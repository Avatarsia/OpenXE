<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;
use Xentral\Modules\RepairIntegration\Gateway\RepairBelegGateway;
use Xentral\Modules\RepairIntegration\Gateway\RepairDetailsGateway;
use Xentral\Modules\RepairIntegration\Gateway\RepairSyncQueueGateway;

final class RepairTicketMergeService
{
    /** Tabellen des WP-/App-Abgleichs, die ueber ticket_id am Reparaturvorgang haengen. */
    private const EXCHANGE_TABLES = [
        'repair_status_exchange', 'repair_status_exchange_events', 'repair_media_exchange', 'repair_exchange_pending',
        'repair_media_failures', 'repair_mobile_token', 'repair_mobile_note', 'repair_mobile_result', 'repair_mobile_image',
        'repair_detail_events', 'repair_checklist',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly RepairDetailsGateway $detailsGateway,
        private readonly RepairSyncQueueGateway $syncQueueGateway,
        private readonly RepairBelegGateway $belegGateway,
    ) {}

    /**
     * MCP-compatible: returns structured array.
     * Merges source ticket into target ticket within a transaction.
     */
    public function mergeTickets(int $sourceTicketId, int $targetTicketId): array
    {
        if ($sourceTicketId === $targetTicketId) {
            throw new \InvalidArgumentException('Quell- und Ziel-Ticket sind identisch');
        }

        $source = $this->db->fetchRow(
            'SELECT `id`, `schluessel`, `privat` FROM `ticket` WHERE `id` = :id',
            ['id' => $sourceTicketId]
        );
        $target = $this->db->fetchRow(
            'SELECT `id`, `schluessel`, `privat` FROM `ticket` WHERE `id` = :id',
            ['id' => $targetTicketId]
        );

        if (!$source || !$target) {
            throw new \InvalidArgumentException('Ticket nicht gefunden');
        }

        $this->db->beginTransaction();
        try {
            // 0. Der Abgleich sperrt dieselben Zeilen: kein Event darf waehrend des Umzugs dazwischenkommen.
            $this->db->fetchAll(
                'SELECT `id` FROM `ticket_repair_details` WHERE `ticket_id` IN (:source_id, :target_id) FOR UPDATE',
                ['source_id' => $sourceTicketId, 'target_id' => $targetTicketId]
            );
            $sourceDetails = $this->detailsGateway->getByTicketId($sourceTicketId);
            $targetDetails = $this->detailsGateway->getByTicketId($targetTicketId);
            $wpNumber = trim((string)($sourceDetails['wp_request_number'] ?? ''));
            if ($wpNumber !== '') {
                $this->assertWpRequestSurvives($wpNumber, $source, $target, $targetDetails);
            }

            // 1. Move messages (ticket_nachricht.ticket = schluessel VARCHAR)
            $this->db->perform(
                'UPDATE `ticket_nachricht` SET `ticket` = :target_key WHERE `ticket` = :source_key',
                ['target_key' => $target['schluessel'], 'source_key' => $source['schluessel']]
            );

            // 2. Move protocol entries (ticket_protokoll.ticket = ticket.id INT)
            $this->db->perform(
                'UPDATE `ticket_protokoll` SET `ticket` = :target_id WHERE `ticket` = :source_id',
                ['target_id' => $targetTicketId, 'source_id' => $sourceTicketId]
            );

            // 3. Move header files (datei_stichwoerter with objekt='ticket_header')
            $this->db->perform(
                "UPDATE `datei_stichwoerter` SET `parameter` = :target_id
                 WHERE `objekt` = 'ticket_header' AND `parameter` = :source_id",
                ['target_id' => (string)$targetTicketId, 'source_id' => (string)$sourceTicketId]
            );

            // 4. Handle repair_details
            if ($wpNumber !== '') {
                $this->moveExchangeData($sourceTicketId, $targetTicketId, $targetDetails === null);
            }
            if ($sourceDetails !== null && $targetDetails === null) {
                $this->detailsGateway->moveToTicket(
                    $sourceTicketId, $targetTicketId, $target['schluessel']
                );
            } elseif ($sourceDetails !== null && $targetDetails !== null) {
                $this->detailsGateway->deleteByTicketId($sourceTicketId);
            }

            // 5. Move beleg links
            $this->belegGateway->moveToTicket(
                $sourceTicketId, $targetTicketId, $target['schluessel']
            );

            // 6. Pending sync entries follow a moved WP request, otherwise they are obsolete
            if ($wpNumber !== '' && $targetDetails === null) {
                $this->syncQueueGateway->moveToTicket($sourceTicketId, $targetTicketId, $target['schluessel']);
            } else {
                $this->syncQueueGateway->deletePendingForTicket($sourceTicketId);
            }

            // 7. Update message counts
            $this->updateMessageCount($target['schluessel']);
            $this->updateMessageCount($source['schluessel']);

            // 8. Close source ticket
            $this->db->perform(
                "UPDATE `ticket` SET
                    `status` = 'abgeschlossen',
                    `notiz` = CONCAT('Zusammengefuehrt mit Ticket #', :target_key, ' am ', NOW(), '\n', COALESCE(`notiz`, ''))
                 WHERE `id` = :source_id",
                ['target_key' => $target['schluessel'], 'source_id' => $sourceTicketId]
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Count what was moved
        $messageCount = (int)$this->db->fetchValue(
            'SELECT `nachrichten_anz` FROM `ticket` WHERE `id` = :id',
            ['id' => $targetTicketId]
        );

        return [
            'success' => true,
            'source_ticket' => $source['schluessel'],
            'target_ticket' => $target['schluessel'],
            'messages_in_target' => $messageCount,
        ];
    }

    /**
     * WP kennt nur seine Vorgangsnummer: ginge sie beim Zusammenfuehren verloren,
     * liefe jede weitere Uebertragung des Vorgangs endlos auf Fehler.
     */
    private function assertWpRequestSurvives(string $wpNumber, array $source, array $target, ?array $targetDetails): void
    {
        $targetNumber = trim((string)($targetDetails['wp_request_number'] ?? ''));
        if ($targetNumber !== '' && $targetNumber !== $wpNumber) {
            throw new \DomainException(sprintf(
                'Zusammenfuehren nicht moeglich: Beide Tickets gehoeren zu verschiedenen WordPress-Reparaturen (%s und %s). Es wurde nichts geaendert.',
                $wpNumber,
                $targetNumber
            ));
        }
        if ($targetDetails !== null && $targetNumber === '') {
            throw new \DomainException(sprintf(
                'Zusammenfuehren nicht moeglich: Die WordPress-Reparatur %s wuerde verloren gehen, weil das Ziel-Ticket eigene Reparatur-Details hat. '
                . 'Bitte Quelle und Ziel tauschen. Es wurde nichts geaendert.',
                $wpNumber
            ));
        }
        if (!empty($target['privat']) && empty($source['privat'])) {
            throw new \DomainException(sprintf(
                'Zusammenfuehren nicht moeglich: Das Ziel-Ticket ist privat, die WordPress-Reparatur %s koennte nicht mehr abgeglichen werden. Es wurde nichts geaendert.',
                $wpNumber
            ));
        }
    }

    /**
     * Zieht den Abgleichstand auf das Ziel um. $moveRequest: der Vorgang selbst
     * zieht um (Ziel hatte keine Details), sonst haben beide dieselbe WP-Nummer
     * und der Stand des Ziels hat Vorrang.
     */
    private function moveExchangeData(int $sourceTicketId, int $targetTicketId, bool $moveRequest): void
    {
        $ids = ['target_id' => $targetTicketId, 'source_id' => $sourceTicketId];
        if ($moveRequest) {
            // Der Status gehoert zum Vorgang. Bliebe der Status des Ziel-Tickets, ginge er als
            // vermeintlich neue Aenderung an WP und damit an den Kunden. Die uebernommenen
            // Protokolle des Ziels gelten als erfasst, sofern der Quellstatus es war.
            $this->db->perform(
                'UPDATE `repair_status_exchange` e
                 INNER JOIN `ticket` s ON s.`id` = e.`ticket_id` AND s.`status` = e.`native_status`
                 SET e.`history_id` = GREATEST(e.`history_id`, (
                     SELECT COALESCE(MAX(p.`id`), 0) FROM `ticket_protokoll` p WHERE p.`ticket` = :target_id))
                 WHERE e.`ticket_id` = :source_id',
                $ids
            );
            $this->db->perform(
                'UPDATE `ticket` t INNER JOIN `ticket` s ON s.`id` = :source_id SET t.`status` = s.`status` WHERE t.`id` = :target_id',
                $ids
            );
        }
        foreach (self::EXCHANGE_TABLES as $table) {
            if ($moveRequest) {
                // Ohne Details sind Reste am Ziel verwaist und wuerden den Umzug blockieren.
                $this->db->perform("DELETE FROM `{$table}` WHERE `ticket_id` = :target_id", ['target_id' => $targetTicketId]);
            }
            $this->db->perform("UPDATE IGNORE `{$table}` SET `ticket_id` = :target_id WHERE `ticket_id` = :source_id", $ids);
            $this->db->perform("DELETE FROM `{$table}` WHERE `ticket_id` = :source_id", ['source_id' => $sourceTicketId]);
        }
    }

    private function updateMessageCount(string $schluessel): void
    {
        $this->db->perform(
            'UPDATE `ticket` SET `nachrichten_anz` = (
                SELECT COUNT(`id`) FROM `ticket_nachricht` WHERE `ticket` = :key
             ) WHERE `schluessel` = :key2',
            ['key' => $schluessel, 'key2' => $schluessel]
        );
    }
}
