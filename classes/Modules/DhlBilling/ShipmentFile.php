<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use InvalidArgumentException;
use RuntimeException;

final class ShipmentFile
{
    public function parse(string $path, string $filename): array
    {
        if (!is_file($path) || !is_readable($path) || filesize($path) > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('DHL-Datei nicht lesbar oder groesser als 10 MiB.');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $source = match ($extension) {
            'txt', 'csv' => $this->csv($path),
            'xlsx' => (new XlsxReader())->rows($path),
            default => throw new InvalidArgumentException('Erwartet wird eine TXT-, CSV- oder XLSX-Datei.'),
        };
        $format = $extension === 'xlsx' ? 'Excel' : 'CSV';
        $invoice = $this->biaInvoice($filename);
        $rows = [];
        $header = null;
        $footer = false;
        foreach ($source as $fields) {
            $fields = array_map('trim', $fields);
            if (!array_filter($fields, 'strlen')) {
                continue;
            }
            if ($header === null) {
                if ($format === 'CSV' && ($fields[0] ?? '') === '1') {
                    $format = 'ESN216';
                    $header = [];
                    $name = $fields[2] ?? '';
                    $this->checkInvoice($invoice, $this->biaInvoice($name));
                    // Das DHL-Muster verwendet im Kopf RS02_2155_Rechnung-Abrechnung.
                    if (preg_match('/^RS02[_ ]\d+[_ ](\d+)-/i', $name, $match)) {
                        $this->checkInvoice($invoice, $match[1]);
                    }
                } else {
                    $header = $this->columns($fields);
                }
                continue;
            }
            if ($footer) {
                throw new InvalidArgumentException('Unerwartete Daten nach ESN-Fusssatz.');
            }
            if ($format === 'ESN216' && $fields[0] === '3') {
                if (!ctype_digit($fields[1] ?? '') || (int)$fields[1] !== count($rows)) {
                    throw new InvalidArgumentException('Anzahl der ESN-Datensaetze stimmt nicht.');
                }
                $footer = true;
                continue;
            }
            if (count($rows) >= 20000) {
                throw new InvalidArgumentException('Maximal 20000 DHL-Positionen erlaubt.');
            }
            if ($format === 'ESN216') {
                if ($fields[0] !== '2' || !isset($fields[54]) || ($fields[53] !== '' && $fields[54] !== 'KGM')) {
                    throw new InvalidArgumentException('Ungueltige ESN-216-Position oder Gewichtseinheit.');
                }
                $tracking = $fields[2];
                $product = $fields[50];
                $service = $fields[51];
                $weight = $fields[53];
                $amountCents = null;
            } else {
                if (isset($header['invoice'])) {
                    $number = $fields[$header['invoice']] ?? '';
                    if ($number === '') {
                        throw new InvalidArgumentException('Rechnungsnummer in DHL-Position fehlt.');
                    }
                    $this->checkInvoice($invoice, $number);
                }
                $tracking = $fields[$header['tracking']] ?? '';
                $product = $fields[$header['product']] ?? '';
                $service = $fields[$header['service'] ?? -1] ?? '';
                $weight = $fields[$header['weight'] ?? -1] ?? '';
                $amountCents = $this->decimal($fields[$header['amount']] ?? '', 2);
            }
            if ($tracking !== '' && (!preg_match('/^[a-z0-9][a-z0-9-]{0,38}$/iD', $tracking)
                || preg_match('/^\d+e[+-]\d+$/iD', $tracking))) {
                throw new InvalidArgumentException('Sendungsnummer ungueltig. Als Text exportieren.');
            }
            if (strlen($product) > 512 || strlen($service) > 2048) {
                throw new InvalidArgumentException('Zu lange Produkt- oder Servicebezeichnung.');
            }
            $weightGrams = $weight === '' ? null : $this->decimal($weight, 3);
            $rows[] = compact('tracking', 'product', 'service', 'weightGrams', 'amountCents');
        }
        if ($format === 'ESN216' && !$footer) {
            throw new InvalidArgumentException('ESN-Fusssatz fehlt.');
        }
        if (!$rows) {
            throw new InvalidArgumentException('Keine DHL-Positionen gefunden.');
        }

        return compact('invoice', 'format', 'rows');
    }

    private function biaInvoice(string $name): string
    {
        return preg_match('/^BIACSV(\d{1,32})_\d+/i', $name, $match) ? $match[1] : '';
    }

    private function checkInvoice(string &$invoice, string $number): void
    {
        if ($number === '') {
            return;
        }
        if (!preg_match('/^\d{1,32}$/D', $number) || ($invoice !== '' && $invoice !== $number)) {
            throw new InvalidArgumentException('Ungueltige oder abweichende DHL-Rechnungsnummer.');
        }
        $invoice = $number;
    }

    private function columns(array $fields): array
    {
        $columns = [];
        foreach ($fields as $index => $field) {
            $key = match (strtolower(preg_replace('/[\s.-]+/', '', $field))) {
                'rechnungsnummer', 'invoicenumber', 'invoiceno' => 'invoice',
                'sendungsnummer', 'shipmentnumber', 'trackingnumber' => 'tracking',
                'bezeichnung', 'description' => 'product',
                'produkt', 'product' => 'code',
                'service', 'services' => 'service',
                'abrechnungsgewicht', 'gewicht', 'billingweight', 'chargeableweight' => 'weight',
                'nettobetrag', 'netamount' => 'amount',
                default => null,
            };
            if ($key !== null) {
                if (isset($columns[$key])) {
                    throw new InvalidArgumentException('Doppelte Spalte in DHL-Datei.');
                }
                $columns[$key] = $index;
            }
        }
        $columns['product'] ??= $columns['code'] ?? null;
        if (!isset($columns['tracking'], $columns['product'], $columns['amount'])) {
            throw new InvalidArgumentException('DHL-Spalten Sendungsnummer, Bezeichnung oder Nettobetrag fehlen.');
        }
        return $columns;
    }

    private function decimal(string $value, int $scale): int
    {
        if (!preg_match('/^(-?)(\d{1,9})(?:[.,](\d+))?$/D', $value, $parts)
            || ($scale === 3 && $parts[1] === '-')) {
            throw new InvalidArgumentException('Ungueltiger DHL-Nettobetrag oder Gewichtsangabe.');
        }
        $fraction = rtrim($parts[3] ?? '', '0');
        if (strlen($fraction) > $scale) {
            throw new InvalidArgumentException('Zu viele Nachkommastellen in DHL-Position.');
        }
        return (int)($parts[1] . $parts[2] . str_pad($fraction, $scale, '0'));
    }

    private function csv(string $path): iterable
    {
        $stream = fopen($path, 'rb');
        if (!$stream) {
            throw new RuntimeException('DHL-Datei konnte nicht geoeffnet werden.');
        }
        $delimiter = null;
        $line = '';
        while (($part = fgets($stream, 65537)) !== false) {
            $line .= $part;
            if (strlen($line) >= 65536) {
                throw new InvalidArgumentException('Zu lange DHL-Zeile.');
            }
            if (substr_count($line, '"') % 2 !== 0) {
                continue;
            }
            if (trim($line) !== '') {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
                if (!mb_check_encoding($line, 'UTF-8')) {
                    $line = mb_convert_encoding($line, 'UTF-8', 'Windows-1252');
                }
                $delimiter ??= str_contains($line, ';') ? ';' : ',';
                $fields = str_getcsv($line, $delimiter, '"', '');
                if (count($fields) > 128 || str_contains($line, "\0")) {
                    throw new InvalidArgumentException('Ungueltige DHL-Textdatei.');
                }
                yield $fields;
            }
            $line = '';
        }
        if ($line !== '' || !feof($stream)) {
            throw new InvalidArgumentException('Unvollstaendige DHL-Textdatei.');
        }
    }
}
