<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

final class MailSignature
{
    private const REPLY = '/^(?:>|(?:von|from|gesendet|sent|betreff|subject) *:|.*\b(?:schrieb|wrote)\b'
        . '|[-_ ]*(?:original[- ]?message|(?:begin )?forwarded message|urspr(?:u|ue|\x{fc})ngliche nachricht|'
        . '(?:anfang der )?weitergeleitete[n]? nachricht)|_{5,})/iu';
    private const SIGNOFF = '/^(?:--+|mfg|lg|vg|(?:mit )?(?:(?:freundlich|best|viel|lieb|herzlich)(?:en|e) )?'
        . 'gr(?:u|ue|\x{fc})(?:ss|\x{df})(?:e|en)?|(?:kind |best )?regards)[,.!]?$/iu';
    private const STREET = '/^(?!Bitte |Versand |Lieferung |An |Adresse )\p{Lu}[\p{L} .-]{0,80}'
        . '(?:stra(?:ss|\x{df})e|str\.|weg|platz|gasse|ring|allee|damm|ufer|'
        . 'markt|steig|chaussee|berg|hof|park) \d{1,5}(?: ?[a-z]|[-\/]\d{1,5})?$/iu';
    private const COUNTRY = [
        'DE' => ['D', 'DE', 'Deutschland', 'Germany'],
        'AT' => ['A', 'AT', 'Austria', 'Oesterreich', "\u{d6}sterreich"],
        'CH' => ['CH', 'Schweiz', 'Switzerland'],
    ];

    /** Only for the current sender's decoded plain text. */
    public static function extract(string $text, string $peer, string $mailbox): array
    {
        if ($peer === '' || strcasecmp($peer, $mailbox) === 0 || !preg_match('//u', $text)) {
            return [];
        }
        $explicit = false;
        $otherContact = false;
        $newParagraph = false;
        $block = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim(preg_replace('/\h+/u', ' ', $line));
            if (preg_match(self::REPLY, $line)) {
                break;
            }
            if (!$explicit && preg_match(self::SIGNOFF, $line)) {
                $explicit = true;
                $otherContact = false;
                $block = [];
            } elseif ($line !== '') {
                if (preg_match('/\b(?:(?:liefer|rechnungs|versand)(?:adresse|anschrift)|ansprechpartner)\b/iu', $line)) {
                    $otherContact = true;
                }
                if ($newParagraph) {
                    $block = [];
                    $newParagraph = false;
                }
                $block[] = $line;
            } elseif (!$explicit) {
                $newParagraph = true;
            }
        }
        if ($otherContact || !$block || count($block) > 30) {
            return [];
        }
        $signature = implode("\n", $block);
        preg_match_all('/[^\s<>()\[\],;:|@]{1,100}@[\w.-]+/u', $signature, $emails);
        foreach ($emails[0] as $email) {
            if (strcasecmp(rtrim($email, '.'), $peer) !== 0) {
                return [];
            }
        }

        $lines = preg_split('/ *(?:\n|[|;,\x{2022}\x{b7}]) */u', $signature, -1, PREG_SPLIT_NO_EMPTY);
        $addresses = [];
        $phones = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::STREET, $line)) {
                $address = self::address($line, $lines[$i + 1] ?? '', $lines[$i + 2] ?? '');
                if ($address) {
                    $addresses[$line . "\n" . $lines[$i + 1]] = $address;
                }
            }
            if (preg_match('/^(tel(?:efon|ephone)?|phone|festnetz|mobile?|handy|t|m)\.?(?:(?: *: *| )(.*))?$/i', $line, $match)) {
                $number = $match[2] ?? '';
                if ($explicit && $number === '') {
                    $number = $lines[$i + 1] ?? '';
                }
                if (self::validPhone($number)) {
                    $digits = preg_replace('/\D/', '', $number);
                    $key = preg_match('/^[mh]/i', $match[1]) ? 'mobil' : 'telefon';
                    $phones[$key][$digits] = $number;
                }
            }
        }
        $result = count($addresses) === 1 ? reset($addresses) : [];
        if (!$explicit && !$emails[0]) {
            $name = preg_match('/^\p{Lu}[\p{L}.-]+(?: \p{Lu}[\p{L}.-]+){1,4}$/u', $block[0]);
            if (!$result || !$phones || (!$name && $lines[0] !== $result['strasse'])) {
                return [];
            }
        }
        foreach ($phones as $key => $numbers) {
            if (count($numbers) === 1) {
                $result[$key] = reset($numbers);
            }
        }
        return $result;
    }

    public static function validPhone(string $value): bool
    {
        if (!preg_match('/^(?:\+[1-9]|\(0|0)[0-9 ().\/-]{5,35}[0-9]$/D', $value)) {
            return false;
        }
        $digits = preg_replace('/\D/', '', $value);
        return strlen($digits) >= 7 && strlen($digits) <= 16 && trim($digits, '0') !== '';
    }

    private static function address(string $street, string $city, string $next): array
    {
        if (!preg_match('/^(?:(D|DE|A|AT|CH) *-? *)?(\d{4,5}) (\p{Lu}[\p{L} .()-]{1,70})$/u', $city, $match)) {
            return [];
        }
        if (mb_strlen($match[3]) > 64) {
            return [];
        }
        $address = ['strasse' => $street, 'plz' => $match[2], 'ort' => $match[3]];
        foreach (self::COUNTRY as $code => $names) {
            if (in_array($match[1], $names, true) || in_array($next, $names, true)) {
                if (isset($address['land']) || strlen($match[2]) !== ($code === 'DE' ? 5 : 4)) {
                    return [];
                }
                $address['land'] = $code;
            }
        }
        if (strlen($match[2]) === 5) {
            $address['land'] = 'DE';
        }
        return $address;
    }
}
