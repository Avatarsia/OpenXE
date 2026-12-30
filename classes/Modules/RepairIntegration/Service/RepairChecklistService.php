<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;

/** WP fuehrt die interne Checkliste. Lokal nur bestaetigte Revisionen spiegeln. */
final class RepairChecklistService
{
    private const STATES = [null, 'ok', 'issue', 'na'];
    private const PHOTO_KEYS = ['eingang_fotos', 'eingang_seriennummer'];
    public const MAX_PHOTO_BYTES = 3145728;

    public function __construct(private readonly Database $db) {}

    public static function tokenKey(int $ticketId, string $number): string
    {
        return 'repair_checklist_' . hash('sha256', $ticketId . ':' . $number);
    }

    private function binding(int $ticketId, RepairConfigService $config, callable $authorize): array
    {
        if (!$config->isEnabled()) {
            throw new \RuntimeException('EXCHANGE_DISABLED');
        }
        $tickets = new RepairImageExchangeService($this->db, $config);
        $ticket = $tickets->ticket($ticketId);
        $number = $ticket['wp_request_number'];
        if (!$authorize(self::tokenKey($ticketId, $number))
            || !in_array($ticket['service_type'], ['reparatur', 'wartung'], true)
            || !$this->active($ticketId, $number)) {
            throw new \RuntimeException('FORBIDDEN');
        }
        return $ticket;
    }

    private function photoReference(mixed $photo): array
    {
        if (!is_int($photo['id'] ?? null) || $photo['id'] < 1 || !in_array($photo['key'] ?? null, self::PHOTO_KEYS, true)) {
            throw new \RuntimeException('INVALID_PHOTO_REFERENCE');
        }
        return ['id'=>$photo['id'], 'key'=>$photo['key']];
    }

    private function isJpeg(string $bytes): bool
    {
        if (!str_ends_with($bytes, "\xff\xd9") || strlen($bytes) > self::MAX_PHOTO_BYTES) return false;
        $info = @getimagesizefromstring($bytes);
        return $info && $info[2] === IMAGETYPE_JPEG && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= 16000000;
    }

    public function photo(int $ticketId, RepairConfigService $config, RepairExchangeTransport $transport,
        callable $authorize, array $data, ?string $upload = null): array
    {
        $ticket = $this->binding($ticketId, $config, $authorize);
        $number = $ticket['wp_request_number'];
        if ($upload !== null) {
            $uuid = $data['client_request_id'] ?? null;
            if (!in_array($data['key'] ?? null, self::PHOTO_KEYS, true) || !is_string($uuid)
                || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $uuid)
                || !$this->isJpeg($upload)) {
                throw new \InvalidArgumentException('INVALID_ITEM');
            }
            $photo = $transport->uploadChecklistPhoto($number, $data['key'], $uuid, $upload);
            $result = ['photo'=>$this->photoReference($photo)];
        } else {
            if (!is_int($data['photo_id'] ?? null) || $data['photo_id'] < 1) throw new \InvalidArgumentException('INVALID_ITEM');
            $bytes = $transport->checklistPhoto($number, $data['photo_id']);
            if (!$this->isJpeg($bytes)) throw new \RuntimeException('INVALID_CHECKLIST_PHOTO');
            $result = ['jpeg_base64'=>base64_encode($bytes)];
        }
        if ($this->binding($ticketId, $config, $authorize) !== $ticket) throw new \RuntimeException('FORBIDDEN');
        return $result;
    }

    public function exchange(int $ticketId, RepairConfigService $config, RepairExchangeTransport $transport,
        callable $authorize, ?array $change = null): array
    {
        $ticket = $this->binding($ticketId, $config, $authorize);
        $number = $ticket['wp_request_number'];
        if ($change === null) {
            $response = $transport->json('GET', 'checklist?' . http_build_query(['request_number' => $number]));
        } else {
            if (!array_key_exists('state', $change) || !in_array($change['state'], self::STATES, true)
                || !is_string($change['key'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $change['key'])) {
                throw new \InvalidArgumentException('INVALID_ITEM');
            }
            $item = ['key' => $change['key'], 'state' => $change['state'],
                'note' => $this->string($change['note'] ?? null, 500), 'if_match' => $this->stamp($change['if_match'] ?? null)];
            $response = $transport->json('POST', 'checklist', ['request_number' => $number, 'items' => [$item]]);
        }
        $checklist = $this->validate($response['checklist'] ?? null, true);
        if ($this->binding($ticketId, $config, $authorize) !== $ticket) {
            throw new \RuntimeException('FORBIDDEN');
        }
        // Unveraenderte Polls brauchen keinen Schreib-Lock. receive prueft erneut unter Lock.
        if ($checklist['revision'] > (int)$this->db->fetchValue('SELECT revision FROM repair_checklist WHERE ticket_id=:id', ['id'=>$ticketId])) {
            $this->receive($ticketId, $checklist);
        }
        // Fotoverweise erst nach dem Spiegeln ergaenzen, auch bei gleicher Revision.
        if (isset($response['checklist']['private_photos'])) {
            $checklist['private_photos'] = array_map($this->photoReference(...), $response['checklist']['private_photos']);
        }
        return $checklist;
    }

    private function active(int $ticketId, string $number): bool
    {
        return (bool)$this->db->fetchValue('SELECT 1 FROM ticket_repair_details
            WHERE ticket_id=:id AND wp_request_number=:number AND anonymized_at IS NULL', ['id'=>$ticketId, 'number'=>$number]);
    }

    private function stamp(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
            throw new \InvalidArgumentException('INVALID_STAMP');
        }
        return $value;
    }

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
            // Vor der Migration auf 1.15.0 fehlt die Tabelle; der Reparatur-Tab muss trotzdem laden.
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
        $states = ['ok' => 'ok', 'issue' => '<strong class="repair-check-issue">Mangel</strong>', 'na' => 'entf&auml;llt'];
        $rows = '';
        foreach ($checklist['sections'] as $section) {
            $items = [];
            $done = 0;
            foreach ($section['items'] ?? [] as $item) {
                if (isset($states[$item['state'] ?? ''])) $done++;
                $items[] = $escape($item['label'] ?? '') . ': ' . ($states[$item['state'] ?? ''] ?? '<em>offen</em>')
                    . (($item['note'] ?? '') !== '' ? ' (' . nl2br($escape($item['note'])) . ')' : '');
            }
            $rows .= '<details class="repair-check-section" data-section="' . $escape($section['key'] ?? '') . '">'
                . '<summary>' . $escape($section['label'] ?? '') . '<small>' . $done . ' von ' . count($items) . ' erledigt</small></summary>'
                . '<div>' . implode('<br>', $items) . '</div></details>';
        }
        $updated = '';
        if (is_string($checklist['updated_at_utc'] ?? null)) {
            $updated = ' &middot; Stand ' . (new \DateTimeImmutable($checklist['updated_at_utc']))
                ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
                . (($checklist['updated_by'] ?? '') !== '' ? ', ' . $escape($checklist['updated_by']) : '');
        }
        return '<fieldset><legend>Werkstatt-Checkliste' . $updated . '</legend>' . $rows . '</fieldset>';
    }

    /** Uebernimmt nur bekannte Schluessel, damit kein fremder Inhalt gespeichert wird. */
    private function validate(mixed $checklist, bool $requireStamp = false): array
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
                $clean = [
                    'key' => $this->string($item['key'] ?? null, 100), 'label' => $this->string($item['label'] ?? null, 255),
                    'state' => $item['state'] ?? null, 'note' => $this->string($item['note'] ?? '', 500),
                ];
                if ($requireStamp) {
                    $clean['stamp'] = $this->stamp($item['stamp'] ?? null);
                }
                $items[] = $clean;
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
