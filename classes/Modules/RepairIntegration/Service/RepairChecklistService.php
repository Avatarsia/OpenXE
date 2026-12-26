<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;

/** sync/checklist: WP fuehrt die Werkstatt-Checkliste, OpenXE zeigt den letzten Stand nur an. */
final class RepairChecklistService
{
    private const STATES = [null, 'ok', 'issue', 'na'];

    public function __construct(private readonly Database $db) {}

    /** @return array{success: bool, applied: bool} */
    public function receive(int $ticketId, mixed $checklist): array
    {
        $checklist = $this->validate($checklist);
        $this->db->beginTransaction();
        try {
            $details = $this->db->fetchRow('SELECT anonymized_at FROM ticket_repair_details WHERE ticket_id=:id FOR UPDATE', ['id' => $ticketId]);
            if (!$details) {
                throw new \RuntimeException('TICKET_NOT_FOUND');
            }
            $stored = (int)$this->db->fetchValue('SELECT revision FROM repair_checklist WHERE ticket_id=:id', ['id' => $ticketId]);
            $applied = empty($details['anonymized_at']) && $checklist['revision'] > $stored;
            if ($applied) {
                $this->db->perform('REPLACE INTO repair_checklist(ticket_id,revision,payload) VALUES(:id,:revision,:payload)', [
                    'id' => $ticketId, 'revision' => $checklist['revision'],
                    'payload' => json_encode($checklist, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return ['success' => true, 'applied' => $applied];
    }

    public function renderForTicket(int $ticketId): string
    {
        try {
            $payload = $this->db->fetchValue('SELECT payload FROM repair_checklist WHERE ticket_id=:id', ['id' => $ticketId]);
        } catch (\Throwable $e) {
            // Vor der Migration auf 1.14.0 fehlt die Tabelle; der Reparatur-Tab muss trotzdem laden.
            error_log('RepairIntegration: Checkliste nicht lesbar: ' . $e->getMessage());
            return '';
        }
        return self::render(is_string($payload) ? $payload : null);
    }

    public static function render(?string $json): string
    {
        $checklist = json_decode($json ?? '', true);
        if (!is_array($checklist) || !is_array($checklist['sections'] ?? null)) return '';
        $escape = static fn(mixed $value): string => htmlspecialchars(is_scalar($value) ? (string)$value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $states = ['ok' => 'ok', 'issue' => '<strong style="color:#b00020">Mangel</strong>', 'na' => 'entf&auml;llt'];
        $rows = '';
        foreach ($checklist['sections'] as $section) {
            $items = [];
            foreach ($section['items'] ?? [] as $item) {
                $items[] = $escape($item['label'] ?? '') . ': ' . ($states[$item['state'] ?? ''] ?? '<em>offen</em>')
                    . (($item['note'] ?? '') !== '' ? ' (' . nl2br($escape($item['note'])) . ')' : '');
            }
            $rows .= '<tr><td width="145" valign="top"><strong>' . $escape($section['label'] ?? '') . ':</strong></td><td>'
                . implode('<br>', $items) . '</td></tr>';
        }
        $updated = '';
        if (is_string($checklist['updated_at_utc'] ?? null)) {
            $updated = ' &middot; Stand ' . (new \DateTimeImmutable($checklist['updated_at_utc']))
                ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
                . (($checklist['updated_by'] ?? '') !== '' ? ', ' . $escape($checklist['updated_by']) : '');
        }
        return '<fieldset><legend>Werkstatt-Checkliste' . $updated . '</legend><table width="100%" class="mkTableFormular">' . $rows . '</table></fieldset>';
    }

    /** Uebernimmt nur bekannte Schluessel, damit kein fremder Inhalt gespeichert wird. */
    private function validate(mixed $checklist): array
    {
        if (!is_array($checklist) || !is_int($checklist['revision'] ?? null) || $checklist['revision'] < 0
            || !is_array($checklist['sections'] ?? null) || count($checklist['sections']) > 20) {
            throw new \InvalidArgumentException('INVALID_CHECKLIST');
        }
        $updatedAt = $checklist['updated_at_utc'] ?? null;
        if ($updatedAt !== null && (!is_string($updatedAt)
            || ($time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $updatedAt, new \DateTimeZone('UTC'))) === false
            || $time->format('Y-m-d\TH:i:s\Z') !== $updatedAt)) {
            throw new \InvalidArgumentException('INVALID_CHECKLIST');
        }
        $updatedBy = $checklist['updated_by'] ?? null;
        $sections = [];
        foreach ($checklist['sections'] as $section) {
            if (!is_array($section) || !is_array($section['items'] ?? null) || count($section['items']) > 100) {
                throw new \InvalidArgumentException('INVALID_CHECKLIST');
            }
            $items = [];
            foreach ($section['items'] as $item) {
                if (!is_array($item) || !in_array($item['state'] ?? null, self::STATES, true)) {
                    throw new \InvalidArgumentException('INVALID_CHECKLIST');
                }
                $items[] = [
                    'key' => $this->string($item['key'] ?? null, 100), 'label' => $this->string($item['label'] ?? null, 255),
                    'state' => $item['state'] ?? null, 'note' => $this->string($item['note'] ?? '', 500),
                ];
            }
            $sections[] = ['key' => $this->string($section['key'] ?? null, 100), 'label' => $this->string($section['label'] ?? null, 255), 'items' => $items];
        }
        return [
            'revision' => $checklist['revision'], 'updated_at_utc' => $updatedAt,
            'updated_by' => $updatedBy === null ? null : $this->string($updatedBy, 100), 'sections' => $sections,
        ];
    }

    private function string(mixed $value, int $length): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $length) {
            throw new \InvalidArgumentException('INVALID_CHECKLIST');
        }
        return $value;
    }
}
