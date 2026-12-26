<?php
declare(strict_types=1);

namespace Tests\Integration\Modules\RepairIntegration;

use PHPUnit\Framework\TestCase;
use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\Database;
use Xentral\Components\Database\DatabaseConfig;
use Xentral\Components\Database\SqlQuery\QueryFactory;
use Xentral\Modules\RepairIntegration\Gateway\RepairDetailsGateway;
use Xentral\Modules\RepairIntegration\Gateway\RepairStatusConfigGateway;
use Xentral\Modules\RepairIntegration\Migration\RepairIntegrationMigration;
use Xentral\Modules\RepairIntegration\Service\RepairConfigService;
use Xentral\Modules\RepairIntegration\Service\RepairStatusExchangeService;
use Xentral\Modules\RepairIntegration\Service\RepairStatusService;
use Xentral\Modules\RepairIntegration\Service\RepairSyncService;
use Xentral\Modules\RepairIntegration\Gateway\RepairSyncQueueGateway;
use Xentral\Modules\RepairIntegration\Gateway\RepairBelegGateway;
use Xentral\Modules\RepairIntegration\Hook\BelegVersendetHook;

final class RepairStatusExchangePersistenceTest extends TestCase
{
    private static Database $db;
    private RepairStatusExchangeService $exchange;

    public static function setUpBeforeClass(): void
    {
        if (getenv('REPAIR_STATUS_EXCHANGE_DATABASE') !== 'repair_status_exchange_20261020') {
            self::markTestSkipped('Requires isolated repair_status_exchange_20261020 database.');
        }
        self::$db = new Database(new MysqliAdapter(new DatabaseConfig('127.0.0.1', 'root',
            (string)getenv('REPAIR_TEST_PASSWORD'), 'repair_status_exchange_20261020', 'utf8mb4')), new QueryFactory('mysql'));
    }

    protected function setUp(): void
    {
        foreach (self::$db->fetchCol('SHOW TABLES') as $table) {
            self::$db->perform('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        self::$db->perform('CREATE TABLE systemconfig (`namespace` varchar(100), `key` varchar(100), `value` text, UNIQUE KEY (`namespace`, `key`))');
        self::$db->perform('CREATE TABLE ticket (id int PRIMARY KEY, schluessel varchar(255), status varchar(50), privat int DEFAULT 0) ENGINE=InnoDB');
        self::$db->perform('CREATE TABLE ticket_protokoll (id int AUTO_INCREMENT PRIMARY KEY,ticket int,zeit datetime,bearbeiter varchar(100),grund text)');
        self::$db->perform('CREATE TABLE hook (id int AUTO_INCREMENT PRIMARY KEY, name varchar(255), alias varchar(255), aktiv int, parametercount int, description text)');
        self::$db->perform('CREATE TABLE hook_register (id int AUTO_INCREMENT PRIMARY KEY, hook_action int, `function` varchar(255), aktiv int, position int, hook int, module varchar(255), module_parameter int)');
        self::$db->perform('CREATE TABLE userrights (id int AUTO_INCREMENT PRIMARY KEY, `user` int NOT NULL, module varchar(64) NOT NULL, action varchar(64) NOT NULL, permission tinyint(1) NOT NULL)');
        (new RepairIntegrationMigration(self::$db))->install();
        $config = new RepairConfigService(self::$db);
        $config->set('enabled', '1');
        $config->set('sync_v2_enabled', '1');
        $config->set('wp_api_url', 'https://example.invalid');
        $this->exchange = new RepairStatusExchangeService(self::$db, $config, new RepairStatusConfigGateway(self::$db));
        self::$db->perform("INSERT INTO ticket VALUES (1, '202610200001', 'in_reparatur', 0)");
        (new RepairDetailsGateway(self::$db))->create(['ticket_id' => 1, 'ticket_schluessel' => '202610200001', 'wp_request_number' => '202610200001', 'service_type' => 'reparatur']);
    }

    private function event(string $status = 'completed', string $time = '2026-10-20T10:00:00.000001Z'): array
    {
        return ['request_number' => '202610200001', 'status' => $status,
            'event_id' => '00112233-4455-4677-8899-aabbccddeeff', 'origin' => 'wp', 'changed_at_utc' => $time, 'revision' => 0];
    }

    public function testMobileSnapshotNotesStatusRotationAndRevocation(): void
    {
        $config = new RepairConfigService(self::$db);
        $statuses = new RepairStatusConfigGateway(self::$db);
        $mobile = new \Xentral\Modules\RepairIntegration\Service\RepairMobileService(
            self::$db, new \Xentral\Modules\RepairIntegration\Service\RepairImageExchangeService(self::$db,$config), $statuses,
            new RepairStatusService(self::$db,$statuses,new RepairDetailsGateway(self::$db)), $this->exchange
        );
        $token = bin2hex(random_bytes(16));
        $snapshot = ['request_number'=>'202610200001','revision'=>1,'token_hash'=>hash('sha256',$token),'ack_note_ids'=>[],
            'history'=>[['id'=>11,'ts'=>'2026-10-19T10:00:00Z','entry_type'=>'note','text'=>'Backfill']],
            'detail'=>['id'=>81,'request_number'=>'202610200001','status'=>'in_progress','status_label'=>'In Arbeit',
                'available_status_transitions'=>[['key'=>'completed','label'=>'Fertig']], 'images'=>[],
                'notes'=>[['id'=>12,'ts'=>'2026-10-20T10:00:00Z','entry_type'=>'note','text'=>'WP-Notiz <test>']]]];
        self::assertSame(['success'=>true,'notes'=>[]],$mobile->sync($snapshot));
        $mobile->sync($snapshot);
        self::assertSame(2,(int)self::$db->fetchValue('SELECT COUNT(*) FROM ticket_protokoll'));
        self::assertSame(2,(int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_mobile_note WHERE protocol_id IS NOT NULL'));
        self::assertSame(1,$mobile->identify($token));
        self::assertSame(81,$mobile->authorize(1,$token)['id']);
        self::assertSame(0,$mobile->identify(bin2hex(random_bytes(16))));

        self::$db->beginTransaction();
        $note = $mobile->addNote(1,'Werkstatt');
        $mobile->changeStatus(1,$snapshot['detail'],['new_status'=>'completed','note'=>'Fertig']);
        self::$db->commit();
        $detail = $mobile->detail(1,$snapshot['detail']);
        self::assertSame('completed',$detail['status']);
        self::assertCount(3,$detail['notes']);
        self::assertSame('completed',$this->exchange->getSnapshot(1)['status_event']['status']);
        self::assertSame(1,(int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
        $event = json_decode(self::$db->fetchValue('SELECT payload FROM repair_sync_queue'),true);
        $batch = $mobile->sync($snapshot);
        self::assertSame($batch['notes'][1]['id'],$event['mobile_note_id']);
        self::assertCount(2,$batch['notes']);
        self::assertSame(-$note['id'],$batch['notes'][0]['id']);
        $snapshot['revision']++;
        $snapshot['ack_note_ids'] = array_column($batch['notes'],'id');
        $snapshot['detail']['notes'][] = ['id'=>15,'openxe_note_id'=>-$note['id'],'ts'=>$note['ts'],'entry_type'=>'note','text'=>'Werkstatt'];
        self::assertSame([],$mobile->sync($snapshot)['notes']);
        self::assertSame(4,(int)self::$db->fetchValue('SELECT COUNT(*) FROM ticket_protokoll'));

        $revoked = ['revision'=>3,'token_hash'=>null,'detail'=>null,'request_number'=>'202610200001'];
        $mobile->sync($revoked);
        $mobile->sync($snapshot);
        self::assertSame(0,$mobile->identify($token));
        $snapshot['revision']=4;
        $snapshot['token_hash']=hash('sha256',$newToken=bin2hex(random_bytes(16)));
        $mobile->sync($snapshot);
        self::assertSame(1,$mobile->identify($newToken));
        self::assertSame(0,$mobile->identify($token));
        self::$db->perform('UPDATE ticket_repair_details SET anonymized_at=NOW() WHERE ticket_id=1');
        self::assertSame(0,$mobile->identify($newToken));
        $snapshot['revision']=5;
        $mobile->sync($snapshot);
        self::assertSame(4,(int)self::$db->fetchValue('SELECT revision FROM repair_mobile_token'));
    }

    public function testReceiveIsAtomicIdempotentAndReturnsCanonicalRevision(): void
    {
        $result = $this->exchange->receive($this->event());
        self::assertTrue($result['applied']);
        self::assertSame(1, $result['event']['revision']);
        self::assertSame('repariert', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        $retry = $this->exchange->receive($this->event());
        self::assertFalse($retry['applied']);
        self::assertSame($result['event'], $retry['event']);
        self::assertSame(0, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
        $older = $this->event('new', '2026-10-19T10:00:00.000001Z');
        $older['event_id'] = '10112233-4455-4677-8899-aabbccddeeff';
        self::assertSame($result['event'], $this->exchange->receive($older)['event']);
    }

    public function testLocalWriteAndOutboxRollbackTogetherThenRetryKeepsIdentity(): void
    {
        self::$db->perform("CREATE TRIGGER reject_queue BEFORE INSERT ON repair_sync_queue FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected queue failure'");
        try {
            $this->exchange->changeLocalStatus(1, 'repariert');
            self::fail('Expected atomic outbox failure');
        } catch (\mysqli_sql_exception $e) {
            self::assertStringContainsString('injected queue failure', $e->getMessage());
        }
        self::assertSame('in_reparatur', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        self::assertNull($this->exchange->getSnapshot(1)['status_event']);
        self::$db->perform('DROP TRIGGER reject_queue');
        $event = $this->exchange->changeLocalStatus(1, 'repariert');
        self::assertNotNull($event);
        self::assertNull($this->exchange->captureLocalChange(1, 'repariert'));
        self::assertSame($event, json_decode(self::$db->fetchValue('SELECT payload FROM repair_sync_queue'), true));
    }

    public function testUnknownHistoryIsUnclearAndPreviewNeverWrites(): void
    {
        $remote = ['status' => 'completed', 'status_event' => null, 'history_ambiguous' => true, 'history_status_changed_at_utc' => null];
        self::assertSame('unclear', $this->exchange->reconcile(1, $remote)['state']);
        self::assertSame(0, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_status_exchange'));
        self::assertSame('in_reparatur', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        $resolved = $this->exchange->reconcile(1, $remote, true, 'remote');
        self::assertTrue($resolved['changed']);
        self::assertSame('completed', $resolved['event']['status']);
    }

    public function testHistoryRecoveryUsesOriginalTimeAndNeverReissuesEvent(): void
    {
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''in_reparatur''')");
        $event = $this->exchange->captureLocalChange(1);
        self::assertSame('2026-10-19T10:00:00.000000Z', $event['changed_at_utc']);
        self::assertNull($this->exchange->captureLocalChange(1));
        self::assertSame(1, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
    }

    public function testPrivateAndUnmappedTicketsNeverExportStatus(): void
    {
        self::$db->perform('UPDATE ticket SET privat=1 WHERE id=1');
        self::assertNull($this->exchange->captureLocalChange(1, 'neu'));
        self::assertNull($this->exchange->getSnapshot(1)['status']);
        self::$db->perform("UPDATE ticket SET privat=0,status='offen' WHERE id=1");
        self::assertNull($this->exchange->captureLocalChange(1, 'neu'));
        self::assertSame('unmapped', $this->exchange->reconcile(1, ['status'=>'new'])['state']);
    }

    public function testExistingStatusServiceProducesAtomicV2EventAndQueue(): void
    {
        $service = new RepairStatusService(self::$db, new RepairStatusConfigGateway(self::$db), new RepairDetailsGateway(self::$db));
        $service->changeStatus(1, 'repariert');
        self::assertSame('completed', $this->exchange->getSnapshot(1)['status_event']['status'] ?? null);
        self::assertSame(1, (int)self::$db->fetchValue("SELECT COUNT(*) FROM repair_sync_queue WHERE action='status_exchange'"));
    }

    public function testExistingSyncQueuesStableTargetedEventWithoutQuoteDetails(): void
    {
        $config = new RepairConfigService(self::$db);
        $service = new RepairSyncService(self::$db, new RepairSyncQueueGateway(self::$db),
            new RepairStatusConfigGateway(self::$db), new RepairDetailsGateway(self::$db), $config);
        self::assertTrue($service->checkAndQueueStatusChange(1, 'neu'));
        $payload = json_decode(self::$db->fetchValue('SELECT payload FROM repair_sync_queue'), true);
        self::assertSame('openxe', $payload['origin'] ?? null);
        self::assertArrayNotHasKey('quote_amount', $payload);
        self::assertFalse($service->checkAndQueueStatusChange(1, 'neu'));
    }

    public function testDelayedCoreWriteIsRecoveredBeforeRemoteReceiveAndKeepsHistoryTime(): void
    {
        $this->exchange->receive($this->event('in_progress', '2026-10-18T10:00:00.000001Z'));
        self::$db->perform("UPDATE ticket SET status='repariert' WHERE id=1");
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''repariert''')");
        $late = $this->event('new', '2026-10-18T11:00:00.000001Z');
        $late['event_id'] = '10112233-4455-4677-8899-aabbccddeeff';
        $result = $this->exchange->receive($late);
        self::assertFalse($result['applied']);
        self::assertSame('completed', $result['event']['status']);
        self::assertSame('2026-10-19T10:00:00.000000Z', $result['event']['changed_at_utc']);
    }

    public function testExplicitResolutionCanResolveUnloggedCoreWriteAfterExistingEvent(): void
    {
        $this->exchange->receive($this->event('in_progress', '2026-10-18T10:00:00.000001Z'));
        self::$db->perform("UPDATE ticket SET status='repariert' WHERE id=1");
        $resolved = $this->exchange->reconcile(1, ['status' => 'new', 'status_event' => null], true, 'remote');
        self::assertTrue($resolved['changed']);
        self::assertSame('neu', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        self::assertSame(2, $resolved['event']['revision']);
    }

    public function testSameNativeStatusRoundTripAfterCrashIsRecoveredFromNewHistory(): void
    {
        $this->exchange->receive($this->event('in_progress', '2026-10-18T10:00:00.000001Z'));
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES
            (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''repariert'''),
            (1,'2026-10-19 13:00:00','staff','Ge&auml;ndert: Status ''in_reparatur''')");
        $event = $this->exchange->captureLocalChange(1);
        self::assertNotNull($event);
        self::assertSame('2026-10-19T11:00:00.000000Z', $event['changed_at_utc']);
        self::assertNull($this->exchange->captureLocalChange(1));
    }

    public function testFineNativeStatusIsPreservedAndMaintenanceMappingIsUsed(): void
    {
        self::$db->perform("INSERT INTO ticket_status_config (slug,label_de,category,sort_order,wp_status_mapping,is_active) VALUES ('special_repair','Special','repair',999,'in_progress',1)");
        self::$db->perform("UPDATE ticket SET status='special_repair' WHERE id=1");
        $this->exchange->receive($this->event('in_progress'));
        self::assertSame('special_repair', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        self::$db->perform("UPDATE ticket_repair_details SET service_type='wartung' WHERE ticket_id=1");
        $event = $this->event('completed', '2026-10-20T10:00:00.000002Z');
        $event['event_id'] = '10112233-4455-4677-8899-aabbccddeeff';
        $this->exchange->receive($event);
        self::assertSame('wartung_fertig', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
    }

    public function testSameSecondConflictingHistoryAndDstFoldAreUnclear(): void
    {
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES
            (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''repariert'''),
            (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''in_reparatur''')");
        self::assertTrue($this->exchange->getSnapshot(1)['history_ambiguous']);
        self::$db->perform('DELETE FROM ticket_protokoll');
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES (1,'2026-10-25 02:30:00','staff','Ge&auml;ndert: Status ''in_reparatur''')");
        self::assertTrue($this->exchange->getSnapshot(1)['history_ambiguous']);
    }

    public function testEqualUnknownHistoryGetsStableBaselineWithoutPretendingNewUserChange(): void
    {
        $remote = ['status'=>'in_progress', 'status_event'=>null, 'history_ambiguous'=>true];
        $first = $this->exchange->reconcile(1, $remote, true);
        self::assertSame('equal', $first['state']);
        self::assertSame('1970-01-01T00:00:00.000000Z', $first['event']['changed_at_utc']);
        $again = $this->exchange->reconcile(1, $remote, true);
        self::assertFalse($again['changed']);
        self::assertSame($first['event'], $again['event']);
    }

    public function testEventIdentityCannotBeReusedWithDifferentStatus(): void
    {
        $this->exchange->receive($this->event());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('STATUS_EVENT_CONFLICT');
        $this->exchange->receive($this->event('new'));
    }

    public function testHistoricalLocalAndCanonicalRemoteCanBeOrderedWithoutRemoteHistoryFlag(): void
    {
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''in_reparatur''')");
        $result = $this->exchange->reconcile(1, ['status'=>'completed','status_event'=>$this->event()]);
        self::assertSame('remote_newer', $result['state']);
    }

    public function testStaleHistoryCannotRedateUnloggedCoreChangeBehindCanonicalEvent(): void
    {
        $this->exchange->receive($this->event('in_progress', '2026-10-20T10:00:00.000001Z'));
        self::$db->perform("UPDATE ticket SET status='repariert' WHERE id=1");
        self::$db->perform("INSERT INTO ticket_protokoll (ticket,zeit,bearbeiter,grund) VALUES (1,'2026-10-19 12:00:00','staff','Ge&auml;ndert: Status ''repariert''')");
        self::assertNull($this->exchange->captureLocalChange(1));
        self::assertTrue($this->exchange->getSnapshot(1)['history_ambiguous']);
        self::assertSame(1, (int)self::$db->fetchValue('SELECT revision FROM repair_status_exchange WHERE ticket_id=1'));
    }

    public function testSentDocumentAdvancesStatusWithV2EventAndNoQuoteOnlyEvent(): void
    {
        self::$db->perform('CREATE TABLE angebot (id int PRIMARY KEY,belegnr varchar(30),gesamtsumme decimal(10,2))');
        self::$db->perform("INSERT INTO angebot VALUES(1,'ANG-1',100)");
        (new RepairBelegGateway(self::$db))->link(1, '202610200001', 'angebot', 1, 'ANG-1', true, 'test');
        self::$db->perform("UPDATE ticket SET status='in_diagnose' WHERE id=1");
        $config = new RepairConfigService(self::$db);
        $sync = new RepairSyncService(self::$db, new RepairSyncQueueGateway(self::$db), new RepairStatusConfigGateway(self::$db), new RepairDetailsGateway(self::$db), $config);
        $hook = new BelegVersendetHook(self::$db, new RepairBelegGateway(self::$db), new RepairDetailsGateway(self::$db), new RepairStatusConfigGateway(self::$db), $sync);
        $hook->onBelegVersendet('angebot', 1);
        self::assertSame('quote_sent', $this->exchange->getSnapshot(1)['status_event']['status'] ?? null);
        self::assertSame(1, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
        $before = $this->exchange->getSnapshot(1)['status_event'];
        $hook->onBelegVersendet('angebot', 1);
        self::assertSame($before, $this->exchange->getSnapshot(1)['status_event']);
        self::assertSame(1, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
    }

    public function testWorkerAdoptsNewerCanonicalResponseAndCompletesStableOutbox(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $response = $this->event('completed', (new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'));
        $router = tempnam(sys_get_temp_dir(), 'repair-status-http-');
        file_put_contents($router, '<?php header("Content-Type: application/json"); echo ' . var_export(json_encode(['success'=>true,'applied'=>false,'event'=>$response]), true) . ';');
        $process = proc_open([PHP_BINARY, '-S', $address, $router], [0=>['pipe','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
        try {
            for ($i=0;$i<100;$i++) {
                $ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
                if ($ready) { fclose($ready); break; }
                usleep(10000);
            }
            self::assertTrue($i < 100, 'HTTP fixture did not start');
            $config = new RepairConfigService(self::$db);
            $config->set('wp_api_url', 'http://' . $address);
            $config->set('wp_api_key', 'test-only');
            $sync = new RepairSyncService(self::$db, new RepairSyncQueueGateway(self::$db), new RepairStatusConfigGateway(self::$db), new RepairDetailsGateway(self::$db), $config);
            $queue = new RepairSyncQueueGateway(self::$db);
            for ($legacy=10;$legacy<70;$legacy++) {
                $queue->enqueue($legacy, (string)$legacy, 'status_change', '{}', 'http://example.invalid');
            }
            self::assertTrue($sync->checkAndQueueStatusChange(1, 'neu'));
            self::assertSame(1, $sync->processQueue());
            self::assertSame('repariert', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
            self::assertSame('completed', self::$db->fetchValue("SELECT status FROM repair_sync_queue WHERE action='status_exchange'"));
            self::assertSame(2, $this->exchange->getSnapshot(1)['status_event']['revision']);
            self::assertSame(1, (int)self::$db->fetchValue("SELECT COUNT(*) FROM repair_sync_queue WHERE action='status_exchange'"));
        } finally {
            if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            unlink($router);
        }
    }

    public function testWertgarantiePersistsIndependentlyOfStatusEventAndClearsExplicitly(): void
    {
        $gateway = new RepairDetailsGateway(self::$db);
        $block = ['contract_number'=>'66326566','status'=>'future_status','status_label'=>'Neuer Status','checked_at'=>null,'live'=>false];
        $event = $this->event();
        $event['service_details']['wertgarantie'] = $block;
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['wertgarantie'], true));
        self::assertTrue($this->exchange->receive($this->event())['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['wertgarantie'], true));
        $event['service_details']['wertgarantie'] = ['contract_number'=>'invalid'];
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['wertgarantie'], true));
        $event['service_details']['wertgarantie'] = null;
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertNull($gateway->getByTicketId(1)['wertgarantie']);
    }

    public function testWertgarantieMigrationUpgradeIsIdempotent(): void
    {
        self::$db->perform('ALTER TABLE ticket_repair_details DROP COLUMN wertgarantie');
        self::$db->perform("UPDATE systemconfig SET value='1.9.0' WHERE namespace='repair_integration' AND `key`='schema_version'");
        $migration = new RepairIntegrationMigration(self::$db);
        $migration->upgrade();
        self::assertSame('1.14.0', $migration->getCurrentVersion());
        self::assertNull((new RepairDetailsGateway(self::$db))->getByTicketId(1)['wertgarantie']);
        self::$db->perform("UPDATE systemconfig SET value='1.9.0' WHERE namespace='repair_integration' AND `key`='schema_version'");
        $migration->upgrade();
        self::assertFalse($migration->needsUpgrade());
    }


    public function testLegacyPushMappingPersistsAndToleratesInvalidMetadata(): void
    {
        $class = new \ReflectionClass(\Xentral\Modules\RepairIntegration\Api\RepairApiController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $map = $class->getMethod('mapInboundData');
        $gateway = new RepairDetailsGateway(self::$db);
        $id = (int)$gateway->getByTicketId(1)['id'];
        $block = ['contract_number'=>'66326566','status'=>'verified','status_label'=>'Verifiziert','checked_at'=>'2026-11-06T14:37:06+01:00','live'=>true];
        foreach ([$block, 'invalid', null] as $value) {
            $payload = ['request_number'=>'202610200001','service_type'=>'reparatur','service_details'=>['wertgarantie'=>$value]];
            $class->getMethod('validatePushDetailsSchema')->invoke($controller, $payload);
            $gateway->update($id, $map->invoke($controller, $payload));
            self::assertSame($value === null ? null : $block, json_decode($gateway->getByTicketId(1)['wertgarantie'] ?? 'null', true));
        }
        $gateway->update($id, $map->invoke($controller, ['service_details'=>['wertgarantie'=>$block]]));
        $gateway->update($id, $map->invoke($controller, ['service_details'=>[]]));
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['wertgarantie'], true));
    }
    public function testShippingFeedbackPersistsIndependentlyOfStatusEventAndClearsExplicitly(): void
    {
        $gateway = new RepairDetailsGateway(self::$db);
        $block = ['choice'=>'shipped','choice_label'=>'Bereits versendet','responded_at'=>null,'tracking_number'=>'00340434123456789','carrier'=>'dhl','carrier_label'=>'DHL'];
        $event = $this->event();
        $event['service_details']['shipping_feedback'] = $block;
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['shipping_feedback'], true));
        self::assertTrue($this->exchange->receive($this->event())['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['shipping_feedback'], true));
        $event['service_details']['shipping_feedback'] = ['choice'=>'invalid'];
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['shipping_feedback'], true));
        $event['service_details']['shipping_feedback'] = null;
        self::assertTrue($this->exchange->receive($event)['success']);
        self::assertNull($gateway->getByTicketId(1)['shipping_feedback']);
    }

    public function testShippingFeedbackMigrationUpgradeIsIdempotent(): void
    {
        self::$db->perform('ALTER TABLE ticket_repair_details DROP COLUMN shipping_feedback');
        self::$db->perform("UPDATE systemconfig SET value='1.10.0' WHERE namespace='repair_integration' AND `key`='schema_version'");
        $migration = new RepairIntegrationMigration(self::$db);
        $migration->upgrade();
        self::assertSame('1.14.0', $migration->getCurrentVersion());
        self::assertNull((new RepairDetailsGateway(self::$db))->getByTicketId(1)['shipping_feedback']);
        $gateway = new RepairDetailsGateway(self::$db);
        $saved = '{"choice":"later"}';
        $gateway->update((int)$gateway->getByTicketId(1)['id'], ['shipping_feedback'=>$saved]);
        self::$db->perform("UPDATE systemconfig SET value='1.10.0' WHERE namespace='repair_integration' AND `key`='schema_version'");
        $migration->upgrade();
        self::assertFalse($migration->needsUpgrade());
        self::assertSame($saved, $gateway->getByTicketId(1)['shipping_feedback']);
    }


    public function testShippingFeedbackLegacyPushMappingPersistsAndToleratesInvalidMetadata(): void
    {
        $class = new \ReflectionClass(\Xentral\Modules\RepairIntegration\Api\RepairApiController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $map = $class->getMethod('mapInboundData');
        $gateway = new RepairDetailsGateway(self::$db);
        $id = (int)$gateway->getByTicketId(1)['id'];
        $block = ['choice'=>'shipped','choice_label'=>'Bereits versendet','responded_at'=>null,'tracking_number'=>'00340434123456789','carrier'=>'dhl','carrier_label'=>'DHL'];
        foreach ([$block, 'invalid', null] as $value) {
            $payload = ['request_number'=>'202610200001','service_type'=>'reparatur','service_details'=>['shipping_feedback'=>$value]];
            $class->getMethod('validatePushDetailsSchema')->invoke($controller, $payload);
            $gateway->update($id, $map->invoke($controller, $payload));
            self::assertSame($value === null ? null : $block, json_decode($gateway->getByTicketId(1)['shipping_feedback'] ?? 'null', true));
        }
        $gateway->update($id, $map->invoke($controller, ['service_details'=>['shipping_feedback'=>$block]]));
        $gateway->update($id, $map->invoke($controller, ['service_details'=>[]]));
        self::assertSame($block, json_decode($gateway->getByTicketId(1)['shipping_feedback'], true));
    }

    public function testStatusModelMigrationAndAllMappingsAreIdempotent(): void
    {
        $migration = new RepairIntegrationMigration(self::$db);
        self::$db->perform('ALTER TABLE ticket_repair_details DROP COLUMN quote_decision');
        (new RepairConfigService(self::$db))->set('schema_version', '1.11.0');
        $migration->upgrade();
        $migration->upgrade();
        self::assertSame('1.14.0', $migration->getCurrentVersion());
        $gateway = new RepairStatusConfigGateway(self::$db);
        $groups = [
            'new'=>['neu'], 'received'=>['eingegangen'], 'cancelled'=>['storniert'], 'closed'=>['abgeschlossen'],
            'in_progress'=>['in_diagnose','freigegeben','in_reparatur','wartung_laeuft','re_analyse','re_freigabe','re_umsetzung','ind_planung','ind_freigabe','ind_fertigung'],
            'completed'=>['kv_abgelehnt','repariert','versendet','wartung_fertig','re_abgelehnt','re_fertig','ind_abgelehnt','ind_fertig'],
            'quote_sent'=>['kv_gesendet','re_angebot','ind_angebot'],
        ];
        foreach ($groups as $wp => $slugs) foreach ($slugs as $slug) {
            self::assertSame($wp, $gateway->getWpMapping($slug));
            $config = $gateway->getBySlug($slug);
            self::assertSame($slug, $gateway->getByWpMapping($wp, $config['category'], $slug)['slug']);
        }
        self::assertSame('eingegangen', $gateway->getNextStatus('neu'));
        self::assertNull($gateway->getNextStatus('eingegangen'));
        self::assertNull($gateway->getNextStatus('storniert'));
        self::assertTrue($gateway->isTerminal('storniert'));
        foreach (['repair','maintenance','reverse_engineering','individualization'] as $category) {
            foreach (['new'=>'neu','received'=>'eingegangen','cancelled'=>'storniert','closed'=>'abgeschlossen'] as $wp=>$slug) {
                self::assertSame($slug, $gateway->getByWpMapping($wp,$category)['slug']);
            }
        }
        foreach (['repair'=>['in_diagnose','repariert','kv_gesendet'],
            'maintenance'=>['wartung_laeuft','wartung_fertig',null],
            'reverse_engineering'=>['re_analyse','re_fertig','re_angebot'],
            'individualization'=>['ind_planung','ind_fertig','ind_angebot']] as $category=>$defaults) {
            foreach (['in_progress','completed','quote_sent'] as $index=>$wp) {
                self::assertSame($defaults[$index], $gateway->getByWpMapping($wp,$category)['slug'] ?? null);
            }
            foreach (\Xentral\Modules\RepairIntegration\Service\RepairStatusModel::LEGACY as $old=>$wp) {
                self::assertSame($gateway->getByWpMapping($wp,$category), $gateway->getByWpMapping($old,$category));
            }
        }
    }

    public function testStaleEventNeverRevertsNewerQuoteDecision(): void
    {
        $gateway = new RepairDetailsGateway(self::$db);
        $id = (int)$gateway->getByTicketId(1)['id'];
        $approved = $this->event('approved');
        $this->exchange->receive($approved);
        $gateway->update($id, ['quote_decision' => 'declined']);
        $this->exchange->receive($approved);
        self::assertSame('declined', $gateway->getByTicketId(1)['quote_decision'], 'duplicate legacy status');
        $older = ['event_id' => '20112233-4455-4677-8899-aabbccddeeff'] + $this->event('approved', '2026-10-19T10:00:00.000001Z');
        self::assertSame('not_newer', $this->exchange->receive($older)['reason']);
        self::assertSame('declined', $gateway->getByTicketId(1)['quote_decision'], 'older legacy status');
        // Decided in OpenXE, still in the outbox: WordPress reports "undecided" with an older event.
        $older['status'] = 'quote_sent';
        $older['service_details'] = ['quote_decision' => null];
        self::assertSame('declined', $this->exchange->receive($older)['event']['service_details']['quote_decision']);
        self::assertSame('declined', $gateway->getByTicketId(1)['quote_decision'], 'older event without decision');
        // An explicit decision is attached freshly by WordPress and may be newer than its event.
        $older['service_details'] = ['quote_decision' => 'approved'];
        $this->exchange->receive($older);
        self::assertSame('approved', $gateway->getByTicketId(1)['quote_decision']);
    }

    public function testReconcileKeepsNewerLocalQuoteDecision(): void
    {
        $gateway = new RepairDetailsGateway(self::$db);
        $this->exchange->changeLocalStatus(1, 'repariert');
        $gateway->update((int)$gateway->getByTicketId(1)['id'], ['quote_decision' => 'approved']);
        $remote = ['status' => 'quote_sent', 'quote_decision' => null, 'status_event' => $this->event('quote_sent')];
        $result = $this->exchange->reconcile(1, $remote, true);
        self::assertSame('local_newer', $result['state']);
        self::assertSame('approved', $gateway->getByTicketId(1)['quote_decision']);
        self::assertSame('approved', $result['event']['service_details']['quote_decision']);
    }

    public function testQuoteDecisionPersistsAcrossV1V2AndNativePushes(): void
    {
        $gateway = new RepairDetailsGateway(self::$db);
        $controller = (new \ReflectionClass(\Xentral\Modules\RepairIntegration\Api\RepairApiController::class))->newInstanceWithoutConstructor();
        $map = new \ReflectionMethod($controller, 'mapInboundData');
        $id = (int)$gateway->getByTicketId(1)['id'];
        foreach (['approved', 'declined', null] as $value) {
            $gateway->update($id, $map->invoke($controller, ['service_details'=>['quote_decision'=>$value]]));
            self::assertSame($value, $gateway->getByTicketId(1)['quote_decision']);
        }
        $event = $this->event('approved');
        $this->exchange->receive($event);
        self::assertSame('in_reparatur', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
        self::assertSame('approved', $gateway->getByTicketId(1)['quote_decision']);
        $this->exchange->receive($event);
        self::assertSame('approved', $gateway->getByTicketId(1)['quote_decision']);
        $event['service_details']['quote_decision']='invalid';
        $this->exchange->receive($event);
        self::assertSame('approved', $gateway->getByTicketId(1)['quote_decision']);
        $event['service_details']['quote_decision']=null;
        $this->exchange->receive($event);
        self::assertNull($gateway->getByTicketId(1)['quote_decision']);
        foreach (['freigegeben'=>'approved','re_freigabe'=>'approved','ind_freigabe'=>'approved',
            'kv_abgelehnt'=>'declined','re_abgelehnt'=>'declined','ind_abgelehnt'=>'declined'] as $slug=>$value) {
            $sent = $this->exchange->changeLocalStatus(1, $slug);
            self::assertSame($value, $sent['service_details']['quote_decision']);
            self::assertSame($value, $gateway->getByTicketId(1)['quote_decision']);
            self::assertSame($value, $this->exchange->getSnapshot(1)['quote_decision']);
        }
        $this->exchange->changeLocalStatus(1, 'versendet');
        $received = $this->event('returned', '2099-10-20T10:00:00.000001Z');
        $received['event_id']='11112233-4455-4677-8899-aabbccddeeff';
        self::assertSame('completed', $this->exchange->receive($received)['event']['status']);
        self::assertSame('versendet', self::$db->fetchValue('SELECT status FROM ticket WHERE id=1'));
    }
}
