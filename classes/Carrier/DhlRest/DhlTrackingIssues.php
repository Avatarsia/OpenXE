<?php

// SPDX-License-Identifier: LicenseRef-EGPL-3.1

namespace Xentral\Carrier\DhlRest;

use Xentral\Components\Database\Database;
use Xentral\Components\Database\Exception\QueryFailureException;

final class DhlTrackingIssues
{
    public const URL = 'https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode=';
    public const MODULES = ['dhl_rest', 'versandarten_dhl_rest', 'dhl', 'versandarten_dhl'];
    private ?bool $installed = null;
    private bool $disabled = false;

    public function __construct(private readonly Database $db)
    {
    }

    private function installed(): bool
    {
        return $this->installed ??= (bool)$this->db->fetchValue(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dhl_tracking_issue'"
        );
    }

    private function ensureSchema(): void
    {
        if (!$this->installed()) {
            $this->db->perform("CREATE TABLE IF NOT EXISTS dhl_tracking_issue (
                versandpaket INT UNSIGNED PRIMARY KEY,
                tracking_hash CHAR(64) CHARACTER SET ascii NOT NULL,
                issue VARCHAR(24) NOT NULL,
                checked_at DATETIME NOT NULL
            ) ENGINE=InnoDB");
            $this->installed = true;
        }
    }

    public function record(int $id, string $tracking, ?string $issue): void
    {
        if ($this->disabled) {
            return;
        }
        try {
            if ($issue === null) {
                if ($this->installed()) {
                    $this->db->perform('DELETE FROM dhl_tracking_issue WHERE versandpaket = :id', ['id' => $id]);
                }
                return;
            }
            $this->ensureSchema();
            $this->db->perform(
                'INSERT INTO dhl_tracking_issue (versandpaket, tracking_hash, issue, checked_at)
                 VALUES (:id, :hash, :issue, NOW())
                 ON DUPLICATE KEY UPDATE tracking_hash = VALUES(tracking_hash), issue = VALUES(issue), checked_at = NOW()',
                ['id' => $id, 'hash' => hash('sha256', $tracking), 'issue' => $issue]
            );
        } catch (QueryFailureException | \mysqli_sql_exception $e) {
            // Optional diagnostics must never stop the shipment queue.
            $this->disabled = true;
            error_log('DHL tracking: could not persist shipment diagnostics');
        }
    }

    // Both package views use alias v. Never reuse an issue for a replacement label.
    private const CURRENT = "di.versandpaket = v.id AND di.tracking_hash = BINARY SHA2(v.tracking, 256)
                              AND v.status IN ('neu', 'versendet')";

    private function labelSql(): string
    {
        return "CONCAT(CASE di.issue
                    WHEN 'failure' THEN 'DHL meldet ein Sendungsproblem'
                    WHEN 'return' THEN 'DHL meldet eine Retoure'
                    WHEN 'access' THEN 'DHL-Abfrage: Zugriff verweigert'
                    WHEN 'limit' THEN 'DHL-Abfragelimit erreicht'
                    WHEN 'request' THEN 'DHL-Abfrage fehlgeschlagen'
                    WHEN 'pending' THEN 'Bei DHL noch nicht gefunden'
                    WHEN 'ambiguous' THEN 'Keine eindeutige DHL-Zuordnung'
                    ELSE 'DHL-Status unbekannt' END,
                    ' (', DATE_FORMAT(di.checked_at, '%d.%m.%Y %H:%i'), ')')";
    }

    public function hintSql(): string
    {
        return $this->installed()
            ? '(SELECT '.$this->labelSql().' FROM dhl_tracking_issue di WHERE '.self::CURRENT.')'
            : 'NULL';
    }

    // Latest affected package on a delivery. Its detail view lists all packages individually.
    public function deliveryLinkSql(): string
    {
        if (!$this->installed()) {
            return 'NULL';
        }
        return "(SELECT CONCAT('<br><a target=\"_blank\" rel=\"noopener noreferrer\" href=\"".self::URL."',
                     TRIM(v.tracking), '\"><strong>', ".$this->labelSql().", ' &ndash; bei DHL ansehen</strong></a>')
                 FROM dhl_tracking_issue di
                 JOIN versandpakete v ON ".self::CURRENT."
                 JOIN versandarten va ON va.type = v.versandart
                 WHERE va.modul IN ('".implode("','", self::MODULES)."')
                   AND TRIM(v.tracking) <> '' AND TRIM(v.tracking) NOT REGEXP '[^a-zA-Z0-9._-]'
                   AND (v.lieferschein_ohne_pos = l.id OR EXISTS (
                       SELECT 1 FROM versandpaket_lieferschein_position vlp
                       JOIN lieferschein_position lp ON lp.id = vlp.lieferschein_position
                       WHERE vlp.versandpaket = v.id AND lp.lieferschein = l.id
                   ))
                 ORDER BY di.checked_at DESC, v.id DESC LIMIT 1)";
    }
}
