<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Xentral\Components\Database\Database;

final class Mail
{
    private const UNAVAILABLE = 'Mail nicht verfuegbar. Bitte Zuordnung und Freigabe pruefen.';
    private const LINKABLE = "m.link_source = 'contact' AND m.job = '' AND m.direction = 'in'
        AND m.answered_at IS NULL AND m.archive_only = 0";
    private const CHILD = 'c.user_id = m.user_id AND c.mailbox = m.mailbox AND c.peer = m.peer
        AND c.reply_to = m.message_id AND c.address_id > 0';

    public function __construct(
        private readonly Database $db,
        private readonly Access $access,
        private readonly ?MailCustomer $customers = null
    ) {
    }

    public static function install(Database $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS kommunikation_mail (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            mailbox VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            message_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reply_to VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            peer VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            direction VARCHAR(3) NOT NULL,
            urgent TINYINT(1) NOT NULL DEFAULT 0,
            archive_only TINYINT(1) NOT NULL DEFAULT 0,
            local_label VARCHAR(7) CHARACTER SET ascii NOT NULL DEFAULT '',
            candidate_id INT NULL,
            peer_name VARCHAR(100) NOT NULL DEFAULT '',
            signature_fields TEXT NULL,
            occurred_at DATETIME NOT NULL,
            subject VARCHAR(255) NOT NULL,
            snippet VARCHAR(500) NOT NULL,
            address_id INT NOT NULL DEFAULT 0,
            job VARCHAR(100) NOT NULL DEFAULT '',
            link_source VARCHAR(10) NOT NULL,
            answered_at DATETIME NULL,
            answer_source VARCHAR(10) NOT NULL DEFAULT '',
            UNIQUE KEY message (user_id, mailbox, message_id),
            KEY reply (user_id, mailbox, reply_to),
            KEY history (user_id, address_id, occurred_at),
            KEY tasks (user_id, answered_at, direction)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach ([
            'urgent' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'archive_only' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'local_label' => "VARCHAR(7) CHARACTER SET ascii NOT NULL DEFAULT ''",
            'candidate_id' => 'INT NULL',
            'peer_name' => "VARCHAR(100) NOT NULL DEFAULT ''",
            'signature_fields' => 'TEXT NULL',
        ] as $column => $definition) {
            if (!$db->fetchValue(
                "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
                 AND table_name = 'kommunikation_mail' AND column_name = :column",
                compact('column')
            )) {
                $db->exec("ALTER TABLE kommunikation_mail ADD COLUMN $column $definition");
            }
        }
        $db->exec('CREATE TABLE IF NOT EXISTS kommunikation_mail_cursor (
            folder_hash CHAR(64) CHARACTER SET ascii PRIMARY KEY,
            last_uid INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->exec('CREATE TABLE IF NOT EXISTS kommunikation_mail_label (
            folder_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            message_uid INT UNSIGNED NOT NULL,
            PRIMARY KEY (folder_hash, message_uid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    private function permitted(): bool
    {
        return $this->access->userId() > 0 && $this->access->can('kommunikation', 'list')
            && $this->access->can('kommunikation', 'mail')
            && $this->access->can('adresse', 'list') && $this->access->can('adresse', 'brief');
    }

    public function tasks(): array
    {
        $tasks = [];
        foreach ($this->visible() as $row) {
            $tasks[] = [
                'id' => 'mail:' . $row['id'], 'type' => $row['address_id'] ? 'reply' : 'assign',
                'address' => $row['target'], 'name' => $row['name'], 'at' => $row['occurred_at'],
                'text' => trim(($row['direction'] === 'in' ? 'Von ' : 'An ') . $row['peer']
                    . "\n" . $row['subject'] . "\n" . $row['snippet']),
                'job' => $row['job'], 'urgent' => $row['direction'] === 'in' && (bool)$row['urgent'],
            ] + (isset($row['candidate']) ? ['candidate' => $row['candidate']] : []) + ($row['address_id']
                ? ['canLink' => (bool)$row['can_link']]
                : ['archive' => (bool)$row['archive_only']]);
        }

        return $tasks;
    }

    public function history(int $address): array
    {
        if ($address <= 0 || !$this->permitted() || !$this->access->address($address)) {
            return [];
        }
        $events = [];
        foreach ($this->visible($address) as $row) {
            $status = match (true) {
                $row['direction'] === 'out' => 'Gesendet',
                (bool)$row['answered_at'] => 'Beantwortet',
                (bool)$row['archive_only'] => 'Archiviert',
                default => 'Antwort offen',
            };
            $events[] = [
                'channel' => 'mail', 'at' => $row['occurred_at'], 'title' => 'E-Mail · ' . $status,
                'text' => trim($row['subject'] . "\n" . $row['snippet']), 'job' => $row['job'],
                'source' => $row['mailbox'],
            ];
        }

        return $events;
    }

    /** Fetch subject and preview only after checking owner, current contact, consent and job. */
    private function visible(?int $address = null): \Generator
    {
        if (!$this->permitted()) {
            return;
        }
        $user = $this->access->userId();
        $filter = $address === null
            ? "(m.address_id = 0 OR (m.direction = 'in' AND m.archive_only = 0 AND m.answered_at IS NULL))"
            : 'm.address_id = :address';
        $rows = $this->db->fetchAll(
            "SELECT m.id, m.address_id, m.job, m.peer, m.direction, m.occurred_at, m.mailbox, m.answered_at,
                    m.archive_only, m.candidate_id, p.address_id AS parent_address, p.job AS parent_job,
                    (" . self::LINKABLE . " AND NOT EXISTS (SELECT 1 FROM kommunikation_mail c WHERE "
                        . self::CHILD . ")) AS can_link
             FROM kommunikation_mail m LEFT JOIN kommunikation_mail p
               ON p.user_id = m.user_id AND p.mailbox = m.mailbox AND p.message_id = m.reply_to AND p.peer = m.peer
             WHERE m.user_id = :user AND $filter ORDER BY m.occurred_at DESC, m.id DESC",
            compact('user', 'address')
        );
        $contacts = MailImport::contacts($this->db, array_column($rows, 'peer'));
        $checked = [];
        foreach ($rows as $row) {
            $peer = $row['peer'];
            $stored = (int)$row['address_id'];
            $matches = $contacts[$peer] ?? [];
            if ($stored && !in_array($stored, $matches, true)) {
                continue;
            }
            $candidate = null;
            if (!$stored && $row['candidate_id'] !== null && !$row['parent_address']
                && $matches === ($row['candidate_id'] ? [(int)$row['candidate_id']] : [])) {
                $candidate = $this->customers?->proposal((int)$row['id']);
            }
            if (!$stored && $row['candidate_id'] && $matches !== [(int)$row['candidate_id']]) {
                continue;
            }
            try {
                foreach ($candidate ? [] : ($stored ? [$stored] : $matches) as $id) {
                    if (!isset($checked[$id][$row['job']])) {
                        $this->check($id, $row['job']);
                        $checked[$id][$row['job']] = true;
                    }
                }
                if (!$stored && $row['parent_address']) {
                    $this->check((int)$row['parent_address'], $row['parent_job']);
                }
            } catch (DomainException) {
                continue;
            }
            $target = $stored ?: (!$candidate && count($matches) === 1 ? $matches[0] : 0);
            $content = $this->db->fetchRow(
                'SELECT m.subject, m.snippet, m.urgent, a.name FROM kommunikation_mail m
                 LEFT JOIN adresse a ON a.id = :target AND a.geloescht = 0 AND BINARY LOWER(TRIM(a.email)) = m.peer
                 WHERE m.id = :id AND m.user_id = :user AND m.address_id = :stored AND m.job = :job',
                compact('user', 'stored', 'target') + ['id' => $row['id'], 'job' => $row['job']]
            );
            if ($content && (!$target || $content['name'] !== null)) {
                if ($row['candidate_id'] !== null) {
                    try {
                        MailCustomer::requireReferences($this->db, $this->access, $content['subject']);
                    } catch (DomainException) {
                        continue;
                    }
                }
                if ($candidate) {
                    $content['candidate'] = $candidate;
                    $content['name'] = $candidate['name'] ?: $peer;
                    if ($candidate['existing']) {
                        $content['snippet'] = '';
                    }
                }
                $content['name'] ??= $peer;
                yield $row + $content + ['target' => $target];
            }
        }
    }

    public function assign(array $input): void
    {
        [$user, $id, $address, $job] = $this->validate($input);
        $row = $this->db->fetchRow(
            'SELECT m.mailbox, m.peer, m.address_id, m.candidate_id, m.subject,
                    p.address_id AS parent_address, p.job AS parent_job
             FROM kommunikation_mail m LEFT JOIN kommunikation_mail p
               ON p.user_id = m.user_id AND p.mailbox = m.mailbox AND p.message_id = m.reply_to AND p.peer = m.peer
             WHERE m.id = :id AND m.user_id = :user',
            compact('user', 'id')
        );
        if (!$row || ($row['address_id'] && ((int)$row['address_id'] !== $address || $job === ''))
            || ($row['candidate_id'] && (int)$row['candidate_id'] !== $address)) {
            throw new DomainException(self::UNAVAILABLE);
        }
        if ($row['candidate_id'] !== null) {
            MailCustomer::requireReferences($this->db, $this->access, $row['subject']);
        }
        if ($row['parent_address']) {
            $this->check((int)$row['parent_address'], $row['parent_job']);
        }
        $matches = MailImport::contacts($this->db, [$row['peer']])[$row['peer']] ?? [];
        foreach ($matches as $match) {
            $this->check($match, '');
        }
        if (!in_array($address, $matches, true)) {
            throw new DomainException(self::UNAVAILABLE);
        }
        $this->db->beginTransaction();
        try {
            // Check for linked replies in the update itself, even when the task was loaded earlier.
            $guard = $row['address_id']
                ? 'm.address_id = :address AND ' . self::LINKABLE . ' AND c.id IS NULL'
                : 'm.address_id = 0';
            $children = $row['address_id'] ? 'LEFT JOIN kommunikation_mail c ON ' . self::CHILD : '';
            if ($this->db->fetchAffected(
                "UPDATE kommunikation_mail m JOIN adresse a ON a.id = :address AND BINARY LOWER(TRIM(a.email)) = m.peer
                 $children
                 SET m.address_id = :address, m.job = :job, m.link_source = 'manual',
                     m.candidate_id = NULL, m.peer_name = '', m.signature_fields = NULL
                 WHERE m.id = :id AND m.user_id = :user AND $guard AND a.geloescht = 0 AND TRIM(a.kundennummer) <> ''",
                compact('user', 'id', 'address', 'job')
            ) !== 1) {
                throw new DomainException(self::UNAVAILABLE);
            }
            if (count($matches) === 1) {
                MailImport::threads($this->db, $user, $row['mailbox'], $row['peer'], $address);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function answer(array $input): void
    {
        [$user, $id, $address, $job] = $this->validate($input);
        $at = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d H:i:s');
        if ($this->db->fetchAffected(
            "UPDATE kommunikation_mail m JOIN adresse a ON a.id = m.address_id AND BINARY LOWER(TRIM(a.email)) = m.peer
             SET m.answered_at = :at, m.answer_source = 'manual'
             WHERE m.user_id = :user AND m.id = :id AND m.address_id = :address AND m.job = :job
               AND m.direction = 'in' AND m.archive_only = 0 AND m.answered_at IS NULL AND a.geloescht = 0",
            compact('user', 'id', 'address', 'job', 'at')
        ) !== 1) {
            throw new DomainException(self::UNAVAILABLE);
        }
    }

    private function validate(array $input): array
    {
        $id = $input['id'] ?? null;
        $address = $input['address'] ?? null;
        $job = $input['job'] ?? '';
        if (!$this->permitted() || !is_int($id) || $id <= 0 || !is_int($address) || $address <= 0
            || !is_string($job) || strlen($job) > 100) {
            throw new DomainException(self::UNAVAILABLE);
        }
        $this->check($address, $job);

        return [$this->access->userId(), $id, $address, $job];
    }

    private function check(int $address, string $job): void
    {
        $this->access->requireAddress($address);
        if (!$this->access->allowed('mail', $address) || !$this->db->fetchValue(
            "SELECT 1 FROM adresse WHERE id = :address AND geloescht = 0 AND TRIM(kundennummer) <> ''",
            compact('address')
        )) {
            throw new DomainException(self::UNAVAILABLE);
        }
        if ($job !== '') {
            $this->access->requireJob($address, $job);
        }
    }
}
