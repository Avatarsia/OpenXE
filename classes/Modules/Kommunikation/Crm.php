<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;
use Xentral\Components\Database\Database;

final class Crm
{
    private const TITLES = [
        'phone' => 'Telefonnotiz',
        'note' => 'Interne Notiz',
        'wa' => 'WhatsApp (manuell)',
    ];

    public function __construct(private readonly Database $db, private readonly Access $access)
    {
    }

    // The address preview and native reminder list have no document-level ACL.
    // Keep restricted text exclusively behind the permission checks in this module.
    private const LINK = 'Details in Kommunikation in der Kundenakte.';

    public static function install(Database $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS kommunikation_crm (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            draft CHAR(32) NULL,
            fingerprint CHAR(64) NULL,
            call_id BIGINT UNSIGNED NULL,
            address_id INT NOT NULL,
            job VARCHAR(100) NOT NULL,
            channel VARCHAR(10) NOT NULL,
            note_id INT UNSIGNED NULL,
            due_id INT NULL,
            protected_title VARCHAR(180) NULL,
            protected_text TEXT NULL,
            UNIQUE KEY draft_user (user_id, draft),
            UNIQUE KEY phone_event (call_id),
            UNIQUE KEY document_id (note_id),
            UNIQUE KEY reminder_id (due_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['protected_title' => 'VARCHAR(180)', 'protected_text' => 'TEXT'] as $name => $type) {
            if (!$db->fetchValue(
                "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
                 AND table_name = 'kommunikation_crm' AND column_name = :name", ['name' => $name]
            )) {
                $db->exec("ALTER TABLE kommunikation_crm ADD COLUMN $name $type NULL");
            }
        }
    }

    private function canRemind(): bool
    {
        return $this->access->can('adresse', 'brief') && $this->access->can('kommunikation', 'remind');
    }

    public function owners(): array
    {
        if (!$this->canRemind()) {
            return [];
        }
        $projects = $this->access->projectSql('a.projekt');
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT a.id, a.name FROM adresse a JOIN user u ON u.adresse = a.id
             WHERE a.geloescht = 0 AND a.mitarbeiternummer <> '' AND ($projects)
               AND u.activ = 1 AND (u.id = :current OR u.type = 'admin' OR (
                   (SELECT COUNT(DISTINCT r.action) FROM userrights r WHERE r.user = u.id AND r.permission = 1
                    AND r.module = 'kommunikation' AND r.action IN ('list', 'remind')) = 2 AND
                   (SELECT COUNT(DISTINCT r.action) FROM userrights r WHERE r.user = u.id AND r.permission = 1
                    AND r.module = 'adresse' AND r.action IN ('list', 'brief')) = 2
               ))
             ORDER BY a.name, a.id",
            ['current' => $this->access->userId()]
        );
        return array_map(static fn(array $row) => ['id' => (int)$row['id'], 'name' => $row['name']], $rows);
    }

    public function tasks(): array
    {
        $employee = $this->access->employeeId();
        if (!$this->canRemind() || $employee <= 0) {
            return [];
        }
        $now = self::now();
        $projects = $this->access->projectSql('w.projekt');
        $addresses = $this->access->projectSql('a.projekt');
        $rows = $this->db->fetchAll(
            "SELECT w.id, w.adresse, c.job FROM wiedervorlage w
             JOIN kommunikation_crm c ON c.due_id = w.id AND c.address_id = w.adresse
             JOIN adresse a ON a.id = w.adresse
             WHERE w.abgeschlossen = 0 AND w.bearbeiter = :employee AND w.datum_erinnerung <= :today
               AND a.geloescht = 0 AND ($projects) AND ($addresses)",
            ['employee' => $employee, 'today' => $now->format('Y-m-d')]
        );
        $ids = [];
        foreach ($rows as $row) {
            $address = (int)$row['adresse'];
            if ($this->access->address($address) && $this->visibleJob($address, $row['job'])) {
                $ids[] = (int)$row['id'];
            }
        }
        if (!$ids) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT w.id, w.adresse, a.name, COALESCE(c.protected_text, w.beschreibung) AS beschreibung, c.job,
                    TIMESTAMP(w.datum_erinnerung, w.zeit_erinnerung) AS appointment
             FROM wiedervorlage w
             JOIN kommunikation_crm c ON c.due_id = w.id AND c.address_id = w.adresse
             JOIN adresse a ON a.id = w.adresse
             WHERE w.id IN (:ids) AND w.abgeschlossen = 0 AND w.bearbeiter = :employee
               AND a.geloescht = 0 AND ($projects) AND ($addresses)
             ORDER BY appointment, w.id",
            ['ids' => $ids, 'employee' => $employee]
        );
        $tasks = [];
        foreach ($rows as $row) {
            $tasks[] = [
                'id' => 'due:' . $row['id'], 'type' => 'due', 'address' => (int)$row['adresse'],
                'name' => $row['name'], 'at' => $row['appointment'], 'job' => $row['job'],
                'text' => self::plain($row['beschreibung'], true),
                'urgent' => $row['appointment'] < $now->format('Y-m-d H:i:s'),
            ];
        }
        return $tasks;
    }

    public function history(int $address): array
    {
        if (!$this->access->can('adresse', 'brief')) {
            return [];
        }
        $this->access->requireAddress($address);
        $projects = $this->access->projectSql('d.projekt');
        $rows = $this->db->fetchAll(
            "SELECT d.id, c.job, c.channel FROM dokumente d
             LEFT JOIN kommunikation_crm c ON c.note_id = d.id
             WHERE d.adresse_to = :address AND d.deleted = 0 AND d.typ IN ('telefon','notiz')
               AND (c.id IS NULL OR c.address_id = d.adresse_to) AND ($projects)
             ORDER BY d.datum DESC, d.uhrzeit DESC, d.id DESC LIMIT 200",
            ['address' => $address]
        );
        $ids = [];
        foreach ($rows as $row) {
            if ($row['channel'] === 'due' && !$this->canRemind()) {
                continue;
            }
            if ($this->visibleJob($address, $row['job'] ?? '')) {
                $ids[] = (int)$row['id'];
            }
        }
        if (!$ids) {
            return [];
        }
        $subject = $this->canRemind() ? 'COALESCE(c.protected_title, d.betreff)'
            : "CASE WHEN c.due_id IS NULL THEN d.betreff ELSE '' END";
        $rows = $this->db->fetchAll(
            "SELECT d.typ, $subject AS betreff, COALESCE(c.protected_text, d.content) AS content,
                    d.bearbeiter, c.channel, c.job,
                    TIMESTAMP(d.datum, COALESCE(d.uhrzeit, MAKETIME(0,0,0))) AS recorded
             FROM dokumente d LEFT JOIN kommunikation_crm c ON c.note_id = d.id
             WHERE d.id IN (:ids) AND d.adresse_to = :address AND d.deleted = 0 AND ($projects)
               AND d.typ IN ('telefon','notiz') AND (c.id IS NULL OR c.address_id = d.adresse_to)
             ORDER BY d.datum DESC, d.uhrzeit DESC, d.id DESC",
            ['address' => $address, 'ids' => $ids]
        );
        $events = [];
        foreach ($rows as $row) {
            $channel = $row['channel'] ?? ($row['typ'] === 'telefon' ? 'phone' : 'note');
            $events[] = [
                'channel' => $channel, 'at' => $row['recorded'], 'job' => $row['job'] ?? '',
                'title' => self::plain($row['betreff']) ?: (self::TITLES[$channel] ?? 'Rückruf'),
                'text' => self::plain($row['content'], $row['channel'] !== null),
                'source' => self::plain($row['bearbeiter'] ?? '') ?: 'CRM',
            ];
        }
        return $events;
    }

    private function visibleJob(int $address, string $job): bool
    {
        if ($job === '') {
            return true;
        }
        try {
            $this->access->requireJob($address, $job);
            return true;
        } catch (DomainException $e) {
            return false;
        }
    }

    public function save(array $input): array
    {
        if (!$this->access->can('kommunikation', 'write') || !$this->access->can('adresse', 'brief')) {
            throw new DomainException('Keine Berechtigung für CRM-Notizen.');
        }
        $address = self::id($input['address'] ?? null);
        $this->access->requireAddress($address);
        $job = $input['job'] ?? '';
        $channel = $input['channel'] ?? null;
        $draft = $input['key'] ?? null;
        $call = $input['call'] ?? 0;
        $due = $input['due'] ?? '';
        if (!is_string($job) || strlen($job) > 100 || !is_string($channel) || !isset(self::TITLES[$channel])
            || !is_string($draft) || !preg_match('/^[a-f0-9]{32}$/D', $draft) || !is_string($due)
            || !is_int($call) || $call < 0 || ($call && $channel !== 'phone')) {
            throw new DomainException('Ungültige Notiz.');
        }
        if ($job !== '') {
            $this->access->requireJob($address, $job);
        }
        $text = self::text($input['text'] ?? null);
        $owner = $due === '' ? 0 : self::id($input['owner'] ?? null);
        if ($owner && !$this->canRemind()) {
            throw new DomainException('Keine Berechtigung für Rückrufe.');
        }
        $user = $this->access->userId();
        $fingerprint = hash('sha256', serialize([$address, $job, $channel, $call, $text, $due, $owner]));
        return $this->atomic(function () use ($user, $draft, $fingerprint, $call, $address, $job, $channel, $text, $due, $owner) {
            // A concurrent retry waits for the first transaction, including the native inserts.
            $this->db->perform(
                'INSERT INTO kommunikation_crm (user_id, draft, fingerprint, call_id, address_id, job, channel)
                 VALUES (:user, :draft, :fingerprint, :call, :address, :job, :channel)
                 ON DUPLICATE KEY UPDATE id = id',
                compact('user', 'draft', 'fingerprint', 'address', 'job', 'channel') + ['call' => $call ?: null]
            );
            $row = $this->db->fetchRow(
                'SELECT id, fingerprint, note_id, due_id FROM kommunikation_crm
                 WHERE user_id = :user AND draft = :draft FOR UPDATE',
                compact('user', 'draft')
            );
            if (!$row || $row['fingerprint'] !== $fingerprint) {
                throw new DomainException('Dieser Entwurf oder Anruf wurde bereits gespeichert.');
            }
            if ($row['note_id']) {
                return ['note' => (int)$row['note_id'], 'due' => (int)$row['due_id']];
            }
            $now = self::now();
            $project = $this->customerProject($address);
            $reminder = 0;
            $title = self::TITLES[$channel];
            if ($owner) {
                $date = self::appointment($due, $now);
                OwnerAccess::requireReminder($this->db, $this->access, $owner, $address, $job);
                $this->db->perform(
                    "INSERT INTO wiedervorlage
                     (adresse, projekt, bezeichnung, beschreibung, ergebnis, module, action, bearbeiter,
                      adresse_mitarbeiter, datum_angelegt, zeit_angelegt, datum_erinnerung, zeit_erinnerung, erinnerung)
                     VALUES (:address, :project, 'Rückruf', :text, '', 'adresse', 'brief', :owner,
                             :owner, DATE(:created), TIME(:created), DATE(:due), TIME(:due), :due)",
                    compact('address', 'project', 'owner', 'due') +
                    ['text' => $job === '' ? self::encode($text) : self::LINK, 'created' => $now->format('Y-m-d H:i:s')]
                );
                $reminder = (int)$this->db->lastInsertId();
                $title .= ' - Rückruf am ' . $date->format('d.m.Y H:i');
            }
            $note = $this->document($address, $project, $channel, self::TITLES[$channel],
                $job === '' ? $text : self::LINK, $now);
            $this->db->perform(
                'UPDATE kommunikation_crm SET note_id = :note, due_id = :reminder,
                 protected_title = :title, protected_text = :text WHERE id = :id',
                ['note' => $note, 'reminder' => $reminder ?: null, 'id' => $row['id'],
                 'title' => $reminder ? $title : null, 'text' => $job !== '' ? self::encode($text) : null]
            );
            return ['note' => $note, 'due' => $reminder];
        });
    }

    public function complete(array $input): void
    {
        $this->changeReminder($input, true);
    }

    public function postpone(array $input): void
    {
        $this->changeReminder($input, false);
    }

    private function changeReminder(array $input, bool $complete): void
    {
        $employee = $this->access->employeeId();
        if (!$this->canRemind() || $employee <= 0) {
            throw new DomainException('Keine Berechtigung für Rückrufe.');
        }
        $address = self::id($input['address'] ?? null);
        $id = self::id($input['id'] ?? null);
        $this->access->requireAddress($address);
        $this->atomic(function () use ($id, $address, $employee, $input, $complete) {
            $row = $this->db->fetchRow(
                'SELECT w.projekt, c.job, TIMESTAMP(w.datum_erinnerung, w.zeit_erinnerung) AS appointment
                 FROM wiedervorlage w
                 JOIN kommunikation_crm c ON c.due_id = w.id AND c.address_id = w.adresse
                 WHERE w.id = :id AND w.adresse = :address AND w.bearbeiter = :employee
                   AND w.abgeschlossen = 0 FOR UPDATE',
                compact('id', 'address', 'employee')
            );
            if (!$row || !$this->access->project((int)$row['projekt'])
                || !$this->visibleJob($address, $row['job'])
                || (isset($input['expected']) && $input['expected'] !== $row['appointment'])) {
                throw new DomainException('Rückruf nicht mehr verfügbar oder geändert. Bitte neu laden.');
            }
            $now = self::now();
            $text = self::text($input['text'] ?? '', true);
            $date = null;
            if ($complete) {
                $title = 'Rückruf erledigt';
                if ($text === '') {
                    $text = 'Wiedervorlage abgeschlossen.';
                }
                $this->db->perform(
                    'UPDATE wiedervorlage SET abgeschlossen = 1, datum_abschluss = :today, ergebnis = :result
                     WHERE id = :id',
                    ['today' => $now->format('Y-m-d'), 'id' => $id,
                     'result' => $row['job'] === '' ? self::encode($text) : self::LINK]
                );
            } else {
                $title = 'Rückruf verschoben';
                $date = self::appointment($input['due'] ?? null, $now);
                if ($date->format('Y-m-d H:i:s') === $row['appointment']) {
                    throw new DomainException('Bitte einen anderen Termin wählen.');
                }
                $text = trim('Neuer Termin am ' . $date->format('d.m.Y H:i') . " Uhr.\n" . $text);
                $this->db->perform(
                    'UPDATE wiedervorlage SET datum_erinnerung = DATE(:due), zeit_erinnerung = TIME(:due),
                     erinnerung = :due WHERE id = :id',
                    ['due' => $date->format('Y-m-d H:i:s'), 'id' => $id]
                );
            }
            $this->db->perform(
                "INSERT INTO wiedervorlage_protokoll
                 (wiedervorlageid, adresse_mitarbeiter, erinnerung_alt, erinnerung_neu, bezeichnung, beschreibung, ergebnis)
                 VALUES (:id, :employee, :previous, :next, :title, '', :result)",
                compact('id', 'employee', 'title') + [
                    'previous' => $row['appointment'], 'next' => $date?->format('Y-m-d H:i:s'),
                    'result' => $row['job'] === '' ? self::encode($text) : self::LINK,
                ]
            );
            $note = $this->document($address, (int)$row['projekt'], 'due', 'Kommunikation', self::LINK, $now);
            $this->db->perform(
                "INSERT INTO kommunikation_crm (user_id, address_id, job, channel, note_id, protected_title, protected_text)
                 VALUES (:user, :address, :job, 'due', :note, :title, :text)",
                ['user' => $this->access->userId(), 'address' => $address, 'job' => $row['job'], 'note' => $note,
                 'title' => $title, 'text' => self::encode($text)]
            );
        });
    }

    private function customerProject(int $address): int
    {
        $row = $this->db->fetchRow(
            'SELECT projekt FROM adresse WHERE id = :address AND geloescht = 0 FOR UPDATE',
            ['address' => $address]
        );
        if (!$row || !$this->access->project((int)$row['projekt'])) {
            throw new DomainException('Kunde nicht verfügbar.');
        }
        return (int)$row['projekt'];
    }

    private function document(
        int $address,
        int $project,
        string $channel,
        string $title,
        string $text,
        DateTimeImmutable $now
    ): int {
        $employee = self::id($this->access->employeeId());
        $name = $this->db->fetchValue(
            'SELECT name FROM adresse WHERE id = :employee AND geloescht = 0',
            ['employee' => $employee]
        );
        if (!$name) {
            throw new DomainException('Mitarbeiteradresse fehlt.');
        }
        $this->db->perform(
            "INSERT INTO dokumente
             (adresse_from, adresse_to, typ, von, firma, an, email_an, firma_an, adresse, plz, ort, land, datum,
              betreff, content, signatur, send_as, email, printer, fax, created, bearbeiter, uhrzeit, projekt,
              internebezeichnung)
             VALUES (:employee, :address, :type, '', '', '', '', '', '', '', '', '', DATE(:created),
                     :title, :content, 0, '', '', 0, 0, :created, :author, TIME(:created), :project, '')",
            compact('employee', 'address', 'title', 'project') + [
                'type' => $channel === 'phone' ? 'telefon' : 'notiz',
                'content' => self::encode($text), 'created' => $now->format('Y-m-d H:i:s'),
                'author' => mb_substr(htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), 0, 128, 'UTF-8'),
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    private function atomic(callable $operation): mixed
    {
        if ($this->db->inTransaction()) {
            return $operation();
        }
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    }

    private static function appointment(mixed $value, DateTimeImmutable $now): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $now->getTimezone());
            if ($date && $date->format('Y-m-d H:i') === $value && $date > $now) {
                return $date;
            }
        }
        throw new DomainException('Bitte einen gültigen Termin in der Zukunft wählen.');
    }

    private static function id(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new DomainException('Ungültige Zuordnung.');
        }
        return $value;
    }

    private static function text(mixed $value, bool $optional = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
            || (!$optional && trim($value) === '') || mb_strlen(trim($value), 'UTF-8') > 850) {
            throw new DomainException('Bitte einen Text mit maximal 850 Zeichen eingeben.');
        }
        return trim($value);
    }

    private static function encode(string $text): string
    {
        // Native CRM inserts the value into a textarea, then optionally parses it as CKEditor HTML.
        // Numeric entities preserve supplementary characters in the utf8mb3 core tables.
        $html = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
        $html = mb_encode_numericentity($html, [0x10000, 0x10ffff, 0, 0x1fffff], 'UTF-8');
        return str_replace('[', '&#91;', htmlspecialchars($html, ENT_QUOTES, 'UTF-8'));
    }

    private static function plain(string $html, bool $nativeText = false): string
    {
        if ($nativeText) {
            $html = htmlspecialchars_decode($html, ENT_QUOTES);
        }
        $html = preg_replace('~<br\s*/?>|</(?:p|div|li)>~i', "\n", $html);
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
