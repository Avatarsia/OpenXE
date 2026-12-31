<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Xentral\Components\Database\Database;

final class Customers
{
    private const MODULES = [
        'angebot' => 'Angebot',
        'auftrag' => 'Auftrag',
        'lieferschein' => 'Lieferschein',
        'rechnung' => 'Rechnung',
        'gutschrift' => 'Gutschrift',
        'ticket' => 'Ticket',
    ];

    private const CONTACT = 'a.id, a.name, a.kundennummer, a.mobil, a.telefon, a.email';

    // Ein Snapshot fuer Vorgangsliste und Verlauf desselben Requests, nie fuer Schreibpruefungen.
    private array $records = [];

    public function __construct(private readonly Database $db, private readonly Access $access)
    {
    }

    public function search(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2 || !$this->access->can('adresse', 'list') || !$this->access->can('adresse', 'brief')) {
            return [];
        }
        if (mb_strlen($query) > 255) {
            throw new DomainException('Bitte den Suchbegriff auf 255 Zeichen begrenzen.');
        }

        $values = ['term' => '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%', 'exact' => $query];
        $like = "LIKE :term ESCAPE '!'";
        $matches = ["a.name $like", "a.kundennummer $like", "a.email $like"];
        if (preg_match('~^[0-9+(). /-]+$~D', $query)) {
            $digits = preg_replace('/[^0-9]/', '', $query);
            if (strlen($digits) >= 3) {
                // Deutsche Ortsvorwahl mit 0, +49, 0049 oder +49 (0).
                if (strlen($digits) >= 7) {
                    $digits = preg_replace('/^(?:00490?|490?|0)(?=[1-9])/', '', $digits);
                }
                $values['phone'] = '%' . $digits . '%';
                foreach (['a.mobil', 'a.telefon'] as $number) {
                    foreach (['+', ' ', '-', '/', '(', ')', '.'] as $separator) {
                        $number = "REPLACE($number, '$separator', '')";
                    }
                    $matches[] = "$number LIKE :phone";
                }
            }
        }

        foreach (array_keys(self::MODULES) as $module) {
            if (!$this->canRead($module)) {
                continue;
            }
            $from = "$module d";
            $condition = "d.belegnr $like";
            if ($module === 'ticket') {
                $condition = "d.schluessel $like OR d.betreff $like";
                if ($this->repairTable('ticket_repair_details')) {
                    $from .= ' LEFT JOIN ticket_repair_details r ON r.ticket_id = d.id';
                    $condition .= " OR r.wp_request_number $like OR r.serial_number $like
                                    OR CONCAT_WS(' ', r.manufacturer, r.model) $like";
                }
            } elseif ($module === 'lieferschein') {
                $condition .= " OR d.id IN (SELECT p.lieferschein " . $this->deliveryPositions() . "
                                AND (p.bezeichnung $like OR p.seriennummer $like OR s.wert $like))";
                $native = $this->nativeSerials();
                if ($native !== '') {
                    $condition .= " OR d.id IN (SELECT p.lieferschein $native AND sn.seriennummer $like)";
                }
            }
            $matches[] = "a.id IN (SELECT d.adresse FROM $from WHERE " . $this->visible($module) . " AND ($condition))";
        }
        $rows = $this->db->fetchAll(
            'SELECT ' . self::CONTACT . ' FROM adresse a WHERE a.geloescht = 0 AND ('
            . $this->access->projectSql('a.projekt') . ') AND (' . implode(' OR ', $matches) . ')
             ORDER BY (a.kundennummer = :exact OR a.email = :exact OR a.name = :exact) DESC, a.name, a.id LIMIT 30',
            $values
        );

        return array_map([$this, 'contact'], $rows);
    }

    public function customer(int $address): array
    {
        $this->access->requireAddress($address);
        $row = $this->db->fetchRow(
            'SELECT ' . self::CONTACT . ' FROM adresse a WHERE a.id = :address AND a.geloescht = 0 AND ('
            . $this->access->projectSql('a.projekt') . ')',
            ['address' => $address]
        );
        if (!$row) {
            throw new DomainException('Adresse nicht gefunden.');
        }

        return $this->contact($row);
    }

    private function contact(array $row): array
    {
        $numbers = array_values(array_unique(array_filter([
            trim((string)$row['mobil']),
            trim((string)$row['telefon']),
        ])));

        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'number' => (string)$row['kundennummer'],
            'phone' => $numbers[0] ?? '',
            'numbers' => $numbers,
            'email' => (string)$row['email'],
        ];
    }

    public function validJob(int $address, string $job): bool
    {
        if (!preg_match('/^([a-z]+):([1-9][0-9]{0,9})$/D', $job, $match)
            || !$this->canRead($match[1]) || !$this->access->address($address)) {
            return false;
        }
        $module = $match[1];

        return (bool)$this->db->fetchValue(
            "SELECT 1 FROM $module d WHERE d.id = :id AND d.adresse = :address AND " . $this->visible($module),
            ['id' => $match[2], 'address' => $address]
        );
    }

    public function jobs(int $address): array
    {
        $open = array_filter($this->entries($address), static fn(array $entry): bool => !$entry['closed']);

        return array_column($open, 'job');
    }

    public function history(int $address): array
    {
        $events = [];
        foreach ($this->entries($address) as $entry) {
            $job = $entry['job'];
            $events[] = [
                'channel' => $entry['repair'] ? 'repair' : 'document',
                'at' => $entry['at'],
                'title' => $job['title'],
                'text' => trim($job['detail'] . ' ' . $job['status']),
                'job' => $job['id'],
                'source' => 'OpenXE',
                'url' => $job['url'],
            ];
        }

        return $events;
    }

    private function entries(int $address): array
    {
        $this->access->requireAddress($address);
        if (isset($this->records[$address])) {
            return $this->records[$address];
        }
        $entries = [];
        foreach (self::MODULES as $module => $label) {
            if (!$this->canRead($module)) {
                continue;
            }
            $from = "$module d";
            $dateColumn = $module === 'ticket' ? 'd.zeit' : 'd.datum';
            $fields = 'd.belegnr AS ref';
            $hasTicketStatus = false;
            if ($module === 'ticket') {
                $fields = 'd.schluessel AS ref, d.betreff';
                if ($this->repairTable('ticket_repair_details')) {
                    $from .= ' LEFT JOIN ticket_repair_details r ON r.ticket_id = d.id';
                    $fields .= ', r.service_type, r.wp_request_number, r.manufacturer, r.model, r.serial_number';
                }
                if ($this->repairTable('ticket_status_config')) {
                    $from .= ' LEFT JOIN ticket_status_config c ON c.slug = d.status';
                    $fields .= ', c.label_de';
                    $hasTicketStatus = true;
                }
            } elseif ($module === 'rechnung' || $module === 'gutschrift') {
                $fields .= ', d.zahlungsstatus';
            } elseif ($module === 'lieferschein') {
                $fields .= ", (SELECT GROUP_CONCAT(DISTINCT CONCAT_WS(' ', p.bezeichnung,
                                NULLIF(p.seriennummer, ''), s.wert)) " . $this->deliveryPositions() . "
                                AND p.lieferschein = d.id) AS devices";
                $native = $this->nativeSerials();
                if ($native !== '') {
                    $fields .= ", (SELECT GROUP_CONCAT(DISTINCT sn.seriennummer) $native
                                   AND p.lieferschein = d.id) AS serials";
                }
            }
            // Nur den Verlauf begrenzen. Auch aeltere offene Vorgaenge bleiben auswaehlbar.
            $visible = 'd.adresse = :address AND ' . $this->visible($module);
            $closed = $this->closedSql($module, $hasTicketStatus);
            $rows = $this->db->fetchAll(
                "SELECT d.id, d.status, $dateColumn AS event_date, $fields, $closed AS is_closed
                 FROM $from
                 LEFT JOIN (SELECT d.id FROM $module d WHERE $visible
                            ORDER BY $dateColumn DESC, d.id DESC LIMIT 100) recent ON recent.id = d.id
                 WHERE $visible AND (recent.id IS NOT NULL OR ($closed) = 0)
                 ORDER BY event_date DESC, d.id DESC",
                ['address' => $address]
            );
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $date = (string)$row['event_date'];
                $repair = isset($row['service_type']);
                $detail = $row['betreff'] ?? $row['devices'] ?? '';
                if (($row['serials'] ?? '') !== '') {
                    $detail = trim('SN ' . $row['serials'] . ' ' . $detail);
                }
                if ($repair) {
                    $detail = trim(implode(' ', [$row['wp_request_number'], $row['manufacturer'], $row['model']]));
                    if ($row['serial_number']) {
                        $detail .= ' (SN ' . $row['serial_number'] . ')';
                    }
                }
                $entries[] = [
                    'at' => strlen($date) === 10 ? $date . ' 00:00:00' : $date,
                    'repair' => $repair,
                    'closed' => (bool)$row['is_closed'],
                    'job' => [
                        'id' => "$module:$id",
                        'title' => ($repair ? ucfirst(str_replace('_', ' ', $row['service_type'])) : $label)
                            . ' ' . ($row['ref'] ?: "#$id"),
                        'status' => $row['label_de'] ?? trim($row['status'] . ' ' . ($row['zahlungsstatus'] ?? '')),
                        'url' => "index.php?module=$module&action=edit&id=$id",
                        'detail' => mb_substr($detail, 0, 500),
                    ],
                ];
            }
        }
        usort($entries, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);

        return $this->records[$address] = $entries;
    }

    private function closedSql(string $module, bool $hasTicketStatus): string
    {
        $condition = "d.status IN ('abgeschlossen', 'storniert', 'geschlossen')" . match ($module) {
            'angebot' => " OR d.status IN ('abgelehnt', 'beauftragt', 'bestellt')",
            'lieferschein' => " OR d.status = 'versendet'",
            'rechnung', 'gutschrift' => " OR d.zahlungsstatus = 'bezahlt'",
            default => '',
        };
        $closed = "CASE WHEN $condition THEN 1 ELSE 0 END";

        return $hasTicketStatus ? "COALESCE(c.is_terminal, $closed)" : $closed;
    }

    private function canRead(string $module): bool
    {
        return isset(self::MODULES[$module])
            && $this->access->can($module, 'list') && $this->access->can($module, 'edit');
    }

    private function visible(string $module): string
    {
        $filter = '(' . $this->access->projectSql('d.projekt') . ')';

        return $module === 'ticket' ? $filter . " AND d.privat = 0 AND d.dsgvo = 0 AND d.status <> 'spam'" : $filter;
    }

    private function deliveryPositions(): string
    {
        return "FROM lieferschein_position p LEFT JOIN beleg_chargesnmhd s
                ON s.doctype = 'lieferschein' AND s.doctypeid = p.lieferschein AND s.pos = p.id AND s.type = 'sn'
                WHERE (" . $this->access->projectSql('p.projekt') . ')';
    }

    private function nativeSerials(): string
    {
        if (!$this->access->can('seriennummern', 'list') || !$this->tableExists('seriennummern_beleg_position')
            || !$this->tableExists('seriennummern')) {
            return '';
        }

        return "FROM lieferschein_position p
                JOIN seriennummern_beleg_position b ON b.beleg_typ = 'lieferschein' AND b.beleg_position = p.id
                JOIN seriennummern sn ON sn.id = b.seriennummer AND sn.artikel = p.artikel
                WHERE (" . $this->access->projectSql('p.projekt') . ')';
    }

    private function repairTable(string $name): bool
    {
        return $this->access->can('repairintegration', 'list') && $this->tableExists($name);
    }

    private function tableExists(string $name): bool
    {
        return (bool)$this->db->fetchValue(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :name",
            ['name' => $name]
        );
    }
}
