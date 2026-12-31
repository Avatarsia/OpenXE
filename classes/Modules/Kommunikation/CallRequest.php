<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use RuntimeException;

final class CallRequest
{
    public const MAX_BYTES = 512;

    public static function deviceKey(string $device): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $device)) {
            throw new DomainException('Ungueltige Geraetekennung.');
        }
        $master = getenv('OPENXE_CALL_KEY');
        if (!is_string($master) || !preg_match('/^[0-9a-f]{64}$/D', $master)) {
            throw new RuntimeException('OPENXE_CALL_KEY fehlt oder ist ungueltig.');
        }

        return hash_hmac('sha256', "openxe-device-v1\n" . $device, hex2bin($master), true);
    }

    public static function verify(string $device, string $signature, string $body, int $now): array
    {
        if (strlen($body) > self::MAX_BYTES || !preg_match('/^[0-9a-f]{64}$/D', $signature)) {
            throw new DomainException('Ungueltige Anrufmeldung.');
        }
        $expected = hash_hmac('sha256', "openxe-call-v1\n$device\n$body", self::deviceKey($device));
        if (!hash_equals($expected, $signature)) {
            throw new DomainException('Ungueltige Signatur.');
        }

        $data = json_decode($body, true, 3);
        if (!is_array($data) || count($data) !== 3
            || !is_string($data['event'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $data['event'])
            || !is_string($data['caller'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $data['caller'])
            || !is_int($data['at'] ?? null) || $data['at'] < $now - 60 || $data['at'] > $now + 15
            || json_encode($data) !== $body) {
            throw new DomainException('Ungueltige oder veraltete Anrufmeldung.');
        }

        return $data;
    }

    /** Match complete international numbers or domestic German numbers only. */
    public static function normalize(string $value, string $country): ?string
    {
        $value = str_replace([' ', '-', '/', '.', "\u{00a0}"], '', $value);
        $value = preg_replace('/^(?:\+|00)49\(0\)/', '+49', $value);
        $value = preg_replace('/\(([0-9]+)\)/', '$1', $value);
        if (str_starts_with($value, '00')) {
            $value = '+' . substr($value, 2);
        } elseif (str_starts_with($value, '0') && in_array(strtoupper(trim($country)), ['', 'DE', 'D', 'DEU', 'DEUTSCHLAND'], true)) {
            $value = '+49' . substr($value, 1);
        }

        return preg_match('/^\+(?!490)[1-9][0-9]{7,14}$/D', $value) ? $value : null;
    }

    public static function match(array $row, string $key, string $event, string $caller): ?string
    {
        foreach (['telefon', 'mobil'] as $field) {
            $number = self::normalize((string)$row[$field], (string)$row['land']);
            if ($number !== null && hash_equals(hash_hmac('sha256', "caller\n$event\n$number", $key), $caller)) {
                return $number;
            }
        }

        return null;
    }
}
