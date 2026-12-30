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
use Xentral\Modules\RepairIntegration\Gateway\RepairSyncQueueGateway;
use Xentral\Modules\RepairIntegration\Migration\RepairIntegrationMigration;
use Xentral\Modules\RepairIntegration\Service\RepairConfigService;
use Xentral\Modules\RepairIntegration\Service\RepairSyncService;
use Xentral\Modules\RepairIntegration\Service\RepairExchangeTransport;
use Xentral\Modules\RepairIntegration\Exception\WpRequestMissingException;

final class RepairSyncPersistenceTest extends TestCase
{
    private static Database $db;
    private static Database $secondDb;
    private RepairConfigService $config;
    private RepairSyncService $service;
    private RepairSyncQueueGateway $queue;

    public static function setUpBeforeClass(): void
    {
        if (getenv('REPAIR_TEST_DATABASE') !== 'repair_sync_review_20260908') {
            self::markTestSkipped('Requires explicitly isolated repair_sync_review_20260908 database.');
        }
        $user = rtrim((string)fgets(STDIN), "\r\n");
        $password = rtrim((string)fgets(STDIN), "\r\n");
        self::$db = new Database(new MysqliAdapter(new DatabaseConfig(
            '127.0.0.1', $user, $password, 'repair_sync_review_20260908', 'utf8mb4'
        )), new QueryFactory('mysql'));
        self::$secondDb = new Database(new MysqliAdapter(new DatabaseConfig(
            '127.0.0.1', $user, $password, 'repair_sync_review_20260908', 'utf8mb4'
        )), new QueryFactory('mysql'));
    }

    protected function setUp(): void
    {
        foreach (self::$db->fetchCol('SHOW TABLES') as $table) {
            self::$db->perform('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        self::$db->perform('CREATE TABLE systemconfig (`namespace` varchar(100), `key` varchar(100), `value` text, UNIQUE KEY (`namespace`, `key`))');
        self::$db->perform('CREATE TABLE ticket (id int PRIMARY KEY, schluessel varchar(255), status varchar(50))');
        self::$db->perform('CREATE TABLE ticket_protokoll (id int AUTO_INCREMENT PRIMARY KEY, ticket int, zeit datetime, grund text)');
        self::$db->perform('CREATE TABLE logfile (meldung text, dump text, module text, action text, bearbeiter text, funktionsname text, datum datetime)');
        self::$db->perform('CREATE TABLE hook (id int AUTO_INCREMENT PRIMARY KEY, name varchar(255), alias varchar(255), aktiv int, parametercount int, description text)');
        self::$db->perform('CREATE TABLE hook_register (id int AUTO_INCREMENT PRIMARY KEY, hook_action int, `function` varchar(255), aktiv int, position int, hook int, module varchar(255), module_parameter int)');
        self::$db->perform('CREATE TABLE hook_navigation (module varchar(255))');
        self::$db->perform('CREATE TABLE userrights (id int AUTO_INCREMENT PRIMARY KEY, `user` int NOT NULL, module varchar(64) NOT NULL, action varchar(64) NOT NULL, permission tinyint(1) NOT NULL)');
        (new RepairIntegrationMigration(self::$db))->install();
        $this->config = new RepairConfigService(self::$db);
        $this->config->set('enabled', '1');
        $this->config->set('sync_v2_enabled', '1');
        $this->config->set('wp_api_url', 'https://example.invalid');
        $this->config->set('wp_api_key', 'test-only');
        $this->queue = new RepairSyncQueueGateway(self::$db);
        $this->service = new RepairSyncService(self::$db, $this->queue,
            new RepairStatusConfigGateway(self::$db), new RepairDetailsGateway(self::$db), $this->config);
    }

    private function ticket(int $id = 1, string $key = '202609080001', ?string $detailsKey = null): void
    {
        self::$db->perform('INSERT INTO ticket VALUES (:id, :key, :status)', ['id' => $id, 'key' => $key, 'status' => 'in_reparatur']);
        self::$db->perform('INSERT INTO ticket_protokoll(ticket,zeit,grund) VALUES (:id,NOW(),:text)',
            ['id'=>$id, 'text'=>"Ge\u{00E4}ndert: Status 'in_reparatur'"]);
        (new RepairDetailsGateway(self::$db))->create(['ticket_id' => $id, 'ticket_schluessel' => $detailsKey ?? $key]);
    }

    public function testActivationRequiresConsentAndLeavesExistingJobsUntouched(): void
    {
        $this->ticket();
        self::assertTrue($this->config->isEnabled());
        $this->service->backfillAndQueueCurrentStatuses();
        $this->queue->enqueue(1, '202609080001', 'status_change', '{}', 'https://example.invalid');
        $before = $this->queue->getPendingEntries();
        self::assertCount(2, $before);
        foreach ([['0','1'], ['1','0'], ['0','0']] as [$enabled, $v2]) {
            $this->config->set('enabled', $enabled);
            $this->config->set('sync_v2_enabled', $v2);
            self::assertFalse($this->config->isEnabled());
            self::assertFalse($this->service->queueAndPushStatusChange(1, 'neu'));
            self::assertSame(0, $this->service->processQueue());
            self::assertSame($before, $this->queue->getPendingEntries());
        }
        try {
            $this->config->setIntegration(true, '', '', '');
            self::fail('Expected incomplete configuration');
        } catch (\InvalidArgumentException $e) {
            self::assertFalse($this->config->isEnabled());
        }
        $this->config->setIntegration(true, 'https://example.invalid', 'test-only', 'test-only');
        self::assertTrue($this->config->isEnabled());
        self::assertSame($before, $this->queue->getPendingEntries());
        self::assertCount(1, $this->queue->getPendingEntries(50, true));
        $this->config->setIntegration(false, '', '', '');
        self::assertFalse($this->config->isEnabled());
    }

    private function legacyJob(string $status): void
    {
        $id = $this->queue->enqueue(1, '202609080001', 'status_change', json_encode(['status'=>$status]), 'https://example.invalid');
        $this->queue->supersedeOlderStatuses(1, $id);
    }

    public function testFailedStatusCannotBeRetriedAfterNewStatusWasQueued(): void
    {
        $this->ticket();
        $this->legacyJob('in_progress');
        $old = $this->queue->getPendingEntries()[0];
        $this->queue->markFailed((int)$old['id'], 1, '2000-01-01 00:00:00', 'offline');
        self::$db->perform("UPDATE ticket SET status = 'repariert' WHERE id = 1");
        $this->legacyJob('completed');
        $pending = $this->queue->getPendingEntries();
        self::assertCount(1, $pending);
        self::assertSame('completed', json_decode($pending[0]['payload'], true)['status']);
    }

    public function testInconsistentDetailKeyNeverUpdatesAnotherRequest(): void
    {
        $this->ticket(1, '202609080001', '202609080002');
        self::$db->perform("INSERT INTO ticket VALUES (2, '202609080002', 'neu')");
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertSame(0, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
        self::assertNull(self::$db->fetchValue('SELECT wp_request_number FROM ticket_repair_details'));
        self::assertGreaterThan(0, (int)self::$db->fetchValue('SELECT COUNT(*) FROM logfile'));
    }

    public function testDisabledBackfillResumesAfterConfigurationAndDoesNotRepeatCompletedRows(): void
    {
        $this->ticket();
        $this->config->set('enabled', '0');
        $this->service->backfillAndQueueCurrentStatuses();
        $this->config->set('enabled', '1');
        $this->service->backfillAndQueueCurrentStatuses();
        $first = $this->queue->getPendingEntries();
        self::assertCount(1, $first);
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertSame($first, $this->queue->getPendingEntries());
    }

    public function testMigrationMakesOldMappingsAvailableBeforeBackfill(): void
    {
        $this->ticket();
        $this->config->set('schema_version', '1.0.0');
        self::$db->perform("UPDATE ticket_status_config SET wp_status_mapping = NULL WHERE slug = 'in_reparatur'");
        (new RepairIntegrationMigration(self::$db))->upgrade();
        self::assertSame('pending', $this->config->get('status_backfill_state'));
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertSame('in_progress', json_decode($this->queue->getPendingEntries()[0]['payload'], true)['status']);
        self::assertSame('completed', $this->config->get('status_backfill_state'));
    }

    public function testClaimRejectsStaleBatchEntryAfterSupersession(): void
    {
        $this->ticket();
        $this->legacyJob('in_progress');
        $old = $this->queue->getPendingEntries()[0];
        $this->queue->markProcessing((int)$old['id']);
        self::$db->perform("UPDATE ticket SET status = 'repariert'");
        $this->legacyJob('completed');
        // Reproduces a stale worker/reaper trying to restore an obsolete job.
        $this->queue->markFailed((int)$old['id'], 1, '2000-01-01 00:00:00', 'late failure');
        self::assertCount(1, $this->queue->getPendingEntries());
        $this->expectException(\RuntimeException::class);
        $this->queue->markProcessing((int)$old['id']);
    }

    public function testTicketLockExcludesSecondConnectionDuringDelivery(): void
    {
        $other = new RepairSyncQueueGateway(self::$secondDb);
        self::assertTrue($this->queue->lockTicket(1, 0));
        try {
            self::assertFalse($other->lockTicket(1, 0));
            self::assertTrue($other->lockTicket(2, 0));
            $other->unlockTicket(2);
        } finally {
            $this->queue->unlockTicket(1);
        }
        self::assertTrue($other->lockTicket(1, 0));
        $other->unlockTicket(1);
    }

    public function testMissingUrlDefersAndDuplicateKeysAreSkipped(): void
    {
        $this->ticket();
        $this->ticket(2, '202609080002');
        self::$db->perform("INSERT INTO ticket VALUES (3, '202609080002', 'neu')");
        $this->config->set('wp_api_url', '');
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertNotSame('completed', $this->config->get('status_backfill_state'));
        self::assertCount(0, $this->queue->getPendingEntries());
        $this->config->set('wp_api_url', 'https://example.invalid');
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertCount(1, $this->queue->getPendingEntries());
        self::assertNull(self::$db->fetchValue('SELECT wp_request_number FROM ticket_repair_details WHERE ticket_id = 2'));
    }

    public function testUnmappedTicketDoesNotBlockLaterValidTickets(): void
    {
        $this->ticket();
        $this->ticket(2, '202609080002');
        self::$db->perform("UPDATE ticket SET status = 'offen' WHERE id = 1");
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertCount(1, $this->queue->getPendingEntries());
        self::assertSame(2, (int)$this->queue->getPendingEntries()[0]['ticket_id']);
    }

    public function testPartialBackfillResumesWithoutLosingQueuedRows(): void
    {
        $this->ticket();
        $this->ticket(2, '202609080002');
        self::$db->perform("CREATE TRIGGER fail_second BEFORE INSERT ON repair_sync_queue FOR EACH ROW BEGIN IF NEW.ticket_id = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected insert failure'; END IF; END");
        try {
            $this->service->backfillAndQueueCurrentStatuses();
            self::fail('Expected injected insert failure');
        } catch (\mysqli_sql_exception $e) {
            self::assertStringContainsString('injected insert failure', $e->getMessage());
        }
        $firstId = (int)$this->queue->getPendingEntries()[0]['id'];
        self::$db->perform('DROP TRIGGER fail_second');
        $this->service->backfillAndQueueCurrentStatuses();
        $pending = $this->queue->getPendingEntries();
        self::assertCount(2, $pending);
        self::assertSame($firstId, (int)$pending[0]['id']);
        self::assertSame('completed', $this->config->get('status_backfill_state'));
    }

    public function testFailedReplacementInsertKeepsPreviousDelivery(): void
    {
        $this->ticket();
        $this->service->backfillAndQueueCurrentStatuses();
        $first = $this->queue->getPendingEntries();
        self::$db->perform("CREATE TRIGGER reject_queue BEFORE INSERT ON repair_sync_queue FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected insert failure'");
        try {
            self::$db->perform("UPDATE ticket SET status='repariert'");
            $this->service->checkAndQueueStatusChange(1, 'in_reparatur');
            self::fail('Expected injected insert failure');
        } catch (\mysqli_sql_exception $e) {
            self::assertStringContainsString('injected insert failure', $e->getMessage());
        }
        self::assertSame($first, $this->queue->getPendingEntries());
    }

    public function testCronCannotBackfillBeforeMappingsAreUpgraded(): void
    {
        $this->ticket();
        $this->config->set('schema_version', '1.0.0');
        $this->service->backfillAndQueueCurrentStatuses();
        self::assertCount(0, $this->queue->getPendingEntries());
        self::assertNotSame('completed', $this->config->get('status_backfill_state'));
    }

    public function testWorkerSendsOnlyLatestPayloadWhileHoldingTicketLock(): void
    {
        $this->ticket();
        $this->config->set('wp_api_url', 'repairsynctest://wordpress');
        $this->legacyJob('in_progress');
        self::$db->perform("UPDATE ticket_repair_details SET wp_request_number = '202609080001'");
        self::$db->perform("UPDATE ticket SET status = 'repariert'");
        $this->service->checkAndQueueStatusChange(1, 'in_reparatur');
        $other = new RepairSyncQueueGateway(self::$secondDb);
        RepairHttpCapture::$requests = [];
        $acquired = null;
        RepairHttpCapture::$onRequest = static function () use ($other, &$acquired): void {
            $acquired = $other->lockTicket(1, 0);
            if ($acquired) {
                $other->unlockTicket(1);
            }
        };
        stream_wrapper_register('repairsynctest', RepairHttpCapture::class);
        try {
            $this->service->processQueue();
        } finally {
            stream_wrapper_unregister('repairsynctest');
        }
        self::assertCount(1, RepairHttpCapture::$requests);
        self::assertFalse($acquired);
        $request = RepairHttpCapture::$requests[0];
        self::assertSame('repairsynctest://wordpress/wp-json/p3d/v1/erp-sync/status', $request['url']);
        self::assertSame('POST', $request['options']['method']);
        self::assertStringContainsString('Authorization: Bearer test-only', $request['options']['header']);
        self::assertSame(['request_number' => '202609080001', 'status' => 'completed'], array_intersect_key(json_decode($request['options']['content'], true), array_flip(['request_number', 'status'])));
    }

    public function testSaveDeliversStatusSynchronouslyAndLeavesRetryToCron(): void
    {
        $this->ticket();
        self::$db->perform("UPDATE ticket_repair_details SET wp_request_number = '202609080001'");
        $this->config->set('wp_api_url', 'repairsynctest://wordpress');
        RepairHttpCapture::$requests = [];
        RepairHttpCapture::$onRequest = static function (): void {};
        stream_wrapper_register('repairsynctest', RepairHttpCapture::class);
        try {
            self::assertTrue($this->service->queueAndPushStatusChange(1));
        } finally {
            stream_wrapper_unregister('repairsynctest');
        }
        self::assertCount(1, RepairHttpCapture::$requests);
        $request = RepairHttpCapture::$requests[0];
        self::assertSame('repairsynctest://wordpress/wp-json/p3d/v1/erp-sync/status', $request['url']);
        self::assertSame(8, $request['options']['timeout']);
        self::assertSame(['request_number' => '202609080001', 'status' => 'in_progress'], array_intersect_key(json_decode($request['options']['content'], true), array_flip(['request_number', 'status'])));
        // Der Test-Wrapper liefert keine HTTP-Statuszeile -> Zustellung gilt als
        // fehlgeschlagen, der Eintrag bleibt fuer den Cron-Retry stehen.
        $row = self::$db->fetchRow('SELECT status, retry_count, next_retry_at FROM repair_sync_queue');
        self::assertSame('failed', $row['status']);
        self::assertSame(1, (int)$row['retry_count']);
        self::assertNotNull($row['next_retry_at']);
        self::assertSame(1, (int)self::$db->fetchValue("SELECT COUNT(*) FROM repair_sync_log WHERE direction = 'outbound' AND success = 0"));
        self::assertTrue($this->queue->lockTicket(1, 0));
        $this->queue->unlockTicket(1);
    }

    /** @return array<string, array{int, string, string}> */
    public static function missingRequestAnswers(): array
    {
        return [
            'deleted in WordPress' => [404, '{"code":"erp_request_missing","message":"Request not found","data":{"status":404}}', 'completed'],
            'route missing' => [404, '{"code":"rest_no_route","message":"No route","data":{"status":404}}', 'permanently_failed'],
            'html error page' => [404, '<html>erp_request_missing</html>', 'permanently_failed'],
            'code without 404' => [500, '{"code":"erp_request_missing"}', 'permanently_failed'],
        ];
    }

    /** @dataProvider missingRequestAnswers */
    public function testOnlyConfirmedMissingRequestEndsDelivery(int $code, string $body, string $expected): void
    {
        $this->ticket();
        self::$db->perform("UPDATE ticket_repair_details SET wp_request_number = '202609080001'");
        $router = tempnam(sys_get_temp_dir(), 'repair-wp-');
        file_put_contents($router, '<?php http_response_code(' . $code . '); echo ' . var_export($body, true) . ';');
        $port = random_int(20000, 40000);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && !($socket = @fsockopen('127.0.0.1', $port)); $i++) { usleep(100000); }
            fclose($socket);
            $this->config->set('wp_api_url', 'http://127.0.0.1:' . $port);
            $this->service->checkAndQueueStatusChange(1, 'neu');
            self::$db->perform('UPDATE repair_sync_queue SET max_retries = 1');
            $this->service->processQueue();
            putenv('REPAIR_EXCHANGE_ALLOW_LOCAL_HTTP=1');
            try {
                (new RepairExchangeTransport($this->config))->json('GET', 'manifest?request_number=202609080001');
                self::fail('Expected transport failure');
            } catch (\RuntimeException $error) {
                self::assertSame($expected === 'completed' ? 'WP_REQUEST_MISSING' : 'WP_EXCHANGE_HTTP_' . $code, $error->getMessage());
                self::assertSame($expected === 'completed', $error instanceof WpRequestMissingException);
            } finally {
                putenv('REPAIR_EXCHANGE_ALLOW_LOCAL_HTTP');
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($router);
        }
        self::assertSame($expected, self::$db->fetchValue('SELECT status FROM repair_sync_queue'));
        self::assertSame($code, (int)self::$db->fetchValue("SELECT http_code FROM repair_sync_log WHERE direction = 'outbound' AND success = 0"));
    }

    public function testSaveWithoutMappingQueuesNothingAndSendsNothing(): void
    {
        $this->ticket();
        self::$db->perform("UPDATE ticket_repair_details SET wp_request_number = '202609080001'");
        self::$db->perform("UPDATE ticket SET status = 'offen'");
        RepairHttpCapture::$requests = [];
        self::assertFalse($this->service->queueAndPushStatusChange(1));
        self::assertCount(0, RepairHttpCapture::$requests);
        self::assertSame(0, (int)self::$db->fetchValue('SELECT COUNT(*) FROM repair_sync_queue'));
    }
    public function testV2DecisionStatusesQueueOnlyNewKeysAndExplicitDecision(): void
    {
        $this->ticket();
        $this->service->backfillAndQueueCurrentStatuses();
        foreach (['freigegeben'=>'approved','re_freigabe'=>'approved','ind_freigabe'=>'approved',
            'kv_abgelehnt'=>'declined','re_abgelehnt'=>'declined','ind_abgelehnt'=>'declined'] as $slug=>$decision) {
            self::$db->perform('UPDATE ticket SET status=:status WHERE id=1', ['status'=>$slug]);
            self::assertTrue($this->service->checkAndQueueStatusChange(1, 'neu'));
            $pending = $this->queue->getPendingEntries();
            $payload = json_decode(end($pending)['payload'], true);
            self::assertSame($decision==='approved'?'in_progress':'completed', $payload['status']);
            self::assertSame($decision, $payload['service_details']['quote_decision']);
        }
    }
}

final class RepairHttpCapture
{
    public $context;
    public static array $requests = [];
    public static ?\Closure $onRequest = null;
    private bool $read = false;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        self::$requests[] = ['url' => $path, 'options' => stream_context_get_options($this->context)['http']];
        (self::$onRequest)();
        return true;
    }

    public function stream_read($count): string
    {
        if ($this->read) {
            return '';
        }
        $this->read = true;
        return '{}';
    }

    public function stream_eof(): bool { return $this->read; }
    public function stream_stat(): array { return []; }


}
