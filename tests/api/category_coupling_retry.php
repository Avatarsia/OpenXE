<?php

use Xentral\Components\Http\Session\Session;
use Xentral\Components\WooCommerce\AssignmentPage;
use Xentral\Components\WooCommerce\CategoryCoupling;
use Xentral\Components\WooCommerce\ShopCategoryStore;

require __DIR__ . '/fixtures/category_coupling.php';
require dirname(__DIR__) . '/woocommerce/bootstrap.php';
require dirname(__DIR__) . '/woocommerce/fixtures/product-filter.php';

$db = apiTestDatabase();
createTemporaryTables($db, COUPLING_TABLES);

/** Records statements and optionally fails one. */
final class RecordingDatabase
{
    public array $statements = [];
    public string $failing = '';

    public function __construct(private object $database)
    {
    }

    public function __call(string $method, array $arguments): mixed
    {
        if (isset($arguments[0])) {
            $this->statements[] = $arguments[0];
            if ($this->failing !== '' && str_contains($arguments[0], $this->failing)) {
                throw new RuntimeException('Statement failed');
            }
        }
        return $this->database->$method(...$arguments);
    }
}

function assignmentApp(object $db): object
{
    return (object) [
        'Container' => new class($db) {
            public function __construct(private object $db) {}
            public function get(string $name): object
            {
                return $name === 'Database' ? $this->db : new class extends Session {
                    public function isCsrfTokenValid($tokenKey, $tokenValue, $remove = false) { return $tokenValue === 'token'; }
                };
            }
        },
        'erp' => new class {
            public function RechteVorhanden(string $module, string $action): bool { return true; }
            public function UserProjektRecht(int $project): bool { return true; }
        },
    ];
}

$connector = static function (object $database, bool $coupling = true): Shopimporter_Woocommerce {
    $connector = filterConnectorFor($database, [filterArticle(100)], $coupling);
    $connector->shopid = 2;
    return $connector;
};
$pending = static fn (): array => json_decode(
    $db->fetchValue("SELECT wert FROM konfiguration WHERE name = 'woocommerce_category_export_invalidation_2'") ?: '{}', true
);
$expire = static function () use ($db, $pending): void {
    $state = $pending();
    $state['articles'] = array_map(static fn (): int => time() - 1, $state['articles']);
    $db->perform("UPDATE konfiguration SET wert = :wert WHERE name = 'woocommerce_category_export_invalidation_2'",
        ['wert' => json_encode($state)]);
};

runApiTests([
    'failed_filter_step_is_retried_once_per_deadline' => function () use ($db, $connector, $expire) {
        [, $store] = coupledShop($db);
        $store->setFilters(100, [15]);
        $shop = $connector($db);
        foreach ([1, 2, 3] as $attempt) {
            $shop->client->failures = ['GET products/attributes' => 503];
            $result = $shop->ImportSendList()[0];
            expectSame([100, true, true], [$result->articleId, $result->success, $result->categoryAssignmentDeferred], "Export $attempt");
            // Remote::sendlist() records the retry and the cron job deletes the transfer row.
            $store->markArticleExportInvalidationPending(100);
            $db->exec('DELETE FROM shopexport_artikeluebertragen');

            $shop->ImportGetAuftraegeAnzahl();
            expectSame([], transfers($db), "Before the deadline $attempt");
            $expire();
            $shop->ImportGetAuftraegeAnzahl();
            $shop->ImportGetAuftraegeAnzahl();
            expectSame([100], transfers($db), "After the deadline $attempt");
            expectSame('', articleHash($db, 100), "Hash $attempt");
            expectSame(false, $store->hasPendingExportInvalidations(), "Done $attempt");
        }
        $db->exec('DELETE FROM shopexport_artikeluebertragen');
        $shop->ImportGetAuftraegeAnzahl();
        expectSame([], transfers($db), 'No further attempt without a new failure');
    },
    'tree_change_queues_only_affected_assigned_articles' => function () use ($db, $connector) {
        [, $store, $nodes] = coupledShop($db);
        $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE artikel = 101');
        $db->beginTransaction();
        $store->markExportInvalidationPending($nodes['druckkopf']);
        $db->commit();
        $store->markArticleExportInvalidationPending(102);
        $connector($db)->ImportGetAuftraegeAnzahl();
        expectSame([100, 103], transfers($db), 'Transfers');
        expectSame(['', '', 'hash', ''], array_map(static fn (int $id): string => articleHash($db, $id), [100, 101, 102, 103]), 'Hashes');
        expectSame(true, $store->hasPendingExportInvalidations(), 'Waiting article');
    },
    'switched_off_coupling_queues_nothing_and_adds_no_query' => function () use ($db, $connector, $expire) {
        [, $store] = coupledShop($db);
        $store->markArticleExportInvalidationPending(100);
        $expire();
        $database = new RecordingDatabase($db);
        expectSame(2, $connector($database, false)->ImportGetAuftraegeAnzahl(), 'Orders');
        expectSame([[], '', false], [transfers($db), articleHash($db, 100), $store->hasPendingExportInvalidations()], 'Result');
        // Invalidation, pending tree sync and the order import's own queries, as without the coupling feature.
        expectSame(['SELECT', 'UPDATE', 'SELECT', 'DELETE', 'SELECT', 'SELECT', 'SELECT', 'SELECT'],
            array_map(static fn (string $sql): string => strtok($sql, ' '), $database->statements), 'Statements');
        expectSame([], preg_grep('/shopexport|artikelkategorien|FROM artikel .*FOR UPDATE/', $database->statements), 'Coupling');
    },
    'failed_queueing_keeps_every_article_pending_and_the_order_import_running' => function () use ($db, $connector, $expire, $pending) {
        [, $store] = coupledShop($db);
        $store->markArticleExportInvalidationPending(100);
        $store->markArticleExportInvalidationPending(102);
        $expire();
        $before = $pending();
        $database = new RecordingDatabase($db);
        $database->failing = 'INSERT INTO shopexport_artikeluebertragen';
        $shop = $connector($database);
        expectSame(2, $shop->ImportGetAuftraegeAnzahl(), 'Orders');
        expectSame(1, count($shop->logger->errors), 'Logged');
        expectSame([[], 'hash', $before, false], [transfers($db), articleHash($db, 100), $pending(), $db->inTransaction()], 'Rolled back');
        $database->failing = '';
        $shop->ImportGetAuftraegeAnzahl();
        expectSame([[100, 102], false], [transfers($db), $store->hasPendingExportInvalidations()], 'Next run');
    },
    'category_edit_in_the_assignment_page_keeps_the_retry' => function () use ($db, $expire) {
        foreach ([true, false] as $enabled) {
            $nodes = $enabled ? coupledShop($db)[2] : resetCoupling($db);
            $store = new ShopCategoryStore($db, 2);
            $store->markArticleExportInvalidationPending(102);
            $expire();
            $page = new AssignmentPage(assignmentApp($db));
            $result = $page->handle('cat_rename', ['shop' => 2, 'category' => $nodes['druckkopf'], 'name' => 'Neu', 'csrf_token' => 'token']);
            expectSame([true, null], [$result['ok'], $result['error']], 'Renamed');
            expectSame([$enabled ? [100, 101, 102, 103] : [], '', false],
                [transfers($db), articleHash($db, 102), $store->hasPendingExportInvalidations()], $enabled ? 'On' : 'Off');
        }
    },
    'renewed_deadline_discards_the_transfer' => function () use ($db, $expire, $pending) {
        [$coupling, $store] = coupledShop($db);
        $store->markArticleExportInvalidationPending(100);
        $expire();
        $before = $pending();
        $store->drainExportInvalidations(static function (int $id) use ($db, $coupling): void {
            $coupling->queueTransfer($id);
            // Stands for an export that fails again in the meantime.
            $db->exec("UPDATE konfiguration SET wert = '{\"articles\":{\"100\":9999999999}}' WHERE name = 'woocommerce_category_export_invalidation_2'");
        });
        expectSame([[], 'hash', $before], [transfers($db), articleHash($db, 100), $pending()], 'Rolled back');
    },
]);
