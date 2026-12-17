<?php

use Xentral\Components\Database\Exception\QueryFailureException;
use Xentral\Components\WooCommerce\CategoryCommand;
use Xentral\Components\WooCommerce\ShopCategoryStore;

require __DIR__ . '/fixtures/category_api.php';

// Two connections need permanent tables, so this suite requires an empty disposable database.
$db = apiTestDatabase();
$other = apiTestDatabase();
createTables($db, CATEGORY_API_TABLES);
foreach ([$db, $other] as $connection) {
    $connection->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $connection->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
}

$edit = static fn (int $id, array $body): array => apiData($db, 'PUT', "/v1/shopkategorien/$id", [], $body + ['shop' => 2]);
$delete = static fn (int $id, array $query = []): array => apiData($db, 'DELETE', "/v1/shopkategorien/$id", $query + ['shop' => 2]);
$couple = static fn (string $action, array $body = []): array
    => apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [], $body + ['shop' => 2, 'aktion' => $action]);
$expectLocked = static function (callable $write): void {
    try {
        $write();
    } catch (mysqli_sql_exception $error) {
        expectSame(1205, $error->getCode(), 'Lock wait timeout');
        return;
    }
    throw new RuntimeException('The other session was not locked out');
};

runApiTests([
    'overview_lists_categories_filters_and_errors' => function () use ($db) {
        [, $store, $nodes] = apiShop($db);
        $child = $store->create('Riemen', $nodes['achsen']);
        $store->updateSkipReasons([$nodes['sonstiges'] => 'Abgelehnt, consumer_secret=cs_0123'], []);
        couplingArticle($db, 110, [37], '', 1);
        erpCategory($db, 60, 'Neuheiten');
        $data = apiData($db, 'GET', '/v1/shopkategorien', ['shop' => 2]);
        expectSame(['shop', 'baum_aktiv', 'modus', 'kopplung', 'sync_offen', 'artikel_ohne_shopkategorie', 'hinweise', 'kategorien', 'filter'],
            array_keys($data), 'Fields');
        expectSame([false, 1], [$data['sync_offen'], $data['artikel_ohne_shopkategorie']], 'Status');
        expectNote('"Neuheiten" (60)', $data['hinweise']);
        $categories = array_column($data['kategorien'], null, 'id');
        expectSame(['id' => $nodes['achsen'], 'name' => 'Achsen', 'pfad' => 'Achsen', 'parent' => 0, 'slug' => 'achsen', 'woocommerce_id' => 501,
            'erp_kategorien' => [['erp_id' => 36, 'name' => 'Mechanik']], 'artikel_anzahl' => 1, 'fehler' => null], $categories[$nodes['achsen']], 'Category');
        expectSame('Achsen > Riemen', $categories[$child]['pfad'], 'Path');
        expectSame([14, 20], array_column($categories[$nodes['druckkopf']]['erp_kategorien'], 'erp_id'), 'Shared category');
        expectSame('Abgelehnt, [Zugangsdaten entfernt]', $categories[$nodes['sonstiges']]['fehler'], 'Error');
        expectSame([
            ['erp_id' => 15, 'name' => 'Volcano', 'hauptkategorie' => 'Duesen', 'artikel_anzahl' => 2],
            ['erp_id' => 22, 'name' => 'Heatbreaks', 'hauptkategorie' => 'Hotends', 'artikel_anzahl' => 2],
            ['erp_id' => 37, 'name' => 'Riemen', 'hauptkategorie' => 'Mechanik', 'artikel_anzahl' => 1],
            ['erp_id' => 81, 'name' => 'Acryl', 'hauptkategorie' => 'Platten', 'artikel_anzahl' => 0],
        ], $data['filter'], 'Filters');
        $db->exec("UPDATE konfiguration SET wert = '{' WHERE name = 'woocommerce_article_2_100'");
        expectNote('Artikel-ID 100 sind beschaedigt', apiData($db, 'GET', '/v1/shopkategorien', ['shop' => 2])['hinweise']);
    },
    'coupling_is_enabled_and_changed' => function () use ($db, $couple) {
        $nodes = resetCoupling($db);
        grantPermissions($db, CATEGORY_API_PERMISSIONS);
        $before = apiData($db, 'GET', '/v1/shopkategorien/kopplung', ['shop' => 2]);
        expectSame([false, [], [10]], [$before['kopplung'], $before['verknuepfungen'], array_column($before['gesperrt'], 'erp')], 'Before');
        expectApiError($db, 400, 'aktion=einschalten', 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'sperren', 'gesperrt' => [36]]);
        $data = $couple('einschalten', ['verknuepfungen' => [['erp' => 14, 'shop' => $nodes['druckkopf']], ['erp' => 20, 'shop' => $nodes['druckkopf']]],
            'freigegeben' => [70, 80], 'gesperrt' => [10]]);
        expectSame([true, 0, 0], [$data['kopplung'], $data['artikel_geaendert'], $data['vorgemerkt']], 'Enabled');
        expectNote('"Mechanik" (36)', $data['hinweise']);
        expectNote('aktion=uebertragen', $data['hinweise']);

        $after = apiData($db, 'GET', '/v1/shopkategorien/kopplung', ['shop' => 2]);
        expectSame([['erp' => 14, 'name' => 'Duesen', 'pfad' => 'Duesen', 'shop' => $nodes['druckkopf'], 'shop_name' => 'Druckkopf']],
            array_slice($after['verknuepfungen'], 0, 1), 'Links');
        expectSame([36], array_column($after['offen'], 'erp'), 'Undecided');

        $store = new Xentral\Components\WooCommerce\ShopCategoryStore($db, 2);
        $store->assign(102, []);
        $link = ['verknuepfungen' => [['erp' => 36, 'shop' => $nodes['achsen']]]];
        expectSame([0, 0], array_values(array_intersect_key($couple('verknuepfen', $link + ['bestand' => 'belassen']),
            ['artikel_geaendert' => 1, 'vorgemerkt' => 1])), 'Kept');
        expectSame([], $store->categoriesOf(102), 'Kept article');
        expectSame(['kopplung' => true, 'artikel_geaendert' => 1, 'vorgemerkt' => 1, 'hinweise' => []],
            $couple('verknuepfen', $link + ['bestand' => 'uebernehmen']), 'Adopted');
        expectSame([$nodes['achsen']], $store->categoriesOf(102), 'Adopted article');
        expectSame(1, $couple('sperren', ['gesperrt' => [36]])['artikel_geaendert'], 'Blocked');
        expectSame([], $store->categoriesOf(102), 'Blocked article');
        expectSame(1, $couple('entsperren', ['gesperrt' => [36]])['artikel_geaendert'], 'Unblocked');
        expectApiError($db, 400, 'nicht mit der Shop-Kategorie', 'PUT', '/v1/shopkategorien/kopplung', [],
            ['shop' => 2, 'aktion' => 'loesen', 'verknuepfungen' => [['erp' => 36, 'shop' => $nodes['sonstiges']]]]);
        expectSame(0, $couple('loesen', ['verknuepfungen' => [['erp' => 36]], 'freigegeben' => [80]])['artikel_geaendert'], 'Unlinked');
        expectSame([$nodes['achsen']], $store->categoriesOf(102), 'Unlinked article');
        assignErp($db, 104, 81);
        expectSame(1, $couple('freigeben', ['freigegeben' => [80]])['artikel_geaendert'], 'Released');
        expectSame('Platten', nodeNames($store)[$store->categoriesOf(104)[0]], 'Created category');
    },
    'coupling_change_is_all_or_nothing' => function () use ($db) {
        [, , $nodes] = apiShop($db);
        expectApiError($db, 400, '999', 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'verknuepfen', 'bestand' => 'uebernehmen',
            'verknuepfungen' => [['erp' => 36, 'shop' => $nodes['sonstiges']], ['erp' => 999, 'shop' => $nodes['achsen']]]]);
        expectApiError($db, 400, '999', 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'sperren', 'gesperrt' => [36, 999]]);
        expectApiError($db, 400, '999', 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'loesen', 'freigegeben' => [70, 999]]);
    },
    'released_main_without_visible_product' => function () use ($db) {
        [, $store] = apiShop($db);
        couplingArticle($db, 110, [], '', 0, 0);
        $data = articleCategories($db, 110, ['hinzufuegen' => [70]]);
        expectSame(['geaendert', 'unveraendert', false], [$data['erp'], $data['shop'], $data['uebertragung_vorgemerkt']], 'Response');
        expectNote('"Software" entsteht mit dem ersten sichtbaren Produkt', $data['hinweise']);
        expectSame(false, in_array('Software', nodeNames($store), true), 'Node');
        $data = articleCategories($db, 110, ['hinzufuegen' => [37]]);
        expectSame(['geaendert', false], [$data['shop'], $data['uebertragung_vorgemerkt']], 'Unassigned article');
        expectNote('dem Shop nicht zugeordnet', $data['hinweise']);
        // The exception could not be recorded, so the next run would create the category.
        expectApiError($db, 400, '"Software" ist fuer den Shop freigegeben', 'PUT', '/v1/artikel/100/kategorien', [],
            ['shop' => 2, 'hinzufuegen' => [70], 'ziel' => 'erp']);
    },
    'additive_mode_is_reported' => function () use ($db) {
        [, , $nodes] = apiShop($db);
        $db->exec("UPDATE shopexport SET artikelexport = 0, einstellungen_json = REPLACE(einstellungen_json, '\"replace\"', '\"additive\"')");
        $data = articleCategories($db, 100, ['entfernen' => [$nodes['druckkopf']], 'ziel' => 'shop']);
        expectNote('bleiben in WooCommerce stehen', $data['hinweise']);
        expectNote('Artikelexport des Shops ist ausgeschaltet', $data['hinweise']);
        $data = articleCategories($db, 101, ['entfernen' => [22]]);
        expectNote('bleiben in WooCommerce stehen', $data['hinweise']);
    },
    'rename_follows_or_stays' => function () use ($db, $edit) {
        [$coupling, $store, $nodes] = apiShop($db);
        $data = $edit(36, ['name' => 'Mechanik neu']);
        expectSame(['erp_id' => 36, 'shop_id' => $nodes['achsen'], 'status' => 'verknuepft', 'ziel' => 'beide', 'kopplung' => true, 'hinweise' => []], $data, 'Response');
        expectSame('Mechanik neu', nodeNames($store)[$nodes['achsen']], 'Renamed in the shop');
        expectNote('weiterhin "Druckkopf"', $edit(14, ['name' => 'Duesen neu'])['hinweise']);
        expectSame('filter', $edit(15, ['name' => 'Volcano neu'])['status'], 'Filter value');
        expectSame([100, 103], transfers($db), 'Products with the filter value');

        $edit(36, ['name' => 'Nur ERP', 'ziel' => 'erp']);
        expectNote('Filterwert', $edit(37, ['name' => 'Riemen neu', 'ziel' => 'erp'])['hinweise']);
        $before = databaseContent($db);
        $coupling->reconcile();
        expectSame($before, databaseContent($db), 'The next run changes nothing');
        expectSame(['Mechanik neu', [100, 103]], [nodeNames($store)[$nodes['achsen']], transfers($db)], 'Shop');
        expectApiError($db, 400, 'ID 37', 'PUT', '/v1/shopkategorien/36', [], ['shop' => 2, 'name' => 'RIEMEN NEU']);
        expectSame('verknuepft', $edit(36, ['name' => 'Nur ERP'])['status'], 'Unchanged name');
    },
    'move_follows_or_stays' => function () use ($db, $edit) {
        foreach (['beide', 'erp'] as $target) {
            [$coupling, $store, $nodes] = apiShop($db);
            // Pending since before the command, so it still belongs to the shop.
            assignErp($db, 101, 37);
            $before = shopSide($store, 102);
            $edit(37, ['parent' => 14, 'ziel' => $target]);
            expectSame(14, (int) $db->fetchValue('SELECT parent FROM artikelkategorien WHERE id = 37'), "$target: ERP");
            if ($target === 'beide') {
                expectSame([[$nodes['druckkopf']], [37]], shopSide($store, 102), 'The article follows at once');
            }
            foreach ([1, 2] as $run) {
                $coupling->reconcile();
                expectSame($target === 'beide' ? [[$nodes['druckkopf']], [37]] : $before, shopSide($store, 102), "$target: run $run");
            }
            expectSame([[$nodes['druckkopf']], [22, 37]], shopSide($store, 101), "$target: pending change");
        }
        expectApiError($db, 400, '"Platten" ist fuer den Shop freigegeben', 'PUT', '/v1/shopkategorien/37', [], ['shop' => 2, 'parent' => 80, 'ziel' => 'erp']);
        $data = $edit(37, ['parent' => 51]);
        expectSame(['gesperrt', ['Kategorie ist fuer den Shop gesperrt']], [$data['status'], $data['hinweise']], 'Below a blocked category');
        erpCategory($db, 60, 'Neuheiten');
        expectApiError($db, 400, 'Fuer "Neuheiten > Volcano" ist noch', 'PUT', '/v1/shopkategorien/15', [], ['shop' => 2, 'parent' => 60]);
    },
    'moving_changes_the_kind_of_a_category' => function () use ($db, $edit) {
        [$coupling, $store, $nodes] = apiShop($db);
        $data = $edit(37, ['parent' => 0]);
        $node = array_search('Riemen', nodeNames($store), true);
        expectSame([$node, 'verknuepft'], [$data['shop_id'], $data['status']], 'New main category with a visible product');
        expectSame([[$node], []], shopSide($store, 102), 'Article');

        [$coupling, $store, $nodes] = apiShop($db);
        $data = $edit(36, ['parent' => 14]);
        expectSame([null, 'filter'], [$data['shop_id'], $data['status']], 'Linked main category');
        expectNote('"Achsen" wurde beendet', $data['hinweise']);
        expectSame([[$nodes['achsen'], $nodes['druckkopf']], [36, 37]], shopSide($store, 102), 'The article stays and follows');
    },
    'move_out_of_a_blocked_or_undecided_category' => function () use ($db, $edit) {
        $setup = static function () use ($db): array {
            $shop = apiShop($db);
            assignErp($db, 104, 51);
            $shop[0]->reconcile();
            return $shop;
        };
        [$coupling, $store] = $setup();
        $names = nodeNames($store);
        $data = $edit(51, ['parent' => 0]);
        expectSame(['unentschieden', null], [$data['status'], $data['shop_id']], 'New main category');
        expectNote('war fuer den Shop gesperrt', $data['hinweise']);
        expectSame(0, (int) $db->fetchValue('SELECT parent FROM artikelkategorien WHERE id = 51'), 'ERP');
        $coupling->reconcile();
        expectSame([$names, [[], []], []], [nodeNames($store), shopSide($store, 104), transfers($db)], 'Shop');

        [$coupling, $store, $nodes] = $setup();
        $data = $edit(51, ['parent' => 36, 'ziel' => 'beide']);
        expectSame('filter', $data['status'], 'Below a linked category');
        expectNote('war fuer den Shop gesperrt', $data['hinweise']);
        $coupling->reconcile();
        expectSame([[[], []], []], [shopSide($store, 104), transfers($db)], 'Existing articles stay out');
        articleCategories($db, 100, ['hinzufuegen' => [51]]);
        expectSame([[$nodes['druckkopf'], $nodes['achsen']], [15, 51]], shopSide($store, 100), 'New assignment');

        $setup();
        expectApiError($db, 400, '"Platten" ist fuer den Shop freigegeben', 'PUT', '/v1/shopkategorien/51', [], ['shop' => 2, 'parent' => 80]);
        expectSame(['gesperrt', ['Kategorie ist fuer den Shop gesperrt']],
            array_values(array_intersect_key($edit(10, ['parent' => 36]), ['status' => 1, 'hinweise' => 1])), 'Blocked itself');

        // Moved below a blocked category in the user interface, the shop does not know yet.
        [$coupling] = apiShop($db);
        $db->exec('UPDATE artikelkategorien SET parent = 10 WHERE id = 36');
        expectSame('unentschieden', $edit(36, ['parent' => 0])['status'], 'The link has ended');

        [, $store] = apiShop($db);
        erpCategory($db, 60, 'Neuheiten');
        erpCategory($db, 61, 'Messe', 60);
        erpCategory($db, 62, 'Verwaist', 999);
        foreach ([[61, 0, '"Neuheiten > Messe" ist noch'], [61, 36, '"Neuheiten > Messe" ist noch'], [60, 36, '"Neuheiten" ist noch'],
            [62, 0, 'unter einer geloeschten'], [62, 36, 'unter einer geloeschten']] as [$id, $parent, $text]) {
            expectApiError($db, 400, $text, 'PUT', "/v1/shopkategorien/$id", [], ['shop' => 2, 'parent' => $parent]);
        }
        expectSame('unentschieden', $edit(61, ['parent' => 0, 'ziel' => 'erp'])['status'], 'ERP only');
    },
    'shop_only_follows_pending_erp_changes' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        unassignErp($db, 102, 37);
        $data = articleCategories($db, 102, ['hinzufuegen' => [$nodes['achsen']], 'filter_hinzufuegen' => [37], 'ziel' => 'shop']);
        expectNote('offene ERP-Aenderungen', $data['hinweise']);
        assignErp($db, 104, 37);
        $data = articleCategories($db, 104, ['entfernen' => [$nodes['achsen']], 'ziel' => 'shop']);
        expectSame(['geaendert', []], [$data['shop'], $data['shop_kategorien']], 'Response');
        // The released main category has no shop category yet, the next run would create it.
        assignErp($db, 101, 81);
        articleCategories($db, 101, ['filter_entfernen' => [81], 'ziel' => 'shop']);
        foreach ([1, 2] as $run) {
            $coupling->reconcile();
            expectSame([[$nodes['achsen']], [37]], shopSide($store, 102), "Kept, run $run");
            expectSame([[], [37]], shopSide($store, 104), "Removed, run $run");
            expectSame([22], $store->filtersOf(101), "Removed filter value, run $run");
        }
    },
    'both_ends_an_earlier_exception' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        $achsen = [[$nodes['achsen']], [37]];
        $druckkopf = [[$nodes['druckkopf']], [15]];
        $check = static function (int $id, array $body, string $erp, array $expected, string $name) use ($db, $coupling, $store): void {
            $data = articleCategories($db, $id, $body);
            expectSame([$erp, 'geaendert', true], [$data['erp'], $data['shop'], $data['uebertragung_vorgemerkt']], $name);
            expectSame($expected, shopSide($store, $id), "$name, shop");
            $coupling->reconcile();
            expectSame($expected, shopSide($store, $id), "$name, next run");
        };
        articleCategories($db, 104, ['hinzufuegen' => [37], 'ziel' => 'erp']);
        $check(104, ['hinzufuegen' => [37], 'ziel' => 'beide'], 'unveraendert', $achsen, 'Add after ERP only');
        articleCategories($db, 102, ['entfernen' => [37], 'ziel' => 'erp']);
        $check(102, ['entfernen' => [37]], 'unveraendert', [[], []], 'Remove after ERP only');
        articleCategories($db, 100, ['entfernen' => [$nodes['druckkopf']], 'filter_entfernen' => [15], 'hinzufuegen' => [$nodes['sonstiges']], 'ziel' => 'shop']);
        $check(100, ['hinzufuegen' => [15]], 'unveraendert', [[$nodes['sonstiges'], $nodes['druckkopf']], [15]], 'Add after shop only');
        articleCategories($db, 102, ['hinzufuegen' => [$nodes['achsen'], $nodes['sonstiges']], 'filter_hinzufuegen' => [37, 81], 'ziel' => 'shop']);
        $check(102, ['entfernen' => [37]], 'unveraendert', [[$nodes['sonstiges']], [81]], 'Remove after shop only');
        // Still justified by the other ERP category of the article.
        $check(103, ['entfernen' => [22]], 'geaendert', $druckkopf, 'Shared shop category');
        articleCategories($db, 103, ['entfernen' => [$nodes['druckkopf']], 'ziel' => 'shop']);
        $check(103, ['hauptkategorie' => 15], 'geaendert', $druckkopf, 'Main category');
        articleCategories($db, 103, ['entfernen' => [$nodes['druckkopf']], 'ziel' => 'shop']);
        articleCategories($db, 103, ['hinzufuegen' => [37]]);
        expectSame($achsen[0], $store->categoriesOf(103), 'An exception for another category stays');
    },
    'erp_only_leaves_earlier_changes_to_the_shop' => function () use ($db, $edit, $delete) {
        foreach (['erp', 'beide'] as $target) {
            [$coupling, $store] = apiShop($db);
            unassignErp($db, 102, 37);
            $delete(37, ['ziel' => $target]);
            foreach ([1, 2] as $run) {
                $coupling->reconcile();
                expectSame([[], []], shopSide($store, 102), "$target: run $run");
            }
        }
        foreach (['erp', 'beide'] as $target) {
            [$coupling, $store] = apiShop($db);
            articleCategories($db, 102, ['filter_entfernen' => [37], 'ziel' => 'shop']);
            unassignErp($db, 102, 37);
            $delete(37, ['ziel' => $target]);
            $coupling->reconcile();
            expectSame([[], []], shopSide($store, 102), "$target: without the filter value");
        }
        // Two main categories share the shop category.
        foreach (['erp', 'beide'] as $target) {
            [$coupling, $store] = apiShop($db);
            erpCategory($db, 60, 'Leer');
            assignErp($db, 104, 60);
            $coupling->link(60, $store->categoriesOf(100)[0], true);
            unassignErp($db, 104, 60);
            $delete(60, ['ziel' => $target]);
            $coupling->reconcile();
            expectSame([], $store->categoriesOf(104), "$target: shared shop category");
        }
        [$coupling, $store, $nodes] = apiShop($db);
        $db->exec("UPDATE artikelkategorien SET bezeichnung = 'Oberflaeche' WHERE id = 36");
        $edit(36, ['name' => 'Nur ERP', 'ziel' => 'erp']);
        $coupling->reconcile();
        expectSame('Oberflaeche', nodeNames($store)[$nodes['achsen']], 'Earlier name');

        [, $store, $nodes] = apiShop($db);
        expectSame([], $delete(81, ['ziel' => 'erp'])['hinweise'], 'Unused filter value');
        articleCategories($db, 102, ['entfernen' => [37], 'ziel' => 'erp']);
        $preview = $delete(37, ['ziel' => 'erp', 'vorschau' => 1]);
        expectNote('Filterwert "Riemen" entfaellt', $preview['hinweise']);
        expectSame($preview['hinweise'], $delete(37, ['ziel' => 'erp'])['hinweise'], 'Deleted');
        expectSame([$nodes['achsen']], $store->categoriesOf(102), 'The shop category stays');
    },
    'former_main_category_is_kept' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        couplingArticle($db, 110, [], '15_kat');
        couplingArticle($db, 111, [], '15_kat');
        couplingArticle($db, 112, [], '999_kat');
        $coupling->reconcile();
        articleCategories($db, 110, ['hauptkategorie' => 37]);
        expectSame(['erp' => [15, 37], 'typ' => '37_kat', 'haupt' => [37]], erpSide($db, 110), 'Kept');
        expectSame([[$nodes['druckkopf'], $nodes['achsen']], [15, 37]], shopSide($store, 110), 'Shop');
        articleCategories($db, 111, ['hauptkategorie' => 37, 'entfernen' => [15]]);
        expectSame(['erp' => [37], 'typ' => '37_kat', 'haupt' => [37]], erpSide($db, 111), 'Removed');
        articleCategories($db, 112, ['hauptkategorie' => 37]);
        expectSame([37], erpSide($db, 112)['erp'], 'Deleted category');
    },
    'transfer_all_continues_after_a_locked_article' => function () use ($db, $other) {
        [, $store, $nodes] = apiShop($db);
        $store->assign(104, [$nodes['achsen']]);
        $other->beginTransaction();
        $other->fetchValue('SELECT id FROM artikel WHERE id = 102 FOR UPDATE');
        $data = apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'uebertragen']);
        $other->rollBack();
        expectSame([4, [100, 101, 103, 104]], [$data['vorgemerkt'], transfers($db)], 'Queued');
        expectSame(['1 Artikel nicht vorgemerkt (Artikel-ID 102). Bitte spaeter erneut versuchen.'], $data['hinweise'], 'Notes');
        $data = apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'uebertragen']);
        expectSame([5, []], [$data['vorgemerkt'], $data['hinweise']], 'Repeated');
    },
    'transfer_all_names_products_without_category' => function () use ($db, $couple) {
        apiShop($db);
        $db->beginTransaction();
        for ($id = 1000; $id < 1020; $id++) {
            couplingArticle($db, $id);
        }
        couplingArticle($db, 1100, [], '', 1);
        $db->commit();
        $ids = implode(', ', [104, ...range(1000, 1018)]);
        expectSame(["Ohne Shop-Kategorie: 21 sichtbare Produkte (Artikel-ID $ids und weitere). In WooCommerce verlieren sie mit der Uebertragung alle Kategorien."],
            $couple('uebertragen')['hinweise'], 'Replace');
        $db->exec("UPDATE shopexport SET einstellungen_json = REPLACE(einstellungen_json, '\"replace\"', '\"additive\"')");
        expectSame(["Ohne Shop-Kategorie: 21 sichtbare Produkte (Artikel-ID $ids und weitere)."], $couple('uebertragen')['hinweise'], 'Additive');
    },
    'blocked_main_category_names_what_keeps_the_article' => function () use ($db) {
        [$coupling, $store] = apiShop($db);
        $before = shopSide($store, 103);
        $data = articleCategories($db, 103, ['hauptkategorie' => 10]);
        expectSame(['Kategorie ist fuer den Shop gesperrt. Der Artikel bleibt wegen "Duesen > Volcano", "Hotends > Heatbreaks" in der Shop-Kategorie "Druckkopf".'],
            $data['hinweise'], 'Other categories');
        expectSame(['unveraendert', $before], [$data['shop'], shopSide($store, 103)], 'Shop');
        $data = articleCategories($db, 102, ['hauptkategorie' => 10, 'entfernen' => [37]]);
        expectSame([['Kategorie ist fuer den Shop gesperrt'], [[], []]], [$data['hinweise'], shopSide($store, 102)], 'No other category');
    },
    'article_below_an_undecided_category' => function () use ($db, $couple) {
        $setup = static function (string $statement) use ($db): array {
            $shop = apiShop($db);
            erpCategory($db, 60, 'Neuheiten');
            $db->exec($statement);
            $shop[0]->reconcile();
            return $shop;
        };
        $top = 'UPDATE artikelkategorien SET parent = 0 WHERE id = 15';
        $settled = static function (object $coupling, ShopCategoryStore $store, int $id, array $expected, string $name): void {
            expectSame($expected, shopSide($store, $id), $name);
            $coupling->reconcile();
            expectSame($expected, shopSide($store, $id), "$name, next run");
        };
        // An explicit removal applies to the shop, and a later assignment is mirrored again.
        [$coupling, $store, $nodes] = $setup('INSERT INTO artikelbaum_artikel (artikel, kategorie) VALUES (102, 60)');
        articleCategories($db, 102, ['entfernen' => [37]]);
        $settled($coupling, $store, 102, [[], []], 'Removed');
        assignErp($db, 102, 37);
        $coupling->reconcile();
        $settled($coupling, $store, 102, [[$nodes['achsen']], [37]], 'Assigned again');

        [$coupling, $store, $nodes] = $setup($top);
        articleCategories($db, 103, ['entfernen' => [22]]);
        $settled($coupling, $store, 103, [[$nodes['druckkopf']], [15]], 'Undecided category stays');
        articleCategories($db, 100, ['hinzufuegen' => [37], 'ziel' => 'erp']);
        $settled($coupling, $store, 100, [[$nodes['druckkopf']], [15]], 'ERP only');
        $couple('sperren', ['gesperrt' => [15]]);
        $settled($coupling, $store, 100, [[], []], 'Decided after ERP only');

        [$coupling, $store, $nodes] = $setup($top);
        articleCategories($db, 100, ['entfernen' => [15], 'hinzufuegen' => [60], 'ziel' => 'erp']);
        $settled($coupling, $store, 100, [[$nodes['druckkopf']], [15]], 'ERP only, other undecided category');
        articleCategories($db, 103, ['entfernen' => [15]]);
        $settled($coupling, $store, 103, [[$nodes['druckkopf']], [22]], 'Undecided category removed');
    },
    'switch_without_decisions_is_not_coupled' => function () use ($db) {
        $nodes = resetCoupling($db);
        grantPermissions($db, CATEGORY_API_PERMISSIONS);
        $db->exec("UPDATE shopexport SET einstellungen_json = REPLACE(einstellungen_json, '\"shopCategoryTree\"', '\"categoryCoupling\":\"1\",\"shopCategoryTree\"')");
        foreach (['', '/kopplung'] as $path) {
            expectSame(false, apiData($db, 'GET', "/v1/shopkategorien$path", ['shop' => 2])['kopplung'], "Overview $path");
        }
        foreach ([
            ['POST', '/v1/shopkategorien', ['name' => 'Neu', 'parent' => 0, 'ziel' => 'beide']],
            ['PUT', '/v1/shopkategorien/36', ['name' => 'Neu', 'ziel' => 'beide']],
            ['PUT', '/v1/artikel/100/kategorien', ['hinzufuegen' => [37], 'ziel' => 'beide']],
            ['PUT', '/v1/shopkategorien/kopplung', ['aktion' => 'sperren', 'gesperrt' => [36]]],
            ['PUT', '/v1/shopkategorien/kopplung', ['aktion' => 'uebertragen']],
        ] as [$method, $path, $body]) {
            expectApiError($db, 400, 'aktion=einschalten', $method, $path, [], $body + ['shop' => 2]);
        }
        expectApiError($db, 400, 'aktion=einschalten', 'DELETE', '/v1/shopkategorien/81', ['shop' => 2, 'ziel' => 'beide']);
        expectApiError($db, 400, 'aktion=einschalten', 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'einschalten']);
        $data = articleCategories($db, 100, ['hinzufuegen' => [37]]);
        expectSame(['erp', false, 'unveraendert'], [$data['ziel'], $data['kopplung'], $data['shop']], 'Default');
        expectNote('aktion=einschalten', $data['hinweise']);
        $created = apiData($db, 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'Neu', 'parent' => 0], 201);
        expectSame(['erp', false, 'nur_erp'], [$created['ziel'], $created['kopplung'], $created['status']], 'Created');
        $link = ['verknuepfungen' => [['erp' => 36, 'shop' => $nodes['achsen']]]];
        $couple = static fn (string $action): array
            => apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [], $link + ['shop' => 2, 'aktion' => $action])['kopplung'] ? ['an'] : ['aus'];
        expectSame(['an'], $couple('einschalten'), 'Enabled');
        expectSame(['aus'], $couple('loesen'), 'Without the last decision');
    },
    'shop_category_is_changed_alone' => function () use ($db, $edit, $delete) {
        [$coupling, $store, $nodes] = apiShop($db);
        $erp = $db->fetchAll('SELECT * FROM artikelkategorien ORDER BY id');
        $created = apiData($db, 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'Aktion', 'parent' => $nodes['achsen'], 'ziel' => 'shop'], 201);
        expectSame(['erp_id' => null, 'shop_id' => $nodes['sonstiges'] + 1, 'status' => 'nur_shop', 'ziel' => 'shop', 'kopplung' => true, 'hinweise' => []], $created, 'Created');
        expectSame('verknuepft', $edit($nodes['achsen'], ['name' => 'Achsen & Riemen', 'ziel' => 'shop'])['status'], 'Renamed');
        $edit($created['shop_id'], ['parent' => 0, 'ziel' => 'shop']);
        $coupling->reconcile();
        expectSame(['Druckkopf', 'Achsen & Riemen', 'Sonstiges', 'Aktion'], array_column($store->tree(), 'name'), 'Moved to the end');
        expectSame([true, true], [$store->pendingTreeSync() !== null, $store->hasPendingExportInvalidations()], 'Pending export');
        expectSame(true, $delete($created['shop_id'], ['ziel' => 'shop'])['geloescht'], 'Deleted');
        expectSame($erp, $db->fetchAll('SELECT * FROM artikelkategorien ORDER BY id'), 'ERP');
        expectApiError($db, 404, 'Shop-Kategorie 999', 'DELETE', '/v1/shopkategorien/999', ['shop' => 2, 'ziel' => 'shop']);
        expectApiError($db, 400, '999', 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'X', 'parent' => 999, 'ziel' => 'shop']);
    },
    'deletion_explains_what_stays' => function () use ($db, $delete) {
        [$coupling, $store, $nodes] = apiShop($db);
        assignErp($db, 104, 36);
        $coupling->reconcile();
        // Both articles left their category in the user interface, but the shop does not know yet.
        $db->exec('DELETE FROM artikelbaum_artikel WHERE artikel IN (102, 104)');
        expectSame(true, $delete(37)['geloescht'], 'Subcategory');
        expectSame([[], []], shopSide($store, 102), 'Article of the subcategory');
        $preview = $delete(36, ['vorschau' => 1]);
        $deleted = $delete(36);
        expectSame(['id' => 501, 'alt' => '/achsen/', 'neu' => '/shop/'], $deleted['weiterleitung'], 'Pending removal');
        expectSame($deleted, array_replace($preview, ['geloescht' => true]), 'Preview of a pending removal');
        expectSame([], $store->categoriesOf(104), 'Article of the main category');

        $setups = [
            'shared category' => [],
            'shop only article' => ['DELETE FROM artikelkategorien WHERE id = 37', 'DELETE FROM artikelbaum_artikel WHERE kategorie = 37'],
        ];
        foreach ($setups as $name => $statements) {
            [, $store, $nodes] = apiShop($db);
            $store->assign(104, [$nodes['achsen']]);
            array_map($db->exec(...), $statements);
            erpCategory($db, 60, 'Leer');
            [$id, $node] = $statements === [] ? [60, $nodes['druckkopf']] : [36, $nodes['achsen']];
            if ($statements === []) {
                apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [],
                    ['shop' => 2, 'aktion' => 'verknuepfen', 'bestand' => 'belassen', 'verknuepfungen' => [['erp' => 60, 'shop' => $node]]]);
            }
            $preview = $delete($id, ['vorschau' => 1]);
            $deleted = $delete($id);
            expectSame([true, null], [str_contains($deleted['grund'], 'bleibt mit ihren Artikeln bestehen'), $deleted['weiterleitung']], $name);
            expectSame($deleted, array_replace($preview, ['geloescht' => true]), "$name, preview");
            expectSame(true, isset(nodeNames($store)[$node]), "$name, node");
        }

        [$coupling, $store, $nodes] = apiShop($db);
        $db->exec('DELETE FROM artikelkategorien WHERE id = 37');
        $db->exec('DELETE FROM artikelbaum_artikel WHERE kategorie = 37');
        $store->assign(102, []);
        $deleted = $delete(36, ['ziel' => 'erp']);
        $coupling->reconcile();
        expectSame([null, true], [$deleted['weiterleitung'], isset(nodeNames($store)[$nodes['achsen']])], 'ERP only keeps the shop category');
        erpCategory($db, 60, 'Neuheiten');
        expectSame(true, $delete(60)['geloescht'], 'Undecided category without a shop part');
        $db->exec("UPDATE artikel SET typ = '81_kat' WHERE id = 105");
        expectApiError($db, 400, '1 Variante', 'DELETE', '/v1/shopkategorien/81', ['shop' => 2]);
        expectApiError($db, 404, 'ERP-Kategorie 60', 'DELETE', '/v1/shopkategorien/60', ['shop' => 2]);
    },
    'full_redirect_list' => function () use ($db, $delete) {
        [, $store, $nodes] = apiShop($db);
        $store->assign(102, []);
        $key = ['name' => 'woocommerce_category_redirects_2'];
        $entry = static fn (string $slug, string $status, int $length = 5): array
            => ['name' => str_repeat('x', $length), 'slug' => $slug, 'datum' => '2026-12-17', 'ziel' => 0, 'status' => $status];
        $redirects = [1001 => $entry('alt', 'offen')];
        for ($id = 1002; strlen(json_encode($redirects, JSON_UNESCAPED_SLASHES)) < 64700; $id++) {
            $redirects[$id] = $entry("alt-$id", 'offen');
        }
        $redirects[1001]['name'] = str_repeat('x', 5 + 64997 - strlen(json_encode($redirects, JSON_UNESCAPED_SLASHES)));
        $db->perform('INSERT INTO konfiguration (name, wert, adresse, firma) VALUES (:name, :wert, 0, 0)', $key + ['wert' => json_encode($redirects, JSON_UNESCAPED_SLASHES)]);
        $preview = $delete($nodes['achsen'], ['ziel' => 'shop', 'vorschau' => 1]);
        expectSame([false, true], [$preview['loeschbar'], str_contains($preview['grund'], 'Liste der Weiterleitungen ist voll')], 'Preview');
        expectApiError($db, 400, 'Liste der Weiterleitungen ist voll', 'DELETE', '/v1/shopkategorien/' . $nodes['achsen'], ['shop' => 2, 'ziel' => 'shop']);
        $changed = apiData($db, 'PUT', '/v1/shopkategorien/weiterleitungen/1002', [], ['shop' => 2, 'status' => 'verworfen']);
        expectSame(['id' => 1002, 'name' => 'xxxxx', 'slug' => 'alt-1002', 'datum' => '2026-12-17', 'zielKategorie' => 0, 'zielSlug' => '', 'status' => 'verworfen',
            'noch_aktiv' => false, 'hinfaellig' => false, 'alt' => '/alt-1002/', 'neu' => '/shop/'], $changed, 'Entry');
        expectSame(false, in_array(1002, array_column($store->redirects(), 'id'), true), 'The closed entry made room');
        expectApiError($db, 404, 'Weiterleitung 1002', 'PUT', '/v1/shopkategorien/weiterleitungen/1002', [], ['shop' => 2, 'status' => 'offen']);
        expectApiError($db, 400, 'Status', 'PUT', '/v1/shopkategorien/weiterleitungen/1003', [], ['shop' => 2, 'status' => 'fertig']);
        expectApiError($db, 400, '999', 'PUT', '/v1/shopkategorien/weiterleitungen/1003', [], ['shop' => 2, 'ziel_kategorie' => 999]);
    },
    'invalid_input_is_rejected' => function () use ($db) {
        [, , $nodes] = apiShop($db);
        erpCategory($db, 39, 'Verwaist', 999);
        $article = '/v1/artikel/100/kategorien';
        $coupling = '/v1/shopkategorien/kopplung';
        foreach ([
            ['PUT', $article, '[]'], ['PUT', $article, '{'], ['PUT', $article, 'null'], ['PUT', $article, []],
            ['PUT', $article, ['shop' => 2]], ['PUT', $article, ['shop' => 0, 'hinzufuegen' => [37]]],
            ['PUT', $article, ['hinzufuegen' => [37]]], ['PUT', $article, ['shop' => 2, 'hinzufuegen' => 37]],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => ['x37']]], ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [true]]],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [37], 'ziehl' => 'erp']],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [37], 'ziel' => 'alle']],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [37], 'entfernen' => [37]]],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [999]]], ['PUT', $article, ['shop' => 2, 'entfernen' => [999]]],
            ['PUT', $article, ['shop' => 2, 'hinzufuegen' => [39]]],
            ['PUT', $article, ['shop' => 2, 'filter_hinzufuegen' => [37]]],
            ['PUT', $article, ['shop' => 2, 'ziel' => 'shop', 'hauptkategorie' => 37]],
            ['PUT', $article, ['shop' => 2, 'ziel' => 'shop', 'hinzufuegen' => [999]]],
            ['PUT', $article, ['shop' => 2, 'ziel' => 'shop', 'filter_hinzufuegen' => [36]]],
            ['PUT', $article, ['shop' => 2, 'ziel' => 'shop', 'filter_hinzufuegen' => [51]]],
            ['POST', '/v1/shopkategorien', ['shop' => 2, 'name' => 'X']],
            ['POST', '/v1/shopkategorien', ['shop' => 2, 'name' => '  ', 'parent' => 0]],
            ['POST', '/v1/shopkategorien', ['shop' => 2, 'name' => str_repeat('x', 65), 'parent' => 0]],
            ['POST', '/v1/shopkategorien', ['shop' => 2, 'name' => "Neu \u{1F600}", 'parent' => 0]],
            ['POST', '/v1/shopkategorien', ['shop' => 2, 'name' => 'X', 'parent' => 999]],
            ['PUT', '/v1/shopkategorien/36', ['shop' => 2]],
            ['PUT', $coupling, ['shop' => 2, 'aktion' => 'alles']], ['PUT', $coupling, ['shop' => 2, 'aktion' => 'sperren']],
            ['PUT', $coupling, ['shop' => 2, 'aktion' => 'sperren', 'freigegeben' => [36]]],
            ['PUT', $coupling, ['shop' => 2, 'aktion' => 'verknuepfen', 'verknuepfungen' => [['erp' => 36, 'shop' => 1]]]],
            ['PUT', $coupling, ['shop' => 2, 'aktion' => 'verknuepfen', 'bestand' => 'belassen', 'verknuepfungen' => [['erp' => 36]]]],
            ['PUT', $coupling, ['shop' => 2, 'aktion' => 'einschalten', 'verknuepfungen' => [['erp' => 36, 'shop' => $nodes['achsen']]]]],
            ['PUT', '/v1/shopkategorien/weiterleitungen/1', ['shop' => 2]],
        ] as [$method, $path, $body]) {
            expectApiError($db, 400, '', $method, $path, [], $body);
        }
        expectApiError($db, 400, 'vorschau', 'DELETE', '/v1/shopkategorien/37', ['shop' => 2, 'vorschau' => 'ja']);
        expectApiError($db, 400, 'shop', 'GET', '/v1/shopkategorien');
        expectApiError($db, 404, 'Artikel 999', 'PUT', '/v1/artikel/999/kategorien', [], ['shop' => 2, 'hinzufuegen' => [37]]);
        $db->exec("UPDATE shopexport SET modulename = 'shopimporter_shopware6' WHERE id = 3");
        foreach ([3, 99] as $shop) {
            expectApiError($db, 400, "Shop $shop ist kein WooCommerce-Shop", 'GET', '/v1/shopkategorien', ['shop' => $shop]);
        }
        $db->exec('UPDATE shopexport SET geloescht = 1 WHERE id = 2');
        expectApiError($db, 400, 'wurde geloescht', 'PUT', $article, [], ['shop' => 2, 'hinzufuegen' => [37]]);
    },
    'whole_transaction_is_repeated_once' => function () use ($db) {
        $db->exec('SET SESSION innodb_snapshot_isolation = ON');
        [, $store, $nodes] = apiShop($db);
        $proxy = new InterceptingDatabase($db);
        $command = new CategoryCommand($proxy, 2);
        $insert = 'INSERT INTO shopexport_artikeluebertragen';
        $proxy->before($insert, static fn () => throw new QueryFailureException('Deadlock', 1213));
        $data = $command->assignArticle(100, [37], [], [], [], null, 'beide');
        expectSame(['geaendert', 'geaendert'], [$data['erp'], $data['shop']], 'Repeated');
        expectSame([[$nodes['druckkopf'], $nodes['achsen']], [15, 37]], shopSide($store, 100), 'Shop');

        $before = databaseContent($db);
        $proxy->hooks = [];
        $proxy->before($insert, static fn () => throw new QueryFailureException('Deadlock', 1213), 3);
        try {
            $command->assignArticle(101, [37], [], [], [], null, 'beide');
            throw new LogicException('Missing error');
        } catch (QueryFailureException) {
            expectSame(1, $proxy->hooks[0][2], 'Attempts');
        }
        expectSame([$before, false], [databaseContent($db), $db->inTransaction()], 'Rolled back');
    },
    'conflict_is_reported_without_sql' => function () use ($db, $other) {
        apiShop($db);
        $other->beginTransaction();
        $other->fetchValue('SELECT id FROM artikel WHERE id = 100 FOR UPDATE');
        $response = callApi($db, 'PUT', '/v1/artikel/100/kategorien', [], ['shop' => 2, 'hinzufuegen' => [37]]);
        $other->rollBack();
        expectSame([409, 'Eine andere Aenderung laeuft gerade. Es wurde nichts geaendert. Bitte erneut versuchen.'],
            [$response['status'], $response['error']['message']], 'Response');
        expectSame([15], erpSide($db, 100)['erp'], 'ERP');
    },
    'checks_hold_under_the_locks' => function () use ($db, $other, $expectLocked) {
        $db->exec('SET SESSION innodb_snapshot_isolation = OFF');
        $expectRejected = static function (callable $call, string $text) use ($db): void {
            expectDomainException($call, $text);
            expectSame(false, $db->inTransaction(), 'Closed');
        };
        // A change right before a lock is taken must be seen.
        apiShop($db);
        $proxy = new InterceptingDatabase($db);
        $proxy->before('FROM artikelkategorien', static fn () => $other->exec('UPDATE artikelkategorien SET geloescht = 1 WHERE id = 37'));
        $expectRejected(fn () => (new CategoryCommand($proxy, 2))->assignArticle(100, [37], [], [], [], null, 'beide'), '37 wurde nicht gefunden');
        apiShop($db);
        $proxy = new InterceptingDatabase($db);
        $proxy->before("WHERE typ = :type", static fn () => assignErp($other, 104, 81));
        $expectRejected(fn () => (new CategoryCommand($proxy, 2))->delete(81, 'erp', false), '1 Artikel');
        apiShop($db);
        $proxy = new InterceptingDatabase($db);
        $proxy->before('FROM artikel WHERE id = :article', static fn () => $other->exec('UPDATE artikel SET variante = 1, variante_von = 101 WHERE id = 104'));
        $expectRejected(fn () => (new CategoryCommand($proxy, 2))->assignArticle(104, [37], [], [], [], null, 'beide'), 'Hauptartikel A-101');

        // From then on nobody else can change what has been checked.
        apiShop($db);
        $proxy = new InterceptingDatabase($db);
        $proxy->before('SET geloescht = 1', static function () use ($other, $expectLocked): void {
            $expectLocked(fn () => assignErp($other, 104, 81));
            $expectLocked(fn () => $other->exec("UPDATE artikel SET typ = '81_kat' WHERE id = 104"));
            $expectLocked(fn () => erpCategory($other, 82, 'Neu', 81));
        });
        expectSame(true, (new CategoryCommand($proxy, 2))->delete(81, 'beide', false)['geloescht'], 'Deleted');
        expectSame([0], [$proxy->hooks[0][2]], 'Hook ran');
    },
]);
