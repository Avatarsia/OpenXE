<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Xentral\Modules\DhlBilling\BillingInbox;
use Xentral\Modules\DhlBilling\BillingService;
use Xentral\Modules\DhlBilling\SftpInbox;
use Xentral\Modules\LexwareOffice\Service\LexwareOfficeApiClient;

if (PHP_SAPI !== 'cli') {
    exit;
}
$db = require __DIR__ . '/dhl_test_database.php';
$xml = require __DIR__ . '/dhl_invoice_fixture.php';
$mock = new MockHandler();
$api = new LexwareOfficeApiClient(new Client([
    'base_uri' => 'https://example.invalid/v1/', 'handler' => HandlerStack::create($mock),
]));
$key = null;
$billing = new BillingService($db, $api, static function () use (&$key) { return $key; });
foreach (['dhl_billing_invoice', 'dhl_billing_line'] as $table) {
    $definition = $db->fetchRow("SHOW CREATE TABLE $table")['Create Table'];
    $db->perform(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition));
}
foreach ([
    'versandpakete (id INT, tracking VARCHAR(100), gewicht VARCHAR(10), status VARCHAR(32), lieferschein_ohne_pos INT, versandart VARCHAR(32))',
    'versandarten (type VARCHAR(32), modul VARCHAR(32))',
    'versandpaket_lieferschein_position (versandpaket INT, lieferschein_position INT)',
    'lieferschein_position (id INT, lieferschein INT)',
    'lieferschein (id INT, belegnr VARCHAR(20), auftragid INT)',
    'auftrag (id INT, belegnr VARCHAR(20))',
] as $definition) {
    $db->perform('CREATE TEMPORARY TABLE ' . $definition);
}
$db->perform("INSERT INTO versandarten VALUES ('paket', 'dhl_rest'), ('alt', 'dhl'), ('fremd', 'other')");
$db->perform("INSERT INTO versandpakete VALUES (4, '00301', '1.250', 'versendet', 0, 'paket'),
    (5, 'AA2', '1,0', 'storniert', 12, 'alt'), (6, '00301', '1.250', 'versendet', 0, 'fremd')");
$db->perform("INSERT INTO auftrag VALUES (101, 'A101')");
$db->perform("INSERT INTO lieferschein VALUES (12, 'L12', 101)");
$db->perform("INSERT INTO lieferschein_position VALUES (5, 12)");
$db->perform("INSERT INTO versandpaket_lieferschein_position VALUES (4, 5)");
$check = static function (bool $ok, string $test) {
    if (!$ok) {
        throw new RuntimeException("FAIL $test");
    }
    echo "PASS $test\n";
};
$reject = static function (callable $call, string $label) use ($check) {
    try {
        $call();
    } catch (DomainException | InvalidArgumentException $exception) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
// Exercise the actual install and upgrade statements without booting the installer.
$schema = file_get_contents(__DIR__ . '/../database/struktur.sql');
$upgrade = file_get_contents(__DIR__ . '/../upgrade/data/upgrade.php');
preg_match('/CREATE TABLE `prozessstarter` [^;]+;/', $schema, $tableSql);
preg_match("/INSERT INTO prozessstarter [^;]*'dhl_billing'[^;]*;/", $schema, $installSql);
preg_match("/INSERT INTO prozessstarter[^\"]*'dhl_billing'[^\"]*/", $upgrade, $upgradeSql);
$db->perform(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $tableSql[0]));
$db->perform($installSql[0]);
$check((int)$db->fetchValue("SELECT COUNT(*) FROM prozessstarter WHERE parameter='dhl_billing' AND aktiv=0 AND periode=15") === 1,
    'Neue Installation deaktiviert den Prozessstarter');
$db->perform('DELETE FROM prozessstarter');
$db->perform($upgradeSql[0]);
$check((int)$db->fetchValue("SELECT COUNT(*) FROM prozessstarter WHERE parameter='dhl_billing' AND aktiv=0") === 1,
    'Upgrade registriert den Prozessstarter deaktiviert');
$db->perform("UPDATE prozessstarter SET aktiv=1, periode=45 WHERE parameter='dhl_billing'");
$db->perform($upgradeSql[0]);
$check((int)$db->fetchValue('SELECT COUNT(*) FROM prozessstarter') === 1
    && (int)$db->fetchValue('SELECT periode FROM prozessstarter WHERE aktiv=1') === 45,
    'Upgrade behaelt manuelle Konfiguration bei');
$directory = sys_get_temp_dir() . '/dhl-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$pdf = $directory . '/rechnung.pdf';
$csv = $directory . '/pakete.csv';
$header = "Sendungsnummer;Bezeichnung;Service;Gewicht;Nettobetrag\n";
$source = $header . "00301;Paket;;1,250;5,40\n00301;;Service;;0,59\nAA2;Paket;;0,500;6,30\n";
$success = new Response(202, [], '{"id":"file-a","voucherId":"voucher-a"}');
$state = static fn($id) => $billing->detail($id)['state'];
$xml = str_replace('DHL &amp; Test', 'DHL Paket GmbH', $xml);
$original = invoicePdf([[gzcompress($xml), '/Filter/FlateDecode']]);
try {
    file_put_contents($pdf, $original);
    file_put_contents($csv, $source);
    $reject(fn() => $billing->import(null, null), 'Leerer Import gesperrt');
    $reject(fn() => $billing->import(null, $csv, 'a.csv'), 'Fehlende Rechnungsnummer');
    $reject(fn() => $billing->import($pdf, null, '', '999'), 'Abweichende PDF-Nummer');
    $reject(fn() => $billing->import($pdf, $csv, 'BIACSV123_1.csv'), 'Abweichende Positionsnummer');
    $id = $billing->import(null, $csv, 'a.csv', '0012345');
    $reject(fn() => $billing->send($id), 'Positionen ohne PDF nicht sendbar');
    $check($billing->import($pdf, null) === $id, 'PDF ergaenzt vorhandene Positionen');
    $check($billing->import($pdf, $csv, 'a.csv') === $id && count($billing->invoices()) === 1, 'Import idempotent');
    $check($billing->known(hash_file('sha256', $pdf)) && $billing->known(hash_file('sha256', $csv)), 'Beide Dateien bekannt');
    $detail = $billing->detail($id);
    $check($detail['number'] === '0012345' && $detail['seller'] === 'DHL Paket GmbH'
        && $detail['sumCents'] === 1229 && (int)$detail['net_cents'] === 1229, 'Nettoabgleich in Cent und fuehrende Nullen');
    [$a, $b] = $detail['shipments'];
    $check($a['orders'] === [101 => 'A101'] && $a['deliveries'] === [12 => 'L12'] && $a['issues'] === []
        && $a['amountCents'] === 599 && $a['localGrams'] === 1250, 'MariaDB Zuordnung, Gewicht und Zuschlag');
    $check(in_array('Paket storniert', $b['issues']) && in_array('Gewicht weicht ab', $b['issues']), 'Auffaellige Sendung');
    $reject(fn() => $billing->import(null, $csv, 'a.csv', '002'), 'Identische Datei unter anderer Nummer');
    $check(count($billing->invoices()) === 1, 'Fehler rollt Kopf zurueck');
    file_put_contents($csv, $header . "00301;Andere;;1,25;5,40\n");
    $reject(fn() => $billing->import(null, $csv, 'a.csv', '0012345'), 'Kein Ueberschreiben bestehender Positionen');
    $second = $billing->import(null, $csv, 'a.csv', '002');
    $check(str_contains(implode(' ', $billing->detail($second)['shipments'][0]['issues']), '0012345'), 'Mehrfachabrechnung sichtbar');
    $reject(fn() => $billing->send($id), 'Fehlender API-Key verhindert Versand');
    $key = bin2hex(random_bytes(16));
    $mock->append($success);
    $billing->send($id, true);
    $check(str_contains((string)$mock->getLastRequest()->getBody(), $original), 'Unveraendertes BLOB bis zum Multipart-Request');
    $check($state($id) === 'sent' && $billing->detail($id)['voucher_id'] === 'voucher-a', 'Beleg-ID gespeichert');
    $reject(fn() => $billing->send($id), 'Zweiter Upload gesperrt');
    file_put_contents($pdf, invoicePdf());
    $billing->import($pdf, null, '', '002');
    $mock->append(new Response(403), $success);
    $billing->send($second, true);
    $check($mock->count() === 2, 'Kein automatischer Versand ohne eindeutiges ZUGFeRD');
    $reject(fn() => $billing->send($second), 'HTTP-Ablehnung gemeldet');
    $check($state($second) === 'rejected', 'Eindeutige Ablehnung');
    $billing->send($second);
    $check($state($second) === 'sent', 'Bewusster zweiter Versuch moeglich');
    file_put_contents($pdf, invoicePdf([[str_replace('0012345', '000003', $xml), '']]));
    $third = $billing->import($pdf, null);
    $mock->append(new Response(503));
    $reject(fn() => $billing->send($third), 'Unklare Lexware-Antwort gemeldet');
    $check($state($third) === 'uncertain', 'Unbestaetigte Uebergabe gesperrt');
    $reject(fn() => $billing->send($third), 'Kein blinder Retry');
    file_put_contents($pdf, invoicePdf([[str_replace('0012345', '000004', $xml), '']]));
    file_put_contents($csv, "Rechnungsnummer;" . $header . str_repeat("000004;A;Paket;;1,2;0,01\n", 121));
    touch($pdf, time() - 90);
    touch($csv, time() - 90);
    putenv('DHL_BILLING_SFTP_URL=');
    $inbox = new BillingInbox($billing, new SftpInbox());
    $mock->append($success);
    $check($inbox->run($directory, true) === [] && $mock->count() === 0, 'Vollstaendiger Ordnerlauf mit Mock-API');
    $fourth = $billing->invoices(0, 1)[0];
    $check($fourth['number'] === '000004' && $fourth['state'] === 'sent'
        && $billing->detail((int)$fourth['id'])['sumCents'] === 121, 'Mehrere SQL-Batches und PDF verknuepft');
    $check($inbox->run($directory, true) === [] && count($billing->invoices()) === 4, 'Zweiter Ordnerlauf ohne Duplikate');
} finally {
    unlink($pdf);
    unlink($csv);
    rmdir($directory);
}
