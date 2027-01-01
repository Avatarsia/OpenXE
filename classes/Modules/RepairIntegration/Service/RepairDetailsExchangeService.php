<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;

/** sync/details: uebernimmt Stammdatenkorrekturen aus WP per Compare-and-set. */
final class RepairDetailsExchangeService
{
    /** Feld => Anzeigename. */
    private const FIELDS = [
        'serial_number' => 'Seriennummer', 'manufacturer' => 'Hersteller', 'model' => 'Modell',
        'full_name' => 'Name', 'company_name' => 'Firma', 'email' => 'E-Mail', 'phone' => 'Telefon',
        'street' => 'Strasse', 'house_number' => 'Hausnummer', 'zip' => 'PLZ', 'city' => 'Ort', 'country' => 'Land',
    ];

    /** Felder mit eigener Spalte in ticket_repair_details => Spaltenlaenge. */
    private const COLUMNS = ['serial_number' => 100, 'manufacturer' => 100, 'model' => 100, 'company_name' => 255];

    /** ticket_protokoll.grund ist im Core varchar(255). */
    private const PROTOCOL_LENGTH = 255;

    public function __construct(private readonly Database $db) {}

    /** @return array{success: bool, fields: array<string, string>} */
    public function receive(int $ticketId, array $data): array
    {
        $eventId = is_string($data['event_id'] ?? null) ? strtolower($data['event_id']) : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $eventId) !== 1) {
            throw new \InvalidArgumentException('INVALID_EVENT_ID');
        }
        $changedAt = $this->changedAt($data['changed_at_utc'] ?? null);
        $changes = $this->changes($data['changes'] ?? null);

        $this->db->beginTransaction();
        try {
            // Zeilensperre: gleiche oder konkurrierende Events laufen nacheinander.
            $details = $this->db->fetchRow('SELECT * FROM ticket_repair_details WHERE ticket_id=:id FOR UPDATE', ['id' => $ticketId]);
            if (!$details) {
                throw new \RuntimeException('TICKET_NOT_FOUND');
            }
            $known = $this->db->fetchRow('SELECT ticket_id,result FROM repair_detail_events WHERE event_id=:event', ['event' => $eventId]);
            if ($known) {
                if ((int)$known['ticket_id'] !== $ticketId) {
                    throw new \InvalidArgumentException('EVENT_ID_CONFLICT');
                }
                $fields = json_decode((string)$known['result'], true, 512, JSON_THROW_ON_ERROR);
            } else {
                // Anonymisierte Vorgaenge duerfen keine Kundendaten zurueckbekommen.
                $anonymized = !empty($details['anonymized_at']);
                $fields = $anonymized ? array_fill_keys(array_keys($changes), 'noted') : $this->apply($ticketId, $details, $changes);
                if (!$anonymized) {
                    $this->protocol($ticketId, $changedAt, $details, $changes, $fields);
                }
                $this->db->perform('INSERT INTO repair_detail_events(event_id,ticket_id,result) VALUES(:event,:id,:result)',
                    ['event' => $eventId, 'id' => $ticketId, 'result' => json_encode($fields, JSON_THROW_ON_ERROR)]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return ['success' => true, 'fields' => $fields];
    }

    private function changedAt(mixed $value): string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value) === 1) {
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', substr($value, 0, 19), new \DateTimeZone('UTC'));
            if ($time !== false && $time->format('Y-m-d\TH:i:s') === substr($value, 0, 19)) {
                return $time->format('Y-m-d H:i:s');
            }
        }
        throw new \InvalidArgumentException('INVALID_CHANGED_AT');
    }

    /** @return array<string, array{old: string, new: string}> */
    private function changes(mixed $changes): array
    {
        if (!is_array($changes) || $changes === []) {
            throw new \InvalidArgumentException('INVALID_CHANGES');
        }
        $result = [];
        foreach ($changes as $field => $change) {
            if (!isset(self::FIELDS[$field])) {
                throw new \InvalidArgumentException('UNKNOWN_FIELD');
            }
            if (!is_array($change) || !array_key_exists('old', $change) || !array_key_exists('new', $change)) {
                throw new \InvalidArgumentException('INVALID_CHANGES');
            }
            foreach (['old', 'new'] as $key) {
                $value = $change[$key] ?? '';
                if (!is_string($value) || mb_strlen($value, 'UTF-8') > (self::COLUMNS[$field] ?? 255)) {
                    throw new \InvalidArgumentException('INVALID_VALUE');
                }
                $result[$field][$key] = trim($value);
            }
        }
        return $result;
    }

    /** @return array<string, string> */
    private function apply(int $ticketId, array $details, array $changes): array
    {
        $fields = [];
        foreach ($changes as $field => $change) {
            if (!isset(self::COLUMNS[$field])) {
                $fields[$field] = 'noted';
                continue;
            }
            $current = trim((string)$details[$field]);
            if ($current === $change['new']) {
                $fields[$field] = 'unchanged';
            } elseif ($current === '' || $current === $change['old']) {
                $this->db->perform("UPDATE ticket_repair_details SET `{$field}`=:value WHERE ticket_id=:id",
                    ['value' => $change['new'], 'id' => $ticketId]);
                $fields[$field] = 'applied';
            } else {
                $fields[$field] = 'conflict';
            }
        }
        return $fields;
    }

    private function protocol(int $ticketId, string $changedAt, array $details, array $changes, array $fields): void
    {
        // Konflikte zuerst: sie brauchen eine Entscheidung und duerfen nicht der Kuerzung zum Opfer fallen.
        $entries = [];
        foreach (['conflict', 'noted', 'applied'] as $result) {
            foreach (array_keys($fields, $result, true) as $field) {
                $entries[] = [$result, self::FIELDS[$field], $result === 'applied' ? (string)$details[$field] : $changes[$field]['old'],
                    $changes[$field]['new'], (string)($details[$field] ?? '')];
            }
        }
        if ($entries === []) {
            return;
        }
        // Der Core zeigt grund als HTML an, deshalb wie RepairMobileService::protocol() als Entities ablegen.
        $this->db->perform('INSERT INTO ticket_protokoll(ticket,zeit,bearbeiter,grund) VALUES(:id,FROM_UNIXTIME(:ts),:author,:text)', [
            'id' => $ticketId, 'ts' => strtotime($changedAt . ' UTC'), 'author' => 'WordPress', 'text' => $this->shortText($entries),
        ]);
        // Verknuepfung wie bei Notizen, damit die Anonymisierung den Eintrag findet. acknowledged=1 ohne
        // wp_id wird weder an WP noch an die App ausgeliefert. text haelt den ungekuerzten Wortlaut.
        $this->db->perform("INSERT INTO repair_mobile_note(ticket_id,protocol_id,entry_type,text,created_at,acknowledged)
            VALUES(:id,:protocol,'details',:text,:time,1)", [
            'id' => $ticketId, 'protocol' => (int)$this->db->lastInsertId(), 'text' => self::text($entries, 255, 255), 'time' => $changedAt,
        ]);
    }

    /** Kuerzt zuerst alte, dann neue Werte, bis der Eintrag als HTML in die Spalte passt. */
    private function shortText(array $entries): string
    {
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach ([[255, 255], [30, 255], [12, 60], [12, 30], [8, 16]] as [$old, $new]) {
            $text = $escape(self::text($entries, $old, $new));
            if (mb_strlen($text, 'UTF-8') <= self::PROTOCOL_LENGTH) {
                return $text;
            }
        }
        for ($count = count($entries) - 1; $count > 0; $count--) {
            $text = $escape(self::text(array_slice($entries, 0, $count), 8, 16) . '; +' . (count($entries) - $count) . ' weitere');
            if (mb_strlen($text, 'UTF-8') <= self::PROTOCOL_LENGTH) {
                return $text;
            }
        }
        return 'Stammdaten aus WordPress: ' . count($entries) . ' Felder, siehe WordPress';
    }

    private static function text(array $entries, int $oldLength, int $newLength): string
    {
        $cut = static fn(string $value, int $length): string => $value === '' ? '(leer)'
            : (mb_strlen($value, 'UTF-8') > $length ? mb_substr($value, 0, $length - 1, 'UTF-8') . "\u{2026}" : $value);
        $parts = [];
        foreach ($entries as [$result, $label, $old, $new, $current]) {
            $parts[] = $label . ' ' . $cut($old, $oldLength) . ' -> ' . $cut($new, $newLength)
                . ['conflict' => ' (Konflikt, OpenXE: ' . $cut($current, $oldLength) . ')', 'noted' => ' (nur notiert)', 'applied' => ''][$result];
        }
        return 'Stammdaten aus WordPress: ' . implode('; ', $parts);
    }
}
