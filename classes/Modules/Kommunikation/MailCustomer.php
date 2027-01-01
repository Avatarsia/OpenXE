<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Throwable;
use Xentral\Components\Database\Database;

/** A label can suggest a customer. Only the authenticated owner can confirm one. */
final class MailCustomer
{
    private const STALE = 'Vorschlag nicht mehr verfügbar. Bitte die Arbeitsliste aktualisieren.';
    private const CONTACT_FIELDS = ['strasse', 'plz', 'ort', 'land', 'telefon', 'mobil'];

    public function __construct(
        private readonly Database $db,
        private readonly Access $access,
        private readonly object $app
    ) {
    }

    public static function promotable(Database $db, Access $access, int $address): bool
    {
        return $access->can('kommunikation', 'mail') && $access->can('kommunikation', 'consent')
            && $access->can('adresse', 'rollen') && $access->can('adresse', 'edit')
            && $access->address($address)
            && (bool)$db->fetchValue(
                "SELECT 1 FROM adresse a WHERE a.id = :address AND a.geloescht = 0
                 AND TRIM(a.kundennummer) = '' AND TRIM(a.mitarbeiternummer) = '' AND TRIM(a.lieferantennummer) = ''
                 AND NOT EXISTS (SELECT 1 FROM kommunikation_consent WHERE address_id = a.id AND channel = 'mail')
                 AND NOT EXISTS (SELECT 1 FROM adresse_rolle WHERE adresse = a.id)",
                compact('address')
            );
    }

    public static function requireReferences(Database $db, Access $access, string $subject): void
    {
        $documents = MailImport::documents($db, $subject);
        if (count($documents) > 10) {
            throw new DomainException(self::STALE);
        }
        foreach ($documents as $doc) {
            $access->requireJob((int)$doc['adresse'], $doc['kind'] . ':' . $doc['id']);
        }
    }

    private function pending(int $id, bool $lock = false): array
    {
        return $this->db->fetchRow(
            "SELECT id, mailbox, message_id, peer, peer_name, candidate_id, subject, reply_to, archive_only,
                    direction, signature_fields
             FROM kommunikation_mail WHERE id = :id AND user_id = :user AND address_id = 0
               AND candidate_id IS NOT NULL AND job = '' AND link_source = 'review' AND answered_at IS NULL"
            . ($lock ? ' FOR UPDATE' : ''),
            ['id' => $id, 'user' => $this->access->userId()]
        );
    }

    public function proposal(int $id): ?array
    {
        $mail = $this->pending($id);
        return $mail ? $this->suggest($mail) : null;
    }

    private function suggest(array $mail): ?array
    {
        $existing = (int)$mail['candidate_id'];
        if (!$this->access->can('kommunikation', 'consent') || !$this->access->can('adresse', 'rollen')
            || ($existing ? !self::promotable($this->db, $this->access, $existing)
                : !$this->access->can('adresse', 'create'))) {
            return null;
        }
        $user = $this->access->userId();
        $company = (int)$this->app->User->GetFirma();
        $name = $mail['peer_name'];
        $fixed = 0;
        $row = [];
        if ($existing) {
            $row = $this->db->fetchRow(
                "SELECT name, projekt, strasse, plz, ort, land, telefon, mobil,
                        EXISTS (SELECT 1 FROM kommunikation_consent
                                WHERE address_id = :existing AND channel IN ('phone', 'wa') AND enabled = 1) AS protected
                 FROM adresse WHERE id = :existing AND firma IN (0, :company)
                 AND geloescht = 0 AND BINARY LOWER(TRIM(email)) = :peer",
                compact('existing', 'company') + ['peer' => $mail['peer']]
            );
            if (!$row) {
                return null;
            }
            $name = $row['name'];
            $fixed = (int)$row['projekt'];
        }
        $projects = $this->db->fetchAll(
            "SELECT id, abkuerzung, name FROM projekt WHERE geloescht = 0 AND firma IN (0, :company)
             AND (:fixed = 0 OR id = :fixed) AND " . $this->access->projectSql('id') . ' ORDER BY abkuerzung, id',
            compact('company', 'fixed')
        );
        if (!$projects || !$company) {
            return null;
        }
        $choices = [];
        foreach ($projects as $p) {
            $choices[(int)$p['id']] = trim($p['abkuerzung'] . ' ' . $p['name']) ?: 'Projekt ' . $p['id'];
        }
        $project = (int)$this->db->fetchValue(
            'SELECT IF(u.projekt_bevorzugen = 1, u.projekt, f.standardprojekt)
             FROM user u JOIN firma f ON f.id = u.firma WHERE u.id = :user AND u.firma = :company',
            compact('user', 'company')
        );
        if (count($choices) === 1) {
            $project = array_key_first($choices);
        } elseif (!isset($choices[$project])) {
            $project = 0;
        }
        $peer = $mail['peer'];
        $editable = self::editableFields($row);
        $version = hash('sha256', serialize([$user, $company, $mail, $row, $project, $choices, $editable]));
        $candidate = compact('existing', 'peer', 'name', 'project', 'choices', 'version', 'editable');
        if ($mail['direction'] === 'in' && $mail['signature_fields']) {
            $fields = json_decode($mail['signature_fields'], true);
            $signature = is_array($fields) ? self::suggestedFields($fields, $row, $editable) : [];
            if ($signature) {
                $candidate['signature'] = $signature;
            }
        }
        return $candidate;
    }

    private static function validPostalCode(array $fields, array $row): bool
    {
        $country = strtoupper(trim((string)($fields['land'] ?? $row['land'] ?? '')));
        $code = trim((string)($fields['plz'] ?? $row['plz'] ?? ''));
        return $country === '' || $code === '' || match ($country) {
            'DE' => strlen($code) === 5,
            'AT', 'CH' => strlen($code) === 4,
            default => false,
        };
    }

    private static function editableFields(array $row): array
    {
        $fields = self::CONTACT_FIELDS;
        if (!empty($row['protected'])) {
            // These three fields together determine both phone and WhatsApp consent.
            $fields = array_diff($fields, ['land', 'telefon', 'mobil']);
        }
        return array_values(array_filter($fields, static fn($key) => trim((string)($row[$key] ?? '')) === ''));
    }

    private static function suggestedFields(array $fields, array $row, array $editable): array
    {
        $address = ['strasse', 'plz', 'ort', 'land'];
        if (!self::validPostalCode($fields, $row)) {
            $fields = array_diff_key($fields, array_flip($address));
        }
        foreach ($address as $key) {
            $current = trim((string)($row[$key] ?? ''));
            if ($current !== '' && isset($fields[$key]) && mb_strtolower($current) !== mb_strtolower($fields[$key])) {
                // Never combine two different addresses.
                $fields = array_diff_key($fields, array_flip($address));
                break;
            }
        }
        return array_intersect_key($fields, array_flip($editable));
    }

    private static function confirmedFields(array $input, array $candidate, array $row): array
    {
        // Derive both sets from the locked records, never from the browser's field list.
        $offered = $candidate['signature'] ?? [];
        $manual = array_diff_key(array_flip($candidate['editable']), $offered);
        // A tab opened before field selection sent all suggestions without asking.
        if (!isset($input['signature'], $input['manual'])) {
            throw new DomainException('Bitte die Seite neu laden und die gewünschten Kontaktdaten auswählen.');
        }
        if (!is_array($input['signature']) || array_diff_key($input['signature'], $offered)
            || !is_array($input['manual']) || array_diff_key($input['manual'], $manual)) {
            throw new DomainException(self::STALE);
        }
        $fields = [];
        foreach ($input['signature'] + $input['manual'] as $key => $value) {
            if (!is_string($value) || preg_match('/[\p{C}<>{}\x{10000}-\x{10ffff}]/u', $value)) {
                throw new DomainException('Bitte die ausgewählten Kontaktdaten prüfen.');
            }
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            // Only these column names may reach the INSERT/UPDATE.
            $valid = match ($key) {
                'strasse', 'ort' => mb_strlen($value) <= ($key === 'strasse' ? 255 : 64)
                    && preg_match('/\p{L}/u', $value),
                'plz' => preg_match('/^[0-9]{4,5}$/D', $value),
                'land' => in_array($value, ['DE', 'AT', 'CH'], true),
                'telefon', 'mobil' => MailSignature::validPhone($value),
                default => false,
            };
            if (!$valid) {
                throw new DomainException('Bitte Anschrift und Rufnummern prüfen.');
            }
            $fields[$key] = $value;
        }
        if ((isset($fields['plz']) || isset($fields['land'])) && !self::validPostalCode($fields, $row)) {
            throw new DomainException('Die Postleitzahl passt nicht zum Land.');
        }
        return $fields;
    }

    public function confirm(array $input): array
    {
        $this->access->requireDesk('mail');
        $this->access->requireDesk('consent');
        $id = $input['id'] ?? null;
        if (!is_int($id) || $id <= 0 || !is_string($input['version'] ?? null)
            || ($input['enableMail'] ?? null) !== true || !($mail = $this->pending($id))) {
            throw new DomainException(self::STALE);
        }
        // Serialize two different messages for the same peer, even across mailbox owners.
        $key = hash('sha256', "kommunikation.customer\0" . $mail['peer']);
        if ((int)$this->db->fetchValue('SELECT GET_LOCK(:key, 3)', compact('key')) !== 1) {
            throw new DomainException('Kundenanlage läuft bereits. Bitte die Arbeitsliste aktualisieren.');
        }
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            try {
                $result = $this->save($id, $mail['peer'], $input);
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:key)', compact('key'));
        }

        // Legacy ERP uses a separate connection. Notify hooks only about committed rows.
        $address = $result['address'];
        try {
            if (!$mail['candidate_id']) {
                $this->app->erp->RunHook('AfterAddressCreate', 1, $address);
            }
        } catch (Throwable $e) {
            error_log('OpenXE Kommunikation: customer hook failed (' . get_class($e) . ')');
            $result['warning'] = 'Bitte den Hook zur Adressanlage prüfen.';
        }
        return $result;
    }

    private function save(int $id, string $peer, array $input): array
    {
        $mail = $this->pending($id, true);
        if (!$mail || $mail['peer'] !== $peer || !filter_var($peer, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException(self::STALE);
        }
        $existing = (int)$mail['candidate_id'];
        // Lock the indexed email range before the first consistent read. The separate
        // normalized lookup also detects whitespace and duplicates in hidden projects.
        $this->db->fetchCol('SELECT id FROM adresse WHERE email = :peer FOR UPDATE', compact('peer'));
        $current = [];
        if ($existing) {
            $current = $this->db->fetchRow('SELECT plz, land FROM adresse WHERE id = :existing FOR UPDATE', compact('existing'));
            $this->db->fetchCol('SELECT id FROM adresse_rolle WHERE adresse = :existing FOR UPDATE', compact('existing'));
            $this->db->fetchCol(
                'SELECT channel FROM kommunikation_consent WHERE address_id = :existing FOR UPDATE', compact('existing')
            );
        }
        if ((MailImport::contacts($this->db, [$peer])[$peer] ?? []) !== ($existing ? [$existing] : [])) {
            throw new DomainException(self::STALE);
        }
        $candidate = $this->suggest($mail);
        if (!$candidate || !hash_equals($candidate['version'], $input['version'])) {
            throw new DomainException(self::STALE);
        }
        $project = $input['project'] ?? $candidate['project'];
        if (!is_int($project) || $project <= 0 || !isset($candidate['choices'][$project])) {
            throw new DomainException('Bitte ein verfügbares Projekt wählen.');
        }
        $user = $this->access->userId();
        $mailbox = $mail['mailbox'];
        $parent = $this->db->fetchValue(
            'SELECT address_id FROM kommunikation_mail WHERE user_id = :user AND mailbox = :mailbox
             AND peer = :peer AND message_id = :reply FOR UPDATE',
            compact('user', 'mailbox', 'peer') + ['reply' => $mail['reply_to']]
        );
        if ($parent) {
            throw new DomainException(self::STALE);
        }
        self::requireReferences($this->db, $this->access, $mail['subject']);
        $fields = self::confirmedFields($input, $candidate, $current);
        $address = $existing ?: $this->create($input['name'] ?? null, $peer, $project, $fields);
        $this->access->requireAddress($address);
        if ($existing && $fields) {
            $set = array_map(static fn($field) => "$field = :$field", array_keys($fields));
            $this->db->perform('UPDATE adresse SET ' . implode(', ', $set) . ' WHERE id = :address',
                $fields + compact('address'));
        }
        $this->db->perform(
            "INSERT INTO adresse_rolle (adresse, projekt, subjekt, praedikat, objekt, parameter, von, bis)
             VALUES (:address, :project, 'Kunde', 'von', 'Projekt', :project, CURDATE(), '0000-00-00')",
            compact('address', 'project')
        );
        $row = $this->db->fetchRow('SELECT * FROM adresse WHERE id = :address', compact('address'));
        // Reserve through the native project/parent/company sequence, never MAX()+1.
        $this->app->erp->Firmendaten('next_kundennummer', '', true);
        $number = trim((string)$this->app->erp->GetNextKundennummer($project, $row));
        if (!$number || mb_strlen($number) > 255 || preg_match('/[\p{C}<>{}]/u', $number)
            || $this->db->fetchValue('SELECT 1 FROM adresse WHERE kundennummer = :number LIMIT 1 FOR UPDATE', compact('number'))
            || $this->db->fetchAffected(
                "UPDATE adresse SET kundennummer = :number WHERE id = :address AND geloescht = 0
                 AND TRIM(kundennummer) = '' AND BINARY LOWER(TRIM(email)) = :peer",
                compact('address', 'number', 'peer')
            ) !== 1) {
            throw new DomainException('Keine eindeutige Kundennummer. Bitte den Nummernkreis prüfen.');
        }
        $this->db->perform(
            "INSERT INTO objekt_protokoll (objekt, objektid, action_long, meldung, bearbeiter, zeitstempel)
             VALUES ('adresse', :address, 'adresse_next_kundennummer', :message, :actor, NOW())",
            ['address' => $address, 'message' => 'Kundenrolle und E-Mail-Freigabe in Kommunikation bestätigt.',
                'actor' => 'OpenXE User ' . $user]
        );
        $this->db->perform(
            "INSERT INTO kommunikation_consent (address_id, channel, contact_hash, enabled, changed_by, changed_at)
             VALUES (:address, 'mail', :hash, 1, :user, NOW())",
            compact('address', 'user') + ['hash' => hash('sha256', $peer)]
        );
        if ($this->db->fetchAffected(
            "UPDATE kommunikation_mail SET address_id = :address, link_source = 'manual',
             candidate_id = NULL, peer_name = '', signature_fields = NULL
             WHERE id = :id AND user_id = :user AND address_id = 0",
            compact('address', 'id', 'user')
        ) !== 1) {
            throw new DomainException(self::STALE);
        }
        MailImport::threads($this->db, $user, $mailbox, $peer, $address);
        return compact('address', 'number');
    }

    private function create(mixed $name, string $peer, int $project, array $contact): int
    {
        if (!is_string($name) || !preg_match('/\p{L}/u', $name) || mb_strlen($name) > 100
            || preg_match('/[\p{C}<>\x{10000}-\x{10ffff}]/u', $name)) {
            throw new DomainException('Bitte den Namen prüfen und auf 100 Zeichen begrenzen.');
        }
        $fields = [
            'name' => trim($name), 'email' => $peer, 'firma' => (int)$this->app->User->GetFirma(), 'projekt' => $project,
            'zahlungsweise' => (string)$this->app->erp->StandardZahlungsweise($project),
            'zahlungsweiselieferant' => (string)$this->app->erp->StandardZahlungsweiseLieferant($project),
            'versandart' => (string)$this->app->erp->StandardVersandart($project),
        ] + $contact;
        // Match CreateAdresse defaults on the same connection as the role and mail.
        // Core versions differ in which legacy columns lack a default under STRICT.
        foreach ($this->db->fetchAll(
            "SELECT COLUMN_NAME AS col, DATA_TYPE AS kind FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'adresse' AND is_nullable = 'NO'
             AND column_default IS NULL AND extra = ''"
        ) as $column) {
            $key = $column['col'];
            if (preg_match('/^[a-z][a-z0-9_]*$/iD', $key)) {
                $fields[$key] ??= str_ends_with($column['kind'], 'int') ? 0 : '';
            }
        }
        $set = array_map(static fn($key) => "`$key` = :$key", array_keys($fields));
        $this->db->perform('INSERT INTO adresse SET ' . implode(', ', $set), $fields);
        return $this->db->lastInsertId();
    }
}
