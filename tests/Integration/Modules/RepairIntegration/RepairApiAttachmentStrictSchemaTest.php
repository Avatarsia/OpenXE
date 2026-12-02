<?php
declare(strict_types=1);

namespace Tests\Integration\Modules\RepairIntegration;

use PHPUnit\Framework\TestCase;
use Xentral\Components\Database\{Database,DatabaseConfig};
use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\SqlQuery\QueryFactory;
use Xentral\Modules\RepairIntegration\Api\{RepairApiAuth,RepairApiController};
use Xentral\Modules\RepairIntegration\Gateway\{RepairDetailsGateway,RepairStatusConfigGateway};
use Xentral\Modules\RepairIntegration\Service\RepairConfigService;

/**
 * Anhang-Import (storeTicketAttachment) gegen datei-Schema mit
 * geschuetzt NOT NULL ohne Default unter Strict SQL (Live-MariaDB).
 *
 * Braucht eine isolierte, strikte MariaDB/MySQL-Datenbank:
 * REPAIR_ATTACH_TEST_DATABASE=repair_attach_strict_20261202,
 * REPAIR_TEST_PASSWORD, optional REPAIR_TEST_PORT (Standard 3306).
 */
final class RepairApiAttachmentStrictSchemaTest extends TestCase
{
    private const DB_NAME = 'repair_attach_strict_20261202';
    private Database $db;
    private string $root;

    protected function setUp(): void
    {
        if (getenv('REPAIR_ATTACH_TEST_DATABASE') !== self::DB_NAME) {
            self::markTestSkipped('Explicit isolated attachment DB required.');
        }
        $this->root = sys_get_temp_dir() . '/repair-attach-test-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
        $GLOBALS['repairAttachTestRoot'] = $this->root;
        if (!class_exists('Config', false)) {
            // getDmsRoot() liest WFuserdata/WFdbname aus der globalen Config-Klasse.
            eval('class Config { public $WFuserdata; public $WFdbname; public function __construct() { $this->WFuserdata = $GLOBALS["repairAttachTestRoot"]; $this->WFdbname = "attachtest"; } }');
        }
        $conf = new \Config();
        if ($conf->WFuserdata !== $this->root) {
            self::markTestSkipped('Fremde Config-Klasse geladen; DMS-Pfad nicht isolierbar.');
        }

        $port = getenv('REPAIR_TEST_PORT') !== false ? (int)getenv('REPAIR_TEST_PORT') : null;
        $this->db = new Database(
            new MysqliAdapter(new DatabaseConfig('127.0.0.1', 'root', (string)getenv('REPAIR_TEST_PASSWORD'), self::DB_NAME, 'utf8mb4', $port)),
            new QueryFactory('mysql')
        );
        foreach ($this->db->fetchCol('SHOW TABLES') as $t) {
            $this->db->perform('DROP TABLE `' . str_replace('`', '``', $t) . '`');
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $p) {
            $p->isDir() ? rmdir($p->getPathname()) : unlink($p->getPathname());
        }
        rmdir($this->root);
    }

    private function createSchema(bool $withProtected): void
    {
        // Spalten wie upgrade/data/db_schema.json (Core-Schema).
        $this->db->perform(
            'CREATE TABLE datei (id int(10) AUTO_INCREMENT PRIMARY KEY, titel varchar(255) NOT NULL, beschreibung text NOT NULL,'
            . ' nummer varchar(255) NOT NULL, geloescht int(11) NOT NULL' . ($withProtected ? ', geschuetzt int(11) NOT NULL' : '')
            . ', logdatei timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), firma int(1) NOT NULL)'
        );
        $this->db->perform(
            'CREATE TABLE datei_version (id int(10) AUTO_INCREMENT PRIMARY KEY, datei int(10) NOT NULL, ersteller varchar(255) NOT NULL,'
            . ' datum datetime NOT NULL, version int(5) NOT NULL, dateiname varchar(255) NOT NULL, bemerkung varchar(255) NOT NULL,'
            . ' logdatei timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), size varchar(255) NOT NULL)'
        );
        $this->db->perform(
            'CREATE TABLE datei_stichwoerter (id int(11) AUTO_INCREMENT PRIMARY KEY, datei int(10) NOT NULL, subjekt varchar(255) NOT NULL,'
            . ' objekt varchar(255) NOT NULL, parameter varchar(255) NOT NULL,'
            . ' logdatei timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),'
            . ' sort int(11) NOT NULL DEFAULT 0, parameter2 int(11) NOT NULL DEFAULT 0, objekt2 varchar(255) NOT NULL)'
        );
    }

    private function store(string $marker): void
    {
        $controller = new RepairApiController(
            $this->db,
            new RepairApiAuth(),
            new RepairConfigService($this->db),
            new RepairDetailsGateway($this->db),
            new RepairStatusConfigGateway($this->db)
        );
        $method = new \ReflectionMethod($controller, 'storeTicketAttachment');
        $method->invoke($controller, '<html>Beleg</html>', 'Beleg-202611180001.html', $marker, 'https://example.com/Beleg.html', '202611180001', 7, '2026-11-18 10:00:00');
    }

    public function testAttachmentImportSetsGeschuetztUnderStrictSql(): void
    {
        self::assertStringContainsString('STRICT', (string)$this->db->fetchValue('SELECT @@SESSION.sql_mode'));
        $this->createSchema(true);

        $this->store('WP-REPAIR-MEDIA-ID-42');

        self::assertSame('0', (string)$this->db->fetchValue("SELECT geschuetzt FROM datei WHERE nummer='WP-REPAIR-MEDIA-ID-42'"));
        self::assertSame(1, (int)$this->db->fetchValue('SELECT COUNT(*) FROM datei_version'));
        self::assertSame('7', (string)$this->db->fetchValue("SELECT parameter FROM datei_stichwoerter WHERE objekt='Ticket' AND subjekt='Anhang'"));
        $versionId = (int)$this->db->fetchValue('SELECT id FROM datei_version');
        $found = false;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $p) {
            if ($p->isFile() && $p->getFilename() === (string)$versionId) {
                $found = true;
            }
        }
        self::assertTrue($found, 'Physische DMS-Datei fehlt');
    }

    public function testAttachmentImportStillWorksWithoutGeschuetztColumn(): void
    {
        $this->createSchema(false);

        $this->store('WP-REPAIR-MEDIA-ID-43');

        self::assertSame(1, (int)$this->db->fetchValue("SELECT COUNT(*) FROM datei WHERE nummer='WP-REPAIR-MEDIA-ID-43'"));
    }
}
