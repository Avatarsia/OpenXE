<?php
declare(strict_types=1);

namespace Tests\Integration\Modules\RepairIntegration;

use PHPUnit\Framework\TestCase;
use Xentral\Components\Database\{Database,DatabaseConfig};
use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\SqlQuery\QueryFactory;
use Xentral\Modules\RepairIntegration\Api\{RepairApiAuth,RepairApiController};
use Xentral\Modules\RepairIntegration\Gateway\{RepairBelegGateway,RepairDetailsGateway,RepairStatusConfigGateway,RepairSyncQueueGateway};
use Xentral\Modules\RepairIntegration\Migration\RepairIntegrationMigration;
use Xentral\Modules\RepairIntegration\Service\RepairExchangeTransport;
use Xentral\Modules\RepairIntegration\Service\{RepairChecklistService,RepairConfigService,RepairDetailsExchangeService,RepairImageExchangeService,RepairTicketMergeService};

/**
 * sync/details, sync/document, sync/checklist, Initial-Retry und Merge gegen
 * das echte Core-Schema unter Strict SQL.
 *
 * Braucht REPAIR_V2_DATABASE=repair_system_v2_20261226 und REPAIR_TEST_PASSWORD.
 */
final class RepairSystemV2Test extends TestCase
{
    private const DB_NAME = 'repair_system_v2_20261226';
    private const NUMBER = '202612260001';
    private const SECRET = 'test-only-secret';
    private const EVENT = '00112233-4455-4677-8899-aabbccddeeff';
    private const TABLES = ['ticket', 'ticket_nachricht', 'ticket_protokoll', 'adresse', 'datei', 'datei_version',
        'datei_stichwoerter', 'hook', 'hook_register', 'userrights'];

    private Database $db;
    private string $root;
    /** @var array<string, list<string>> */
    private static array $schema = [];

    protected function setUp(): void
    {
        if (getenv('REPAIR_V2_DATABASE') !== self::DB_NAME) {
            self::markTestSkipped('Requires isolated ' . self::DB_NAME . ' database.');
        }
        $this->root = sys_get_temp_dir() . '/repair-v2-test-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
        $GLOBALS['repairAttachTestRoot'] = $this->root;
        if (!class_exists('Config', false)) {
            // getDmsRoot() liest WFuserdata/WFdbname aus der globalen Config-Klasse.
            eval('class Config { public $WFuserdata; public $WFdbname; public function __construct() { $this->WFuserdata = $GLOBALS["repairAttachTestRoot"]; $this->WFdbname = "attachtest"; } }');
        }
        if ((new \Config())->WFuserdata !== $this->root) {
            self::markTestSkipped('Fremde Config-Klasse geladen; DMS-Pfad nicht isolierbar.');
        }
        $this->db = new Database(new MysqliAdapter(new DatabaseConfig('127.0.0.1', 'root',
            (string)getenv('REPAIR_TEST_PASSWORD'), self::DB_NAME, 'utf8mb4')), new QueryFactory('mysql'));
        self::assertStringContainsString('STRICT', (string)$this->db->fetchValue('SELECT @@SESSION.sql_mode'));
        foreach ($this->db->fetchCol('SHOW TABLES') as $table) {
            $this->db->perform('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        $this->db->perform('CREATE TABLE systemconfig (`namespace` varchar(100), `key` varchar(100), `value` text, UNIQUE KEY (`namespace`, `key`))');
        foreach (self::coreSchema() as $table => $columns) {
            $this->db->perform("CREATE TABLE `{$table}` (" . implode(',', $columns) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        (new RepairIntegrationMigration($this->db))->install();
        $config = new RepairConfigService($this->db);
        $config->set('enabled', '1');
        $config->set('sync_v2_enabled', '1');
        $config->set('wp_api_url', 'https://example.invalid');
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->root);
    }

    /** Spaltendefinitionen aus dem ausgelieferten Core-Schema. */
    private static function coreSchema(): array
    {
        if (self::$schema !== []) {
            return self::$schema;
        }
        $schema = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/upgrade/data/db_schema.json'), true);
        foreach ($schema['tables'] as $table) {
            if (!in_array($table['name'], self::TABLES, true)) {
                continue;
            }
            foreach ($table['columns'] as $column) {
                self::$schema[$table['name']][] = '`' . $column['Field'] . '` ' . $column['Type']
                    . ($column['Null'] === 'NO' ? ' NOT NULL' : ' NULL')
                    . ($column['Default'] !== null ? ' DEFAULT ' . (str_contains($column['Default'], '(') || is_numeric($column['Default'])
                        ? $column['Default'] : "'" . trim($column['Default'], "'") . "'") : '')
                    . ($column['Key'] === 'PRI' ? ' AUTO_INCREMENT PRIMARY KEY' : '');
            }
        }
        self::assertCount(count(self::TABLES), self::$schema);
        return self::$schema;
    }

    private function controller(): RepairApiController
    {
        return new RepairApiController($this->db, new RepairApiAuth(), new RepairConfigService($this->db),
            new RepairDetailsGateway($this->db), new RepairStatusConfigGateway($this->db));
    }

    private function push(array $override = []): void
    {
        $data = $override + ['request_number' => self::NUMBER, 'service_type' => 'reparatur', 'exchange_initial' => true, 'status' => 'new',
            'device' => ['manufacturer' => 'Bambu', 'model' => 'X1', 'serial_number' => 'ALT-1'],
            'customer' => ['name' => 'Erika Muster', 'email' => 'erika@example.invalid', 'company' => null]];
        (new \ReflectionMethod(RepairApiController::class, 'processPushDetails'))->invoke($this->controller(), $data);
    }

    private function ticketId(string $key = self::NUMBER): int
    {
        return (int)$this->db->fetchValue('SELECT id FROM ticket WHERE schluessel=:key', ['key' => $key]);
    }

    private function addTicket(string $key, string $status = 'neu', int $privat = 0): int
    {
        $this->db->perform("INSERT INTO ticket(schluessel,projekt,bearbeiter,quelle,status,adresse,kunde,warteschlange,mailadresse,prio,betreff,
            zugewiesen,inbearbeitung,inbearbeitung_user,firma,notiz,kommentar,tags,privat)
            VALUES(:key,'','','',:status,0,'','','',3,'',0,0,'',1,'','','',:privat)", ['key' => $key, 'status' => $status, 'privat' => $privat]);
        return (int)$this->db->lastInsertId();
    }

    private function details(array $changes, string $event = self::EVENT, ?int $ticketId = null): array
    {
        return (new RepairDetailsExchangeService($this->db))->receive($ticketId ?? $this->ticketId(),
            ['request_number' => self::NUMBER, 'event_id' => $event, 'changed_at_utc' => '2026-12-26T10:00:00.000000Z', 'changes' => $changes]);
    }

    private function detail(string $column): string
    {
        return (string)$this->db->fetchValue("SELECT `{$column}` FROM ticket_repair_details WHERE wp_request_number=:n", ['n' => self::NUMBER]);
    }

    private function rows(string $table, string $where = '1=1'): int
    {
        return (int)$this->db->fetchValue("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
    }

    private function assertRejected(string $code, callable $call): void
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            self::assertSame($code, $e->getMessage());
            return;
        }
        self::fail($code . ' erwartet');
    }

    public function testDetailsCompareAndSetWritesOneProtocolPerEvent(): void
    {
        $this->push();
        $this->db->perform("UPDATE ticket_repair_details SET manufacturer='Prusa', company_name=NULL");
        $adresse = $this->db->fetchAll('SELECT * FROM adresse');
        $before = $this->rows('ticket_protokoll');
        $changes = [
            'serial_number' => ['old' => 'ALT-1', 'new' => 'NEU-<b>2'],
            'manufacturer' => ['old' => 'Bambu', 'new' => 'Creality'],
            'model' => ['old' => 'X', 'new' => 'X1'],
            'company_name' => ['old' => null, 'new' => 'Muster GmbH'],
            'zip' => ['old' => '12345', 'new' => '54321'],
        ];
        $expected = ['success' => true, 'fields' => ['serial_number' => 'applied', 'manufacturer' => 'conflict', 'model' => 'unchanged',
            'company_name' => 'applied', 'zip' => 'noted']];

        self::assertSame($expected, $this->details($changes));
        self::assertSame($expected, $this->details($changes), 'Doppelversand muss dieselbe Antwort liefern');

        self::assertSame('NEU-<b>2', $this->detail('serial_number'));
        self::assertSame('Prusa', $this->detail('manufacturer'));
        self::assertSame('Muster GmbH', $this->detail('company_name'));
        self::assertSame($adresse, $this->db->fetchAll('SELECT * FROM adresse'), 'Adressstamm darf sich nie aendern');
        self::assertSame($before + 1, $this->rows('ticket_protokoll'));
        $grund = (string)$this->db->fetchValue('SELECT grund FROM ticket_protokoll ORDER BY id DESC LIMIT 1');
        self::assertStringNotContainsString('<b>', $grund);
        $text = html_entity_decode($grund, ENT_QUOTES, 'UTF-8');
        self::assertStringContainsString('Seriennummer ALT-1 -> NEU-<b>2', $text);
        self::assertStringContainsString('PLZ 12345 -> 54321 (nur notiert)', $text);
        self::assertStringContainsString('Hersteller Bambu -> Creality (Konflikt, OpenXE: Prusa)', $text);
        self::assertStringNotContainsString('Modell', $text);
    }

    public function testDetailsUnchangedWritesNoProtocolAndLongValuesFitStrictSchema(): void
    {
        $this->push();
        $before = $this->rows('ticket_protokoll');
        self::assertSame(['model' => 'unchanged'], $this->details(['model' => ['old' => '', 'new' => 'X1']])['fields']);
        self::assertSame($before, $this->rows('ticket_protokoll'));

        $changes = ['serial_number' => ['old' => 'ALT-1', 'new' => str_repeat('&', 100)]];
        foreach (['full_name', 'email', 'phone', 'street', 'house_number', 'zip', 'city', 'country'] as $field) {
            $changes[$field] = ['old' => str_repeat('"', 255), 'new' => str_repeat("\u{1F527}", 255)];
        }
        $this->details($changes, '10112233-4455-4677-8899-aabbccddeeff');
        self::assertSame($before + 1, $this->rows('ticket_protokoll'));
        self::assertSame(str_repeat('&', 100), $this->detail('serial_number'));
        self::assertStringContainsString(str_repeat('&', 100), (string)$this->db->fetchValue("SELECT text FROM repair_mobile_note WHERE entry_type='details'"));
    }

    public function testDetailsRejectsInvalidInputAndLeavesAnonymizedRequestsAlone(): void
    {
        $this->push();
        $this->assertRejected('UNKNOWN_FIELD', fn() => $this->details(['anonymized_at' => ['old' => '', 'new' => 'x']]));
        $this->assertRejected('INVALID_VALUE', fn() => $this->details(['model' => ['old' => '', 'new' => str_repeat('x', 101)]]));
        $this->assertRejected('INVALID_VALUE', fn() => $this->details(['model' => ['old' => '', 'new' => ['x']]]));
        $this->assertRejected('INVALID_CHANGES', fn() => $this->details([]));
        $this->assertRejected('INVALID_EVENT_ID', fn() => $this->details(['model' => ['old' => '', 'new' => 'x']], 'keine-uuid'));
        self::assertSame(0, $this->rows('repair_detail_events'));

        $this->db->perform('UPDATE ticket_repair_details SET anonymized_at=NOW(), serial_number=NULL');
        $before = $this->rows('ticket_protokoll');
        self::assertSame(['serial_number' => 'noted'], $this->details(['serial_number' => ['old' => '', 'new' => 'PRIVAT']])['fields']);
        self::assertSame('', $this->detail('serial_number'));
        self::assertSame($before, $this->rows('ticket_protokoll'));
    }

    private function document(string $content = '<html>Beleg</html>', array $override = []): array
    {
        return $override + ['request_number' => self::NUMBER, 'file_name' => 'Beleg-' . self::NUMBER . '.html', 'mime_type' => 'text/html',
            'sha256' => hash('sha256', $content), 'content_base64' => base64_encode($content)];
    }

    /** @return list<string> Inhalte aller physischen DMS-Dateien */
    private function dmsFiles(): array
    {
        $contents = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $path) {
            if ($path->isFile()) {
                $contents[] = (string)file_get_contents($path->getPathname());
            }
        }
        return $contents;
    }

    public function testDocumentIsStoredOnceAndDetectsExistingName(): void
    {
        $this->push();
        $id = $this->ticketId();
        self::assertSame(['success' => true, 'stored' => true], $this->controller()->importDocument($id, $this->document()));
        self::assertSame(['<html>Beleg</html>'], $this->dmsFiles());
        $nachricht = (string)$this->db->fetchValue("SELECT id FROM ticket_nachricht WHERE medium='api'");
        self::assertSame(1, $this->rows('datei_stichwoerter', "objekt='Ticket' AND subjekt='Anhang' AND parameter='{$nachricht}'"));

        // Der Inhalt wird beim Senden frisch erzeugt: gleicher Name zaehlt, nicht gleicher Hash.
        $present = ['success' => true, 'stored' => false, 'reason' => 'already_present'];
        self::assertSame($present, $this->controller()->importDocument($id, $this->document()));
        self::assertSame($present, $this->controller()->importDocument($id, $this->document('<html>anders</html>')));
        self::assertCount(1, $this->dmsFiles());

        $pdf = "%PDF-1.4\n" . str_repeat("\0\xff", 50);
        self::assertTrue($this->controller()->importDocument($id, $this->document($pdf, ['file_name' => 'Beleg-1.pdf', 'mime_type' => 'application/pdf']))['stored']);
        self::assertContains($pdf, $this->dmsFiles());
    }

    public function testDocumentWithoutApiMessageIsStoredAtTicketHeader(): void
    {
        $this->push();
        $id = $this->ticketId();
        $this->db->perform('DELETE FROM ticket_nachricht');
        self::assertTrue($this->controller()->importDocument($id, $this->document())['stored']);
        self::assertSame(1, $this->rows('datei_stichwoerter', "objekt='ticket_header' AND parameter='{$id}'"));
        self::assertSame('already_present', $this->controller()->importDocument($id, $this->document())['reason']);
    }

    public function testDocumentRejectsWrongHashSizeNameAndType(): void
    {
        $this->push();
        $id = $this->ticketId();
        $reject = fn(string $code, array $data) => $this->assertRejected($code, fn() => $this->controller()->importDocument($id, $data));
        $reject('DOCUMENT_HASH_MISMATCH', $this->document(override: ['sha256' => str_repeat('0', 64)]));
        $reject('DOCUMENT_TOO_LARGE', $this->document(str_repeat('x', 716801)));
        $reject('INVALID_DOCUMENT_NAME', $this->document(override: ['file_name' => '../Beleg-1.html']));
        $reject('INVALID_DOCUMENT_NAME', $this->document(override: ['file_name' => 'Beleg-1.pdf']));
        $reject('INVALID_DOCUMENT_TYPE', $this->document(override: ['mime_type' => 'text/php']));
        $reject('INVALID_DOCUMENT_CONTENT', $this->document(override: ['content_base64' => '***']));
        $reject('INVALID_DOCUMENT_CONTENT', $this->document('<html>', ['file_name' => 'Beleg-1.pdf', 'mime_type' => 'application/pdf']));
        $reject('INVALID_DOCUMENT', $this->document(override: ['sha256' => null]));
        self::assertSame(0, $this->rows('datei'));
        self::assertSame([], $this->dmsFiles());
        self::assertTrue($this->controller()->importDocument($id, $this->document(str_repeat('x', 716800)))['stored'], 'Grenzwert ist erlaubt');
    }

    private function checklist(int $revision, string $note = ''): array
    {
        return ['revision' => $revision, 'updated_at_utc' => '2026-12-26T10:00:00Z', 'updated_by' => '<i>Werkstatt', 'sections' => [
            ['key' => 'diagnose', 'label' => 'Diagnose', 'items' => [
                ['key' => 'diagnose_mechanik', 'label' => 'Mechanik', 'state' => 'issue', 'note' => $note],
                ['key' => 'diagnose_firmware', 'label' => 'Firmware', 'state' => null, 'note' => ''],
            ]]]];
    }

    public function testPrivateChecklistPhotosNeverReachMirrorOrDms(): void
    {
        $this->push();
        $id = $this->ticketId();
        $config = new RepairConfigService($this->db);
        $config->set('wp_api_key', bin2hex(random_bytes(16)));
        $service = new RepairChecklistService($this->db);
        $authorize = static fn(string $key): bool => $key === RepairChecklistService::tokenKey($id, self::NUMBER);
        $upload = ['key'=>'eingang_fotos', 'client_request_id'=>'99ad86ba-c3c8-4c71-8dec-c72717998ee3'];
        $photo = ['id'=>123, 'key'=>'eingang_fotos'];
        ob_start();
        imagejpeg(imagecreatetruecolor(2, 1));
        $jpeg = (string)ob_get_clean();
        $calls = 0;
        $transport = new RepairExchangeTransport($config, function ($method, $path, $body, $max) use (&$calls, $photo, $upload, $jpeg) {
            $calls++;
            if ($method === 'POST') {
                self::assertSame('checklist/photo', $path);
                self::assertInstanceOf(\CURLStringFile::class, $body['photo']);
                self::assertSame('image/jpeg', $body['photo']->mime);
                self::assertSame($jpeg, $body['photo']->data);
                unset($body['photo']);
                self::assertSame(['request_number'=>self::NUMBER] + $upload, $body);
                return json_encode(['success'=>true, 'photo'=>$photo + ['extra'=>'ignored']]);
            }
            if (str_starts_with($path, 'checklist/photo?')) {
                self::assertSame('checklist/photo?request_number=' . self::NUMBER . '&photo_id=123', $path);
                self::assertGreaterThan(8388608, $max);
                return json_encode(['success'=>true, 'jpeg_base64'=>base64_encode($jpeg)]);
            }
            $list = $this->checklist(1);
            foreach ($list['sections'][0]['items'] as &$item) $item['stamp'] = hash('sha256', $item['key']);
            $list['private_photos'] = $calls === 1 ? [] : [$photo + ['url'=>'ignored']];
            return json_encode(['success'=>true, 'checklist'=>$list]);
        });
        self::assertSame([], $service->exchange($id, $config, $transport, $authorize)['private_photos']);
        for ($i=0; $i<2; $i++) {
            self::assertSame(['photo'=>$photo], $service->photo($id, $config, $transport, $authorize, $upload, $jpeg));
        }
        self::assertSame([$photo], $service->exchange($id, $config, $transport, $authorize)['private_photos']);
        self::assertSame(['jpeg_base64'=>base64_encode($jpeg)],
            $service->photo($id, $config, $transport, $authorize, ['photo_id'=>123]));
        foreach ([[['key'=>'diagnose_mechanik']+$upload,$jpeg], [['client_request_id'=>'invalid']+$upload,$jpeg],
            [$upload, 'not a JPEG'], [$upload, str_repeat('x', 3145728)."\xff\xd9"], [['photo_id'=>-1],null]] as [$input,$bytes]) {
            try {
                $service->photo($id, $config, $transport, $authorize, $input, $bytes);
                self::fail('Invalid photo accepted');
            } catch (\InvalidArgumentException $e) { self::assertSame('INVALID_ITEM', $e->getMessage()); }
        }
        $this->db->perform('UPDATE ticket_repair_details SET anonymized_at=NOW()');
        try {
            $service->photo($id, $config, $transport, $authorize, ['photo_id'=>123]);
            self::fail('Anonymized ticket accepted');
        } catch (\RuntimeException $e) { self::assertSame('FORBIDDEN', $e->getMessage()); }
        self::assertSame(5, $calls);
        self::assertStringNotContainsString('private_photos', $this->db->fetchValue('SELECT payload FROM repair_checklist'));
        self::assertSame(0, $this->rows('datei'));
    }

    public function testInternalChecklistLoadsEmptyAndMirrorsOnlyConfirmedStatusAndNote(): void
    {
        $this->push();
        $id = $this->ticketId();
        $config = new RepairConfigService($this->db);
        $config->set('wp_api_key', bin2hex(random_bytes(16)));
        $service = new RepairChecklistService($this->db);
        $authorize = static fn(string $key): bool => $key === RepairChecklistService::tokenKey($id, self::NUMBER);
        $change = ['key'=>'diagnose_mechanik', 'state'=>'issue', 'note'=>'intern', 'if_match'=>hash('sha256', '0')];
        $calls = 0;
        $transport = new RepairExchangeTransport($config, function ($method, $path, $body) use (&$calls, $change) {
            $calls++;
            if ($calls === 1) {
                self::assertSame(['GET', 'checklist?request_number=' . self::NUMBER, null], [$method, $path, $body]);
            } else {
                self::assertSame(['POST', 'checklist'], [$method, $path]);
                self::assertSame(['request_number'=>self::NUMBER, 'items'=>[$change]], json_decode($body, true));
            }
            if ($calls === 3) throw new \RuntimeException('WP_EXCHANGE_HTTP_409');
            $list = $this->checklist($calls - 1, $calls === 1 ? '' : 'intern');
            foreach ($list['sections'][0]['items'] as &$item) {
                $item['stamp'] = hash('sha256', (string)($calls - 1));
                $item['photos'] = ['private'];
                if ($calls === 1) $item['state'] = null;
            }
            return json_encode(['success'=>true, 'checklist'=>$list]);
        });
        $empty = $service->exchange($id, $config, $transport, $authorize);
        self::assertSame(0, $empty['revision']);
        self::assertSame($change['if_match'], $empty['sections'][0]['items'][0]['stamp']);
        self::assertArrayNotHasKey('photos', $empty['sections'][0]['items'][0]);
        self::assertSame(0, $this->rows('repair_checklist'));
        $saved = $service->exchange($id, $config, $transport, $authorize, $change + ['photos'=>[], 'request_number'=>'other']);
        self::assertSame(1, $saved['revision']);
        self::assertStringContainsString('intern', $service->renderForTicket($id));
        $payload = $this->db->fetchValue('SELECT payload FROM repair_checklist');
        self::assertStringNotContainsString('photos', $payload);
        self::assertStringNotContainsString('stamp', $payload);
        foreach (['WP_EXCHANGE_HTTP_409', 'INVALID_STAMP', 'FORBIDDEN', 'TICKET_NOT_EXPORTABLE', 'EXCHANGE_DISABLED'] as $error) {
            if ($error === 'TICKET_NOT_EXPORTABLE') $this->db->perform('UPDATE ticket SET privat=1');
            if ($error === 'EXCHANGE_DISABLED') $config->set('enabled', '0');
            try {
                $service->exchange($id, $config, $transport, $error === 'FORBIDDEN' ? static fn()=>false : $authorize,
                    $error === 'INVALID_STAMP' ? ['if_match'=>''] + $change : $change);
                self::fail('Expected ' . $error);
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
        self::assertSame(3, $calls);
        self::assertSame($payload, $this->db->fetchValue('SELECT payload FROM repair_checklist'));
    }

    public function testChecklistMirrorStartsCollapsedAndCountsOnlyAnsweredItems(): void
    {
        $list = $this->checklist(1);
        $list['sections'][0]['items'][] = ['state'=>'ok'];
        $list['sections'][0]['items'][] = ['state'=>'na'];
        $list['sections'][0]['items'][] = ['state'=>null];
        $list['sections'][] = ['key'=>'endkontrolle', 'label'=>'Endkontrolle', 'items'=>[['state'=>null]]];
        $html = RepairChecklistService::render(json_encode($list));
        self::assertSame(2, substr_count($html, '<details '));
        self::assertStringNotContainsString(' open', $html);
        self::assertStringContainsString('<summary>Diagnose<small>3 von 5 erledigt</small></summary>', $html);
        self::assertStringContainsString('<summary>Endkontrolle<small>0 von 1 erledigt</small></summary>', $html);
    }

    public function testChecklistKeepsNewestRevisionAndEscapesOutput(): void
    {
        $this->push();
        $id = $this->ticketId();
        $service = new RepairChecklistService($this->db);
        self::assertSame('', $service->renderForTicket($id));
        self::assertFalse($service->receive($id, ['revision' => 0, 'updated_at_utc' => null, 'updated_by' => null, 'sections' => []])['applied']);
        self::assertTrue($service->receive($id, $this->checklist(3, '<script>alert(1)</script>'))['applied']);
        self::assertFalse($service->receive($id, $this->checklist(3, 'gleich'))['applied']);
        self::assertFalse($service->receive($id, $this->checklist(2, 'alt'))['applied']);

        $html = $service->renderForTicket($id);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('Mangel', $html);
        self::assertStringContainsString('offen', $html);
        self::assertStringContainsString('26.12.2026 11:00', $html);

        self::assertTrue($service->receive($id, $this->checklist(4, 'neu'))['applied']);
        self::assertStringContainsString('neu', $service->renderForTicket($id));
        $invalid = $this->checklist(5);
        $invalid['sections'][0]['items'][0]['state'] = 'kaputt';
        $this->assertRejected('INVALID_CHECKLIST', fn() => $service->receive($id, $invalid));
        $this->assertRejected('INVALID_CHECKLIST', fn() => $service->receive($id, null));
        self::assertSame('', $this->detail('public_diagnosis') . $this->detail('final_check'), 'Belegfelder bleiben unberuehrt');
    }

    public function testInitialRetryRestoresMissingAddressAndAttachmentStepWithoutOverwriting(): void
    {
        $this->push();
        $id = $this->ticketId();
        $adresse = (int)$this->db->fetchValue('SELECT adresse FROM ticket');
        self::assertGreaterThan(0, $adresse);
        // Zustand nach einem Abbruch direkt hinter dem Commit, danach in OpenXE weitergearbeitet.
        $this->db->perform("UPDATE ticket SET adresse=0, status='in_reparatur'");
        $this->db->perform("UPDATE ticket_repair_details SET serial_number='OPENXE'");
        $log = $this->root . '/error.log';
        $previous = ini_set('error_log', $log);
        try {
            $this->push(['media_urls' => [['url' => 'http://example.invalid/bild.jpg', 'media_id' => 5]]]);
        } finally {
            ini_set('error_log', (string)$previous);
        }

        self::assertSame($adresse, (int)$this->db->fetchValue('SELECT adresse FROM ticket'));
        self::assertSame(1, $this->rows('adresse'));
        self::assertStringContainsString('Anhang-URL ohne https abgelehnt', (string)file_get_contents($log), 'Anhang-Schritt muss nachgeholt werden');
        self::assertSame('in_reparatur', $this->db->fetchValue('SELECT status FROM ticket'));
        self::assertSame('OPENXE', $this->detail('serial_number'));
        self::assertSame(1, $this->rows('ticket'));
        self::assertSame(1, $this->rows('ticket_nachricht'));
        self::assertSame($id, $this->ticketId());
    }

    public function testInitialRetryKeepsManualAddressAndExistingAttachments(): void
    {
        $this->push();
        $nachricht = (int)$this->db->fetchValue('SELECT id FROM ticket_nachricht');
        (new \ReflectionMethod(RepairApiController::class, 'storeTicketAttachment'))->invoke($this->controller(),
            'bild', 'bild.jpg', 'WP-REPAIR-MEDIA-ID-5', 'https://example.invalid/bild.jpg', self::NUMBER, $nachricht, null);
        $marker = (new \ReflectionMethod(RepairApiController::class, 'attachmentMarker'))->invoke(null, 'https://example.invalid/bild.jpg', 5);
        $this->db->perform('UPDATE datei SET nummer=:marker', ['marker' => $marker]);
        $this->db->perform('UPDATE ticket SET adresse=4711');

        $this->push(['media_urls' => [['url' => 'https://example.invalid/bild.jpg', 'media_id' => 5]]]);

        self::assertSame(4711, (int)$this->db->fetchValue('SELECT adresse FROM ticket'));
        self::assertSame(1, $this->rows('datei'));
        self::assertCount(1, $this->dmsFiles());
    }

    public function testBlankCompanyIsPrivateCustomer(): void
    {
        foreach (['' => 'private', "  \t" => 'private', ' Muster GmbH ' => 'business'] as $company => $type) {
            $mapped = (new \ReflectionMethod(RepairApiController::class, 'mapInboundData'))->invoke($this->controller(),
                ['request_number' => self::NUMBER, 'service_type' => 'reparatur', 'customer' => ['company' => $company]]);
            self::assertSame($type, $mapped['customer_type']);
            self::assertSame(trim((string)$company), $mapped['company_name']);
        }
    }

    private function merger(): RepairTicketMergeService
    {
        return new RepairTicketMergeService($this->db, new RepairDetailsGateway($this->db),
            new RepairSyncQueueGateway($this->db), new RepairBelegGateway($this->db));
    }

    private function fillExchangeTables(int $id): void
    {
        $hash = str_repeat('a', 64);
        foreach ([
            "repair_status_exchange(ticket_id,native_status,request_number,status,event_id,origin,changed_at_utc,revision,history_id)
                VALUES(:id,'in_reparatur','" . self::NUMBER . "','in_progress','" . self::EVENT . "','wp',NOW(6),2,1)",
            "repair_status_exchange_events(event_id,ticket_id,payload) VALUES('" . self::EVENT . "',:id,'{}')",
            "repair_media_exchange(ticket_id,origin_id,file_id,version_id,sha256,uploaded_at_utc) VALUES(:id,'wp-1',1,1,'{$hash}','')",
            'repair_exchange_pending(ticket_id) VALUES(:id)',
            "repair_media_failures(ticket_id,origin_id,direction,last_attempt,next_retry_at,last_error) VALUES(:id,'wp-2','pull',NOW(),NOW(),'x')",
            "repair_mobile_token(ticket_id,token_hash,revision,detail) VALUES(:id,'{$hash}',1,'{}')",
            "repair_mobile_note(ticket_id,wp_id,entry_type,text,created_at) VALUES(:id,7,'note','Notiz',NOW())",
            "repair_mobile_result(ticket_id,route,request_id,result) VALUES(:id,'note','" . self::EVENT . "','{}')",
            "repair_mobile_image(ticket_id,file_id,origin_id) VALUES(:id,1,'openxe-1')",
            "repair_detail_events(event_id,ticket_id,result) VALUES('" . self::EVENT . "',:id,'{}')",
            "repair_checklist(ticket_id,revision,payload) VALUES(:id,3,'{}')",
            "repair_sync_queue(ticket_id,ticket_schluessel,action,payload,target_url) VALUES(:id,'" . self::NUMBER . "','status_exchange','{}','')",
        ] as $insert) {
            $this->db->perform('INSERT INTO ' . $insert, ['id' => $id]);
        }
    }

    private const MOVED = ['ticket_repair_details', 'repair_status_exchange', 'repair_status_exchange_events', 'repair_media_exchange',
        'repair_exchange_pending', 'repair_media_failures', 'repair_mobile_token', 'repair_mobile_note', 'repair_mobile_result',
        'repair_mobile_image', 'repair_detail_events', 'repair_checklist', 'repair_sync_queue'];

    public function testMergeMovesWholeWpRequestToTicketWithoutDetails(): void
    {
        $this->push();
        $source = $this->ticketId();
        $this->db->perform("UPDATE ticket SET status='in_reparatur'");
        $this->fillExchangeTables($source);
        $target = $this->addTicket('202612260099');
        // Verwaister Rest am Ziel darf den Umzug nicht blockieren.
        $this->db->perform("INSERT INTO repair_checklist VALUES(:id,9,'{}')", ['id' => $target]);

        self::assertTrue($this->merger()->mergeTickets($source, $target)['success']);

        foreach (self::MOVED as $table) {
            self::assertSame(1, $this->rows($table, "ticket_id={$target}"), $table);
            self::assertSame(0, $this->rows($table, "ticket_id={$source}"), $table);
        }
        self::assertSame(3, (int)$this->db->fetchValue('SELECT revision FROM repair_checklist'));
        self::assertSame('in_reparatur', $this->db->fetchValue('SELECT status FROM ticket WHERE id=:id', ['id' => $target]));
        self::assertSame($target, (new RepairImageExchangeService($this->db, new RepairConfigService($this->db)))->ticketId(self::NUMBER),
            'WP muss den Vorgang weiter unter seiner Nummer erreichen');
    }

    /** @return array<string, array> */
    private function snapshot(): array
    {
        $rows = [];
        foreach ($this->db->fetchCol('SHOW TABLES') as $table) {
            $rows[$table] = $this->db->fetchAll("SELECT * FROM `{$table}`");
        }
        return $rows;
    }

    public function testMergeOfTwoWpRequestsIsRejectedWithoutChanges(): void
    {
        $this->push();
        $this->push(['request_number' => '202612260002']);
        $source = $this->ticketId();
        $this->fillExchangeTables($source);
        $before = $this->snapshot();
        try {
            $this->merger()->mergeTickets($source, $this->ticketId('202612260002'));
            self::fail('Ablehnung erwartet');
        } catch (\DomainException $e) {
            self::assertStringContainsString('verschiedenen WordPress-Reparaturen (202612260001 und 202612260002)', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testMergeWithDetailsWithoutWpNumberKeepsWpRequest(): void
    {
        $this->push();
        $wp = $this->ticketId();
        $manual = $this->addTicket('202612260099');
        (new RepairDetailsGateway($this->db))->create(['ticket_id' => $manual, 'ticket_schluessel' => '202612260099', 'service_type' => 'reparatur']);
        $before = $this->snapshot();
        try {
            $this->merger()->mergeTickets($wp, $manual);
            self::fail('Ablehnung erwartet');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Bitte Quelle und Ziel tauschen', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());

        self::assertTrue($this->merger()->mergeTickets($manual, $wp)['success']);
        self::assertSame(1, $this->rows('ticket_repair_details'));
        self::assertSame($wp, (int)$this->db->fetchValue('SELECT ticket_id FROM ticket_repair_details'));
    }

    public function testMigrationUpgradeFrom113IsRepeatable(): void
    {
        $this->push();
        $migration = new RepairIntegrationMigration($this->db);
        self::assertSame('1.15.0', $migration->getCurrentVersion());
        $fresh = [$this->db->fetchAll('SHOW COLUMNS FROM repair_checklist'), $this->db->fetchAll('SHOW COLUMNS FROM repair_detail_events')];
        $this->db->perform('DROP TABLE repair_checklist');
        $this->db->perform('DROP TABLE repair_detail_events');
        (new RepairConfigService($this->db))->set('schema_version', '1.13.0');
        self::assertSame('', (new RepairChecklistService($this->db))->renderForTicket($this->ticketId()), 'Tab laedt auch vor der Migration');

        $migration->upgrade();
        self::assertSame('1.15.0', $migration->getCurrentVersion());
        self::assertSame($fresh, [$this->db->fetchAll('SHOW COLUMNS FROM repair_checklist'), $this->db->fetchAll('SHOW COLUMNS FROM repair_detail_events')]);
        (new RepairChecklistService($this->db))->receive($this->ticketId(), $this->checklist(1));

        $migration->upgrade();
        (new RepairConfigService($this->db))->set('schema_version', '1.13.0');
        $migration->upgrade();
        $migration->install();
        self::assertSame(1, $this->rows('repair_checklist'), 'Wiederholung darf keine Daten verlieren');
        self::assertSame('1.15.0', $migration->getCurrentVersion());
        self::assertFalse($migration->needsUpgrade());
    }

    /** Vorabstand der v2: 1.14.0 mit Checkliste, aber ohne Kaufdatenfelder. */
    public function testMigrationUpgradeFromEarlyV2AddsPurchaseFieldsAndKeepsChecklist(): void
    {
        $this->push();
        (new RepairChecklistService($this->db))->receive($this->ticketId(), $this->checklist(1));
        $this->db->perform('ALTER TABLE ticket_repair_details DROP COLUMN order_number, DROP COLUMN po_number');
        (new RepairConfigService($this->db))->set('schema_version', '1.14.0');

        $migration = new RepairIntegrationMigration($this->db);
        self::assertTrue($migration->needsUpgrade());
        $migration->upgrade();

        self::assertSame('1.15.0', $migration->getCurrentVersion());
        self::assertSame(2, (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'ticket_repair_details' AND COLUMN_NAME IN ('order_number', 'po_number')"
        ));
        self::assertSame(1, $this->rows('repair_checklist'));
    }

    /** Startet den echten Entry-Point www/repairapi/index.php. */
    private function withServer(callable $test): void
    {
        (new RepairConfigService($this->db))->set('inbound_shared_secret', self::SECRET);
        $app = dirname(__DIR__, 4);
        $router = $this->root . '/router.php';
        file_put_contents($router, '<?php class Config { public $WFdbhost="127.0.0.1"; public $WFdbuser="root"; public $WFdbpass; public $WFdbname='
            . var_export(self::DB_NAME, true) . '; public $WFdbport=3306; public $WFuserdata=' . var_export($this->root, true)
            . '; public function __construct() { $this->WFdbpass=(string)getenv("REPAIR_TEST_PASSWORD"); } }'
            . ' $_SERVER["PATH_INFO"]=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); require ' . var_export($app . '/www/repairapi/index.php', true) . ';');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', $address, $router], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 200; $i++) {
                if ($ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05)) {
                    fclose($ready);
                    break;
                }
                usleep(10000);
            }
            self::assertLessThan(200, $i, 'HTTP fixture did not start');
            $test(static function (string $path, string $body, ?string $secret = self::SECRET) use ($address): array {
                $time = (string)time();
                $headers = ['Content-Type: application/json'];
                if ($secret !== null) {
                    $headers[] = 'X-Timestamp: ' . $time;
                    $headers[] = 'X-Signature: ' . hash_hmac('sha256', $time . '.' . $body, $secret);
                }
                $response = file_get_contents('http://' . $address . '/' . $path, false, stream_context_create(['http' => [
                    'method' => 'POST', 'header' => $headers, 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]));
                return [(int)explode(' ', $http_response_header[0])[1], json_decode((string)$response, true)];
            });
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testInitialRouteRejectsLegacyAndDisabledModeOverHttp(): void
    {
        $this->withServer(function (callable $post): void {
            $legacy = ['request_number'=>self::NUMBER, 'service_type'=>'reparatur'];
            $initial = json_encode($legacy + ['exchange_initial'=>true]);
            self::assertSame([400, ['success'=>false, 'error'=>'LEGACY_DETAIL_PUSH_DISABLED']],
                $post('repair-status', json_encode($legacy)));
            $config = new RepairConfigService($this->db);
            $config->set('sync_v2_enabled', '0');
            self::assertSame(503, $post('repair-status', $initial)[0]);
            $config->set('sync_v2_enabled', '1');
            $config->set('enabled', '0');
            self::assertSame(503, $post('repair-status', $initial)[0]);
            self::assertSame(0, $this->rows('ticket'));
            $config->set('enabled', '1');
            self::assertSame(200, $post('repair-status', $initial)[0]);
            self::assertSame(1, $this->rows('ticket'));
        });
    }

    public function testNewRoutesOverHttp(): void
    {
        $this->push();
        $bodies = [
            'sync/details' => ['request_number' => self::NUMBER, 'event_id' => self::EVENT, 'changed_at_utc' => '2026-12-26T10:00:00.000000Z',
                'changes' => ['serial_number' => ['old' => 'ALT-1', 'new' => 'NEU']]],
            'sync/document' => $this->document(str_repeat('x', 716800)),
            'sync/checklist' => ['request_number' => self::NUMBER, 'checklist' => $this->checklist(1)],
        ];
        $this->withServer(function (callable $post) use ($bodies): void {
            foreach ($bodies as $path => $data) {
                $body = json_encode($data, JSON_THROW_ON_ERROR);
                self::assertSame([401, ['success' => false, 'error' => 'MISSING_AUTH']], $post($path, $body, null), $path);
                self::assertSame([401, ['success' => false, 'error' => 'INVALID_SIGNATURE']], $post($path, $body, 'falsch'), $path);
            }
            self::assertSame(0, $this->rows('repair_detail_events') + $this->rows('repair_checklist') + $this->rows('datei'));

            self::assertSame([200, ['success' => true, 'fields' => ['serial_number' => 'applied']]], $post('sync/details', json_encode($bodies['sync/details'])));
            self::assertSame([200, ['success' => true, 'stored' => true]], $post('sync/document', json_encode($bodies['sync/document'])));
            self::assertSame([200, ['success' => true, 'applied' => true]], $post('sync/checklist', json_encode($bodies['sync/checklist'])));
            foreach ($bodies as $path => $data) {
                self::assertSame(200, $post($path, json_encode($data))[0], $path . ' wiederholt');
                self::assertSame([404, ['success' => false, 'error' => 'TICKET_NOT_FOUND']],
                    $post($path, json_encode(['request_number' => '202612269999'] + $data)), $path);
                self::assertSame(422, $post($path, '{"request_number":["x"]}')[0], $path);
                self::assertSame(422, $post($path, '{kaputt')[0], $path);
            }
            self::assertSame([422, ['success' => false, 'error' => 'BODY_TOO_LARGE']], $post('sync/document', str_repeat(' ', 1048577)));

            (new RepairConfigService($this->db))->set('sync_v2_enabled', '0');
            foreach ($bodies as $path => $data) {
                self::assertSame([503, ['success' => false, 'error' => 'EXCHANGE_DISABLED']], $post($path, json_encode($data)), $path);
            }
        });
    }

    public function testRateLimitAnswers429AndFailedAuthLogsNoBody(): void
    {
        $this->push();
        $this->withServer(function (callable $post): void {
            $secretBody = '{"request_number":"' . self::NUMBER . '","customer":{"email":"fremd@example.invalid"}}';
            foreach (['repair-status', 'ping'] as $path) {
                self::assertSame(401, $post($path, $secretBody, 'falsch')[0]);
                $log = $this->db->fetchRow('SELECT * FROM repair_sync_log ORDER BY id DESC LIMIT 1');
                self::assertSame(['length' => strlen($secretBody), 'sha256' => hash('sha256', $secretBody)], json_decode($log['payload_sent'], true));
                self::assertSame('INVALID_SIGNATURE', $log['error_message']);
                self::assertStringNotContainsString('fremd@', implode('|', $log));
            }
            self::assertSame(0, $this->rows('repair_api_ratelimit'), 'Abgelehnte Auth zaehlt nicht');

            // Beide angrenzenden Minuten fuellen, damit ein Minutenwechsel den Test nicht kippt.
            foreach ([0, 60, 120] as $offset) {
                $this->db->perform('INSERT INTO repair_api_ratelimit(identifier_hash,window_key,request_count) VALUES(:key,:window,60)',
                    ['key' => md5('127.0.0.1'), 'window' => date('YmdHi', time() + $offset)]);
            }
            foreach (['repair-status', 'ping', 'sync/details'] as $path) {
                self::assertSame([429, ['success' => false, 'error' => 'RATE_LIMIT_EXCEEDED']], $post($path, $secretBody), $path);
            }
        });
    }
}
