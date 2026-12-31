<?php
declare(strict_types=1);

namespace Xentral\Modules\Welcome\Service;

use Xentral\Modules\RepairIntegration\Gateway\RepairDetailsGateway;

final class WorkplaceSchedule
{
    private $app;

    public function __construct($app)
    {
        $this->app = $app;
    }

    public function repairs(): ?array
    {
        if (!class_exists(RepairDetailsGateway::class)
            || !$this->app->erp->RechteVorhanden('repairintegration', 'list')) {
            return null;
        }

        $db = $this->app->Container->get('Database');
        // The optional module may be deployed before its migrations have run.
        if ((int)$db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
             AND table_name IN ('ticket_repair_details', 'ticket_status_config')"
        ) !== 2) {
            return null;
        }

        $closed = $db->fetchCol(
            'SELECT slug FROM ticket_status_config WHERE is_active = 1 AND is_terminal = 1'
        ) ?: ['abgeschlossen'];
        $items = [];
        foreach (['active' => 0, 'waiting' => 1] as $group => $waiting) {
            $rows = $db->fetchAll(
                "SELECT t.id, t.schluessel, t.kunde, rd.manufacturer, rd.model, rd.service_type,
                        COALESCE(sc.label_de, t.status) AS status
                 FROM ticket t
                 INNER JOIN ticket_repair_details rd ON rd.ticket_id = t.id
                 LEFT JOIN ticket_status_config sc ON sc.slug = t.status
                 WHERE t.status != 'spam' AND t.status NOT IN (:closed)
                   AND (t.status IN ('warten_e', 'warten_kd') OR COALESCE(sc.wp_status_mapping, '') = 'quote_sent') = :waiting
                 ORDER BY t.zeit DESC, t.id DESC LIMIT 8",
                ['closed' => $closed, 'waiting' => $waiting]
            );
            foreach ($rows as $row) {
                $device = trim($row['manufacturer'] . ' ' . $row['model']);
                $items[] = [
                    'id' => (int)$row['id'],
                    'number' => (string)$row['schluessel'],
                    'title' => $device !== '' ? $device : (string)$row['service_type'],
                    'name' => (string)$row['kunde'],
                    'status' => (string)$row['status'],
                    'group' => $group,
                ];
            }
        }

        return $items;
    }

    public function appointments(): ?array
    {
        $user = $this->app->User;
        $id = (int)$user->GetID();
        if ($id <= 0 || !$this->app->erp->RechteVorhanden('kalender', 'list')) {
            return null;
        }

        $db = $this->app->Container->get('Database');
        $groups = $db->fetchCol(
            'SELECT DISTINCT kg.id FROM kalender_gruppen kg
             INNER JOIN kalender_gruppen_mitglieder kgm ON kgm.kalendergruppe = kg.id
             INNER JOIN user u ON u.adresse = kgm.adresse WHERE u.id = :id AND kg.id > 0',
            ['id' => $id]
        );
        $keys = ['adresse_kalender_termine'];
        foreach ($groups as $group) {
            $keys[] = 'kalender_gruppe_' . $group;
        }
        $settings = array_column($user->GetParameter($keys), 'value', 'name');
        $selected = [];
        foreach ($groups as $group) {
            if (($settings['kalender_gruppe_' . $group] ?? '') == 1) {
                $selected[] = $group;
            }
        }
        $mine = (int)($settings['adresse_kalender_termine'] ?? 0) > 0;
        $access = [];
        $params = [];
        if ($mine || !$selected) {
            $access[] = 'ku.userid = :id';
            $params['id'] = $id;
            if (!$mine) {
                $access[] = 'ke.public = 1';
            }
        }
        if ($groups) {
            $access[] = 'ku.gruppe IN (:groups)';
            $params['groups'] = $mine || !$selected ? $groups : $selected;
        }
        $rows = $db->fetchAll(
            "SELECT DISTINCT ke.id, ke.von, ke.allDay, ke.bezeichnung, DATE(ke.von) = CURDATE() AS today
             FROM kalender_event ke LEFT JOIN kalender_user ku ON ku.event = ke.id
             WHERE ke.von >= CURDATE() AND ke.von < CURDATE() + INTERVAL 2 DAY
               AND (" . implode(' OR ', $access) . ')
             ORDER BY ke.von, ke.id',
            $params
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int)$row['id'],
                'time' => $row['allDay'] ? 'Ganztags' : substr($row['von'], 11, 5),
                'title' => (string)$row['bezeichnung'],
                'day' => $row['today'] ? 'Heute' : 'Morgen',
            ];
        }

        return $items;
    }
}
