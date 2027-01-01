<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Laminas\Mail\Protocol\Imap;
use Xentral\Components\Database\Database;

/** Interactive IMAP view. Listing and previewing never create mail records. */
final class Mailbox
{
    private const UNAVAILABLE = 'Mail nicht verfügbar. Bitte das Postfach aktualisieren.';
    private const DISABLED = 'Das Postfach ist für diesen Benutzer nicht eingerichtet.';

    public function __construct(private readonly Database $db, private readonly Access $access)
    {
    }

    /** Do not connect to IMAP for normal OpenXE page loads. */
    public static function enabled(Access $access): bool
    {
        try {
            $access->requireDesk('mail');
            self::configuration($access->userId());
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    private static function configuration(int $user): array
    {
        $base = getenv('KZ_MAIL_DIR');
        if (!$base || $user <= 0 || !($root = realpath($base))) {
            throw new DomainException(self::DISABLED);
        }
        // Never accept a path, account or owner supplied by the browser.
        $file = $root . DIRECTORY_SEPARATOR . $user . DIRECTORY_SEPARATOR . '.env';
        if (realpath($file) !== $file || !is_file($file) || !is_readable($file)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($file) & 0037) !== 0)) {
            throw new DomainException(self::DISABLED);
        }
        foreach ([dirname(__DIR__, 3), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $directory) {
            if ($directory !== '' && str_starts_with($file, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR)) {
                throw new DomainException(self::DISABLED);
            }
        }
        $config = MailImap::configuration(@parse_ini_file($file, false, INI_SCANNER_RAW) ?: []);
        if ($config['mode'] !== 'openxe' || $config['owner'] !== $user) {
            throw new DomainException(self::DISABLED);
        }
        return $config;
    }

    public function dispatch(array $input): array
    {
        $this->access->requireDesk('mail');
        $config = self::configuration($this->access->userId());
        $direction = $input['direction'] ?? null;
        $op = $input['op'] ?? '';
        if (!in_array($direction, ['in', 'out'], true)) {
            throw new DomainException('Bitte den Ordner prüfen.');
        }
        $before = $input['before'] ?? 0;
        $query = $input['query'] ?? '';
        $uid = $input['uid'] ?? null;
        $key = $input['key'] ?? null;
        $label = $input['label'] ?? '';
        if ($op === 'mailPage') {
            if (!is_int($before) || $before < 0 || $before > 4294967295 || !is_string($query)
                || !preg_match('/^[^\x00-\x1f\x7f]{0,120}$/uD', $query)) {
                throw new DomainException('Bitte Suchbegriff oder Seite prüfen.');
            }
        } elseif (!in_array($op, ['mailPreview', 'mailLabel', 'mailTake'], true)
            || !is_int($uid) || $uid <= 0 || $uid > 4294967295
            || !is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)
            || ($op === 'mailLabel' && $label !== 'archive' && !($direction === 'in' && $label === 'open'))
            || ($op === 'mailTake' && $label !== '')) {
            throw new DomainException(self::UNAVAILABLE);
        }

        MailImap::authorize($this->db, $config);
        $imap = new Imap($config['host'], 993, 'ssl');
        try {
            if (!$imap->login($config['login'], $config['password'])) {
                throw new DomainException('IMAP-Anmeldung fehlgeschlagen.');
            }
            $reader = new MailReader($imap, $config, $direction);
            $scope = implode("\0", [
                $config['owner'], $config['host'], $config['login'], $config['mailbox'], $direction,
                $config[$direction === 'in' ? 'inbox' : 'sent'], $reader->validity(), $config['since'],
            ]);
            if ($op === 'mailPage') {
                $page = $reader->page($before, $query);
                return [
                    'rows' => $this->rows($config['mailbox'], $direction, $scope, $page['rows']),
                    'next' => $page['next'], 'mailbox' => $config['mailbox'],
                ];
            }

            // Recheck identity and access on every operation before fetching any text.
            $header = $reader->fetch($uid, false);
            $row = $this->rows($config['mailbox'], $direction, $scope, [$header])[0] ?? null;
            if (!$row || $row['status'] === 'readonly' || !hash_equals($row['key'], $key)
                || ($op === 'mailPreview' && $row['promotable'])) {
                throw new DomainException(self::UNAVAILABLE);
            }
            if ($op === 'mailLabel' && $row['status'] !== 'unknown') {
                if ($row['label'] === $label) {
                    return $row;
                }
                throw new DomainException(self::UNAVAILABLE);
            }
            if ($op === 'mailTake') {
                if (!$row['address']) {
                    throw new DomainException(self::UNAVAILABLE);
                }
                if ($row['status'] !== 'customer') {
                    return $row;
                }
            }
            $body = $reader->fetch($uid, true);
            if ($body['at'] !== $header['at'] || !str_starts_with($body['raw'], $header['raw'])) {
                throw new DomainException(self::UNAVAILABLE);
            }
            // Do not hold a DB transaction open while waiting for the IMAP server.
            $this->db->beginTransaction();
            try {
                MailImap::authorize($this->db, $config);
                $current = $this->rows($config['mailbox'], $direction, $scope, [$header])[0] ?? null;
                if (!$current || !hash_equals($current['key'], $key)) {
                    throw new DomainException(self::UNAVAILABLE);
                }
                if ($op === 'mailPreview') {
                    $mail = MailMessage::parse($config['mailbox'], $direction, $body['raw']);
                    $result = ['snippet' => $mail['snippet']];
                } else {
                    MailImport::store(
                        $this->db, $config['owner'], $config['mailbox'], $direction, $body['raw'], $body['at'],
                        $label, $op === 'mailLabel', $row['address']
                    );
                    $result = $this->rows($config['mailbox'], $direction, $scope, [$header])[0] ?? null;
                    if (!$result || $result['label'] !== $label || !hash_equals($result['key'], $key)
                        || in_array($result['status'], ['unknown', 'customer'], true)) {
                        throw new DomainException('Die Auswahl hat sich geändert. Bitte das Postfach aktualisieren.');
                    }
                }
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $imap->logout();
        }
    }

    private function rows(string $mailbox, string $direction, string $scope, array $headers): array
    {
        $parsed = $peers = $ids = [];
        foreach ($headers as $header) {
            try {
                $mail = MailMessage::overview($mailbox, $direction, $header['raw']);
            } catch (DomainException) {
                continue;
            }
            $parsed[] = [$header, $mail];
            array_push($peers, ...$mail['peers']);
            $reference = $mail['reference_id'] ?? $mail['message_id'];
            if ($reference !== '') {
                $ids[] = $reference;
            }
            if (!empty($mail['reply_to'])) {
                $ids[] = $mail['reply_to'];
            }
        }
        $contacts = MailImport::contacts($this->db, $peers);
        $user = $this->access->userId();
        $stored = $ids ? array_column($this->db->fetchAll(
            'SELECT m.message_id, m.id, m.peer, m.direction, m.address_id, m.job, m.archive_only,
                    m.local_label, m.candidate_id, m.answered_at, p.address_id AS parent_address, p.job AS parent_job
             FROM kommunikation_mail m LEFT JOIN kommunikation_mail p
               ON p.user_id = m.user_id AND p.mailbox = m.mailbox AND p.message_id = m.reply_to AND p.peer = m.peer
             WHERE m.user_id = :user AND m.mailbox = :mailbox AND m.message_id IN (:ids)',
            compact('user', 'mailbox', 'ids')
        ), null, 'message_id') : [];

        $rows = $authorized = $candidates = [];
        foreach ($parsed as [$header, $mail]) {
            $peer = $mail['peer'];
            $entry = $stored[$mail['reference_id'] ?? $mail['message_id']] ?? null;
            $address = (int)($contacts[$peer][0] ?? 0);
            if (!empty($entry['candidate_id']) && (int)$entry['candidate_id'] !== $address) {
                continue;
            }
            $promotable = false;
            try {
                foreach ($mail['peers'] as $participant) {
                    $matches = $contacts[$participant] ?? [];
                    if (count($matches) > 1) {
                        continue 2;
                    }
                    if ($matches) {
                        $id = $matches[0];
                        if (!isset($authorized[$id])) {
                            $this->access->requireAddress($id);
                            $authorized[$id] = $this->access->allowed('mail', $id) && $this->db->fetchValue(
                                "SELECT 1 FROM adresse WHERE id = :id AND geloescht = 0 AND TRIM(kundennummer) <> ''",
                                compact('id')
                            );
                        }
                        if (!$authorized[$id]) {
                            if ($mail['message_id'] === '' || $participant !== $peer || !empty($entry['address_id'])) {
                                continue 2;
                            }
                            $candidates[$id] ??= MailCustomer::promotable($this->db, $this->access, $id);
                            if (!$candidates[$id]) {
                                continue 2;
                            }
                            $promotable = true;
                        }
                    }
                }
                // A reference can restrict visibility even before a mail row exists.
                MailCustomer::requireReferences($this->db, $this->access, $mail['subject']);
                $parent = $stored[$mail['reply_to'] ?? ''] ?? null;
                if ($parent && $parent['peer'] === $peer && $parent['address_id']) {
                    if ((int)$parent['address_id'] !== $address) {
                        continue;
                    }
                    $this->access->requireJob($address, $parent['job']);
                }
                if ($entry) {
                    if ($entry['direction'] !== $direction || $entry['peer'] !== $peer
                        || ($entry['address_id'] && (int)$entry['address_id'] !== $address)) {
                        continue;
                    }
                    if ($entry['address_id']) {
                        $this->access->requireJob($address, $entry['job']);
                    } elseif ($entry['parent_address']) {
                        if ((int)$entry['parent_address'] !== $address) {
                            continue;
                        }
                        $this->access->requireJob($address, $entry['parent_job']);
                    }
                }
            } catch (DomainException) {
                continue;
            }
            $status = match (true) {
                $mail['message_id'] === '' => 'readonly',
                !$entry => $address && !$promotable ? 'customer' : 'unknown',
                !$entry['address_id'] => 'assign',
                $direction === 'out' => 'sent',
                (bool)$entry['answered_at'] => 'answered',
                (bool)$entry['archive_only'] => 'archive',
                default => 'open',
            };
            $rows[] = [
                'uid' => $header['uid'], 'at' => $header['at'], 'subject' => $mail['subject'],
                'key' => hash('sha256', implode("\0", [
                    $scope, $header['uid'], $header['at'], $header['raw'], $address, (int)$promotable,
                ])),
                'peer' => $peer, 'status' => $status, 'address' => $promotable ? 0 : $address,
                'promotable' => $promotable,
                'task' => $status === 'assign' ? 'mail:' . $entry['id'] : '',
                'label' => $status === 'readonly' ? '' : ($entry['local_label'] ?? ''),
            ];
        }
        return $rows;
    }
}
