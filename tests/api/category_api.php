<?php

require __DIR__ . '/fixtures/category_api.php';

$db = apiTestDatabase();
createTemporaryTables($db, CATEGORY_API_TABLES);

runApiTests([
    'both_changes_erp_category_and_filter' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        $data = articleCategories($db, 100, ['hinzufuegen' => [37]]);
        expectSame([
            'erp' => 'geaendert', 'shop' => 'geaendert', 'ziel' => 'beide',
            'shop_kategorien' => [['id' => $nodes['druckkopf'], 'name' => 'Druckkopf'], ['id' => $nodes['achsen'], 'name' => 'Achsen']],
            'filter' => [['erp_id' => 15, 'name' => 'Volcano'], ['erp_id' => 37, 'name' => 'Riemen']],
            'uebertragung_vorgemerkt' => true, 'kopplung' => true, 'hinweise' => [],
        ], $data, 'Response');
        expectSame(['erp' => [15, 37], 'typ' => '', 'haupt' => []], erpSide($db, 100), 'ERP');
        expectSame([[$nodes['druckkopf'], $nodes['achsen']], [15, 37]], shopSide($store, 100), 'Shop');
        expectSame([[100], ''], [transfers($db), articleHash($db, 100)], 'Transfer');
        $before = databaseContent($db);
        expectSame(0, $coupling->reconcile()['artikel'], 'Next run');
        $again = articleCategories($db, 100, ['hinzufuegen' => [37]]);
        expectSame(['unveraendert', 'unveraendert', true], [$again['erp'], $again['shop'], $again['uebertragung_vorgemerkt']], 'Repeated');
        expectSame($before, databaseContent($db), 'Nothing written');
        $removed = articleCategories($db, 100, ['entfernen' => [37], 'ziel' => 'beide']);
        expectSame(['geaendert', 'geaendert'], [$removed['erp'], $removed['shop']], 'Removed');
        expectSame([[$nodes['druckkopf']], [15]], shopSide($store, 100), 'Shop after removal');
        expectSame([100], transfers($db), 'Still one transfer');
    },
    'erp_only_survives_next_run' => function () use ($db) {
        [$coupling, $store] = apiShop($db);
        $before = shopSide($store, 100);
        $data = articleCategories($db, 100, ['hinzufuegen' => [37], 'entfernen' => [15], 'ziel' => 'erp']);
        expectSame(['geaendert', 'unveraendert', false], [$data['erp'], $data['shop'], $data['uebertragung_vorgemerkt']], 'Response');
        expectSame([37], erpSide($db, 100)['erp'], 'ERP');
        foreach ([1, 2] as $run) {
            expectSame(0, $coupling->reconcile()['artikel'], "Run $run");
            expectSame($before, shopSide($store, 100), "Shop after run $run");
        }
        expectSame([], transfers($db), 'Transfers');
    },
    'erp_only_keeps_pending_change' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        assignErp($db, 104, 37);
        $data = articleCategories($db, 104, ['hinzufuegen' => [15], 'ziel' => 'erp']);
        expectSame(['geaendert', 'geaendert', true], [$data['erp'], $data['shop'], $data['uebertragung_vorgemerkt']], 'Response');
        expectNote('offene ERP-Aenderungen', $data['hinweise']);
        $coupling->reconcile();
        expectSame([[$nodes['achsen']], [37]], shopSide($store, 104), 'Shop');
        expectSame([15, 37], erpSide($db, 104)['erp'], 'ERP');
    },
    'shop_only_leaves_erp' => function () use ($db) {
        [$coupling, $store, $nodes] = apiShop($db);
        $before = erpSide($db, 100);
        $data = articleCategories($db, 100, ['hinzufuegen' => [$nodes['sonstiges']], 'entfernen' => [$nodes['druckkopf']],
            'filter_hinzufuegen' => [37], 'filter_entfernen' => [15], 'ziel' => 'shop']);
        expectSame(['unveraendert', 'geaendert', true], [$data['erp'], $data['shop'], $data['uebertragung_vorgemerkt']], 'Response');
        expectSame($before, erpSide($db, 100), 'ERP');
        $coupling->reconcile();
        expectSame([[$nodes['sonstiges']], [37]], shopSide($store, 100), 'Shop');
        expectSame([[100], ''], [transfers($db), articleHash($db, 100)], 'Transfer');
    },
    'undecided_main_writes_nothing' => function () use ($db) {
        apiShop($db);
        erpCategory($db, 60, 'Neuheiten');
        erpCategory($db, 61, 'Messe', 60);
        $text = 'Fuer "Neuheiten > Messe" ist noch nicht festgelegt, ob sie in den Shop darf.'
            . ' Verknuepfen, freigeben oder sperren, oder ziel=erp angeben.';
        foreach ([['hinzufuegen' => [37, 61]], ['hauptkategorie' => 61]] as $body) {
            expectApiError($db, 400, $text, 'PUT', '/v1/artikel/100/kategorien', [], $body + ['shop' => 2]);
        }
        expectApiError($db, 400, $text, 'PUT', '/v1/shopkategorien/61', [], ['shop' => 2, 'name' => 'Neu']);
        expectApiError($db, 400, 'Fuer "Neuheiten" ist noch', 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'Neu', 'parent' => 60]);
    },
    'blocked_main_changes_erp_only' => function () use ($db) {
        [, $store] = apiShop($db);
        $before = shopSide($store, 100);
        $data = articleCategories($db, 100, ['hinzufuegen' => [51]]);
        expectSame(['geaendert', 'unveraendert', ['Kategorie ist fuer den Shop gesperrt']],
            [$data['erp'], $data['shop'], $data['hinweise']], 'Response');
        expectSame([15, 51], erpSide($db, 100)['erp'], 'ERP');
        expectSame($before, shopSide($store, 100), 'Shop');
    },
    'failure_in_shop_rolls_back_erp' => function () use ($db) {
        apiShop($db);
        $db->exec("UPDATE konfiguration SET wert = '{\"categories\":[' WHERE name = 'woocommerce_article_2_100'");
        expectApiError($db, 500, 'beschaedigt', 'PUT', '/v1/artikel/100/kategorien', [], ['shop' => 2, 'hinzufuegen' => [37]]);
    },
    'default_without_coupling_is_erp' => function () use ($db) {
        $nodes = resetCoupling($db);
        grantPermissions($db, CATEGORY_API_PERMISSIONS);
        $config = couplingConfig($db);
        $data = articleCategories($db, 100, ['hinzufuegen' => [37]]);
        expectSame(['erp', false, 'geaendert', 'unveraendert'], [$data['ziel'], $data['kopplung'], $data['erp'], $data['shop']], 'Response');
        expectNote('Kopplung ist ausgeschaltet', $data['hinweise']);
        $created = apiData($db, 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'Neu', 'parent' => 0], 201);
        expectSame(['erp', false, 'nur_erp', null], [$created['ziel'], $created['kopplung'], $created['status'], $created['shop_id']], 'Created');
        expectSame($config, couplingConfig($db), 'Shop data');
        expectApiError($db, 400, 'ziel=beide', 'PUT', '/v1/artikel/100/kategorien', [], ['shop' => 2, 'hinzufuegen' => [22], 'ziel' => 'beide']);
        $data = articleCategories($db, 100, ['hinzufuegen' => [$nodes['achsen']], 'ziel' => 'shop']);
        expectSame('geaendert', $data['shop'], 'The shop tree is enough for ziel=shop');
        $db->exec("UPDATE shopexport SET einstellungen_json = '{\"felder\":{}}'");
        expectApiError($db, 400, 'ziel=shop', 'PUT', '/v1/artikel/100/kategorien', [],
            ['shop' => 2, 'hinzufuegen' => [$nodes['sonstiges']], 'ziel' => 'shop']);
    },
    'main_category_only_when_named' => function () use ($db) {
        [, $store, $nodes] = apiShop($db);
        $db->exec("UPDATE artikel SET typ = '15_kat' WHERE id = 100");
        articleCategories($db, 100, ['hinzufuegen' => [22]]);
        expectSame(['erp' => [15, 22], 'typ' => '15_kat', 'haupt' => []], erpSide($db, 100), 'Unchanged');
        expectApiError($db, 400, 'hauptkategorie', 'PUT', '/v1/artikel/100/kategorien', [], ['shop' => 2, 'entfernen' => [15]]);
        articleCategories($db, 100, ['hauptkategorie' => 37, 'entfernen' => [15]]);
        expectSame(['erp' => [22, 37], 'typ' => '37_kat', 'haupt' => [37]], erpSide($db, 100), 'Changed');
        expectSame([[$nodes['druckkopf'], $nodes['achsen']], [22, 37]], shopSide($store, 100), 'Shop');
        articleCategories($db, 100, ['hauptkategorie' => 22]);
        expectSame(['erp' => [22, 37], 'typ' => '22_kat', 'haupt' => [22]], erpSide($db, 100), 'Flag moved');
    },
    'create_main_and_sub' => function () use ($db) {
        [$coupling, $store] = apiShop($db);
        $db->exec('UPDATE artikelkategorien SET projekt = 7 WHERE id = 14');
        $names = nodeNames($store);
        $main = apiData($db, 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => ' Filament ', 'parent' => 0], 201);
        expectSame([null, 'freigegeben', 'beide', true, []],
            [$main['shop_id'], $main['status'], $main['ziel'], $main['kopplung'], $main['hinweise']], 'Main');
        $sub = apiData($db, 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'Revo', 'parent' => 14, 'ziel' => 'beide'], 201);
        expectSame([null, 'filter'], [$sub['shop_id'], $sub['status']], 'Sub');
        $row = $db->fetchRow('SELECT * FROM artikelkategorien WHERE id = :id', ['id' => $sub['erp_id']]);
        expectSame(['Revo', 14, 7, 0, '', ''], [$row['bezeichnung'], (int) $row['parent'], (int) $row['projekt'], (int) $row['geloescht'],
            $row['next_nummer'], $row['steuer_erloese_inland_normal']], 'Row');
        expectSame('Filament', $db->fetchValue('SELECT bezeichnung FROM artikelkategorien WHERE id = :id', ['id' => $main['erp_id']]), 'Trimmed');
        $coupling->reconcile();
        expectSame($names, nodeNames($store), 'Nodes');
        expectApiError($db, 400, 'ID 15', 'POST', '/v1/shopkategorien', [], ['shop' => 2, 'name' => 'volcano', 'parent' => 36]);

        $data = articleCategories($db, 104, ['hinzufuegen' => [$main['erp_id']]]);
        expectSame(['Filament'], array_column($data['shop_kategorien'], 'name'), 'Created with the first visible product');
        expectSame(['geaendert', true, [104]], [$data['shop'], $data['uebertragung_vorgemerkt'], transfers($db)], 'Queued');
    },
    'move_below_descendant_is_rejected' => function () use ($db) {
        [, $store, $nodes] = apiShop($db);
        erpCategory($db, 38, 'GT2', 37);
        foreach ([36, 37, 38] as $parent) {
            expectApiError($db, 400, 'unter sich selbst', 'PUT', '/v1/shopkategorien/36', [], ['shop' => 2, 'parent' => $parent]);
        }
        $child = $store->create('Unter Achsen', $nodes['achsen']);
        expectApiError($db, 400, 'unter sich selbst', 'PUT', '/v1/shopkategorien/' . $nodes['achsen'], [],
            ['shop' => 2, 'parent' => $child, 'ziel' => 'shop']);
    },
    'delete_preview_writes_nothing' => function () use ($db) {
        [, , $nodes] = apiShop($db);
        $before = databaseContent($db);
        $preview = static fn (int $id, string $target): array
            => apiData($db, 'DELETE', "/v1/shopkategorien/$id", ['shop' => 2, 'ziel' => $target, 'vorschau' => 1]);
        $used = $preview(36, 'beide');
        expectSame([false, 1, 0, false], [$used['loeschbar'], $used['unterkategorien'], $used['artikel'], $used['geloescht']], 'Parent');
        $used = $preview(37, 'erp');
        expectSame([false, 0, 1], [$used['loeschbar'], $used['unterkategorien'], $used['artikel']], 'Used');
        $used = $preview($nodes['achsen'], 'shop');
        expectSame([false, 0, 1], [$used['loeschbar'], $used['unterkategorien'], $used['artikel']], 'Used shop category');
        $free = $preview($nodes['sonstiges'], 'shop');
        expectSame([true, null, false], [$free['loeschbar'], $free['grund'], $free['geloescht']], 'Free shop category');
        expectSame($before, databaseContent($db), 'Database');
        expectApiError($db, 400, '1 Unterkategorie', 'DELETE', '/v1/shopkategorien/36', ['shop' => 2]);
        expectApiError($db, 400, '1 Artikel', 'DELETE', '/v1/shopkategorien/37', ['shop' => 2]);
    },
    'delete_lists_redirect' => function () use ($db) {
        [, $store, $nodes] = apiShop($db);
        articleCategories($db, 102, ['entfernen' => [37]]);
        apiData($db, 'DELETE', '/v1/shopkategorien/37', ['shop' => 2]);
        $before = databaseContent($db);
        $preview = apiData($db, 'DELETE', '/v1/shopkategorien/36', ['shop' => 2, 'vorschau' => 1]);
        expectSame($before, databaseContent($db), 'Database after preview');
        $deleted = apiData($db, 'DELETE', '/v1/shopkategorien/36', ['shop' => 2]);
        expectSame(['loeschbar' => true, 'grund' => null, 'unterkategorien' => 0, 'artikel' => 0,
            'weiterleitung' => ['id' => 501, 'alt' => '/achsen/', 'neu' => '/shop/'], 'hinweise' => [],
            'ziel' => 'beide', 'kopplung' => true, 'geloescht' => true], $deleted, 'Deleted');
        expectSame(array_replace($deleted, ['geloescht' => false]), $preview, 'The preview names the same result');
        expectSame(false, isset(nodeNames($store)[$nodes['achsen']]), 'Node');
        $list = apiData($db, 'GET', '/v1/shopkategorien/weiterleitungen', ['shop' => 2]);
        expectSame([['/achsen/', '/shop/', 'offen', true]], array_map(
            static fn (array $entry): array => [$entry['alt'], $entry['neu'], $entry['status'], $entry['noch_aktiv']], $list), 'List');
        $changed = apiData($db, 'PUT', '/v1/shopkategorien/weiterleitungen/501', [],
            ['shop' => 2, 'ziel_kategorie' => $nodes['druckkopf'], 'status' => 'erledigt']);
        expectSame(['/achsen/', '/druckkopf/', 'erledigt'], [$changed['alt'], $changed['neu'], $changed['status']], 'Changed');
        expectSame([$changed], apiData($db, 'GET', '/v1/shopkategorien/weiterleitungen', ['shop' => 2]), 'Stored');
    },
    'transfer_all_queues_visible_products' => function () use ($db) {
        apiShop($db);
        couplingArticle($db, 110, [], '', 1);
        couplingArticle($db, 111, [], '', 0, 0);
        foreach ([1, 2] as $run) {
            $data = apiData($db, 'PUT', '/v1/shopkategorien/kopplung', [], ['shop' => 2, 'aktion' => 'uebertragen']);
            expectSame(['kopplung' => true, 'artikel_geaendert' => 0, 'vorgemerkt' => 5, 'hinweise' => [
                'Ohne Shop-Kategorie: 1 sichtbares Produkt (Artikel-ID 104). In WooCommerce verliert es mit der Uebertragung alle Kategorien.',
            ]], $data, "Run $run");
            expectSame([100, 101, 102, 103, 104], transfers($db), 'Transfers');
        }
    },
    'variant_is_rejected' => function () use ($db) {
        [, , $nodes] = apiShop($db);
        foreach (['beide' => 37, 'erp' => 37, 'shop' => $nodes['achsen']] as $target => $category) {
            expectApiError($db, 400, 'Hauptartikel A-100', 'PUT', '/v1/artikel/105/kategorien', [],
                ['shop' => 2, 'hinzufuegen' => [$category], 'ziel' => $target]);
        }
    },
    'no_secrets_in_responses' => function () use ($db) {
        apiShop($db);
        $list = apiData($db, 'GET', '/v1/shopkategorien', ['shop' => 2]);
        expectSame([2, true, 'replace', true], [$list['shop'], $list['baum_aktiv'], $list['modus'], $list['kopplung']], 'List');
        apiData($db, 'GET', '/v1/shopkategorien/kopplung', ['shop' => 2]);
        apiData($db, 'GET', '/v1/shopkategorien/weiterleitungen', ['shop' => 2]);
        foreach ([3, 99] as $shop) {
            callApi($db, 'GET', '/v1/shopkategorien', ['shop' => $shop]);
        }
        expectSame(true, count(ApiResponses::$bodies) > 40, 'Responses of all tests');
        foreach (ApiResponses::$bodies as $body) {
            expectSame(0, preg_match('/geheim|einstellungen_json|SELECT |UPDATE /', $body), $body);
        }
    },
    'permissions_are_separate' => function () use ($db) {
        apiShop($db);
        $ui = file_get_contents(dirname(__DIR__, 2) . '/www/pages/api.php');
        foreach ([
            ['GET', '/v1/shopkategorien', 'list_shop_categories'],
            ['GET', '/v1/shopkategorien/kopplung', 'list_shop_categories'],
            ['GET', '/v1/shopkategorien/weiterleitungen', 'list_shop_categories'],
            ['POST', '/v1/shopkategorien', 'edit_shop_categories'],
            ['PUT', '/v1/shopkategorien/14', 'edit_shop_categories'],
            ['DELETE', '/v1/shopkategorien/14', 'edit_shop_categories'],
            ['PUT', '/v1/shopkategorien/kopplung', 'edit_shop_categories'],
            ['PUT', '/v1/shopkategorien/weiterleitungen/501', 'edit_shop_categories'],
            ['PUT', '/v1/artikel/100/kategorien', 'edit_article_categories'],
        ] as [$method, $path, $permission]) {
            expectSame(1, substr_count($ui, "'$permission'"), "$permission in the permission list");
            grantPermissions($db, array_values(array_diff(CATEGORY_API_PERMISSIONS, [$permission])));
            expectSame(7421, callApi($db, $method, $path, ['shop' => 2], '{}')['error']['code'] ?? null, "$method $path denied");
            grantPermissions($db, [$permission]);
            $allowed = callApi($db, $method, $path, ['shop' => 2] + ($method === 'DELETE' ? ['vorschau' => 1] : []), '{}');
            expectSame($method === 'GET' || $method === 'DELETE' ? 200 : 400, $allowed['status'], "$method $path allowed");
        }
    },
]);
