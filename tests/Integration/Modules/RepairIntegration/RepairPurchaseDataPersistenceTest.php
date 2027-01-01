<?php
declare(strict_types=1);

namespace Tests\Integration\Modules\RepairIntegration;

use PHPUnit\Framework\TestCase;
use Xentral\Components\Database\{Database,DatabaseConfig};
use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\SqlQuery\QueryFactory;
use Xentral\Modules\RepairIntegration\Api\{RepairApiAuth,RepairApiController};
use Xentral\Modules\RepairIntegration\Gateway\{RepairDetailsGateway,RepairStatusConfigGateway};
use Xentral\Modules\RepairIntegration\Migration\RepairIntegrationMigration;
use Xentral\Modules\RepairIntegration\Service\RepairConfigService;

/**
 * Kaufdaten aus dem Push: Schema 1.14.0, Speichern und Erhalten.
 *
 * Braucht eine isolierte, strikte MariaDB-Datenbank:
 * REPAIR_PURCHASE_TEST_DATABASE=repair_purchase_data_20261227,
 * REPAIR_TEST_PASSWORD, optional REPAIR_TEST_PORT (Standard 3306).
 */
final class RepairPurchaseDataPersistenceTest extends TestCase
{
    private const DB_NAME = 'repair_purchase_data_20261227';
    private const KEY = '202612270001';
    private Database $db;
    private RepairIntegrationMigration $migration;

    protected function setUp(): void
    {
        if (getenv('REPAIR_PURCHASE_TEST_DATABASE') !== self::DB_NAME) {
            self::markTestSkipped('Explicit isolated purchase data DB required.');
        }
        $port = getenv('REPAIR_TEST_PORT') !== false ? (int)getenv('REPAIR_TEST_PORT') : null;
        $this->db = new Database(
            new MysqliAdapter(new DatabaseConfig('127.0.0.1', 'root', (string)getenv('REPAIR_TEST_PASSWORD'), self::DB_NAME, 'utf8mb4', $port)),
            new QueryFactory('mysql')
        );
        foreach ($this->db->fetchCol('SHOW TABLES') as $table) {
            $this->db->perform('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        $this->db->perform('CREATE TABLE hook (id int AUTO_INCREMENT PRIMARY KEY, name varchar(255), alias varchar(255), aktiv int, parametercount int, description text)');
        $this->db->perform('CREATE TABLE hook_register (id int AUTO_INCREMENT PRIMARY KEY, hook_action int, `function` varchar(255), aktiv int, position int, hook int, module varchar(255), module_parameter int)');
        $this->db->perform('CREATE TABLE userrights (id int AUTO_INCREMENT PRIMARY KEY, `user` int NOT NULL, module varchar(64) NOT NULL, action varchar(64) NOT NULL, permission tinyint(1) NOT NULL)');
        $this->db->perform('CREATE TABLE ticket (id int PRIMARY KEY, schluessel varchar(255), quelle varchar(255), adresse int, privat int, zeit datetime, status varchar(50))');
        $this->db->perform("INSERT INTO ticket VALUES (7, '" . self::KEY . "', 'manuell', 3, 0, NOW(), 'neu')");
        $this->migration = new RepairIntegrationMigration($this->db);
        $this->migration->install();
    }

    /** @return string[] */
    private function newColumns(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_repair_details'
             AND COLUMN_NAME IN ('order_number', 'po_number') ORDER BY COLUMN_NAME"
        );
        return array_map(static fn(array $r): string => $r['name'] . ' ' . $r['type'] . ' ' . $r['nullable'], $rows);
    }

    private function push(array $serviceDetails): array
    {
        $gateway = new RepairDetailsGateway($this->db);
        $controller = new RepairApiController($this->db, new RepairApiAuth(), new RepairConfigService($this->db), $gateway, new RepairStatusConfigGateway($this->db));
        $payload = ['request_number' => self::KEY, 'service_type' => 'reparatur', 'service_details' => $serviceDetails];
        (new \ReflectionMethod($controller, 'validatePushDetailsSchema'))->invoke($controller, $payload);
        (new \ReflectionMethod($controller, 'processPushDetails'))->invoke($controller, $payload);
        return array_intersect_key(
            $gateway->getByTicketId(7),
            array_flip(['order_number', 'po_number', 'invoice_number', 'purchase_date', 'seller'])
        );
    }

    public function testInstallAndUpgradeCreateTheColumnsOnceAndKeepData(): void
    {
        $expected = ['order_number varchar(100) YES', 'po_number varchar(100) YES'];
        self::assertSame('1.15.0', $this->migration->getCurrentVersion());
        self::assertSame($expected, $this->newColumns());

        $this->db->perform('ALTER TABLE ticket_repair_details DROP COLUMN order_number, DROP COLUMN po_number');
        $config = new RepairConfigService($this->db);
        $config->set('schema_version', '1.13.0');
        $gateway = new RepairDetailsGateway($this->db);
        $id = $gateway->create(['ticket_id' => 7, 'ticket_schluessel' => self::KEY, 'invoice_number' => 'ALT-1']);
        $this->migration->upgrade();
        self::assertSame('1.15.0', $this->migration->getCurrentVersion());
        self::assertSame($expected, $this->newColumns());
        self::assertSame('ALT-1', $gateway->getByTicketId(7)['invoice_number']);
        self::assertNull($gateway->getByTicketId(7)['order_number']);

        $gateway->update($id, ['order_number' => 'ORD-1', 'po_number' => 'PO-1']);
        $config->set('schema_version', '1.13.0');
        $this->migration->upgrade();
        $this->migration->install();
        self::assertFalse($this->migration->needsUpgrade());
        self::assertSame($expected, $this->newColumns());
        self::assertSame('ORD-1', $gateway->getByTicketId(7)['order_number']);
        self::assertSame('PO-1', $gateway->getByTicketId(7)['po_number']);
    }

    public function testRepeatedPushUpdatesFilledFieldsAndKeepsStoredOnes(): void
    {
        self::assertStringContainsString('STRICT', (string)$this->db->fetchValue('SELECT @@SESSION.sql_mode'));
        $first = ['invoice_number' => 'R-1', 'purchase_date' => '2026-05-13', 'seller' => "H\u{00E4}ndler O'Brien", 'order_number' => 'ORD-1', 'po_number' => 'PO-1'];
        self::assertEquals($first, $this->push($first));

        self::assertEquals($first, $this->push(['invoice_number' => '', 'purchase_date' => null, 'seller' => '', 'order_number' => '', 'po_number' => '']));
        self::assertEquals($first, $this->push([]));
        self::assertEquals($first, $this->push(['purchase_date' => '2026-02-31']));

        $changed = ['invoice_number' => 'R-2', 'purchase_date' => '2024-02-29', 'seller' => 'Neu', 'order_number' => 'ORD-2', 'po_number' => 'PO-2'];
        self::assertEquals($changed, $this->push($changed));
    }

    public function testOverlongValuesDoNotAbortThePushUnderStrictSql(): void
    {
        $long = str_repeat("\u{00FC}", 300);
        $row = $this->push(['invoice_number' => $long, 'seller' => $long, 'order_number' => $long, 'po_number' => $long]);
        self::assertSame(str_repeat("\u{00FC}", 255), $row['seller']);
        foreach (['invoice_number', 'order_number', 'po_number'] as $field) {
            self::assertSame(str_repeat("\u{00FC}", 100), $row[$field]);
        }
    }
}
