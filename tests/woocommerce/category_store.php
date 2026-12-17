<?php
// SPDX-License-Identifier: AGPL-3.0-only
require __DIR__ . '/bootstrap.php';

use Xentral\Components\WooCommerce\ShopCategoryStore;

require __DIR__ . '/fixtures/category-store.php';

/** @return array{ShopCategoryStore,int,int} Store with "Ersatzteile" (123) > "Duesen" (124), both bound to WooCommerce. */
function storeWithSyncedChild(CategoryStoreDatabase $db): array
{
    $store = new ShopCategoryStore($db, 5);
    $parent = $store->create('Ersatzteile');
    $child = $store->create('Duesen', $parent);
    $store->setWcId($parent, 123, 'ersatzteile');
    $store->setWcId($child, 124, 'duesen');
    return [$store, $parent, $child];
}

function rejectsInvalid(callable $call): void
{
    try {
        $call();
    } catch (InvalidArgumentException $error) {
        return;
    }
    throw new LogicException('Invalid argument accepted.');
}

runTests([
    'create_rename_keeps_slug' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $name = "  \u{00c4} \u{00d6}-\u{00dc} Stra\u{00df}e!! \u{1f4e6}";
        same([], $store->tree());
        same(1, $store->create($name));
        same(2, $store->create($name));
        same(3, $store->create('ae oe ue strasse'));
        $store->rename(1, 'New name');
        $tree = $store->tree();
        same(['ae-oe-ue-strasse', 'ae-oe-ue-strasse-2', 'ae-oe-ue-strasse-3'], array_column($tree, 'slug'));
        same(['New name', $name, 'ae oe ue strasse'], array_column($tree, 'name'));
        $store->setWcId(1, 72, 'existing-woo-slug');
        $store->rename(1, 'Imported');
        same(72, $store->tree()[0]['wcId']);
        same('existing-woo-slug', $store->tree()[0]['slug']);
        check(str_contains($db->config['woocommerce_category_tree_5'], '\ud83d\udce6'));
        same([], (new ShopCategoryStore($db, 50))->tree());
    },
    'move_rejects_cycle' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $root = $store->create('Root');
        $child = $store->create('Child', $root);
        $grandchild = $store->create('Grandchild', $child);
        $before = $db->config;
        foreach ([$root, $grandchild] as $parent) {
            try {
                $store->move($root, $parent, 0);
                throw new LogicException('Cycle accepted.');
            } catch (InvalidArgumentException $error) {
                same($before, $db->config);
            }
        }
        $store->move($grandchild, $root, -1);
        same([$grandchild, $child], array_column($store->tree()[0]['children'], 'id'));
        $store->move($child, 0, -1);
        same([$child, $root], array_column($store->tree(), 'id'));
    },
    'delete_only_empty' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $root = $store->create('Root');
        $child = $store->create('Child', $root);
        $store->assign(12, [$child]);
        foreach ([$root, $child] as $id) {
            try {
                $store->delete($id);
                throw new LogicException('Non-empty category deleted.');
            } catch (RuntimeException $error) {
                same("Kategorie ist nicht leer.", $error->getMessage());
            }
        }
        $store->assign(12, []);
        $store->delete($child);
        $store->delete($root);
        same([], $store->tree());
        same('{"nextId":3,"nodes":{}}', $db->config['woocommerce_category_tree_5']);
        same(3, $store->create('Recreated'));
    },
    'assign_multiple_categories' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $a = $store->create('First');
        $b = $store->create('Second');
        $other = new ShopCategoryStore($db, 50);
        $other->assign(12, [$other->create('Other shop')]);
        $store->assign(12, [(string) $a, $b, $a]);
        $store->assign(10, [$a]);
        $store->setOnRequest(13, true);
        same([$a, $b], $store->categoriesOf(12));
        same([10, 12], $store->articlesIn($a));
        same([12], $store->articlesIn($b));
        same([13, 9], $store->articlesWithoutCategory([13, 12, 9, 10]));
        try {
            $store->assign(12, [99]);
            throw new LogicException('Unknown category assigned.');
        } catch (InvalidArgumentException $error) {
            same([$a, $b], $store->categoriesOf(12));
        }
        $store->assign(12, []);
        same([], $store->articlesIn($b));
        same([$a], $other->categoriesOf(12));
    },
    'on_request_flag_roundtrip' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        same(false, $store->isOnRequest(9));
        same([], $db->config);
        $db->config['woocommerce_article_5_9'] = '{"onRequest":true}';
        same(true, $store->isOnRequest(9));
        same([], $store->categoriesOf(9));
        $category = $store->create('First');
        $store->assign(9, [$category]);
        same(true, $store->isOnRequest(9));
        $store->setOnRequest(9, false);
        same(false, $store->isOnRequest(9));
        same([$category], $store->categoriesOf(9));
        $store->setOnRequest(10, true);
        same(['categories' => [], 'onRequest' => true], json_decode($db->config['woocommerce_article_5_10'], true));
    },
    'bound_slug_cannot_change' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $id = $store->create('Original');
        $store->setWcId($id, 72, 'imported');
        $store->setWcId($id, 72, 'imported');
        try {
            $store->setWcId($id, 72, 'changed');
            check(false, 'changing a bound slug must fail');
        } catch (InvalidArgumentException $error) {
            same('imported', $store->tree()[0]['slug']);
        }
    },
    'config_limit_is_exclusive' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $store->create('Lock');
        $db->beginTransaction();
        $db->fetchValue('SELECT wert FROM konfiguration WHERE name = :name FOR UPDATE', ['name' => 'woocommerce_category_tree_5']);
        $write = (new ReflectionClass($store))->getMethod('writeConfig');
        $write->setAccessible(true);
        $payload = static fn (int $bytes): array => ['x' => str_repeat('a', $bytes - strlen('{"x":""}'))];
        $write->invoke($store, 'woocommerce_category_tree_5', $payload(64999));
        try {
            $write->invoke($store, 'woocommerce_category_tree_5', $payload(65000));
            check(false, '65000 bytes must be rejected');
        } catch (LengthException $error) {
            check(true);
        }
    },
    'tree_json_stays_below_limit' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        for ($i = 1; $i <= 500; $i++) {
            same($i, $store->create('Category ' . $i));
        }
        $json = $db->config['woocommerce_category_tree_5'];
        check(strlen($json) < 65000);
        same(500, count($store->tree()));
        try {
            $store->create(str_repeat("\u{1f4e6}", 6000));
            throw new LogicException('Oversize tree written.');
        } catch (LengthException $error) {
            same($json, $db->config['woocommerce_category_tree_5']);
        }
        same(false, $db->inTransaction());
        same(501, $store->create('After rejection'));
    },
    'coupling_fields_survive_store_writes' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        same(['main' => [], 'filter' => []], $store->couplingState(12));
        same([], $store->filtersOf(12));
        $store->setCouplingState(12, [3, '1', 3], ['15']);
        $store->setFilters(12, [15]);
        $store->setFilters(13, [22, 15, 22]);
        // The initial import requires an empty tree, so it runs before any local category exists.
        $store->importCategories([
            71 => ['name' => 'Root', 'parent' => 0, 'sort' => 0, 'slug' => 'root'],
        ], [12 => [71]]);
        $root = $store->tree()[0]['id'];
        $expectFields = static function () use ($store): void {
            same(['main' => [1, 3], 'filter' => [15]], $store->couplingState(12));
            same([15], $store->filtersOf(12));
        };
        $expectFields();
        same([$root], $store->categoriesOf(12));
        $second = $store->create('Second');
        $store->assign(12, [$second, $root]);
        $store->setOnRequest(12, true);
        $expectFields();
        $store->setCouplingState(12, [1, 3], [15]);
        $store->setFilters(12, [15]);
        same([$second, $root], $store->categoriesOf(12));
        same(true, $store->isOnRequest(12));
        same([12, 13], $store->articlesWithFilter(15));
        same([13], $store->articlesWithFilter(22));
        same([], $store->articlesWithFilter(1));
        $store->setCouplingState(12, [], []);
        $store->setFilters(12, []);
        same(['main' => [], 'filter' => []], $store->couplingState(12));
        same([], $store->filtersOf(12));
        $before = $db->config;
        foreach (['x', 1.5, 0, -1, null] as $invalid) {
            rejectsInvalid(static fn () => $store->setFilters(12, [$invalid]));
            rejectsInvalid(static fn () => $store->setCouplingState(12, [$invalid], []));
        }
        same($before, $db->config);
    },
    'locked_coupling_read_requires_transaction' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $store->create('Root');
        $initial = $db->config;
        try {
            $store->couplingState(12, true);
            throw new LogicException('Lock without transaction accepted.');
        } catch (RuntimeException $error) {
            same('Eine Transaktion ist fuer den Sperrzugriff erforderlich.', $error->getMessage());
        }
        $db->beginTransaction();
        same(['main' => [], 'filter' => []], $store->couplingState(12, true));
        $store->setCouplingState(12, [1], [15]);
        $store->setFilters(12, [15]);
        check($db->inTransaction(), 'The outer transaction must stay open.');
        same(['main' => [1], 'filter' => [15]], $store->couplingState(12, true));
        $db->rollBack();
        same($initial, $db->config);
    },
    'article_rows_are_materialized_before_locking' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $store->setCouplingState(12, [1], [15]);
        $store->setFilters(13, [15]);
        $db->beginTransaction();
        $store->couplingState(14, true);
        $db->commit();
        same([], $db->gapLocks);
        same(['main' => [1], 'filter' => [15]], $store->couplingState(12));
        same([15], $store->filtersOf(13));
    },
    'empty_state_writes_no_row' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $store->assign(12, [$store->create('Root')]);
        $before = $db->config;
        foreach ([99, 12] as $articleId) {
            $store->setCouplingState($articleId, [], []);
            $store->setFilters($articleId, []);
        }
        same($before, $db->config);
    },
    'states_are_per_shop' => static function () {
        $db = new CategoryStoreDatabase();
        $store = new ShopCategoryStore($db, 5);
        $other = new ShopCategoryStore($db, 50);
        $store->setCouplingState(20, [2], []);
        $store->setCouplingState(12, [1], [15]);
        $store->setOnRequest(14, true);
        $other->setCouplingState(13, [7], [15]);
        $other->setFilters(13, [15]);
        same([12 => ['main' => [1], 'filter' => [15]], 20 => ['main' => [2], 'filter' => []]], $store->couplingStates());
        same([13 => ['main' => [7], 'filter' => [15]]], $other->couplingStates());
        same([], $store->articlesWithFilter(15));
        same([13], $other->articlesWithFilter(15));
    },
    'delete_records_redirect' => static function () {
        $db = new CategoryStoreDatabase();
        [$store, $parent, $child] = storeWithSyncedChild($db);
        same([], $store->redirects());
        $store->delete($child);
        same([[
            'id' => 124, 'name' => 'Duesen', 'slug' => 'duesen', 'datum' => date('Y-m-d'),
            'zielKategorie' => $parent, 'zielSlug' => 'ersatzteile', 'status' => 'offen',
            'noch_aktiv' => true, 'hinfaellig' => false,
        ]], $store->redirects());
        same([], (new ShopCategoryStore($db, 50))->redirects());
    },
    'acknowledged_deletion_is_inactive' => static function () {
        [$store, , $child] = storeWithSyncedChild(new CategoryStoreDatabase());
        $store->delete($child);
        $store->acknowledgeDeletion(124);
        same([124], array_column($store->redirects(), 'id'));
        same(false, $store->redirects()[0]['noch_aktiv']);
    },
    'unsynced_category_needs_no_redirect' => static function () {
        $store = new ShopCategoryStore(new CategoryStoreDatabase(), 5);
        $store->delete($store->create('Local only'));
        same([], $store->redirects());
    },
    'deleted_target_is_replaced' => static function () {
        [$store, $parent, $child] = storeWithSyncedChild(new CategoryStoreDatabase());
        $store->delete($child);
        // A category that never reached WooCommerce can be a target as well.
        $local = $store->create('Local only', $parent);
        $store->updateRedirect(124, $local, null);
        $store->delete($local);
        same([$parent], array_column($store->redirects(), 'zielKategorie'));
        $store->delete($parent);
        same([124, 123], array_column($store->redirects(), 'id'));
        same([0, 0], array_column($store->redirects(), 'zielKategorie'));
        same(['', ''], array_column($store->redirects(), 'zielSlug'));
    },
    'reused_slug_is_obsolete' => static function () {
        [$store, , $child] = storeWithSyncedChild(new CategoryStoreDatabase());
        $store->delete($child);
        $store->acknowledgeDeletion(124);
        same(false, $store->redirects()[0]['hinfaellig']);
        $store->create('Duesen');
        same(true, $store->redirects()[0]['hinfaellig']);
    },
    'redirect_is_unique_per_slug' => static function () {
        [$store, $parent, $child] = storeWithSyncedChild(new CategoryStoreDatabase());
        $store->delete($child);
        $store->acknowledgeDeletion(124);
        $store->updateRedirect(124, 0, 'erledigt');
        $again = $store->create('Duesen', $parent);
        $store->setWcId($again, 130, 'duesen');
        $store->delete($again);
        same([[130, 'duesen', $parent, 'offen']], array_map(
            static fn (array $redirect): array => [$redirect['id'], $redirect['slug'], $redirect['zielKategorie'], $redirect['status']],
            $store->redirects()
        ));
    },
    'redirects_read_during_a_deletion_stay_consistent' => static function () {
        $db = new CategoryStoreDatabase();
        [$store, , $child] = storeWithSyncedChild($db);
        $db->afterRead = static fn () => $store->delete($child);
        foreach ($store->redirects() as $redirect) {
            same(true, $redirect['noch_aktiv']);
        }
        same([true], array_column($store->redirects(), 'noch_aktiv'));
    },
    'redirect_update_is_validated' => static function () {
        $db = new CategoryStoreDatabase();
        [$store, $parent, $child] = storeWithSyncedChild($db);
        $store->delete($child);
        $store->updateRedirect(124, null, 'erledigt');
        same(['erledigt', $parent], [$store->redirects()[0]['status'], $store->redirects()[0]['zielKategorie']]);
        $store->updateRedirect(124, 0, null);
        same(['erledigt', 0], [$store->redirects()[0]['status'], $store->redirects()[0]['zielKategorie']]);
        $before = $db->config;
        rejectsInvalid(static fn () => $store->updateRedirect(124, $parent, 'foo'));
        rejectsInvalid(static fn () => $store->updateRedirect(999, null, 'offen'));
        rejectsInvalid(static fn () => $store->updateRedirect(124, 99, 'offen'));
        same($before, $db->config);
    },
    'full_list_keeps_open_redirects' => static function () {
        $db = new CategoryStoreDatabase();
        [$store, , $child] = storeWithSyncedChild($db);
        $key = 'woocommerce_category_redirects_5';
        $store->delete($child);
        $template = json_decode($db->config[$key], true)[124];
        // Fill the row up to the limit; every filler entry is larger than the one added below.
        $fill = static function (array $status) use ($template): array {
            $entries = [];
            for ($id = 1001; ; $id++) {
                $entry = ['name' => str_repeat('a', 200), 'slug' => 'alt-' . $id, 'status' => $status[$id] ?? 'offen'] + $template;
                if (strlen(json_encode($entries + [$id => $entry])) >= 65000) {
                    return $entries;
                }
                $entries[$id] = $entry;
            }
        };
        $entries = $fill([1002 => 'erledigt', 1003 => 'verworfen']);
        $db->config[$key] = json_encode($entries);
        $next = $store->create('Naechste');
        $store->setWcId($next, 125, 'naechste');
        while (strlen($db->config[$key]) < 64999) {
            $entries[1001]['name'] .= 'a';
            $db->config[$key] = json_encode($entries);
        }
        $store->delete($next);
        check(strlen($db->config[$key]) < 65000);
        unset($entries[1002]);
        same([...array_keys($entries), 125], array_column($store->redirects(), 'id'));

        $entries = $fill([]);
        while (strlen(json_encode($entries)) < 64999) {
            $entries[1001]['name'] .= 'a';
        }
        $db->config[$key] = json_encode($entries);
        $last = $store->create('Letzte');
        $store->setWcId($last, 126, 'letzte');
        $before = $db->config;
        try {
            $store->delete($last);
            throw new LogicException('Open redirect dropped.');
        } catch (LengthException $error) {
            same($before, $db->config);
        }
        check(in_array($last, array_column($store->tree(), 'id'), true));
        // Closing an entry of a full list has to stay possible, even though the longer status needs space.
        $store->updateRedirect(1002, null, 'erledigt');
        $store->delete($last);
        same(126, array_column($store->redirects(), 'id', 'slug')['letzte']);
        check(!in_array(1002, array_column($store->redirects(), 'id'), true));
    },
]);
