<?php

// Offline: php tests/dhl_lexware_upload.php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException;
use Xentral\Modules\LexwareOffice\Service\LexwareOfficeApiClient;

require __DIR__.'/../vendor/autoload.php';

$passed = $failed = 0;
function check(bool $ok, string $label): void
{
    global $passed, $failed;
    $ok ? ++$passed : ++$failed;
    printf("[%s] %s\n", $ok ? 'PASS' : 'FAIL', $label);
}

$mock = new MockHandler();
$client = new LexwareOfficeApiClient(new Client([
    'base_uri' => 'https://api.lexware.io/v1/',
    'handler' => HandlerStack::create($mock),
]));
$path = tempnam(__DIR__, 'lexware-');
if ($path === false) {
    throw new RuntimeException('Testdatei konnte nicht angelegt werden.');
}
$key = bin2hex(random_bytes(16));
$pdf = "%PDF-1.7\n%\x00\xFF\n%%EOF\n";
$ids = ['id' => 'file-42', 'voucherId' => 'voucher-7'];
$success = new Response(202, [], json_encode($ids + ['ignored' => true]));
$expectFailure = static function (string $label, int $code, string $filename = 'DHL.pdf') use ($client, $key, $path): void {
    try {
        $client->uploadIncomingVoucher($key, $path, $filename);
        check(false, $label);
    } catch (LexwareOfficeException $e) {
        check($e->getCode() === $code && !str_contains((string)$e, $key), $label);
    }
};

try {
    file_put_contents($path, $pdf);
    $mock->append($success);
    check($client->uploadIncomingVoucher($key, $path, 'DHL 42.PDF') === $ids, '202 liefert beide IDs');
    $request = $mock->getLastRequest();
    check($request->getMethod() === 'POST' && (string)$request->getUri() === 'https://api.lexware.io/v1/files'
        && $request->getHeaderLine('Authorization') === 'Bearer '.$key
        && $request->getHeaderLine('Accept') === 'application/json', 'Belegeingang und Authentifizierung');
    $body = (string)$request->getBody();
    check(str_starts_with($request->getHeaderLine('Content-Type'), 'multipart/form-data; boundary=')
        && str_contains($body, 'name="type"') && str_contains($body, "\r\n\r\nvoucher\r\n")
        && str_contains($body, 'name="file"; filename="DHL 42.PDF"')
        && str_contains($body, 'Content-Type: application/pdf')
        && str_contains($body, "\r\n\r\n".$pdf."\r\n"), 'Multipart mit type=voucher und unveraendertem PDF');

    foreach (['{"id":"f"}', '{"voucherId":"v"}', '{"id":" ","voucherId":"v"}',
        '{"id":"f","voucherId":[]}', 'invalid'] as $response) {
        $mock->append(new Response(202, [], $response));
        $expectFailure('Unklare Antwort: '.$response, 0);
    }
    foreach ([400 => 400, 401 => 401, 406 => 406, 408 => 0, 429 => 429, 503 => 0] as $status => $code) {
        $mock->append(new Response($status, [], json_encode(['message' => $key])));
        $expectFailure("HTTP $status ergibt Code $code ohne Zugangsdaten", $code);
    }
    $mock->append(new ConnectException($key, new Request('POST', 'files')));
    $expectFailure('Verbindungsabbruch bleibt unklar', 0);

    $expectFailure('Falsche Dateiendung', 0, 'DHL.xml');
    $expectFailure('Ungueltiger Multipart-Dateiname', 0, "DHL\r\nX-Header: test.pdf");
    file_put_contents($path, 'kein PDF');
    $expectFailure('Falsche Dateisignatur', 0);
    file_put_contents($path, '');
    $expectFailure('Leere Datei', 0);
    file_put_contents($path, str_pad($pdf, LexwareOfficeApiClient::MAX_UPLOAD_FILE_BYTES, ' '));
    $mock->append($success);
    check($client->uploadIncomingVoucher($key, $path, 'DHL.pdf') === $ids, 'Genau 5 MB erlaubt');
    file_put_contents($path, ' ', FILE_APPEND);
    $expectFailure('Ein Byte ueber 5 MB', 0);
} finally {
    unlink($path);
}
$expectFailure('Fehlende Datei', 0);
printf("%d PASS, %d FAIL\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
