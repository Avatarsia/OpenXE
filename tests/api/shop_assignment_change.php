<?php

use Xentral\Components\WooCommerce\ShopAssignmentChange;
use Xentral\Components\WooCommerce\VisibilityManualActionRequired;
use Xentral\Components\WooCommerce\VisibilityQueue;

require __DIR__ . '/fixtures/shop_assignment.php';

$db = apiTestDatabase();
createTemporaryTables($db, SHOP_ASSIGNMENT_TABLES);

$setActive = static fn (int $id, int $active): callable => static function ($db) use ($id, $active): void {
    $db->perform('UPDATE artikel_onlineshops SET aktiv = :active WHERE id = :id', ['active' => $active, 'id' => $id]);
};
$change = static fn (int $article, array $shops, callable $mutate, array $removed = []): array
    => (new ShopAssignmentChange($db))->run($article, $shops, $mutate, $removed);

$cases = [
    'deactivate_queues_hide' => function () use ($db, $change, $setActive) {
        expectSame([2 => 'hide_queued'], $change(10, [2], $setActive(100, 0))['shops'], 'Outcome');
        expectSame('A-10', shopQueue($db, 2)[10]['sku'], 'SKU');
        expectSame(false, $db->inTransaction(), 'Own transaction is closed');
    },
    'foreign_number_is_used_as_sku' => function () use ($db, $change, $setActive) {
        $db->exec("INSERT INTO artikelnummer_fremdnummern (artikel, nummer, shopid, aktiv) VALUES (10, 'WC-10', 2, 1)");
        $change(10, [2], $setActive(100, 0));
        expectSame('WC-10', shopQueue($db, 2)[10]['sku'], 'SKU');
    },
    'delete_row_queues_hide' => function () use ($db, $change) {
        $result = $change(10, [2], static function ($db): string {
            $db->perform('DELETE FROM artikel_onlineshops WHERE id = :id', ['id' => 100]);
            return 'deleted';
        });
        expectSame(['result' => 'deleted', 'shops' => [2 => 'hide_queued']], $result, 'Result');
        expectSame([10], array_keys(shopQueue($db, 2)), 'Queue');
    },
    'reactivate_cancels_hide' => function () use ($db, $change, $setActive) {
        $change(10, [2], $setActive(100, 0));
        expectSame([2 => 'assigned'], $change(10, [2], $setActive(100, 1))['shops'], 'Outcome');
        expectSame([], shopQueue($db, 2), 'Queue');
        expectSame('', $db->fetchValue('SELECT last_article_hash FROM artikel_onlineshops WHERE id = 100'), 'Hash');
    },
    'second_run_is_unchanged' => function () use ($db, $change, $setActive) {
        $change(10, [2], $setActive(100, 0));
        $queued = shopQueue($db, 2);
        expectSame([2 => 'unchanged'], $change(10, [2], $setActive(100, 0))['shops'], 'Outcome');
        expectSame($queued, shopQueue($db, 2), 'Queue');
    },
    'explicit_removal_is_idempotent' => function () use ($db, $change, $setActive) {
        $change(10, [2], $setActive(100, 0), [2]);
        $queued = shopQueue($db, 2);
        expectSame([2 => 'hide_queued'], $change(10, [2], $setActive(100, 0), [2])['shops'], 'Outcome');
        expectSame($queued, shopQueue($db, 2), 'Queue');
    },
    'explicit_removal_heals_unqueued_row' => function () use ($db, $change, $setActive) {
        $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE id IN (100, 101)');
        expectSame([2 => 'hide_queued', 3 => 'unchanged'], $change(10, [2, 3], $setActive(100, 0), [2])['shops'], 'Outcome');
        expectSame('A-10', shopQueue($db, 2)[10]['sku'], 'Queue');
    },
    'explicit_removal_repeats_still_visible' => function () use ($change, $setActive) {
        $change(10, [3], $setActive(101, 0), [3]);
        expectSame([3 => 'still_visible'], $change(10, [3], $setActive(101, 0), [3])['shops'], 'Outcome');
    },
    'explicit_removal_with_another_active_row' => function () use ($db, $change, $setActive) {
        $db->exec("INSERT INTO artikel_onlineshops (id, artikel, shop, aktiv, pseudolager, lieferzeitmanuell, last_article_hash)
            VALUES (103, 10, 2, 1, '', '', '')");
        expectSame([2 => 'unchanged'], $change(10, [2], $setActive(100, 0), [2])['shops'], 'Outcome');
        expectSame([], shopQueue($db, 2), 'Queue');
    },
    'manual_action_is_reported' => function () use ($db, $change, $setActive) {
        $change(10, [2], $setActive(100, 0));
        (new VisibilityQueue($db, 2))->drain(static fn () => throw new VisibilityManualActionRequired('Bitte pruefen'));
        expectSame([2 => 'hide_manual'], $change(10, [2], $setActive(100, 0), [2])['shops'], 'Outcome');
    },
    'without_scheduled_sync' => function () use ($db, $change, $setActive) {
        foreach (['cronjobaktiv = 0', 'cronjobaktiv = 1, demomodus = 1', 'demomodus = 0, aktiv = 0'] as $set) {
            $db->exec("UPDATE shopexport SET $set WHERE id = 2");
            expectSame([2 => 'hide_waiting'], $change(10, [2], $setActive(100, 0), [2])['shops'], $set);
        }
        expectSame([10], array_keys(shopQueue($db, 2)), 'Queue');
    },
    'legacy_reference_is_cleared' => function () use ($db, $change, $setActive) {
        $db->exec('UPDATE artikel SET shop = 3, shop2 = 2 WHERE id = 10');
        expectSame([2 => 'hide_queued'], $change(10, [2], $setActive(100, 0))['shops'], 'Outcome');
        expectSame(['shop' => 3, 'shop2' => 0],
            array_map('intval', $db->fetchRow('SELECT shop, shop2 FROM artikel WHERE id = 10')), 'Legacy references');
    },
    'only_given_shop_changes' => function () use ($db, $change, $setActive) {
        $db->exec("UPDATE shopexport SET einstellungen_json = '{\"felder\":{\"visibilitySync\":\"1\"}}' WHERE id = 3");
        $change(10, [2], $setActive(100, 0));
        expectSame(1, assignmentActive($db, 101), 'Other assignment');
        expectSame([], shopQueue($db, 3), 'Other queue');
    },
    'without_visibility_sync' => function () use ($db, $change, $setActive) {
        $db->exec("INSERT INTO artikel_onlineshops (id, artikel, shop, aktiv, pseudolager, lieferzeitmanuell, last_article_hash)
            VALUES (103, 10, 4, 1, '', '', '')");
        expectSame([3 => 'still_visible'], $change(10, [3], $setActive(101, 0))['shops'], 'WooCommerce');
        expectSame([4 => 'still_visible'], $change(10, [4], $setActive(103, 0))['shops'], 'Other module');
        expectSame([], shopQueue($db, 3) + shopQueue($db, 4), 'Queues');
    },
    'empty_sku_rolls_back' => function () use ($db, $change, $setActive) {
        try {
            $change(12, [2], $setActive(102, 0));
        } catch (InvalidArgumentException) {
            expectSame(1, assignmentActive($db, 102), 'Assignment');
            expectSame(false, $db->inTransaction(), 'Transaction');
            return;
        }
        throw new RuntimeException('Missing SKU was accepted');
    },
    'joins_open_transaction' => function () use ($db, $change, $setActive) {
        $db->beginTransaction();
        $change(10, [2], $setActive(100, 0));
        expectSame(true, $db->inTransaction(), 'Transaction');
        $db->rollBack();
        expectSame(1, assignmentActive($db, 100), 'Rolled back by the caller');
    },
];

runApiTests(array_map(static fn (callable $test): callable => static function () use ($db, $test): void {
    resetShopAssignments($db);
    $test();
}, $cases));
