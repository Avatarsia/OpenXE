<?php

// Standalone: php tests/dhl_billing_parser.php
declare(strict_types=1);

use Xentral\Modules\DhlBilling\ShipmentFile;

require __DIR__ . '/../classes/Modules/DhlBilling/ShipmentFile.php';
require __DIR__ . '/../classes/Modules/DhlBilling/XlsxReader.php';

$path = tempnam(sys_get_temp_dir(), 'billing');
$parser = new ShipmentFile();
$checks = 0;
$check = static function (bool $ok, string $test) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException("Fehlgeschlagen: $test");
    }
    ++$checks;
};
$reject = static function (string $file, string $reason) use ($parser, $path, $check): void {
    try {
        $parser->parse($path, $file);
    } catch (InvalidArgumentException $exception) {
        $check(str_contains($exception->getMessage(), $reason), $exception->getMessage());
        return;
    }
    throw new RuntimeException("Fehlende Ablehnung: $reason");
};

try {
    $record = array_fill(0, 61, '');
    $record[0] = '2';
    $record[1] = '00000001';
    $record[2] = '004567891234';
    $record[50] = 'DHL Paket';
    $record[51] = 'Service A,Service B';
    $record[53] = '17.17';
    $record[54] = 'KGM';
    $txt = "1;100;RS02_2155_012345-54321;20221224;\r\n" . implode(';', $record) . ";\r\n";
    $file = 'BIACSV012345_0123456789.txt';
    file_put_contents($path, $txt . '3;1');
    $result = $parser->parse($path, $file);
    $check($result['format'] === 'ESN216' && $result['invoice'] === '012345', 'ESN-Kopf');
    $check($result['rows'] === [[
        'tracking' => '004567891234', 'product' => 'DHL Paket', 'service' => 'Service A,Service B',
        'weightGrams' => 17170, 'amountCents' => null,
    ]], 'ESN-Feldzuordnung');
    $reject('BIACSV012346_0123456789.txt', 'Rechnungsnummer');
    file_put_contents($path, $txt);
    $reject($file, 'Fusssatz');
    file_put_contents($path, $txt . '3;2');
    $reject($file, 'Anzahl');
    file_put_contents($path, str_replace('KGM', 'LBR', $txt) . '3;1');
    $reject($file, 'Gewichtseinheit');
    file_put_contents($path, $txt . "3;1\n3;0");
    $reject($file, 'nach ESN');

    $csv = "\xEF\xBB\xBFRechnungsnummer;Produkt;Bezeichnung;Sendungsnummer;\"Abrechnungs-\ngewicht\";Nettobetrag;Gesamt - Nettobetrag\r\n"
        . "00001;1001;\"Paket; Inland\";0034043462967181054D;4,440;6,95;7,06\r\n"
        . "00001;2002;Zuschlag;0034043462967181054D;0;0,11;7,06\r\n";
    file_put_contents($path, $csv);
    $result = $parser->parse($path, 'export.csv');
    $check($result['invoice'] === '00001' && $result['format'] === 'CSV', 'CSV-Kopf');
    $check($result['rows'][0] === [
        'tracking' => '0034043462967181054D', 'product' => 'Paket; Inland', 'service' => '',
        'weightGrams' => 4440, 'amountCents' => 695,
    ], 'CSV-Position');
    $check(array_column($result['rows'], 'amountCents') === [695, 11], 'Einzelpreise');
    file_put_contents($path, $csv . "00002;2002;Zuschlag;0034043462967181054D;0;0,11;7,06");
    $reject('export.csv', 'Rechnungsnummer');
    $header = "Sendungsnummer,Produkt,Nettobetrag\n";
    file_put_contents($path, $header . ",Geb\xFChr,-1.30");
    $result = $parser->parse($path, 'export.csv');
    $check($result['invoice'] === '' && $result['rows'][0]['tracking'] === ''
        && $result['rows'][0]['amountCents'] === -130 && $result['rows'][0]['product'] === "Geb\u{FC}hr", 'Windows-1252');
    file_put_contents($path, $header . "1.21E+17,Paket,1");
    $reject('export.csv', 'Sendungsnummer');
    file_put_contents($path, $header . "00345678,Paket,1.123");
    $reject('export.csv', 'Nachkommastellen');
    file_put_contents($path, $header . str_repeat("00345678,Paket,1\n", 20001));
    $reject('export.csv', '20000');
    $reject('export.xls', 'TXT');

    $xlsx = static function (string $sheet, bool $large = false) use ($path): void {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>Sendungsnummer</t></si><si><t>0000123456789</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        if ($large) {
            $zip->addFromString('xl/padding', str_repeat('0', 32 * 1024 * 1024));
        }
        $zip->close();
    };
    $sheet = '<worksheet><sheetData><row r="1">'
        . '<c r="N1" t="s"><v>0</v></c><c r="L1" t="inlineStr"><is><t>Bezeichnung</t></is></c>'
        . '<c r="AE1" t="inlineStr"><is><t>Abrechnungsgewicht</t></is></c>'
        . '<c r="AF1" t="inlineStr"><is><t>Nettobetrag</t></is></c></row>'
        . '<row r="2"><c r="N2" t="s"><v>1</v></c><c r="L2" t="inlineStr"><is><t>Paket</t></is></c>'
        . '<c r="AE2"><v>2.005</v></c><c r="AF2"><v>0.29</v></c></row></sheetData></worksheet>';
    $xlsx($sheet);
    $result = $parser->parse($path, 'test.xlsx');
    $check($result['format'] === 'Excel' && $result['rows'] === [[
        'tracking' => '0000123456789', 'product' => 'Paket', 'service' => '', 'weightGrams' => 2005, 'amountCents' => 29,
    ]], 'XLSX mit fehlenden Zellen und Textverweisen');
    $xlsx(str_replace('Nettobetrag', 'Gesamt - Nettobetrag', $sheet));
    $reject('test.xlsx', 'Spalten');
    $xlsx('<!DOCTYPE worksheet>' . $sheet);
    $reject('test.xlsx', 'unsichere');
    $xlsx(str_replace('<v>0.29', '<f>1+2</f><v>0.29', $sheet));
    $reject('test.xlsx', 'Formeln');
    $xlsx(str_replace('</worksheet>', '', $sheet));
    $reject('test.xlsx', 'Unvollstaendige');
    $xlsx($sheet, true);
    $reject('test.xlsx', '32 MiB');

    echo "$checks Tests bestanden, 0 fehlgeschlagen\n";
} finally {
    unlink($path);
}
