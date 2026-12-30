<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/bootstrap.php';

use Xentral\Components\WooCommerce\PpcpPayment;

// Synthetic order with the structure returned by the WooCommerce REST API.
function wooPpcpOrder(): array
{
    return [
        'id' => 72, 'payment_method' => 'ppcp-gateway', 'status' => 'processing',
        'total' => '226.00', 'currency' => 'EUR', 'transaction_id' => 'EXAMPLE1234567890',
        'needs_payment' => false, 'date_paid_gmt' => '2026-12-29T11:23:02',
        'refunds' => [],
        'meta_data' => [
            ['key' => '_ppcp_paypal_intent', 'value' => 'CAPTURE'],
            ['key' => '_ppcp_paypal_payment_mode', 'value' => 'live'],
            ['key' => '_ppcp_paypal_payment_source', 'value' => 'paypal'],
            ['key' => '_ppcp_paypal_order_id', 'value' => 'TESTORDER12345678'],
            ['key' => '_ppcp_paypal_fees', 'value' => [
                'gross_amount' => ['currency_code' => 'EUR', 'value' => '226.00'],
                'net_amount' => ['currency_code' => 'EUR', 'value' => '220.30'],
                'paypal_fee' => ['currency_code' => 'EUR', 'value' => '5.70'],
            ]],
        ],
    ];
}


function ppcpImport(array $order, ?array $rules = null, array $changes = []): array
{
    $cart = $changes + [
        'order' => $order, 'auftrag' => 72, 'gesamtsumme' => '226.00', 'waehrung' => 'EUR',
        'transaktionsnummer' => 'EXAMPLE1234567890', 'vorabbezahltmarkieren' => 1,
        'autoversand' => 1, 'autoversandueberschreiben' => 1, 'fastlane' => 1,
    ];
    PpcpPayment::applyShopRule($cart, $rules ?? [['vorabbezahltmarkieren' => '1', 'autoversand' => '1']]);
    return $cart;
}

function checkHeld(array $cart): void
{
    same('ppcp-gateway', $cart['zahlungsweise']);
    foreach (['vorabbezahltmarkieren', 'autoversand', 'autoversandueberschreiben', 'fastlane'] as $field) {
        same(0, $cart[$field], $field);
    }
}

$tests = [
    'paid PPCP uses existing rule and keeps original receipt' => static function () {
        $cart = ppcpImport(wooPpcpOrder());
        same(1, $cart['vorabbezahltmarkieren']);
        same(1, $cart['autoversand']);
        same(wooPpcpOrder(), $cart['order']);
        same('ppcp-gateway', $cart['zahlungsweise']);
    },
    'preserve a shipping hold, disabled rule or missing mapping' => static function () {
        $order = wooPpcpOrder();
        $held = ppcpImport($order, null, ['autoversand' => 0]);
        same(0, $held['autoversand']);
        same(0, $held['autoversandueberschreiben']);
        same(0, $held['fastlane']);
        $rule = ['vorabbezahltmarkieren' => 0, 'autoversand' => 0];
        $cart = ppcpImport($order, [$rule]);
        same(0, $cart['vorabbezahltmarkieren']);
        same(0, $cart['autoversandueberschreiben']);
        checkHeld(ppcpImport($order, []));
        checkHeld(ppcpImport($order, [$rule, $rule]));
    },
    'duplicate payment metadata and missing receipt fail closed' => static function () {
        $order = wooPpcpOrder();
        $order['meta_data'][] = $order['meta_data'][4];
        checkHeld(ppcpImport($order));
        unset($order['meta_data']);
        checkHeld(ppcpImport($order));
    },
    'completed order, decimal strings, correct currency and fees' => static function () {
        $order = wooPpcpOrder();
        $order['status'] = 'completed';
        $order['meta_data'][4]['value']['net_amount']['value'] = '220.3';
        same(1, ppcpImport($order)['vorabbezahltmarkieren']);
    },
    'the shop transaction and order must match' => static function () {
        foreach (['auftrag' => '73', 'transaktionsnummer' => 'OTHERID1234567890', 'waehrung' => 'USD',
            'gesamtsumme' => '225.99'] as $key => $value) {
            checkHeld(ppcpImport(wooPpcpOrder(), null, [$key => $value]));
        }
    },
];
foreach ([
    'unpaid despite processing' => ['needs_payment' => true],
    'pending' => ['status' => 'pending'],
    'on hold' => ['status' => 'on-hold'],
    'no payment date' => ['date_paid_gmt' => null],
    'invalid date' => ['date_paid_gmt' => '2026-02-30T12:00:00'],
    'refund' => ['refunds' => [['total' => '1.00']]],
    'bank transfer' => ['payment_method' => 'bacs'],
    'invoice' => ['payment_method' => 'rechnung'],
    'no transaction' => ['transaction_id' => ''],
    'wrong currency' => ['currency' => 'USD'],
    'zero order' => ['total' => '0.00'],
    'authorization' => ['meta_data' => [0 => ['value' => 'AUTHORIZE']]],
    'sandbox' => ['meta_data' => [1 => ['value' => 'sandbox']]],
    'other source' => ['meta_data' => [2 => ['value' => 'card']]],
    'zero PayPal receipt' => ['meta_data' => [4 => ['value' => ['gross_amount' => ['value' => '0.00']]]]],
    'extra decimals' => ['meta_data' => [4 => ['value' => ['gross_amount' => ['value' => '226.001']]]]],
    'float instead of decimal' => ['meta_data' => [4 => ['value' => ['gross_amount' => ['value' => 226.0]]]]],
    'incorrect net' => ['meta_data' => [4 => ['value' => ['net_amount' => ['value' => '220.29']]]]],
    'different fee currency' => ['meta_data' => [4 => ['value' => ['paypal_fee' => ['currency_code' => 'USD']]]]],
    'no fees' => ['meta_data' => [4 => ['value' => null]]],
    'malformed metadata' => ['meta_data' => [new stdClass()]],
    'malformed receipt' => ['meta_data' => [4 => ['value' => new stdClass()]]],
] as $case => $changes) {
    $tests['hold ' . $case] = static function () use ($changes) {
        checkHeld(ppcpImport(array_replace_recursive(wooPpcpOrder(), $changes)));
    };
}

$tests['recalculated order still matches the unique receipt'] = static function () {
    $db = new class {
        public array $row = [];
        public function SelectRow($sql) { return $this->row; }
    };
    $cart = ppcpImport(wooPpcpOrder());
    check(!PpcpPayment::coversOrder($db, 1, $cart));
    $db->row = array_intersect_key($cart, array_flip(['transaktionsnummer', 'gesamtsumme', 'waehrung']));
    check(PpcpPayment::coversOrder($db, 1, $cart));
    $db->row['gesamtsumme'] = '226.01';
    check(!PpcpPayment::coversOrder($db, 1, $cart));
};

$tests['only first release with unambiguous original cart and matching amounts'] = static function () {
    $db = new class {
        public array $rows = [];
        public function SelectArr($sql) { return $this->rows; }
    };
    $invoice = [
        'id' => 8, 'auftragid' => 2, 'status' => 'angelegt', 'zahlungsweise' => 'ppcp-gateway',
        'ist' => '0.00', 'soll' => '226.00', 'angezahlt' => null, 'waehrung' => 'EUR',
    ];
    $cart = ['order' => wooPpcpOrder()];
    $source = [
        'shopextid' => '72', 'transaktionsnummer' => 'EXAMPLE1234567890', 'gesamtsumme' => '226.00',
        'waehrung' => 'EUR', 'jsonencoded' => '0', 'warenkorb' => base64_encode(serialize($cart)),
    ];
    $db->rows = [$source];
    check(PpcpPayment::coversInvoice($db, $invoice));
    foreach (['ist' => '20.00', 'soll' => '225.99', 'waehrung' => 'USD', 'angezahlt' => '0.00',
        'zahlungsweise' => 'rechnung', 'status' => 'freigegeben', 'auftragid' => 0] as $key => $value) {
        check(!PpcpPayment::coversInvoice($db, [$key => $value] + $invoice), $key);
    }
    $db->rows = [['jsonencoded' => '1', 'warenkorb' => base64_encode(json_encode($cart))] + $source];
    check(PpcpPayment::coversInvoice($db, $invoice));
    foreach ([[], [$source, $source], [['warenkorb' => 'bad data'] + $source],
        [['warenkorb' => base64_encode(serialize(new stdClass()))] + $source],
        [['transaktionsnummer' => 'INVALID1234567890'] + $source]] as $rows) {
        $db->rows = $rows;
        check(!PpcpPayment::coversInvoice($db, $invoice));
    }
};
runTests($tests);
