<?php

/**
 * Lexware Office - Fehlerdetail-Verifikation (Standalone, kein PHPUnit).
 *
 * Lexware meldet Validierungsfehler bei POST /v1/vouchers mit HTTP 406 und
 * einem IssueList-Body. Prueft, dass dieser Body in der Exception-Meldung
 * lesbar ankommt statt als generisches "Unerwartete Antwort".
 *
 * Aufruf:
 *     php tests/lexware_error_details.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException;
use Xentral\Modules\LexwareOffice\Service\LexwareOfficeApiClient;

$failures = 0;

function lexwareErrorFor(int $status, string $body): string
{
    $mock = new MockHandler([new Response($status, ['Content-Type' => 'application/json'], $body)]);
    $client = new LexwareOfficeApiClient(new Client([
        'base_uri' => 'https://api.lexware.io/v1/',
        'handler' => HandlerStack::create($mock),
    ]));
    try {
        $client->createVoucher('key', ['type' => 'salesinvoice']);
    } catch (LexwareOfficeException $e) {
        return $e->getMessage();
    }

    return '(keine Exception)';
}

function check(string $name, string $actual, array $mustContain, array $mustNotContain = []): void
{
    global $failures;
    $ok = true;
    foreach ($mustContain as $needle) {
        if (strpos($actual, $needle) === false) {
            $ok = false;
        }
    }
    foreach ($mustNotContain as $needle) {
        if (strpos($actual, $needle) !== false) {
            $ok = false;
        }
    }
    if (!$ok) {
        $failures++;
    }
    printf("[%s] %s\n       %s\n", $ok ? 'PASS' : 'FAIL', $name, $actual);
}

check(
    '406 IssueList wird angezeigt',
    lexwareErrorFor(406, json_encode(['IssueList' => [
        ['i18nKey' => 'not_unique', 'source' => 'voucherNumber', 'type' => 'validation_failure'],
        ['i18nKey' => 'missing_entity', 'source' => 'voucherItems[0].categoryId', 'type' => 'validation_failure'],
    ]])),
    ['HTTP 406', 'voucherNumber: not_unique', 'voucherItems[0].categoryId: missing_entity'],
    ['Unerwartete Antwort']
);

check(
    '406 IssueList ohne source',
    lexwareErrorFor(406, json_encode(['IssueList' => [['i18nKey' => 'invalid_value', 'type' => 'validation_failure']]])),
    ['invalid_value'],
    ['Unerwartete Antwort']
);

check(
    'details-Format bleibt unveraendert',
    lexwareErrorFor(400, json_encode(['message' => 'Bad', 'details' => [['field' => 'contactId', 'message' => 'invalid']]])),
    ['Bad | contactId: invalid']
);

check(
    'unbekannter Body bleibt generisch',
    lexwareErrorFor(406, json_encode(['foo' => 'bar'])),
    ['Unerwartete Antwort von Lexware Office (HTTP 406)']
);

echo $failures === 0 ? "OK\n" : sprintf("%d FAIL\n", $failures);
exit($failures === 0 ? 0 : 1);
