<?php

use Xentral\Components\Database\Exception\QueryFailureException;
use Xentral\Components\WooCommerce\CategoryCoupling;
use Xentral\Components\WooCommerce\ShopCategoryStore;

require __DIR__ . '/fixtures/category_coupling.php';

// Two connections need permanent tables, so this suite requires an empty disposable database.
$db = apiTestDatabase();
$other = apiTestDatabase();
createTables($db, COUPLING_TABLES);
foreach ([$db, $other] as $connection) {
    $connection->exec('SET SESSION innodb_lock_wait_timeout = 1');
}

/** Runs a hook before the next statement containing the given text. */
final class InterceptingDatabase
{
    public array $hooks = [];

    public function __construct(private object $database)
    {
    }

    public function before(string $statement, callable $hook, int $times = 1): void
    {
        $this->hooks[] = [$statement, $hook, $times];
    }

    public function __call(string $method, array $arguments): mixed
    {
        foreach ($this->hooks as $index => [$statement, $hook, $times]) {
            if ($times > 0 && str_contains((string) ($arguments[0] ?? ''), $statement)) {
                $this->hooks[$index][2]--;
                $hook();
            }
        }
        return $this->database->$method(...$arguments);
    }
}

/** Opens a transaction whose snapshot is older than everything written afterwards. */
$staleTransaction = static function () use ($db): void {
    $db->exec('SET SESSION innodb_snapshot_isolation = OFF');
    $db->beginTransaction();
    $db->fetchValue('SELECT COUNT(*) FROM artikelkategorien');
};
$transferDelete = 'DELETE FROM shopexport_artikeluebertragen';

runApiTests([
    'concurrent_shop_changes_survive_an_old_snapshot' => function () use ($db, $other, $staleTransaction) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $staleTransaction();
        $otherStore = new ShopCategoryStore($other, 2);
        $otherStore->assign(100, [$nodes['druckkopf'], $nodes['sonstiges']]);
        $otherStore->setFilters(100, [15, 81]);
        assignErp($db, 100, 37);
        expectSame(true, $coupling->reconcileArticle(100), 'Changed');
        $db->commit();
        expectSame([$nodes['druckkopf'], $nodes['sonstiges'], $nodes['achsen']], $store->categoriesOf(100), 'Categories');
        expectSame([15, 37, 81], $store->filtersOf(100), 'Filters');
    },
    'concurrent_erp_changes_are_seen_by_an_old_snapshot' => function () use ($db, $other, $staleTransaction) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $staleTransaction();
        assignErp($other, 104, 37);
        $other->exec('UPDATE artikelkategorien SET parent = 20 WHERE id = 37');
        expectSame(true, $coupling->reconcileArticle(104), 'Changed');
        $db->commit();
        expectSame([[$nodes['druckkopf']], [37]], [$store->categoriesOf(104), $store->filtersOf(104)], 'Article');
    },
    'concurrent_link_is_seen_by_an_old_snapshot' => function () use ($db, $other, $staleTransaction) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $staleTransaction();
        $node = (new ShopCategoryStore($other, 2))->create('Neu');
        (new CategoryCoupling($other, 2))->link(36, $node, true);
        assignErp($db, 102, 22);
        expectSame(true, $coupling->reconcileArticle(102), 'Changed');
        $coupling->unlink(36);
        $db->commit();
        $coupling->reconcile();
        expectSame([$node, $nodes['druckkopf']], $store->categoriesOf(102), 'Article');
    },
    'own_transaction_is_repeated_once' => function () use ($db, $other, $transferDelete) {
        $db->exec('SET SESSION innodb_snapshot_isolation = ON');
        [, $store, $nodes] = coupledShop($db);
        $proxy = new InterceptingDatabase($db);
        $coupling = new CategoryCoupling($proxy, 2);
        assignErp($db, 100, 37);
        $proxy->before($transferDelete, static fn () => $other->exec('INSERT INTO shopexport_artikeluebertragen (shop, artikel) VALUES (3, 999)'));
        $result = $coupling->reconcile();
        expectSame([1, []], [$result['artikel'], $result['fehler']], 'Record changed');
        expectSame([$nodes['druckkopf'], $nodes['achsen']], $store->categoriesOf(100), 'Article');

        $errors = [];
        foreach ([1020, 1205, 1213] as $code) {
            $errors["raw $code"] = new mysqli_sql_exception('Test', $code);
            $errors["wrapped $code"] = new QueryFailureException('Test', $code);
            $errors["nested $code"] = new RuntimeException('Test', 0, new mysqli_sql_exception('Test', $code));
        }
        $other->exec('DELETE FROM shopexport_artikeluebertragen');
        foreach ($errors as $name => $error) {
            $db->exec('DELETE FROM shopexport_artikeluebertragen');
            $proxy->hooks = [];
            $proxy->before($transferDelete, static fn () => throw $error);
            expectSame(true, $coupling->queueTransfer(100), $name);
            expectSame([100], transfers($db), "$name, transfers");
            $proxy->hooks = [];
            $proxy->before($transferDelete, static fn () => throw $error, 3);
            try {
                $coupling->queueTransfer(100);
                throw new LogicException("$name must fail the second time");
            } catch (RuntimeException $caught) {
                expectSame($error, $caught, "$name twice");
            }
            expectSame(1, $proxy->hooks[0][2], "$name, attempts");
            expectSame(false, $db->inTransaction(), "$name, closed");
        }
    },
    'other_errors_and_joined_transactions_are_not_repeated' => function () use ($db, $transferDelete) {
        coupledShop($db);
        $proxy = new InterceptingDatabase($db);
        $coupling = new CategoryCoupling($proxy, 2);
        foreach ([[new QueryFailureException('Test', 1064), false], [new QueryFailureException('Test', 1213), true]] as [$error, $joined]) {
            $proxy->hooks = [];
            $proxy->before($transferDelete, static fn () => throw $error, 2);
            if ($joined) {
                $db->beginTransaction();
            }
            try {
                $coupling->queueTransfer(100);
                throw new LogicException('Missing error');
            } catch (QueryFailureException $caught) {
                expectSame($error, $caught, 'Error');
            }
            expectSame(1, $proxy->hooks[0][2], 'Attempts');
            expectSame($joined, $db->inTransaction(), 'The caller keeps its transaction');
        }
        $db->rollBack();
    },
]);
