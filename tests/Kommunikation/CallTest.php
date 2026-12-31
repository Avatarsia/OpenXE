<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\CallRequest;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/CallRequest.php';

$count = 0;
$check = static function (bool $ok, string $test) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
};

// Fixed public test vector, never a provisioning key.
putenv('OPENXE_CALL_KEY=' . str_repeat('ab', 32));
$device = '0123456789abcdef0123456789abcdef';
$key = hash_hmac('sha256', "openxe-device-v1\n$device", str_repeat("\xab", 32), true);
$event = '00112233445566778899aabbccddeeff';
$number = '+493023125000';
$at = 1800000000;
$caller = hash_hmac('sha256', "caller\n$event\n$number", $key);
$body = json_encode(compact('event', 'at', 'caller'), JSON_THROW_ON_ERROR);
$sign = static fn(string $text): string => hash_hmac('sha256', "openxe-call-v1\n$device\n$text", $key);
$signature = $sign($body);
$check(CallRequest::deviceKey($device) === $key, 'Kopplung');
$check($caller === 'bdc19b8ec493b5333b21cedbe5e7b63773ae5a75b890461635b4c5d706acd9b9', 'Pruefwert');
$check($signature === '569e796e19a3b2ed0f8e9668499958281387962540ba940acba88182773786e3', 'Signatur');
foreach ([$at, $at + 60, $at - 15] as $now) {
    $check(CallRequest::verify($device, $signature, $body, $now) === compact('event', 'at', 'caller'), 'Zeitfenster');
}
foreach ([
    [$body, $signature, $at + 61], [$body, $signature, $at - 16],
    [$body, str_repeat('0', 64)], [$body, strtoupper($signature)], [$body, $signature, $at, str_repeat('f', 32)],
    [$body, $signature, $at, ''], [str_replace('1800000000', '1800000001', $body), $signature],
    [''], ['{'], ['[]'], [str_repeat('x', 513)], [$body . "\n"],
    [str_replace('{', '{"at":0,', $body)], [str_replace('{', '{"phone":"private",', $body)],
    [str_replace($caller, $number, $body)], [str_replace($event, 'incoming', $body)],
    [str_replace('1800000000', '"1800000000"', $body)], [str_replace('1800000000', '1800000000.1', $body)],
] as $case) {
    try {
        CallRequest::verify($case[3] ?? $device, $case[1] ?? $sign($case[0]), $case[0], $case[2] ?? $at);
        throw new RuntimeException('Ungueltige Meldung akzeptiert.');
    } catch (DomainException) {
        ++$count;
    }
}

foreach (['030 2312-5000', '+49 (0)30/2312 5000', '0049 (30) 23125000', '(030) 2312.5000', $number] as $phone) {
    $check(CallRequest::normalize($phone, 'DE') === $number, 'Deutsches Format ' . $phone);
}
foreach (['', 'Privat', '112', '23125000', '+4903023125000', '+493023125000 ext. 1', '030 23125000; 030 23125001',
          '+1234567890123456', '+493023125000#', '03023125000' . "\n"] as $invalid) {
    $check(CallRequest::normalize($invalid, 'DE') === null, 'Falsche Nummer erkannt');
}
$check(CallRequest::normalize('03023125000', 'AT') === null, 'Keine fremde Vorwahl erraten');
$check(CallRequest::normalize('0043 1 555 1234', 'AT') === '+4315551234', 'Internationale Nummer');
$row = ['land' => 'DE', 'telefon' => null, 'mobil' => '030 / 23 12 50 00'];
$check(CallRequest::match($row, $key, $event, $caller) === $number, 'Mobil');
$check(CallRequest::match($row, $key, str_repeat('1', 32), $caller) === null, 'Andere Meldung');
$check(CallRequest::match($row, random_bytes(32), $event, $caller) === null, 'Anderes Geraet');
$row['mobil'] = '030 23125001';
$check(CallRequest::match($row, $key, $event, $caller) === null, 'Andere Durchwahl');
putenv('OPENXE_CALL_KEY');
try {
    CallRequest::verify($device, $signature, $body, $at);
    throw new LogicException('Ohne Konfiguration akzeptiert.');
} catch (RuntimeException) {
    ++$count;
}
echo "Anrufe: $count Tests bestanden.\n";
