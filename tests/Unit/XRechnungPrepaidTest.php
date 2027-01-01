<?php

// Standalone: php -d extension=pdo_sqlite tests/Unit/XRechnungPrepaidTest.php
use Xentral\Components\Document\DocumentDataService;

require_once __DIR__ . '/../../www/lib/class.erpapi.php';
require_once __DIR__ . '/../../classes/Components/Document/DocumentDataService.php';

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE rechnung (status TEXT, belegnr TEXT, ist DECIMAL(18,2), angezahlt DECIMAL(18,2))');
$insert = $db->prepare('INSERT INTO rechnung VALUES (?, ?, ?, ?)');
$release = "UPDATE rechnung SET " . erpAPI::RECHNUNG_ANZAHLUNG_SQL . "belegnr = '400001', status = 'freigegeben'";
$service = new DocumentDataService(new stdClass());
$positions = [
    ['id' => 1, 'menge' => 1, 'preis' => '100.00', 'rabatt' => 0, 'steuersatz' => '19.00'],
    ['id' => 2, 'menge' => 1, 'preis' => '100.00', 'rabatt' => 0, 'steuersatz' => '7.00'],
];

$cases = [
    // status, belegnr, ist, angezahlt, expected snapshot, expected BT-115
    ['angelegt', '', '20.00', null, '20.00', 206.00],
    ['angelegt', '0', '20.75', null, '20.75', 205.25],
    ['angelegt', 'RESERVED7', '20.75', null, '20.75', 205.25],
    ['angelegt', '', '0.00', null, '0.00', 226.00],
    ['angelegt', '', '-1.00', null, '0.00', 226.00],
    ['angelegt', '', '226.00', null, '226.00', 0.00],
    ['angelegt', '', '226.00', '20.00', '20.00', 206.00],
    ['freigegeben', '400000', '226.00', null, null, 226.00],
    ['versendet', '400000', '226.00', null, null, 226.00],
];
foreach ($cases as $index => [$status, $number, $paid, $snapshot, $expected, $due]) {
    $db->exec('DELETE FROM rechnung');
    $insert->execute([$status, $number, $paid, $snapshot]);
    $db->exec($release);
    $db->exec('UPDATE rechnung SET ist = 226.00');
    $db->exec($release);
    $stored = $db->query('SELECT angezahlt FROM rechnung')->fetchColumn();
    $amount = $stored === null ? null : number_format($stored, 2, '.', '');
    $head = ['waehrung' => 'EUR', 'soll' => '226.00', 'ist' => '226.00', 'angezahlt' => $amount];
    $totals = $service->calculateDocument('rechnung', $head, $positions)['summen'];
    if ($amount !== $expected || $totals['prepaid_amount'] !== (float)$expected || $totals['payable_amount'] !== $due) {
        throw new RuntimeException("Case $index failed: " . json_encode([$head, $totals]));
    }
}
echo count($cases) . " prepaid invoice cases passed.\n";
