<?php

use Xentral\Modules\Api\Exception\BadRequestException;
use Xentral\Modules\Api\Exception\InvalidArgumentException;
use Xentral\Modules\Api\Resource\ArticleOnlineShopResource;
use Xentral\Modules\Api\Resource\ArticleTreeArticleResource;
use Xentral\Modules\Api\Resource\OnlineShopResource;
use Xentral\Modules\Api\Validator\Rule\DbValueRule;
use Xentral\Modules\Api\Validator\Rule\NotPresentRule;
use Xentral\Modules\Api\Validator\Validator;

require __DIR__ . '/fixtures/shop_assignment.php';

$db = apiTestDatabase();
$db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
createTemporaryTables($db, [...SHOP_ASSIGNMENT_TABLES, 'artikelbaum_artikel']);
$db->exec('CREATE TEMPORARY TABLE artikelkategorien (
    id INT PRIMARY KEY, bezeichnung VARCHAR(64), parent INT, projekt INT, geloescht INT
)');
$db->exec('CREATE TEMPORARY TABLE api_mapping (id_int INT, tabelle VARCHAR(64))');
$db->exec("INSERT INTO artikelkategorien VALUES (5, 'Test', 0, 0, 0)");

$validator = new Validator();
$validator->addValidator('db_value', new DbValueRule($db));
$validator->addValidator('not_present', new NotPresentRule());
$tree = new ArticleTreeArticleResource($db, $validator);
$shops = new ArticleOnlineShopResource($db, $validator);
$shopList = new OnlineShopResource($db, $validator);

$transfers = static fn (): array => array_map(
    static fn (array $row): array => array_map('intval', $row),
    $db->fetchAll('SELECT shop, artikel FROM shopexport_artikeluebertragen ORDER BY id')
);
$expectBadRequest = static function (callable $write, string $message): void {
    try {
        $write();
    } catch (BadRequestException $exception) {
        expectSame(400, $exception->getStatusCode(), 'Status');
        expectSame(true, str_contains($exception->getMessage(), $message), 'Message ' . $exception->getMessage());
        return;
    }
    throw new RuntimeException('Write was accepted');
};

$tests = [
    'empty category include' => function () use ($tree) {
        expectSame([], $tree->getList([], [], [], ['kategorie'])->getData(), 'Empty list');
    },
    'unknown include on empty page' => function () use ($tree) {
        try {
            $tree->getList([], [], [], ['kategorie', 'unknown']);
        } catch (InvalidArgumentException $exception) {
            expectSame(400, $exception->getStatusCode(), 'Unknown include status');
            return;
        }
        throw new RuntimeException('Unknown include was accepted');
    },
    'category assignment writes and populated include' => function () use ($tree) {
        $input = ['artikel' => 123, 'kategorie' => 5, 'haupt' => 1];
        $extra = ['storage_cache' => 123, 'unknown' => 'ignored'];
        $created = $tree->insert($input + $extra)->getData();
        expectSame(1, (int)$created['haupt'], 'Created main assignment');
        $input['haupt'] = 0;
        $updated = $tree->edit($created['id'], $input + $extra)->getData();
        expectSame(0, (int)$updated['haupt'], 'Updated main assignment');
        $rows = $tree->getList([], [], [], ['kategorie'])->getData();
        expectSame('Test', $rows[0]['kategorie']['bezeichnung'], 'Expanded category');
        expectSame([], $tree->getList([], [], [], ['kategorie'], 2, 1)->getData(), 'Empty later page');
    },
    'minimal shop assignment gets strict-mode defaults' => function () use ($db, $shops) {
        $row = $shops->insert(['artikel' => 123, 'shop' => 2])->getData();
        expectSame('', $row['pseudolager'], 'Stock default');
        expectSame('', $row['lieferzeitmanuell'], 'Delivery time default');
        expectSame('', $db->fetchValue(
            'SELECT last_article_hash FROM artikel_onlineshops WHERE id = :id', ['id' => $row['id']]
        ), 'Internal hash default');
    },
    'shop assignment writes accept only public fields' => function () use ($db, $shops) {
        $input = ['artikel' => 123, 'shop' => 2];
        $extra = ['last_article_hash' => 'from-client', 'storage_cache' => 99, 'unknown' => 1];
        $created = $shops->insert($input + [
            'pseudolager' => '7', 'lieferzeitmanuell' => '2 Tage',
        ] + $extra)->getData();
        expectSame('7', $created['pseudolager'], 'Explicit stock on insert');
        expectSame('2 Tage', $created['lieferzeitmanuell'], 'Explicit delivery time on insert');
        $id = ['id' => $created['id']];
        $internal = 'SELECT last_article_hash, storage_cache FROM artikel_onlineshops WHERE id = :id';
        expectSame(['last_article_hash' => '', 'storage_cache' => null], $db->fetchRow($internal, $id),
            'Internal fields after insert');
        $db->perform("UPDATE artikel_onlineshops SET last_article_hash = 'existing' WHERE id = :id", $id);
        $updated = $shops->edit($created['id'], $input + ['lieferzeitmanuell' => '3 Tage'] + $extra)->getData();
        expectSame('7', $updated['pseudolager'], 'Omitted stock preserved on update');
        expectSame('3 Tage', $updated['lieferzeitmanuell'], 'Updated delivery time');
        expectSame(['last_article_hash' => 'existing', 'storage_cache' => null], $db->fetchRow($internal, $id),
            'Internal fields after update');
    },
    'put_aktiv_0_hides' => function () use ($db, $shops) {
        $data = $shops->edit(100, ['artikel' => 10, 'shop' => 2, 'aktiv' => 0])->getData();
        expectSame('hide_queued', $data['shop_sync'], 'Sync');
        expectSame(0, (int)$data['aktiv'], 'Returned row');
        expectSame('A-10', shopQueue($db, 2)[10]['sku'], 'Queue');
    },
    'delete_hides' => function () use ($db, $shops) {
        expectSame(['id' => 100, 'shop_sync' => 'hide_queued'], $shops->delete(100)->getData(), 'Result');
        expectSame(false, $db->fetchValue('SELECT id FROM artikel_onlineshops WHERE id = 100'), 'Row');
        expectSame([10], array_keys(shopQueue($db, 2)), 'Queue');
    },
    'repeated_removal_heals_unqueued_row' => function () use ($db, $shops) {
        $input = ['artikel' => 10, 'shop' => 2, 'aktiv' => 0];
        foreach ([
            fn () => $shops->edit(100, $input),
            fn () => $shops->insert($input),
            fn () => $shops->delete(100),
        ] as $write) {
            $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE id = 100');
            $db->exec('DELETE FROM konfiguration');
            expectSame('hide_queued', $write()->getData()['shop_sync'], 'Sync');
            expectSame([10], array_keys(shopQueue($db, 2)), 'Queue');
        }
    },
    'put_other_field_never_hides' => function () use ($db, $shops) {
        $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE id = 100');
        $data = $shops->edit(100, ['artikel' => 10, 'shop' => 2, 'pseudolager' => '7'])->getData();
        expectSame(['unchanged', []], [$data['shop_sync'], shopQueue($db, 2)], 'Sync and queue');
    },
    'post_reports_disabled_export' => function () use ($db, $shops, $transfers) {
        $db->exec('DELETE FROM artikel_onlineshops WHERE id = 100');
        $db->exec('UPDATE shopexport SET artikelexport = 0 WHERE id = 2');
        $data = $shops->insert(['artikel' => 10, 'shop' => 2, 'aktiv' => 1])->getData();
        expectSame('transfer_waiting', $data['shop_sync'], 'Sync');
        expectSame([['shop' => 2, 'artikel' => 10]], $transfers(), 'Transfers');
    },
    'post_assigns_and_queues_transfer' => function () use ($db, $shops, $transfers) {
        $input = ['artikel' => 10, 'shop' => 2, 'aktiv' => 1];
        $shops->delete(100);
        $created = $shops->insert($input)->getData();
        expectSame('transfer_queued', $created['shop_sync'], 'Sync');
        expectSame([], shopQueue($db, 2), 'Queue');
        expectSame([['shop' => 2, 'artikel' => 10]], $transfers(), 'Transfers');
        // An existing transfer is neither duplicated nor left behind after the next removal.
        $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE artikel = 10 AND shop = 2');
        $shops->edit($created['id'], $input);
        expectSame([['shop' => 2, 'artikel' => 10]], $transfers(), 'Transfers after another assignment');
        $shops->edit($created['id'], ['aktiv' => 0] + $input);
        expectSame([], $transfers(), 'Transfers after removal');
    },
    'put_other_field_is_unchanged' => function () use ($db, $shops, $transfers) {
        $data = $shops->edit(100, ['artikel' => 10, 'shop' => 2, 'pseudolager' => '7'])->getData();
        expectSame(['7', 'unchanged'], [$data['pseudolager'], $data['shop_sync']], 'Result');
        expectSame([[], []], [shopQueue($db, 2), $transfers()], 'Queues');
    },
    'put_moves_shop' => function () use ($db, $shops, $transfers) {
        $db->exec('DELETE FROM artikel_onlineshops WHERE id = 101');
        $data = $shops->edit(100, ['artikel' => 10, 'shop' => 3])->getData();
        expectSame('transfer_queued', $data['shop_sync'], 'Sync of the new shop');
        expectSame([10], array_keys(shopQueue($db, 2)), 'Old shop');
        expectSame([['shop' => 3, 'artikel' => 10]], $transfers(), 'New shop');
    },
    'post_aktiv_0_clears_legacy_only' => function () use ($db, $shops) {
        $db->exec('DELETE FROM artikel_onlineshops WHERE id = 100');
        $db->exec('UPDATE artikel SET shop = 2 WHERE id = 10');
        $data = $shops->insert(['artikel' => 10, 'shop' => 2, 'aktiv' => 0])->getData();
        expectSame('hide_queued', $data['shop_sync'], 'Sync');
        expectSame(0, (int)$db->fetchValue('SELECT shop FROM artikel WHERE id = 10'), 'Legacy reference');
    },
    'variant_is_rejected' => function () use ($db, $shops, $expectBadRequest) {
        $db->exec("INSERT INTO artikel_onlineshops (id, artikel, shop, aktiv, pseudolager, lieferzeitmanuell, last_article_hash)
            VALUES (110, 11, 2, 1, '', '', '')");
        $input = ['artikel' => 11, 'shop' => 2, 'aktiv' => 0];
        $expectBadRequest(fn () => $shops->insert($input), 'Hauptartikel A-10');
        $expectBadRequest(fn () => $shops->edit(110, $input), 'Hauptartikel A-10');
        $expectBadRequest(fn () => $shops->delete(110), 'Hauptartikel A-10');
        expectSame([1, 1], [assignmentActive($db, 110), assignmentActive($db, 100)], 'Rows');
    },
    'put_other_article_is_rejected' => function () use ($db, $shops, $expectBadRequest) {
        $expectBadRequest(fn () => $shops->edit(100, ['artikel' => 12, 'shop' => 2, 'aktiv' => 0]), 'Artikel');
        expectSame(1, assignmentActive($db, 100), 'Row');
    },
    'failed_queue_keeps_assignment' => function () use ($db, $shops) {
        foreach ([
            fn () => $shops->edit(102, ['artikel' => 12, 'shop' => 2, 'aktiv' => 0]),
            fn () => $shops->delete(102),
        ] as $write) {
            $failed = false;
            try {
                $write();
            } catch (BadRequestException $exception) {
                $failed = str_contains($exception->getMessage(), 'SKU');
            }
            expectSame([true, 1], [$failed, assignmentActive($db, 102)], 'Failure and row');
        }
    },
    'shop_list_is_minimal' => function () use ($db, $shopList) {
        $db->exec('UPDATE shopexport SET artikelexport = 0 WHERE id = 3');
        $rows = array_map(static fn (array $row): array => ['id' => (int)$row['id'], 'aktiv' => (int)$row['aktiv']] + $row,
            $shopList->getList()->getData());
        expectSame([
            ['id' => 2, 'aktiv' => 1, 'bezeichnung' => 'Woocommerce', 'modulename' => 'shopimporter_woocommerce',
                'ausblenden_aktiv' => 1, 'abgleich_aktiv' => 1, 'export_aktiv' => 1],
            ['id' => 3, 'aktiv' => 1, 'bezeichnung' => 'B2B', 'modulename' => 'shopimporter_woocommerce',
                'ausblenden_aktiv' => 0, 'abgleich_aktiv' => 1, 'export_aktiv' => 0],
            ['id' => 4, 'aktiv' => 0, 'bezeichnung' => 'Shopware', 'modulename' => 'shopimporter_shopware6',
                'ausblenden_aktiv' => 0, 'abgleich_aktiv' => 0, 'export_aktiv' => 1],
        ], $rows, 'Shops');
    },
    'shop_list_ignores_filters' => function () use ($shopList) {
        $filter = [['property' => 's.passwort', 'expression' => 'eq', 'value' => 'falsch']];
        expectSame(3, count($shopList->getList($filter, ['s.passwort' => 'ASC'], ['s.passwort'])->getData()), 'Shops');
        expectSame(false, isset($shopList->getList([], [], ['s.passwort'])->getData()[0]['passwort']), 'Columns');
    },
];

runApiTests(array_map(static fn (callable $test): callable => static function () use ($db, $test): void {
    resetShopAssignments($db);
    $db->exec("SET SESSION sql_mode = ''");
    $db->exec("INSERT INTO artikel (id, nummer, name_de) VALUES (123, 'A-123', 'Test')");
    $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
    $test();
}, $tests));
