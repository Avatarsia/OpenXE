<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

namespace Xentral\Components\WooCommerce;

/** PayPal seller receivable breakdown stored by WooCommerce PayPal Payments. */
final class PpcpPayment
{
    // Reject floats, malformed amounts, rounding and integer overflow on DECIMAL(18,2).
    private static function cents($amount): ?int
    {
        if (!is_string($amount) || !preg_match('/^([0-9]{1,16})(?:\.([0-9]{1,2}))?$/D', $amount, $parts)) {
            return null;
        }
        return (int)($parts[1] . str_pad($parts[2] ?? '', 2, '0'));
    }

    public static function matches(array $order, string $extId, string $transaction, string $total, string $currency): bool
    {
        $paidAt = $order['date_paid_gmt'] ?? '';
        if (($order['payment_method'] ?? null) !== 'ppcp-gateway'
            || !in_array($order['status'] ?? null, ['processing', 'completed'], true)
            || ($order['needs_payment'] ?? null) !== false || ($order['refunds'] ?? null) !== []
            || !is_string($paidAt) || !preg_match('/^[1-9]\d{3}-\d\d-\d\dT\d\d:\d\d:\d\d$/D', $paidAt)
            || gmdate('Y-m-d\TH:i:s', (int)strtotime($paidAt . 'Z')) !== $paidAt
            || !preg_match('/^[1-9][0-9]*$/D', $extId) || (!is_int($order['id'] ?? null) && !is_string($order['id'] ?? null)) || (string)$order['id'] !== $extId
            || !preg_match('/^[A-Z0-9]{17}$/D', $transaction) || ($order['transaction_id'] ?? null) !== $transaction
            || !preg_match('/^[A-Z]{3}$/D', $currency) || ($order['currency'] ?? null) !== $currency
            || !is_array($order['meta_data'] ?? null)) {
            return false;
        }
        $meta = [];
        foreach ($order['meta_data'] as $entry) {
            if (!is_array($entry)) {
                return false;
            }
            $key = $entry['key'] ?? null;
            if (!is_string($key) || !str_starts_with($key, '_ppcp_paypal_')) {
                continue;
            }
            if (array_key_exists($key, $meta)) {
                return false;
            }
            $meta[$key] = $entry['value'] ?? null;
        }
        if (($meta['_ppcp_paypal_payment_mode'] ?? null) !== 'live'
            || ($meta['_ppcp_paypal_payment_source'] ?? null) !== 'paypal'
            || ($meta['_ppcp_paypal_intent'] ?? null) !== 'CAPTURE'
            || !is_string($meta['_ppcp_paypal_order_id'] ?? null)
            || !preg_match('/^[A-Z0-9]{17}$/D', $meta['_ppcp_paypal_order_id'])) {
            return false;
        }
        $receipt = $meta['_ppcp_paypal_fees'] ?? null;
        if (!is_array($receipt)) {
            return false;
        }
        foreach (['gross_amount', 'net_amount', 'paypal_fee'] as $field) {
            if (!is_array($receipt[$field] ?? null) || ($receipt[$field]['currency_code'] ?? null) !== $currency
                || self::cents($receipt[$field]['value'] ?? null) === null) {
                return false;
            }
        }
        $gross = self::cents($receipt['gross_amount']['value']);
        $net = self::cents($receipt['net_amount']['value']);
        $fee = self::cents($receipt['paypal_fee']['value']);
        return $gross > 0 && $net > 0 && $net + $fee === $gross
            && $gross === self::cents($total) && $gross === self::cents($order['total'] ?? null);
    }

    /** Keep PPCP recognizable until invoice release, including for previously queued carts. */
    public static function applyShopRule(array &$cart, array $rules): void
    {
        $order = $cart['order'] ?? null;
        $cart['zahlungsweise'] = 'ppcp-gateway';
        $cart['vorabbezahltmarkieren'] = 0;
        if (count($rules) !== 1 || !is_array($order) || !self::matches(
            $order, (string)($cart['auftrag'] ?? ''), (string)($cart['transaktionsnummer'] ?? ''),
            (string)($cart['gesamtsumme'] ?? ''), (string)($cart['waehrung'] ?? '')
        )) {
            $cart['autoversand'] = $cart['autoversandueberschreiben'] = $cart['fastlane'] = 0;
            return;
        }
        $cart['vorabbezahltmarkieren'] = (int)$rules[0]['vorabbezahltmarkieren'];
        if (empty($rules[0]['autoversand']) || (isset($cart['autoversand']) && !$cart['autoversand'])) {
            $cart['autoversand'] = $cart['autoversandueberschreiben'] = $cart['fastlane'] = 0;
        }
    }

    /** A transaction must cover the recalculated order and must not belong to another order. */
    public static function coversOrder($db, int $id, array $cart): bool
    {
        $row = $db->SelectRow("SELECT a.transaktionsnummer, a.gesamtsumme, a.waehrung
            FROM auftrag a WHERE a.id=$id AND a.zahlungsweise='ppcp-gateway'
              AND NOT EXISTS (SELECT 1 FROM auftrag a2 WHERE a2.id<>a.id AND a2.transaktionsnummer=a.transaktionsnummer)");
        return !empty($row) && is_array($cart['order'] ?? null) && self::matches(
            $cart['order'], (string)($cart['auftrag'] ?? ''), $row['transaktionsnummer'], $row['gesamtsumme'], $row['waehrung']
        );
    }

    /** Recheck a single original receipt against the final invoice. Never book a payment. */
    public static function coversInvoice($db, array $invoice): bool
    {
        $id = (int)($invoice['id'] ?? 0);
        $orderId = (int)($invoice['auftragid'] ?? 0);
        if ($id < 1 || $orderId < 1 || ($invoice['status'] ?? '') !== 'angelegt'
            || ($invoice['zahlungsweise'] ?? '') !== 'ppcp-gateway' || isset($invoice['angezahlt'])
            || self::cents($invoice['ist'] ?? null) !== 0 || !(self::cents($invoice['soll'] ?? null) > 0)) {
            return false;
        }
        $rows = $db->SelectArr("SELECT a.shopextid, a.transaktionsnummer, a.gesamtsumme, a.waehrung,
                    c.warenkorb, c.jsonencoded
            FROM auftrag a
            JOIN shopexport s ON s.id=a.shop AND s.modulename='shopimporter_woocommerce'
            JOIN shopimport_auftraege c ON c.shopid=a.shop AND c.extid=a.shopextid AND c.imported=1 AND c.trash=0
            WHERE a.id=$orderId AND a.status<>'storniert' AND a.zahlungsweise='ppcp-gateway'
              AND a.transaktionsnummer<>'' AND a.shopextid<>''
              AND NOT EXISTS (SELECT 1 FROM auftrag a2 WHERE a2.id<>a.id AND a2.transaktionsnummer=a.transaktionsnummer)
              AND NOT EXISTS (SELECT 1 FROM rechnung r WHERE r.auftragid=a.id AND r.id<>$id AND r.status<>'storniert')
            LIMIT 2");
        if (!is_array($rows) || count($rows) !== 1) {
            return false;
        }
        $row = $rows[0];
        if ($row['waehrung'] !== $invoice['waehrung'] || $row['gesamtsumme'] !== $invoice['soll']) {
            return false;
        }
        $payload = base64_decode((string)$row['warenkorb'], true);
        if ($payload === false) {
            return false;
        }
        try {
            $cart = $row['jsonencoded'] ? json_decode($payload, true, 64, JSON_THROW_ON_ERROR)
                : @unserialize($payload, ['allowed_classes' => false, 'max_depth' => 64]);
        } catch (\Throwable $e) {
            return false;
        }
        return is_array($cart) && is_array($cart['order'] ?? null) && self::matches(
            $cart['order'], $row['shopextid'], $row['transaktionsnummer'], $row['gesamtsumme'], $row['waehrung']
        );
    }
}
