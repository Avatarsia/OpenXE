<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Laminas\Mail\Protocol\Imap;
use RuntimeException;
use Xentral\Components\Database\Database;

final class MailImap
{
    private const ARCHIVE = 'OpenXE';
    private const OPEN = 'OpenXE-Offen';

    /** No network access before local configuration, owner and ticket routing have been checked. */
    public static function configuration(array $env): array
    {
        $mode = array_key_exists('KZ_MAIL_MODE', $env) ? $env['KZ_MAIL_MODE'] : 'server';
        if (!in_array($mode, ['server', 'openxe'], true)) {
            throw new DomainException('KZ_MAIL_MODE muss server oder openxe sein.');
        }
        $config = ['mode' => $mode];
        foreach (['HOST', 'LOGIN', 'PASSWORD', 'MAILBOX', 'OWNER', 'INBOX', 'SENT', 'SINCE'] as $name) {
            $value = $env['KZ_MAIL_' . $name] ?? null;
            if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new DomainException("KZ_MAIL_$name fehlt oder ist ungueltig.");
            }
            $config[strtolower($name)] = $value;
        }
        // These are literal IMAP atoms, never mail headers or unescaped search expressions.
        foreach (['LABEL' => self::ARCHIVE, 'LABEL_OPEN' => self::OPEN] as $name => $default) {
            $keyword = $env['KZ_MAIL_' . $name] ?? $default;
            if (!is_string($keyword) || !preg_match('/^[a-zA-Z0-9_$][a-zA-Z0-9_.$-]{0,63}$/D', $keyword)) {
                throw new DomainException("KZ_MAIL_$name ist kein zugelassenes IMAP-Keyword.");
            }
            $config[strtolower($name)] = $keyword;
        }
        $config['mailbox'] = strtolower($config['mailbox']);
        $since = DateTimeImmutable::createFromFormat('!Y-m-d', $config['since'], new DateTimeZone('Europe/Berlin'));
        if (!$since || $since->format('Y-m-d') !== $config['since']
            || !filter_var($config['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !filter_var($config['mailbox'], FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[1-9][0-9]{0,9}$/D', $config['owner']) || (int)$config['owner'] > 2147483647
            || strcasecmp($config['inbox'], $config['sent']) === 0
            || strcasecmp($config['label'], $config['label_open']) === 0) {
            throw new DomainException('Ungueltige IMAP-Konfiguration.');
        }
        $config['owner'] = (int)$config['owner'];
        $config['since'] = $since->format('d-M-Y');

        return $config;
    }

    public static function authorize(Database $db, array $config): void
    {
        $user = $config['owner'];
        $employee = $db->fetchValue(
            "SELECT u.adresse FROM user u WHERE u.id = :user AND u.activ = 1 AND
                NOT EXISTS (SELECT 1 FROM module_status WHERE module IN ('kommunikation', 'adresse') AND active = 0) AND
                (u.type = 'admin' OR (
                   (SELECT COUNT(DISTINCT r.action) FROM userrights r WHERE r.user = u.id AND r.permission = 1
                    AND r.module = 'kommunikation' AND r.action IN ('list', 'mail')) = 2 AND
                   (SELECT COUNT(DISTINCT r.action) FROM userrights r WHERE r.user = u.id AND r.permission = 1
                    AND r.module = 'adresse' AND r.action IN ('list', 'brief')) = 2
                ))",
            compact('user')
        );
        if ($employee === false || $employee === null) {
            throw new DomainException('Aktiven Postfachbesitzer und Kommunikations-, Mail- und Adressrechte pruefen.');
        }
        if ($db->fetchValue(
            'SELECT 1 FROM emailbackup WHERE geloescht <> 1
             AND (TRIM(email) = :mailbox OR TRIM(smtp_frommail) = :mailbox OR TRIM(benutzername) IN (:login, :mailbox))
             AND (ticket = 1 OR (adresse > 0 AND adresse <> :employee)) LIMIT 1',
            ['employee' => $employee, 'mailbox' => $config['mailbox'], 'login' => $config['login']]
        ) || $db->fetchValue(
            'SELECT 1 FROM kommunikation_mail WHERE mailbox = :mailbox AND user_id <> :user LIMIT 1',
            ['mailbox' => $config['mailbox'], 'user' => $user]
        )) {
            throw new DomainException('Postfach ist einem anderen Benutzer oder dem Ticketimport zugeordnet.');
        }
    }

    public static function sync(Database $db, array $config): array
    {
        self::authorize($db, $config);
        $serverLabels = $config['mode'] === 'server';
        $imap = new Imap($config['host'], 993, 'ssl');
        $counts = ['imported' => 0, 'duplicates' => 0, 'skipped' => 0];
        try {
            if (!$imap->login($config['login'], $config['password'])) {
                throw new DomainException('IMAP-Anmeldung fehlgeschlagen.');
            }
            foreach (['in' => $config['inbox'], 'out' => $config['sent']] as $direction => $folder) {
                $info = $imap->examine($folder);
                if (empty($info['uidvalidity'])) {
                    throw new DomainException('IMAP-Ordner oder UIDVALIDITY fehlt.');
                }
                $key = hash('sha256', implode("\0", [
                    $config['owner'], $config['host'], $config['mailbox'], $config['since'],
                    $direction, $folder, $info['uidvalidity'],
                ]));
                $last = (int)$db->fetchValue(
                    'SELECT last_uid FROM kommunikation_mail_cursor WHERE folder_hash = :key',
                    compact('key')
                );
                $seen = $serverLabels && $last ? $db->fetchCol(
                    'SELECT message_uid FROM kommunikation_mail_label WHERE folder_hash = :key',
                    compact('key')
                ) : [];
                $batch = self::batch(
                    $imap, $last, $config['since'], $config['label'], $config['label_open'], $seen, $serverLabels
                );
                foreach ($batch as $uid => [$header, $label]) {
                    try {
                        // A tag may have been removed since SEARCH. Never replay an unmarked old UID.
                        if ($uid <= $last && $label === '') {
                            continue;
                        }
                        $peer = MailMessage::parse($config['mailbox'], $direction, $header, true)['peer'];
                        $address = MailImport::requireEligible($db, $config['owner'], $peer, $label);
                        [$raw, $at, $flags] = self::message($imap, $uid);
                        // IMAP flags are mutable even when the message UID and content are stable.
                        $label = self::label($flags, $config['label'], $config['label_open'], $serverLabels);
                        if ($label === null || ($uid <= $last && $label === '')) {
                            continue;
                        }
                        $new = MailImport::store(
                            $db, $config['owner'], $config['mailbox'], $direction, $raw, $at, $label,
                            expectedAddress: $address
                        );
                        ++$counts[$new ? 'imported' : 'duplicates'];
                    } catch (DomainException) {
                        ++$counts['skipped'];
                    }
                    if ($serverLabels && $label !== '') {
                        $db->perform(
                            'INSERT INTO kommunikation_mail_label (folder_hash, message_uid) VALUES (:key, :uid)
                             ON DUPLICATE KEY UPDATE message_uid = message_uid',
                            compact('key', 'uid')
                        );
                    }
                    if ($uid > $last) {
                        $db->perform(
                            'INSERT INTO kommunikation_mail_cursor (folder_hash, last_uid) VALUES (:key, :uid)
                             ON DUPLICATE KEY UPDATE last_uid = GREATEST(last_uid, :uid)',
                            compact('key', 'uid')
                        );
                    }
                }
            }
        } finally {
            $imap->logout();
        }

        return $counts;
    }

    /** @return list<int> */
    public static function search(Imap $imap, string $since, array $criteria): array
    {
        $lines = $imap->requestAndResponse('UID SEARCH', [
            'UNDELETED', 'UNDRAFT', 'SINCE', $since, ...$criteria,
        ]);
        if (!is_array($lines)) {
            throw new RuntimeException('IMAP-Suche fehlgeschlagen.');
        }
        $ids = [];
        foreach ($lines as $line) {
            if (array_shift($line) !== 'SEARCH') {
                continue;
            }
            foreach ($line as $id) {
                if (ctype_digit((string)$id) && (int)$id > 0) {
                    $ids[(int)$id] = true;
                }
            }
        }
        ksort($ids, SORT_NUMERIC);

        return array_keys($ids);
    }

    public static function batch(
        Imap $imap,
        int $last,
        string $since,
        string $archive = self::ARCHIVE,
        string $open = self::OPEN,
        array $seen = [],
        bool $serverLabels = true
    ): \Generator {
        // A reversed n:* range may also return the highest old UID.
        $new = array_filter(self::search($imap, $since, ['UID', ($last + 1) . ':*']), fn($uid) => $uid > $last);
        $marked = $serverLabels && $last ? self::search($imap, $since, [
            'UID', '1:' . $last, 'OR', 'KEYWORD', $archive, 'KEYWORD', $open,
        ]) : [];
        // Independent limits keep a busy inbox from starving late tags and vice versa.
        $late = array_diff(array_filter($marked, fn($uid) => $uid <= $last), $seen);
        foreach ([...array_slice($new, 0, 100), ...array_slice($late, 0, 100)] as $uid) {
            $data = $imap->fetch(['UID', 'FLAGS', 'BODY.PEEK[HEADER]<0.' . MailMessage::MAX_BYTES . '>'], $uid, null, true);
            $header = $data['BODY[HEADER]<0>'] ?? $data['BODY[HEADER]'] ?? null;
            if (!is_string($header) || !is_array($data['FLAGS'] ?? null) || (int)($data['UID'] ?? 0) !== $uid) {
                throw new RuntimeException('Unvollstaendige IMAP-Kopfzeilen.');
            }
            $label = self::label($data['FLAGS'], $archive, $open, $serverLabels);
            if ($label !== null) {
                yield $uid => [$header, $label];
            }
        }
    }

    /** Null excludes the message entirely. An empty string still permits known customers. */
    private static function label(array $flags, string $archive, string $open, bool $serverLabels): ?string
    {
        $flags = array_map('strtolower', $flags);
        if (in_array('\\deleted', $flags, true) || in_array('\\draft', $flags, true)) {
            return null;
        }
        if (!$serverLabels) {
            return '';
        }
        return in_array(strtolower($open), $flags, true) ? 'open'
            : (in_array(strtolower($archive), $flags, true) ? 'archive' : '');
    }

    private static function message(Imap $imap, int $uid): array
    {
        $data = $imap->fetch(
            ['UID', 'FLAGS', 'INTERNALDATE', 'BODY.PEEK[]<0.' . MailMessage::MAX_BYTES . '>'], $uid, null, true
        );
        $raw = $data['BODY[]<0>'] ?? $data['BODY[]'] ?? null;
        $date = DateTimeImmutable::createFromFormat('!j-M-Y H:i:s O', trim($data['INTERNALDATE'] ?? ''));
        if (!$date || !is_string($raw) || !is_array($data['FLAGS'] ?? null) || (int)($data['UID'] ?? 0) !== $uid) {
            throw new RuntimeException('Unvollstaendige IMAP-Antwort.');
        }
        return [$raw, $date->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'), $data['FLAGS']];
    }
}
