<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;

/** Raw MIME is never recomposed: PDF boundaries and attachment bytes stay intact. */
final class MahnungEmlService
{
    private static function split(string $mime): array
    {
        if (!preg_match('/\r\n\r\n|\n\n/', $mime, $match, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Ungueltige EML-Datei.');
        }
        $separator = $match[0][0];
        $offset = $match[0][1];
        return [substr($mime, 0, $offset), $separator, substr($mime, $offset + strlen($separator))];
    }

    public static function header(string $mime, string $name): string
    {
        [$headers] = self::split($mime);
        $headers = preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        preg_match_all('/^'.preg_quote($name, '/').':[ \t]*(.*)$/mi', $headers, $matches);
        return trim(implode(', ', $matches[1]));
    }

    public static function decodedHeader(string $mime, string $name): string
    {
        return mb_decode_mimeheader(self::header($mime, $name));
    }

    public static function addresses(string $mime, array $headers = ['To', 'Cc']): array
    {
        $addresses = [];
        foreach ($headers as $header) {
            // PHPMailer handles quoted names, comments and encoded display names.
            foreach (PHPMailer::parseAddresses(self::header($mime, $header), false) as $address) {
                if (PHPMailer::validateAddress($address['address']) && !isset($addresses[strtolower($address['address'])])) {
                    $addresses[strtolower($address['address'])] = $address['address'];
                }
            }
        }
        return array_values($addresses);
    }

    /** Empty input keeps the archived recipients; otherwise accept one bare mailbox only. */
    public static function recipientOverride($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/[\r\n]/', $value)) {
            throw new RuntimeException('Bitte genau eine gueltige Empfaengeradresse angeben.');
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (strlen($value) > 254 || !PHPMailer::validateAddress($value)) {
            throw new RuntimeException('Bitte genau eine gueltige Empfaengeradresse angeben.');
        }
        return $value;
    }

    public static function refreshHeaders(string $mime, string $date, string $messageId, ?string $recipient = null): string
    {
        if (preg_match('/[\r\n]/', $date.$messageId) || !preg_match('/^<[^<>\s]+@[^<>\s]+>$/', $messageId)) {
            throw new RuntimeException('Ungueltige Versandheader.');
        }
        $recipient = self::recipientOverride($recipient);
        [$headers, $separator, $body] = self::split($mime);
        $newline = $separator === "\r\n\r\n" ? "\r\n" : "\n";
        $lines = preg_split('/\r?\n/', $headers);
        $keep = [];
        $skip = false;
        foreach ($lines as $line) {
            if (!preg_match('/^[ \t]/', $line)) {
                $skip = (bool)preg_match($recipient === null ? '/^(Date|Message-ID):/i' : '/^(Date|Message-ID|To|Cc):/i', $line);
            }
            if (!$skip) {
                $keep[] = $line;
            }
        }
        $keep[] = 'Date: '.$date;
        $keep[] = 'Message-ID: '.$messageId;
        if ($recipient !== null) {
            $keep[] = 'To: '.$recipient;
        }
        return implode($newline, $keep).$separator.$body;
    }

    public static function filename(string $belegnr, string $subject, string $date): string
    {
        $suffix = preg_match('/^\s*Zahlungserinnerung/i', $subject) ? 'Zahlungserinnerung' : 'Mahnung';
        return $date.'_RE'.preg_replace('/[^a-zA-Z0-9._-]/', '_', $belegnr).'_'.$suffix.'.eml';
    }

    public static function archive($app, int $invoiceId, string $mime, string $subject): int
    {
        $belegnr = (string)$app->DB->Select("SELECT belegnr FROM rechnung WHERE id=$invoiceId LIMIT 1");
        $tmp = tempnam($app->erp->GetTMP(), 'mahnung_eml_');
        if ($tmp === false) {
            throw new RuntimeException('EML-Temporaerdatei konnte nicht erstellt werden.');
        }
        try {
            if (file_put_contents($tmp, $mime) !== strlen($mime)) {
                throw new RuntimeException('EML konnte nicht gespeichert werden.');
            }
            $id = (int)$app->erp->CreateDatei(self::filename($belegnr, $subject, date('Ymd')),
                $subject, '', '', $tmp, $app->User->GetName());
            if ($id <= 0) {
                throw new RuntimeException('EML-Archivierung fehlgeschlagen.');
            }
            // CreateDatei returns an ID even when AddDateiVersion cannot copy the file.
            if (@file_get_contents($app->erp->GetDateiPfad($id)) !== $mime) {
                throw new RuntimeException('EML wurde nicht vollstaendig im DMS gespeichert.');
            }
            $app->erp->AddDateiStichwort($id, 'mahnung', 'rechnung', $invoiceId);
            return $id;
        } finally {
            unlink($tmp);
        }
    }

    public static function load($app, int $invoiceId, int $fileId): string
    {
        $valid = $app->DB->Select("SELECT d.id FROM datei d INNER JOIN datei_stichwoerter s ON s.datei=d.id
            WHERE d.id=$fileId AND d.geloescht=0 AND s.subjekt='mahnung'
            AND s.objekt='rechnung' AND s.parameter='$invoiceId' LIMIT 1");
        if (!$valid || strtolower(pathinfo($app->erp->GetDateiName($fileId), PATHINFO_EXTENSION)) !== 'eml') {
            throw new RuntimeException('Keine archivierte Mahn-EML dieser Rechnung.');
        }
        $mime = @file_get_contents($app->erp->GetDateiPfad($fileId));
        if ($mime === false || $mime === '') {
            throw new RuntimeException('EML-Datei nicht lesbar.');
        }
        return $mime;
    }

    /** SMTP transaction deliberately uses the original MIME rather than PHPMailer composition. */
    public static function sendRaw(string $mime, array $account, array $bcc = [], $smtp = null, ?string $recipient = null): void
    {
        $recipient = self::recipientOverride($recipient);
        $from = self::addresses($mime, ['From']);
        $recipients = $recipient === null ? self::addresses($mime) : [$recipient];
        foreach ($bcc as $value) {
            $recipients = array_merge($recipients, self::addresses("To: $value\r\n\r\n", ['To']));
        }
        $recipients = array_values(array_reduce($recipients, static function (array $unique, string $address): array {
            if (!isset($unique[strtolower($address)])) {
                $unique[strtolower($address)] = $address;
            }
            return $unique;
        }, []));
        if (count($from) !== 1 || !$recipients || empty($account['smtp'])
            || (int)($account['smtp_extra'] ?? 0) !== 1
            || strtolower($account['smtp_authtype'] ?? '') !== 'smtp') {
            throw new RuntimeException('Kein passendes SMTP-Konto oder keine Empfaenger.');
        }
        $sender = !empty($account['smtp_frommail']) ? $account['smtp_frommail'] : ($account['email'] ?? '');
        if (strcasecmp($sender, $from[0]) !== 0) {
            throw new RuntimeException('SMTP-Konto passt nicht zum EML-Absender.');
        }
        $smtp = $smtp ?? new SMTP();
        $security = (int)($account['smtp_ssl'] ?? 0);
        $port = (int)($account['smtp_port'] ?? 0) ?: ($security === 2 ? 465 : 25);
        $host = ($security === 2 || $port === 465 ? 'ssl://' : '').$account['smtp'];
        try {
            if (!$smtp->connect($host, $port, 30) || !$smtp->hello(gethostname() ?: 'localhost')) {
                throw new RuntimeException('SMTP-Verbindung fehlgeschlagen.');
            }
            if ($security === 1 && $port !== 465) {
                if (!$smtp->startTLS() || !$smtp->hello(gethostname() ?: 'localhost')) {
                    throw new RuntimeException('SMTP-STARTTLS fehlgeschlagen.');
                }
            }
            if ((!empty($account['benutzername']) || !empty($account['passwort']))
                && !$smtp->authenticate($account['benutzername'] ?? '', $account['passwort'] ?? '')) {
                throw new RuntimeException('SMTP-Anmeldung fehlgeschlagen.');
            }
            if (!$smtp->mail($from[0])) {
                throw new RuntimeException('SMTP-Absender abgelehnt.');
            }
            foreach ($recipients as $recipient) {
                if (!$smtp->recipient($recipient)) {
                    throw new RuntimeException('SMTP-Empfaenger abgelehnt. Es wurde keine Nachricht uebertragen.');
                }
            }
            if (!$smtp->data($mime)) {
                throw new RuntimeException('SMTP-Uebertragung nicht bestaetigt.');
            }
        } finally {
            $smtp->quit();
            $smtp->close();
        }
    }
}
