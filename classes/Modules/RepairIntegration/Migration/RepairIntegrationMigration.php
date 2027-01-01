<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Migration;

use Xentral\Components\Database\Database;

final class RepairIntegrationMigration
{
    private const CONFIG_NAMESPACE = 'repair_integration'; // @php83: add type string
    private const SCHEMA_VERSION_KEY = 'schema_version'; // @php83: add type string
    private const SCHEMA_VERSION = '1.15.0'; // @php83: add type string

    /**
     * Explizite Upgrade-Kette: gespeicherte Version => auszufuehrender Schritt.
     *
     * Jeder Eintrag beschreibt genau einen Sprung (`sql` relativ zu sql/,
     * `to` = danach zu schreibende Version). upgrade() haengelt sich so lange
     * von Schritt zu Schritt, bis fuer die aktuelle Version kein Eintrag mehr
     * existiert. Damit fuehrt eine kuenftige Versionserhoehung nicht mehr
     * versehentlich das falsche (immer dasselbe) SQL-File aus.
     *
     * @var array<string, array{sql: string, to: string}>
     */
    private const UPGRADE_STEPS = [
        '1.0.0' => ['sql' => '003_status_config_upgrade.sql', 'to' => '1.1.0'],
        '1.1.0' => ['sql' => '004_remove_menu_hooks.sql', 'to' => '1.2.0'],
        '1.2.0' => ['sql' => '005_customer_quote_amount.sql', 'to' => '1.3.0'],
        '1.3.0' => ['sql' => '006_repair_status_backfill.sql', 'to' => '1.4.0'],
        '1.4.0' => ['sql' => '007_register_beleg_versendet_hook.sql', 'to' => '1.5.0'],
        '1.5.0' => ['sql' => '008_beleg_positions.sql', 'to' => '1.6.0'],
        '1.6.0' => ['sql' => '009_status_exchange.sql', 'to' => '1.7.0'],
        '1.7.0' => ['sql' => '010_media_exchange.sql', 'to' => '1.8.0'],
        '1.8.0' => ['sql' => '011_beleg_link_userrights.sql', 'to' => '1.9.0'],
        '1.9.0' => ['sql' => 'wertgarantie', 'to' => '1.10.0'],
        '1.10.0' => ['sql' => 'shipping_feedback', 'to' => '1.11.0'],
        '1.11.0' => ['sql' => '012_status_model.sql', 'to' => '1.12.0'],
        '1.12.0' => ['sql' => '013_mobile.sql', 'to' => '1.13.0'],
        '1.13.0' => ['sql' => 'purchase_fields', 'to' => '1.14.0'],
        '1.14.0' => ['sql' => '014_wp_details_checklist.sql', 'to' => '1.15.0'],
    ];

    public function __construct(
        private readonly Database $db,
    ) {}

    public function install(): void
    {
        $this->executeSqlFile(__DIR__ . '/sql/001_create_tables.sql');
        $this->executeSqlFile(__DIR__ . '/sql/002_seed_status_config.sql');
        // Hook-Registrierung ist Core-Konfiguration, kein Schema, und fehlt
        // in 001 - deshalb auch bei Neuinstallation ausfuehren (idempotent).
        $this->executeSqlFile(__DIR__ . '/sql/007_register_beleg_versendet_hook.sql');
        $this->ensurePositionFields();
        $this->executeSqlFile(__DIR__ . '/sql/008_beleg_positions.sql');
        $this->executeSqlFile(__DIR__ . '/sql/009_status_exchange.sql');
        $this->executeSqlFile(__DIR__ . '/sql/010_media_exchange.sql');
        $this->executeSqlFile(__DIR__ . '/sql/011_beleg_link_userrights.sql');
        $this->ensureWertgarantieField();
        $this->ensureShippingFeedbackField();
        $this->ensureQuoteDecisionField();
        $this->executeSqlFile(__DIR__ . '/sql/012_status_model.sql');
        $this->executeSqlFile(__DIR__ . '/sql/013_mobile.sql');
        $this->ensurePurchaseFields();
        $this->executeSqlFile(__DIR__ . '/sql/014_wp_details_checklist.sql');
        $this->setVersion(self::SCHEMA_VERSION);
    }

    /**
     * Bringt eine bereits installierte Datenbank auf SCHEMA_VERSION.
     *
     * Wird bei jedem Install-Aufruf ausgefuehrt und ist ein No-Op, sobald
     * die gespeicherte Version aktuell ist. Die Upgrade-Statements selbst
     * sind zusaetzlich idempotent (INSERT IGNORE / eng gefasste UPDATEs).
     *
     * Laeuft die Kette aus UPGRADE_STEPS ab: jeder Schritt schreibt seine
     * Zielversion, bevor der naechste gesucht wird. Bricht ein Schritt ab,
     * bleibt die zuletzt erfolgreich erreichte Version stehen und der Rest
     * wird beim naechsten Aufruf wiederholt. Eine unbekannte oder die
     * finale Version beendet die Schleife.
     */
    public function upgrade(): void
    {
        $current = $this->getCurrentVersion();
        if ($current === null) {
            return;
        }

        while (isset(self::UPGRADE_STEPS[$current])) {
            $step = self::UPGRADE_STEPS[$current];
            if ($step['sql'] === 'wertgarantie') {
                $this->ensureWertgarantieField();
            } elseif ($step['sql'] === 'shipping_feedback') {
                $this->ensureShippingFeedbackField();
            } elseif ($step['sql'] === 'purchase_fields') {
                $this->ensurePurchaseFields();
            } elseif ($step['sql'] === '005_customer_quote_amount.sql') {
                // SQL PREPARE cannot itself be sent through mysqli::prepare.
                $exists = $this->db->fetchValue(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = 'customer_quote_amount'"
                );
                if ((int)$exists === 0) {
                    $this->db->perform('ALTER TABLE ticket_repair_details ADD COLUMN customer_quote_amount DECIMAL(10,2) DEFAULT NULL AFTER actual_cost');
                }
            } else {
                if ($step['sql'] === '012_status_model.sql') {
                    $this->ensureQuoteDecisionField();
                }
                if ($step['sql'] === '008_beleg_positions.sql') {
                    $this->ensurePositionFields();
                }
                if ($step['sql'] === '014_wp_details_checklist.sql') {
                    // Vorabstaende der v2 trugen 1.14.0 ohne die Kaufdatenfelder.
                    $this->ensurePurchaseFields();
                }
                $this->executeSqlFile(__DIR__ . '/sql/' . $step['sql']);
            }
            $this->setVersion($step['to']);
            $current = $step['to'];
        }

        if ($current !== self::SCHEMA_VERSION) {
            error_log('RepairIntegration upgrade: no upgrade path from version ' . $current . ' to ' . self::SCHEMA_VERSION);
        }
    }

    private function ensureWertgarantieField(): void
    {
        $exists = $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = 'wertgarantie'"
        );
        if ((int)$exists === 0) {
            $this->db->perform('ALTER TABLE ticket_repair_details ADD COLUMN wertgarantie TEXT DEFAULT NULL');
        }
    }

    private function ensureShippingFeedbackField(): void
    {
        $exists = $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = 'shipping_feedback'"
        );
        if ((int)$exists === 0) {
            $this->db->perform('ALTER TABLE ticket_repair_details ADD COLUMN shipping_feedback TEXT DEFAULT NULL');
        }
    }

    private function ensureQuoteDecisionField(): void
    {
        $exists = $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = 'quote_decision'"
        );
        if ((int)$exists === 0) {
            $this->db->perform('ALTER TABLE ticket_repair_details ADD COLUMN quote_decision VARCHAR(16) NULL');
        }
    }

    private function ensurePositionFields(): void
    {
        $columns = [
            'public_diagnosis' => 'TEXT DEFAULT NULL', 'service_work' => 'TEXT DEFAULT NULL',
            'final_check' => 'TEXT DEFAULT NULL', 'position_net_amount' => 'DECIMAL(10,2) DEFAULT NULL',
            'diagnosis_cost_snapshot' => 'DECIMAL(10,2) DEFAULT NULL',
            'wartung_paket_price_snapshot' => 'DECIMAL(10,2) DEFAULT NULL',
            'travel_fee_per_km_snapshot' => 'DECIMAL(10,2) DEFAULT NULL',
        ];
        foreach ($columns as $column => $definition) {
            $exists = $this->db->fetchValue(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = :column",
                ['column' => $column]
            );
            if ((int)$exists === 0) {
                $this->db->perform("ALTER TABLE ticket_repair_details ADD COLUMN `$column` $definition");
            }
        }
    }

    private function ensurePurchaseFields(): void
    {
        foreach (['order_number', 'po_number'] as $column) {
            $exists = $this->db->fetchValue(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME = :column",
                ['column' => $column]
            );
            if ((int)$exists === 0) {
                $this->db->perform("ALTER TABLE ticket_repair_details ADD COLUMN `$column` VARCHAR(100) DEFAULT NULL");
            }
        }
    }

    public function needsInstall(): bool
    {
        return $this->getCurrentVersion() === null;
    }

    /**
     * True, wenn installiert, aber auf einer aelteren Schema-Version.
     */
    public function needsUpgrade(): bool
    {
        $current = $this->getCurrentVersion();

        return $current !== null && version_compare($current, self::SCHEMA_VERSION, '<');
    }

    public function getTargetVersion(): string
    {
        return self::SCHEMA_VERSION;
    }

    public function getCurrentVersion(): ?string
    {
        try {
            $value = $this->db->fetchValue(
                "SELECT `value` FROM `systemconfig` WHERE `namespace` = :ns AND `key` = :key",
                ['ns' => self::CONFIG_NAMESPACE, 'key' => self::SCHEMA_VERSION_KEY]
            );
            return $value !== false ? (string)$value : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function setVersion(string $version): void
    {
        $this->db->perform(
            "INSERT INTO `systemconfig` (`namespace`, `key`, `value`)
             VALUES (:ns, :key, :val)
             ON DUPLICATE KEY UPDATE `value` = :val2",
            [
                'ns' => self::CONFIG_NAMESPACE,
                'key' => self::SCHEMA_VERSION_KEY,
                'val' => $version,
                'val2' => $version,
            ]
        );
    }

    private function executeSqlFile(string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new \RuntimeException("Cannot read SQL file: {$path}");
        }
        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            static fn(string $s): bool => $s !== ''
        );
        foreach ($statements as $statement) {
            $this->db->perform($statement);
        }
    }
}
