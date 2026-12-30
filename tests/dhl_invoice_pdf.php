<?php

// Standalone: php tests/dhl_invoice_pdf.php [path to the public DHL Paket sample PDF]
declare(strict_types=1);

use Xentral\Modules\DhlBilling\InvoicePdf;

require __DIR__ . '/../classes/Modules/DhlBilling/InvoicePdf.php';

$xml = require __DIR__ . '/dhl_invoice_fixture.php';

$reader = new InvoicePdf();
$path = tempnam(sys_get_temp_dir(), 'invoice');
$checks = 0;
$check = static function (bool $ok, string $test) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException("Fehlgeschlagen: $test");
    }
    ++$checks;
};
$inspect = static function (string $pdf) use ($path, $reader): array {
    file_put_contents($path, $pdf);
    return $reader->inspect($path);
};
$reject = static function (string $pdf, string $reason) use ($inspect, $check): void {
    try {
        $inspect($pdf);
    } catch (RuntimeException $exception) {
        $check(str_contains($exception->getMessage(), $reason), $exception->getMessage());
        return;
    }
    throw new RuntimeException("Fehlende Ablehnung: $reason");
};

try {
    $unknown = ['invoice' => '', 'netCents' => null, 'seller' => ''];
    $expected = ['invoice' => '0012345', 'netCents' => 1229, 'seller' => 'DHL & Test'];
    $plain = invoicePdf([[$xml, '']]);
    $flate = '/Filter/FlateDecode';
    $check($inspect($plain) === $expected, 'Unkomprimiertes CII, Kopf-ID, Cent und Verkaeufer');
    $check($inspect(invoicePdf([[gzcompress($xml), $flate]])) === $expected, 'FlateDecode');
    $check($inspect(invoicePdf([[gzcompress($xml), '/Filter [/FlateDecode]']])) === $expected, 'Filter als Array');
    $check($inspect(invoicePdf([[str_replace('0012345', '12X45', $xml), '']]))['invoice'] === '', 'Nur DHL-Ziffern');
    $check($inspect(invoicePdf([[str_replace(':100', ':other', $xml), '']])) === $unknown, 'Fremder Namespace');
    $check($inspect(invoicePdf([[str_replace('12.29', '-0.5', $xml), '']]))['netCents'] === -50, 'Gutschrift');
    foreach (['USD', ''] as $currency) {
        $check($inspect(invoicePdf([[str_replace('EUR', $currency, $xml), '']]))['netCents'] === null, 'Nur EUR');
    }
    $withCurrency = str_replace('<a:TaxBasisTotalAmount>', '<a:TaxBasisTotalAmount currencyID="EUR">', $xml);
    $check($inspect(invoicePdf([[str_replace('>EUR<', '><', $withCurrency), '']])) === $expected, 'EUR am Betrag');
    $reject(invoicePdf([[str_replace('>EUR<', '>USD<', $withCurrency), '']]), 'mehrdeutig');
    $check($inspect(invoicePdf([[str_replace('12.29', '12.291', $xml), '']]))['netCents'] === null, 'Keine Rundung');
    $check($inspect(invoicePdf()) === $unknown, 'PDF ohne Anhang');
    $check($inspect(invoicePdf([['bad data', $flate]])) === $unknown, 'Defektes Flate');
    $check($inspect(invoicePdf([[substr($xml, 0, -8), '']])) === $unknown, 'Defektes XML');
    $check($inspect(invoicePdf([[$xml, '/Filter/ASCII85Decode']])) === $unknown, 'Unbekannter Filter');
    $dtd = '<!DOCTYPE r:CrossIndustryInvoice [<!ENTITY file SYSTEM "file:///missing">]>';
    $check($inspect(invoicePdf([[$dtd . str_replace('0012345', '&file;', $xml), '']])) === $unknown, 'Kein DTD/XXE');

    $reject('not a PDF', 'PDF');
    $reject("%PDF-1.7\n%%EOF\n", 'PDF');
    $reject(substr($plain, 0, -10), 'PDF');
    $reject(str_replace('endstream', 'broken123', $plain), 'PDF');
    $reject(preg_replace('/startxref\n\d+/', "startxref\n0", $plain), 'PDF');
    $reject(invoicePdf([], '/Encrypt 5 0 R'), 'verschluesselt');
    $reject(invoicePdf([], '/En#63rypt 5 0 R'), 'verschluesselt');
    $reject(invoicePdf() . invoicePdf(), 'mehrdeutig');
    $reject(invoicePdf([[$xml, ''], [$xml, '']]), 'mehrdeutig');
    $reject(invoicePdf([[str_replace('0012345', '123</a:ID><a:ID>456', $xml), '']]), 'mehrdeutig');
    $reject(invoicePdf([[str_replace('12.29', '1</a:TaxBasisTotalAmount><a:TaxBasisTotalAmount>2', $xml), '']]), 'mehrdeutig');
    $large = str_repeat(' ', 5 * 1024 * 1024 + 1);
    $check($inspect(str_pad($plain, 5 * 1024 * 1024)) === $expected, 'Genau 5 MiB');
    $reject($large, '5 MiB');
    $reject(invoicePdf([[gzcompress($large), $flate]]), '5 MiB');

    if (isset($argv[1])) {
        $check($reader->inspect($argv[1]) === [
            'invoice' => '1033469107', 'netCents' => 9565, 'seller' => 'DHL Paket GmbH',
        ], 'Deutsche Post Musterrechnung Paket');
    }
    echo "$checks Tests bestanden, 0 fehlgeschlagen\n";
} finally {
    unlink($path);
}
