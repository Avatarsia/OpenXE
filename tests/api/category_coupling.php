<?php

use Xentral\Components\WooCommerce\CategoryCoupling;
use Xentral\Components\WooCommerce\ErpCategories;
use Xentral\Components\WooCommerce\ShopCategoryStore;

require __DIR__ . '/fixtures/category_coupling.php';

$db = apiTestDatabase();
createTemporaryTables($db, COUPLING_TABLES);

$setCategory = static function (int $id, string $set) use ($db): void {
    $db->exec("UPDATE artikelkategorien SET $set WHERE id = $id");
};

runApiTests([
    'projection_uses_main_and_filter' => function () use ($db) {
        [$coupling, , $nodes] = coupledShop($db);
        expectSame(['main' => [$nodes['druckkopf']], 'filter' => [15]], $coupling->project([15]), 'Subcategory');
        expectSame(['main' => [$nodes['druckkopf'], $nodes['achsen']], 'filter' => [15, 22, 37]], $coupling->project([37, 22, 15]), 'Several');
        expectSame(['main' => [$nodes['achsen']], 'filter' => []], $coupling->project([36]), 'Main only');
        foreach ([[51], [80, 81], [999], []] as $erpIds) {
            expectSame(['main' => [], 'filter' => []], $coupling->project($erpIds), json_encode($erpIds));
        }
        $tree = (new ErpCategories($db))->tree();
        expectSame(['id' => 15, 'name' => 'Volcano', 'parent' => 14, 'pfad' => 'Duesen > Volcano'], $tree[15], 'Tree');
    },
    'enable_changes_no_category' => function () use ($db) {
        $nodes = resetCoupling($db);
        $store = new ShopCategoryStore($db, 2);
        $store->assign(100, [$nodes['sonstiges']]);
        $store->assign(104, [$nodes['achsen']]);
        $coupling = new CategoryCoupling($db, 2);
        $before = json_decode($db->fetchValue('SELECT einstellungen_json FROM shopexport WHERE id = 2'));
        $coupling->enable([14 => $nodes['druckkopf'], 20 => $nodes['druckkopf'], 36 => $nodes['achsen']], [70, 80], [10]);
        $json = $db->fetchValue('SELECT einstellungen_json FROM shopexport WHERE id = 2');
        $after = json_decode($json);
        expectSame(true, !empty($after->felder->categoryCoupling), 'Switch');
        unset($after->felder->categoryCoupling);
        expectSame(json_encode($before), json_encode($after), 'Other settings');
        expectSame(true, CategoryCoupling::enabled(['einstellungen_json' => $json]), 'Enabled');
        $coupling->reconcile();
        expectSame([$nodes['sonstiges']], $store->categoriesOf(100), 'Deviating category');
        expectSame([$nodes['achsen']], $store->categoriesOf(104), 'Shop only category');
        expectSame([[15], [22], [37], [15, 22], []], array_map($store->filtersOf(...), [100, 101, 102, 103, 104]), 'Filters');
        expectSame([], transfers($db), 'Transfers');
        expectSame('hash', articleHash($db, 100), 'Hash');
        expectSame('verknuepft', $coupling->state()['haupt'][14]['status'], 'State');
        expectSame(['status' => 'freigegeben', 'node' => null], $coupling->state()['haupt'][70], 'Released');
    },
    'new_assignment_is_mirrored' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $db->exec('INSERT INTO shopexport_artikeluebertragen (shop, artikel) VALUES (2, 100), (2, 100), (3, 100)');
        assignErp($db, 100, 37);
        expectSame(1, $coupling->reconcile()['artikel'], 'Changed articles');
        expectSame([$nodes['druckkopf'], $nodes['achsen']], $store->categoriesOf(100), 'Categories');
        expectSame([15, 37], $store->filtersOf(100), 'Filters');
        expectSame([100], transfers($db), 'Transfers');
        expectSame([100], transfers($db, 3), 'Other shop');
        expectSame('', articleHash($db, 100), 'Hash');
        expectSame('hash', articleHash($db, 101), 'Other hash');
    },
    'typ_counts_as_category' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $db->exec("UPDATE artikel SET typ = '36_kat' WHERE id = 104");
        $coupling->reconcile();
        expectSame([$nodes['achsen']], $store->categoriesOf(104), 'Categories');
        expectSame([36], (new ErpCategories($db))->ofArticle(104), 'ERP categories');
    },
    'shared_category_stays' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        unassignErp($db, 103, 22);
        expectSame(1, $coupling->reconcile()['artikel'], 'Changed articles');
        expectSame([$nodes['druckkopf']], $store->categoriesOf(103), 'Categories');
        expectSame([15], $store->filtersOf(103), 'Filters');
    },
    'shop_exception_survives' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $store->assign(100, [$nodes['sonstiges']]);
        $store->setFilters(100, [37]);
        foreach ([1, 2] as $run) {
            $coupling->reconcile();
            expectSame([$nodes['sonstiges']], $store->categoriesOf(100), "Categories after run $run");
            expectSame([37], $store->filtersOf(100), "Filters after run $run");
        }
        assignErp($db, 100, 22);
        $coupling->reconcile();
        expectSame([$nodes['sonstiges']], $store->categoriesOf(100), 'Another category of the same main changed');
        expectSame([22, 37], $store->filtersOf(100), 'Only the new filter is added');
    },
    'blocked_tree_never_reaches_shop' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        assignErp($db, 100, 51);
        expectSame(0, $coupling->reconcile()['artikel'], 'Changed articles');
        expectSame([$nodes['druckkopf']], $store->categoriesOf(100), 'Categories');
        expectSame(1, $coupling->block(36), 'Blocked articles');
        expectSame([[], []], [$store->categoriesOf(102), $store->filtersOf(102)], 'Blocked');
        expectSame([10, 36], $coupling->state()['gesperrt'], 'State');
        expectDomainException(fn () => $coupling->release(36), 'gesperrt');
        expectSame(1, $coupling->unblock(36), 'Unblocked articles');
        expectSame([[$nodes['achsen']], [37]], [$store->categoriesOf(102), $store->filtersOf(102)], 'Unblocked');
    },
    'variant_is_ignored' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        assignErp($db, 105, 37);
        expectSame(0, $coupling->reconcile()['artikel'], 'Changed articles');
        expectSame(false, $coupling->reconcileArticle(105), 'Single article');
        expectSame([$nodes['druckkopf']], $store->categoriesOf(100), 'Main article');
        expectSame(false, isset(couplingConfig($db)['woocommerce_article_2_105']), 'Entry');
    },
    'released_main_waits_for_product' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        couplingArticle($db, 110, [70], '', 1);
        couplingArticle($db, 111, [70], '', 0, 0);
        $coupling->reconcile();
        expectSame(array_flip($nodes), array_map('strtolower', nodeNames($store)), 'Without visible product');
        $db->exec("UPDATE artikel SET inaktiv = '0' WHERE id = 110");
        expectSame(2, $coupling->reconcile()['artikel'], 'Changed articles');
        $software = array_search('Software', nodeNames($store), true);
        expectSame([$software], $store->categoriesOf(110), 'Category');
        expectSame(['status' => 'verknuepft', 'node' => $software], $coupling->state()['haupt'][70], 'Link');
        expectSame('freigegeben', $coupling->state()['haupt'][80]['status'], 'Other released category');
        expectSame(true, $store->pendingTreeSync() !== null, 'Tree sync');
        expectSame([110], transfers($db), 'Only assigned products are queued');
    },
    'created_category_is_filled_in_the_same_run' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $db->beginTransaction();
        for ($id = 1000; $id < 1205; $id++) {
            couplingArticle($db, $id, [22]);
        }
        couplingArticle($db, 2000, [81]);
        $db->commit();
        $result = $coupling->reconcile();
        expectSame([200, 6], [$result['artikel'], $result['offen']], 'First run');
        $platten = array_search('Platten', nodeNames($store), true);
        expectSame([[$platten], [81]], [$store->categoriesOf(2000), $store->filtersOf(2000)], 'New category');
        $result = $coupling->reconcile();
        expectSame([6, 0], [$result['artikel'], $result['offen']], 'Second run');
        expectSame([$nodes['druckkopf']], $store->categoriesOf(1204), 'Last article');
        expectSame(206, count(transfers($db)), 'Transfers');
    },
    'undecided_main_is_reported' => function () use ($db) {
        [$coupling, $store] = coupledShop($db);
        erpCategory($db, 60, 'Neuheiten');
        couplingArticle($db, 110, [60]);
        $before = nodeNames($store);
        expectNote('"Neuheiten" (60)', $coupling->reconcile()['hinweise']);
        expectNote('"Neuheiten" (60)', $coupling->state()['hinweise']);
        expectSame($before, nodeNames($store), 'Nodes');
        $coupling->release(60);
        expectSame([], $coupling->state()['hinweise'], 'Decided');
    },
    'rename_main_follows_single_link' => function () use ($db, $setCategory) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $setCategory(14, "bezeichnung = 'Duesen neu'");
        $coupling->reconcile();
        expectSame('Druckkopf', nodeNames($store)[$nodes['druckkopf']], 'Shared category');
        expectSame(null, $store->pendingTreeSync(), 'No tree sync');
        $setCategory(36, "bezeichnung = 'Mechanik & Upgrades'");
        $coupling->reconcile();
        expectSame('Mechanik & Upgrades', nodeNames($store)[$nodes['achsen']], 'Single link');
        expectSame(true, $store->pendingTreeSync() !== null, 'Tree sync');
        expectSame(true, $store->hasPendingExportInvalidations(), 'Export invalidation');
        $store->rename($nodes['achsen'], 'Achsen');
        $coupling->reconcile();
        expectSame('Achsen', nodeNames($store)[$nodes['achsen']], 'A name changed in the shop stays');
    },
    'rename_filter_requeues_products' => function () use ($db, $setCategory) {
        [$coupling, $store] = coupledShop($db);
        $store->setFilters(104, [15]);
        $setCategory(15, "bezeichnung = 'Volcano XL'");
        expectSame(0, $coupling->reconcile()['artikel'], 'Changed articles');
        expectSame([100, 103, 104], transfers($db), 'Transfers');
        expectSame(['', 'hash'], [articleHash($db, 100), articleHash($db, 101)], 'Hashes');
        $db->exec('DELETE FROM shopexport_artikeluebertragen');
        $coupling->reconcile();
        expectSame([], transfers($db), 'Second run');
    },
    'deleted_main_keeps_products' => function () use ($db) {
        $deletions = [
            ['UPDATE artikelkategorien SET geloescht = 1 WHERE id = 36'],
            ['DELETE FROM artikelkategorien WHERE id = 36'],
            ['DELETE FROM artikelkategorien WHERE id IN (36, 37)', 'DELETE FROM artikelbaum_artikel WHERE kategorie IN (36, 37)'],
        ];
        foreach ($deletions as $index => $statements) {
            foreach (['run', 'article first'] as $order) {
                [$coupling, $store, $nodes] = coupledShop($db);
                $db->exec("UPDATE artikel SET typ = '36_kat' WHERE id = 102");
                $coupling->reconcile();
                array_map($db->exec(...), $statements);
                if ($index === 2) {
                    $db->exec("UPDATE artikel SET typ = '' WHERE id = 102");
                }
                if ($order === 'article first') {
                    $coupling->reconcileArticle(102);
                }
                foreach ([1, 2] as $run) {
                    $result = $coupling->reconcile();
                    expectSame([], $result['fehler'], 'Errors');
                    expectSame([$nodes['achsen']], $store->categoriesOf(102), "Deletion $index, $order, run $run");
                }
                expectSame(false, isset($coupling->state()['haupt'][36]), 'Link');
                expectNote('"Mechanik" (36) wurde geloescht', $coupling->state()['hinweise']);
            }
        }
        [$coupling, $store, $nodes] = coupledShop($db);
        unassignErp($db, 102, 37);
        $coupling->reconcile();
        $db->exec('UPDATE artikelkategorien SET geloescht = 1 WHERE id = 36');
        $coupling->reconcile();
        expectSame(false, isset(nodeNames($store)[$nodes['achsen']]), 'Empty category');
        $db->exec('UPDATE artikelkategorien SET geloescht = 1 WHERE id = 14');
        $coupling->reconcile();
        expectSame(true, isset(nodeNames($store)[$nodes['druckkopf']]), 'Shared category');
        expectSame([$nodes['druckkopf']], $store->categoriesOf(100), 'Article of the deleted main category');
    },
    'many_products_stay_after_deletion_or_move' => function () use ($db, $setCategory) {
        foreach (['geloescht = 1', 'parent = 20'] as $change) {
            [$coupling, $store, $nodes] = coupledShop($db);
            $db->beginTransaction();
            for ($id = 1000; $id < 1205; $id++) {
                couplingArticle($db, $id, [37]);
            }
            $db->commit();
            $coupling->reconcile();
            $coupling->reconcile();
            $setCategory(36, $change);
            expectSame(true, $coupling->reconcile()['offen'] > 0, 'Several runs are needed');
            expectSame(0, $coupling->reconcile()['offen'], 'Last run');
            $expected = $change === 'geloescht = 1' ? [$nodes['achsen']] : [$nodes['achsen'], $nodes['druckkopf']];
            foreach ([102, 1000, 1204] as $id) {
                expectSame($expected, $store->categoriesOf($id), "$change, article $id");
            }
            expectSame(false, isset($coupling->state()['haupt'][36]), 'Link');
        }
        expectNote('jetzt eine Unterkategorie', $coupling->state()['hinweise']);
        expectSame([36, 37], $store->filtersOf(1204), 'Moved category becomes a filter');
    },
    'deleted_subcategory_drops_only_the_filter' => function () use ($db, $setCategory) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $setCategory(22, 'geloescht = 1');
        $coupling->reconcile();
        $coupling->reconcile();
        expectSame([[$nodes['druckkopf']], []], [$store->categoriesOf(101), $store->filtersOf(101)], 'Only subcategory');
        expectSame([[$nodes['druckkopf']], [15]], [$store->categoriesOf(103), $store->filtersOf(103)], 'Other subcategory');
        // Reassigned before the deletion: a regular change of the article.
        unassignErp($db, 100, 15);
        assignErp($db, 100, 37);
        $setCategory(15, 'geloescht = 1');
        $coupling->reconcile();
        expectSame([[$nodes['achsen']], [37]], [$store->categoriesOf(100), $store->filtersOf(100)], 'Reassigned article');
    },
    'moved_subcategory_takes_products_along' => function () use ($db, $setCategory) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $setCategory(37, 'parent = 20');
        $coupling->reconcile();
        expectSame([[$nodes['druckkopf']], [37]], [$store->categoriesOf(102), $store->filtersOf(102)], 'Article');
    },
    'link_adopts_or_keeps' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        couplingArticle($db, 110, [81]);
        couplingArticle($db, 111, []);
        $store->setCouplingState(110, [], []);
        expectSame(0, $coupling->link(80, $nodes['sonstiges'], false), 'Kept articles');
        // A pending change of another category must survive the link change.
        assignErp($db, 111, 37);
        $coupling->unlink(80);
        $coupling->link(80, $nodes['sonstiges'], false);
        expectSame(1, $coupling->reconcile()['artikel'], 'Only the pending article changes');
        expectSame([$nodes['achsen']], $store->categoriesOf(111), 'Pending change');
        expectSame([[], []], [$store->categoriesOf(110), $store->filtersOf(110)], 'Kept');
        expectSame(1, $coupling->link(80, $nodes['sonstiges'], true), 'Adopted articles');
        expectSame([[$nodes['sonstiges']], [81]], [$store->categoriesOf(110), $store->filtersOf(110)], 'Adopted');
        $coupling->unlink(80);
        expectSame(0, $coupling->reconcile()['artikel'], 'Unlinked articles');
        expectSame([[$nodes['sonstiges']], [81]], [$store->categoriesOf(110), $store->filtersOf(110)], 'Unlinked');
        expectSame(2, $coupling->link(36, $nodes['sonstiges'], true), 'Moved to another shop category');
        expectSame([$nodes['sonstiges']], $store->categoriesOf(102), 'Relinked');
        expectDomainException(fn () => $coupling->link(37, $nodes['achsen'], true), 'keine Hauptkategorie');
        expectDomainException(fn () => $coupling->link(36, 999, true), 'nicht gefunden');
        expectDomainException(fn () => $coupling->unlink(60), 'weder verknuepft');
    },
    'unlink_after_deletion_or_move_keeps_products' => function () use ($db, $setCategory) {
        foreach (['geloescht = 1', 'parent = 20'] as $change) {
            [$coupling, $store, $nodes] = coupledShop($db);
            couplingArticle($db, 110, [], '36_kat');
            $coupling->reconcile();
            $setCategory(36, $change);
            $coupling->unlink(36);
            $coupling->reconcile();
            expectSame([$nodes['achsen']], array_slice($store->categoriesOf(110), 0, 1), "$change, main category");
            expectSame([$nodes['achsen']], array_slice($store->categoriesOf(102), 0, 1), "$change, subcategory");
        }
    },
    'unfinished_relink_never_empties_products' => function () use ($db, $setCategory) {
        foreach ([[[37], '', [37]], [[], '36_kat', []]] as [$erpIds, $type, $filters]) {
            $prepare = function () use ($db, $erpIds, $type): array {
                [$coupling, $store, $nodes] = coupledShop($db);
                manyArticles($db, $coupling, $erpIds, $type);
                expectSame(200, $coupling->link(36, $nodes['sonstiges'], true), 'First run');
                return [$coupling, $store, $nodes];
            };
            $key = static fn (array $categories, array $values): string => json_encode([$categories, $values]);

            foreach (['unlink', 'delete', 'move', 'article first', 'keep', 'keep same', 'relink', 'back', 'block', 'block and delete', 'block and unlink'] as $case) {
                [$coupling, $store, $nodes] = $prepare();
                $before = articleTally($store);
                [$old, $new, $main] = [$nodes['achsen'], $nodes['sonstiges'], $nodes['druckkopf']];
                switch ($case) {
                    case 'unlink':
                        $coupling->unlink(36);
                        break;
                    case 'delete':
                        $setCategory(36, 'geloescht = 1');
                        break;
                    case 'move':
                        $setCategory(36, 'parent = 20');
                        break;
                    case 'article first':
                        $setCategory(36, 'geloescht = 1');
                        array_map($coupling->reconcileArticle(...), range(1000, 1299));
                        break;
                    case 'keep':
                        $coupling->link(36, $main, false);
                        break;
                    case 'keep same':
                        $coupling->link(36, $new, false);
                        break;
                    case 'relink':
                        $coupling->link(36, $main, true);
                        break;
                    case 'back':
                        $coupling->link(36, $old, true);
                        break;
                    case 'block':
                        $coupling->block(36);
                        break;
                    case 'block and delete':
                        $coupling->block(36);
                        $setCategory(36, 'geloescht = 1');
                        break;
                    case 'block and unlink':
                        $coupling->block(36);
                        $coupling->unlink(36);
                        break;
                }
                reconcileAll($coupling);
                $left = $case === 'delete' || $case === 'article first' ? [] : $filters;
                $moved = [36, ...$erpIds];
                $expected = match ($case) {
                    'unlink', 'keep', 'keep same' => $before,
                    // Article 102 was one of the first 200.
                    'delete', 'article first' => [$key([$old], $left) => 101, $key([$new], $left) => 199],
                    'move' => [$key([$old, $main], $moved) => 101, $key([$new, $main], $moved) => 199],
                    'relink' => [$key([$main], $filters) => 300],
                    'back' => [$key([$old], $filters) => 300],
                    default => [$key([], []) => 300],
                };
                ksort($expected);
                expectSame($expected, articleTally($store), "$case, type '$type'");
                $stored = couplingConfig($db);
                $coupling->reconcile();
                expectSame($stored, couplingConfig($db), "$case is settled");
            }
        }
    },
    'interrupted_relink_is_safe' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        // The state after an abort between storing the link and the first article.
        $key = 'woocommerce_article_2_102';
        $before = couplingConfig($db)[$key];
        $coupling->link(36, $nodes['sonstiges'], true);
        $config = json_decode(couplingConfig($db)['woocommerce_category_coupling_2'], true);
        $config['umgezogen'] = [36 => [$nodes['achsen']]];
        $db->perform('UPDATE konfiguration SET wert = :wert WHERE name = :name', ['wert' => $before, 'name' => $key]);
        $db->perform('UPDATE konfiguration SET wert = :wert WHERE name = :name',
            ['wert' => json_encode($config), 'name' => 'woocommerce_category_coupling_2']);
        $store->delete($nodes['sonstiges']);
        $coupling->reconcile();
        $coupling->reconcile();
        expectSame([$nodes['achsen']], $store->categoriesOf(102), 'New shop category deleted before the first article');
    },
    'pending_removal_of_another_category_survives_a_link_end' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        assignErp($db, 102, 22);
        $coupling->reconcile();
        unassignErp($db, 102, 22);
        $coupling->unlink(36);
        $coupling->reconcile();
        expectSame([[$nodes['achsen']], [37]], [$store->categoriesOf(102), $store->filtersOf(102)], 'Article');
    },
    'second_run_writes_nothing' => function () use ($db) {
        [$coupling] = coupledShop($db);
        assignErp($db, 100, 37);
        couplingArticle($db, 110, [70]);
        $coupling->reconcile();
        $before = couplingConfig($db);
        $db->exec('DELETE FROM shopexport_artikeluebertragen');
        $result = $coupling->reconcile();
        expectSame([0, 0, []], [$result['artikel'], $result['offen'], $result['fehler']], 'Result');
        expectSame(false, $coupling->reconcileArticle(104), 'Single article');
        expectSame($before, couplingConfig($db), 'Configuration');
        expectSame([], transfers($db), 'Transfers');
    },
    'deletion_notes_expire' => function () use ($db, $setCategory) {
        $key = 'woocommerce_category_coupling_2';
        foreach (['-31 days' => false, '-29 days' => true] as $age => $kept) {
            [$coupling] = coupledShop($db);
            $setCategory(36, 'geloescht = 1');
            $coupling->reconcile();
            $config = json_decode(couplingConfig($db)[$key], true);
            $config['ereignisse'][36]['datum'] = date('Y-m-d', strtotime($age));
            $db->perform('UPDATE konfiguration SET wert = :wert WHERE name = :name', ['wert' => json_encode($config), 'name' => $key]);
            $deleted = static fn (array $notes): bool => str_contains(implode($notes), 'wurde geloescht');
            expectSame($kept, $deleted($coupling->state()['hinweise']), "$age, read");
            $coupling->reconcile();
            expectSame($kept, isset(json_decode(couplingConfig($db)[$key], true)['ereignisse'][36]), "$age, stored");
        }
        $setCategory(36, 'geloescht = 0');
        expectSame(false, $deleted($coupling->state()['hinweise']), 'Restored');
        expectNote('"Mechanik" (36) ist noch nicht festgelegt', $coupling->reconcile()['hinweise']);
        expectSame([], json_decode(couplingConfig($db)[$key], true)['ereignisse'], 'Restored, stored');
    },
    'import_gap_heals' => function () use ($db) {
        [$coupling, $store] = coupledShop($db);
        $read = static fn (): array => [$store->categoriesOf(102), $store->filtersOf(102), $store->couplingState(102)];
        $before = $read();
        unassignErp($db, 102, 37);
        $coupling->reconcile();
        expectSame([[], []], [$store->categoriesOf(102), $store->filtersOf(102)], 'During the import');
        assignErp($db, 102, 37);
        $coupling->reconcile();
        expectSame($before, $read(), 'After the import');
        expectSame([102], transfers($db), 'Transfers');
    },
    'dangling_link_is_dropped' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $store->assign(102, []);
        $store->delete($nodes['achsen']);
        $before = nodeNames($store);
        $result = $coupling->reconcile();
        expectSame([], $result['fehler'], 'Errors');
        expectSame($before, nodeNames($store), 'Nodes');
        expectSame(false, isset($coupling->state()['haupt'][36]), 'Link');
        expectNote('"Mechanik" (36) wurde geloescht', $result['hinweise']);
        expectSame([], $store->categoriesOf(102), 'Article');
    },
    'erp_cycle_is_reported' => function () use ($db, $setCategory) {
        [$coupling, $store, $nodes] = coupledShop($db);
        erpCategory($db, 90, 'Ringe', 91);
        erpCategory($db, 91, 'Kreise', 90);
        erpCategory($db, 92, 'Darunter', 91);
        erpCategory($db, 93, 'Selbst', 93);
        couplingArticle($db, 110, [90, 92, 93]);
        $result = $coupling->reconcile();
        $notes = array_values(array_filter($result['hinweise'], static fn (string $note): bool => str_contains($note, 'gegenseitig')));
        expectSame(2, count($notes), 'One note for every cycle');
        expectNote('"Ringe" (90), "Kreise" (91)', $notes);
        expectSame([0, []], [$result['artikel'], $result['fehler']], 'Result');
        // Categories that become a cycle later must not empty the products.
        $setCategory(20, 'parent = 22');
        $coupling->reconcile();
        $coupling->reconcile();
        expectSame([$nodes['druckkopf']], $store->categoriesOf(101), 'Article within the new cycle');
    },
    'one_failing_article_does_not_stop_others' => function () use ($db, $setCategory) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $db->exec("UPDATE konfiguration SET wert = '{\"categories\":[' WHERE name = 'woocommerce_article_2_100'");
        assignErp($db, 100, 37);
        assignErp($db, 101, 37);
        $setCategory(15, "bezeichnung = 'Volcano XL'");
        $result = $coupling->reconcile();
        expectSame([100], array_keys($result['fehler']), 'Errors');
        expectSame(1, $result['artikel'], 'Changed articles');
        expectSame([$nodes['druckkopf'], $nodes['achsen']], $store->categoriesOf(101), 'Other article');
        expectSame([101, 103], transfers($db), 'Renamed filter');
        $setCategory(36, 'geloescht = 1');
        $setCategory(14, 'geloescht = 1');
        expectSame([100], array_keys($coupling->reconcile()['fehler']), 'Deleted main category');
        expectSame([100], array_keys((new CategoryCoupling($db, 2))->reconcile()['fehler']), 'Next run');
        expectSame(1, $db->fetchAffected("UPDATE konfiguration SET wert = '{\"categories\":[]}' WHERE name = 'woocommerce_article_2_100'"), 'Repair');
        expectSame([], $coupling->reconcile()['fehler'], 'Repaired');
    },
    'only_enabled_shop_changes' => function () use ($db) {
        [$coupling] = coupledShop($db);
        $other = new ShopCategoryStore($db, 3);
        $other->assign(102, [$other->create('Achsen')]);
        $read = static fn (): array => array_filter(couplingConfig($db), static fn (string $name): bool => preg_match('/_3(_\d+)?$/', $name) === 1, ARRAY_FILTER_USE_KEY);
        $before = $read();
        unassignErp($db, 102, 37);
        $coupling->reconcile();
        $disabled = new CategoryCoupling($db, 3);
        foreach ([fn () => $disabled->reconcile(), fn () => $disabled->reconcileArticle(102), fn () => $disabled->block(10)] as $call) {
            expectDomainException($call, 'nicht eingeschaltet');
        }
        expectSame($before, $read(), 'Shop 3');
        expectSame([], transfers($db, 3), 'Transfers');
    },
    'enable_is_validated' => function () use ($db) {
        $nodes = resetCoupling($db);
        $coupling = new CategoryCoupling($db, 2);
        $before = couplingConfig($db);
        expectDomainException(fn () => (new CategoryCoupling($db, 3))->enable([], [], []), 'ist leer');
        expectDomainException(fn () => $coupling->enable([15 => $nodes['druckkopf']], [], []), 'keine Hauptkategorie');
        expectDomainException(fn () => $coupling->enable([14 => 999], [], []), 'nicht gefunden');
        expectDomainException(fn () => $coupling->enable([10 => $nodes['druckkopf']], [], [10]), 'gesperrt');
        expectDomainException(fn () => $coupling->enable([14 => $nodes['druckkopf']], [14], []), 'zugleich');
        expectSame($before, couplingConfig($db), 'Nothing is stored');
        $db->exec("UPDATE shopexport SET einstellungen_json = '{\"felder\":{\"shopCategoryTree\":\"\"}}' WHERE id = 2");
        expectDomainException(fn () => $coupling->enable([], [], []), 'Shop-Kategorienbaum');
        [$coupling] = coupledShop($db);
        expectDomainException(fn () => $coupling->enable([], [], []), 'bereits');
    },
    'enable_works_after_the_setting_was_ticked' => function () use ($db) {
        $nodes = resetCoupling($db);
        $db->exec("UPDATE shopexport SET einstellungen_json = REPLACE(einstellungen_json, '\"felder\":{', '\"felder\":{\"categoryCoupling\":\"1\",') WHERE id = 2");
        $coupling = new CategoryCoupling($db, 2);
        $coupling->reconcile();
        expectSame([14, 20, 36, 80], array_column($coupling->preview()['freigegeben'], 'erp'), 'Suggestions');
        $coupling->enable([36 => $nodes['achsen']], [], [10]);
        expectSame([37], (new ShopCategoryStore($db, 2))->filtersOf(102), 'Filters');
        expectDomainException(fn () => $coupling->enable([], [], []), 'bereits');
    },
    'open_transaction_is_joined' => function () use ($db) {
        [$coupling, $store, $nodes] = coupledShop($db);
        $before = couplingConfig($db);
        $db->beginTransaction();
        assignErp($db, 100, 37);
        expectSame(true, $coupling->reconcileArticle(100), 'Changed');
        expectSame(false, $coupling->reconcileArticle(100), 'Unchanged');
        couplingArticle($db, 110, [70]);
        $coupling->reconcileTree();
        expectSame(1, $coupling->reconcile()['artikel'], 'Created category');
        $coupling->block(36);
        $coupling->unblock(36);
        $coupling->unlink(36);
        $coupling->link(36, $nodes['achsen'], true);
        expectSame(true, $db->inTransaction(), 'Transaction is still open');
        expectSame([$nodes['druckkopf'], $nodes['achsen']], $store->categoriesOf(100), 'Article');
        $db->rollBack();
        expectSame($before, couplingConfig($db), 'Rolled back');
        expectSame([], transfers($db), 'Transfers');
    },
    'preview_suggests_and_lists' => function () use ($db, $setCategory) {
        $nodes = resetCoupling($db);
        $setCategory(36, "bezeichnung = ' achsen'");
        erpCategory($db, 2, 'Dienstleistungen');
        $store = new ShopCategoryStore($db, 2);
        $store->assign(102, [$nodes['sonstiges']]);
        $coupling = new CategoryCoupling($db, 2);
        $before = couplingConfig($db);
        $preview = $coupling->preview();
        expectSame([[36, $nodes['achsen']]], array_map(static fn (array $link): array => [$link['erp'], $link['shop']], $preview['vorschlaege']), 'Suggestions');
        expectSame([14, 20, 80], array_column($preview['freigegeben'], 'erp'), 'Released');
        expectSame([70], array_column($preview['offen'], 'erp'), 'Open');
        expectSame([2, 10], array_column($preview['gesperrt'], 'erp'), 'Blocked');
        expectSame(['Druckkopf', 'Sonstiges'], array_column($preview['shop_offen'], 'name'), 'Open shop categories');
        expectSame(1, $preview['artikel_ohne_shopkategorie'], 'Uncategorized products');
        $deviations = array_column($preview['abweichungen'], null, 'artikel');
        expectSame([[$nodes['sonstiges']], [$nodes['achsen']]], [$deviations[102]['ist'], $deviations[102]['soll']], 'Deviation');
        expectSame($before, couplingConfig($db), 'Read only');

        [$coupling] = coupledShop($db);
        erpCategory($db, 60, 'Neuheiten');
        $preview = $coupling->preview();
        expectSame([[], [70, 80], [60], [10], []], [$preview['vorschlaege'], array_column($preview['freigegeben'], 'erp'),
            array_column($preview['offen'], 'erp'), array_column($preview['gesperrt'], 'erp'), $preview['abweichungen']], 'Stored decisions');
    },
    'transfer_queue_lists_visible_products' => function () use ($db) {
        [$coupling] = coupledShop($db);
        couplingArticle($db, 110, [], '', 1);
        couplingArticle($db, 111, [], '', 0, 0);
        expectSame(5, $coupling->queueAll(), 'Queued');
        expectSame(5, $coupling->queueAll(), 'Queued again');
        expectSame([100, 101, 102, 103, 104], transfers($db), 'Transfers');
        expectSame(false, $coupling->queueTransfer(111), 'Unassigned');
        $db->exec('UPDATE artikel_onlineshops SET aktiv = 0 WHERE artikel = 100');
        expectSame(false, $coupling->queueTransfer(100), 'Inactive assignment');
    },
]);
