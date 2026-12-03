<?php
// SPDX-License-Identifier: AGPL-3.0-only

use Xentral\Components\WooCommerce\AssignmentPage;
use Xentral\Components\WooCommerce\ShopCategoryStore;
use Xentral\Components\WooCommerce\StockCorrection;
use Xentral\Components\WooCommerce\VisibilityQueue;

require_once __DIR__ . '/fixtures/assignment.php';

$tests = [
    'legacy_only_assignment_is_checked_and_excluded_from_unassigned_filter' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->article['shop2'] = 7;
        $html = $page->render();
        expect(true, str_contains($html, 'ueber Artikelstamm zugeordnet'));
        expect(1, preg_match('/data-command="toggle_shop"[^>]+ checked/', $html));
        $page = new AssignmentPage(assignmentFixtureApp($db, ['unassigned' => 1]));
        expect(false, str_contains($page->render(), 'data-article="9"'));
    },
    'unchecking_a_legacy_only_assignment_clears_all_matching_slots_and_queues_hide' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->article = array_replace($db->article, ['shop' => 7, 'shop2' => 8, 'shop3' => 7]);
        expect(true, assignmentCommand($page, 'toggle_shop')['ok']);
        expect([0, 8, 0], array_values(array_intersect_key($db->article, array_flip(['shop', 'shop2', 'shop3']))));
        expect('WC-ARTICLE', (new VisibilityQueue($db, 7))->pending()[9]['sku']);
        expect(0, $db->assignment['aktiv'] ?? null);
    },
    'variants_follow_the_main_article_but_can_change_delivery_flags' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $db->article['variante'] = 1;
        $db->article['variante_von'] = 6;
        $html = $page->render();
        expect(false, str_contains($html, 'data-command="toggle_shop"'));
        expect(true, str_contains($html, 'folgt Hauptartikel'));
        expect(true, str_contains($html, 'data-command="toggle_soldout"'));
        expect(true, str_contains($html, 'data-command="toggle_onrequest"'));
        expect(false, assignmentCommand($page, 'toggle_shop', ['enabled' => 1])['ok']);
        expect(true, assignmentCommand($page, 'toggle_soldout', ['enabled' => 1])['ok']);
        expect(1, $db->article['ausverkauft']);
        // The exclusion of both delivery flags applies to variants as well.
        expect(['ok' => true, 'error' => null, 'article' => 9, 'cleared' => 'toggle_soldout'],
            assignmentCommand($page, 'toggle_onrequest', ['enabled' => 1]));
        expect(0, $db->article['ausverkauft']);
        expect(true, $store->isOnRequest(9));
    },
    'variant_note_links_the_main_article_row_in_this_list_and_rows_link_to_the_article' => function (): void {
        [, $db, $store] = assignmentSetup();
        $hotends = $store->create('Hotends');
        $db->catalog = [
            6 => ['id' => 6, 'nummer' => '1000004', 'name_de' => 'Volcano Duese', 'projekt' => 4, 'ausverkauft' => 0,
                'variante' => 0, 'variante_von' => 0, 'in_shop' => 1, 'inaktiv' => 1, 'lagerartikel' => 0],
            // The variant is grouped under its main article; its note links to the main row.
            9 => ['id' => 9, 'nummer' => 'ERP-ARTICLE', 'name_de' => 'Heizblock V1', 'projekt' => 4, 'ausverkauft' => 0,
                'variante' => 1, 'variante_von' => 6, 'in_shop' => 1, 'main_nummer' => '1000004', 'main_name' => 'Volcano Duese',
                'main_inaktiv' => 1, 'main_lagerartikel' => 0],
        ];
        $store->assign(6, [$hotends]);
        $html = (new AssignmentPage(assignmentFixtureApp($db, ['inactive' => 1, 'category' => $hotends])))->render();
        expect([6, 9], assignmentRowIds($html));
        $target = 'index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;inactive=1&amp;nostock=1&amp;category=all'
            . '&amp;q_nr=1000004#wc-article-6';
        expect(true, str_contains($html, 'folgt Hauptartikel <a href="' . $target . '" title="Volcano Duese"'
            . ' aria-label="Hauptartikel 1000004 in dieser Liste anzeigen">1000004</a>'));
        expect(true, str_contains($html, '<tr data-article="6" id="wc-article-6" class="wc-row-main">'));
        expect(true, str_contains($html, '<tr data-article="9" id="wc-article-9" class="wc-row-variant">'));
        expect(true, str_contains($html, '<a href="index.php?module=artikel&amp;action=edit&amp;id=9">ERP-ARTICLE</a>'));
        expect(true, str_contains($html, '<a href="index.php?module=artikel&amp;action=edit&amp;id=9">Heizblock V1</a>'));
        // The link target lists the main article (filtered by its number) with the anchor row.
        $html = (new AssignmentPage(assignmentFixtureApp($db, ['inactive' => 1, 'nostock' => 1, 'category' => $hotends, 'q_nr' => '1000004'])))->render();
        expect([6], assignmentRowIds($html));
        expect(true, str_contains($html, 'id="wc-article-6"'));
    },
    'inactive_articles_and_variants_of_inactive_main_articles_are_hidden_by_default' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => ['id' => 1, 'nummer' => 'A1', 'name_de' => 'Aktiv', 'projekt' => 4, 'ausverkauft' => 0, 'variante' => 0, 'in_shop' => 0, 'inaktiv' => 0],
            2 => ['id' => 2, 'nummer' => 'A2', 'name_de' => 'Inaktiv', 'projekt' => 4, 'ausverkauft' => 0, 'variante' => 0, 'in_shop' => 0, 'inaktiv' => 1],
            3 => ['id' => 3, 'nummer' => 'A3', 'name_de' => 'Variante', 'projekt' => 4, 'ausverkauft' => 0, 'variante' => 1, 'variante_von' => 2,
                'in_shop' => 0, 'inaktiv' => 0, 'main_inaktiv' => 1],
        ];
        $html = (new AssignmentPage(assignmentFixtureApp($db, [])))->render();
        expect([1], assignmentRowIds($html));
        expect(true, str_contains($html, 'Inaktive Artikel einblenden'));
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7"'));

        $html = (new AssignmentPage(assignmentFixtureApp($db, ['inactive' => 1])))->render();
        // The variant is grouped under its (inactive) main article 2.
        expect([1, 2, 3], assignmentRowIds($html));
        expect(true, str_contains($html, 'Inaktive Artikel ausblenden'));
        expect(true, str_contains($html, '<small class="wc-flag-note">inaktiv</small>'));
        // The view state survives navigation and AJAX reloads.
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;inactive=1"'));
    },
    'category_project_and_shop_filters_apply_before_sql_pagination' => function (): void {
        [, $db, $store] = assignmentSetup();
        $category = $store->create('Parts');
        for ($id = 1; $id <= 420; $id++) {
            $db->catalog[$id] = [
                'id' => $id, 'nummer' => sprintf('%04d', $id), 'name_de' => 'Part',
                'projekt' => $id % 2 === 0 ? 4 : 5, 'ausverkauft' => 0, 'variante' => 0,
                'in_shop' => $id % 8 === 0 ? 1 : 0,
            ];
            if ($id % 4 === 0) {
                $store->assign($id, [$category]);
            }
        }
        foreach ([
            [0, false, range(202, 398, 4), 'Seite 2 von 3'],
            [$category, true, range(404, 420, 8), 'Seite 2 von 2'],
        ] as [$selected, $filter, $ids, $label]) {
            $page = new AssignmentPage(assignmentFixtureApp($db, [
                'page' => 2, 'category' => $selected, 'unassigned' => (int) $filter,
            ]));
            $html = $page->render();
            expect($ids, assignmentRowIds($html));
            expect(true, str_contains($html, $label));
            expect($ids, $db->batchArticleIds);
        }
    },
    'tree_changes_release_the_tree_lock_before_invalidating_assignments' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $category = $store->create('Parts');
        $store->assign(9, [$category]);
        $db->assignment = ['aktiv' => 1, 'last_article_hash' => 'old'];
        $db->rejectAssignmentWritesAfterTreeLock = true;
        expect(true, assignmentCommand($page, 'cat_rename', ['category' => $category, 'name' => 'Tools'])['ok']);
        expect('Tools', $store->tree()[0]['name']);
        expect('', $db->assignment['last_article_hash']);
        expect(true, assignmentCommand($page, 'toggle_onrequest', ['enabled' => 1])['ok']);
    },
    'toggle_shop_creates_assignment_with_required_columns' => function (): void {
        [$page, $db] = assignmentSetup();
        expect(true, assignmentCommand($page, 'toggle_shop', ['enabled' => '1'])['ok']);
        expect(['aktiv' => 1, 'pseudolager' => '', 'lieferzeitmanuell' => '', 'last_article_hash' => ''], $db->assignment);
    },
    'remove_assignment_enqueues_hide' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->assignment = ['aktiv' => 1];
        expect(true, assignmentCommand($page, 'toggle_shop')['ok']);
        expect(0, $db->assignment['aktiv']);
        expect('WC-ARTICLE', (new VisibilityQueue($db, 7))->pending()[9]['sku']);
    },
    'visibility_disabled_uses_no_queue' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->shop['einstellungen_json'] = '{}';
        $db->assignment = ['aktiv' => 1];
        expect(true, assignmentCommand($page, 'toggle_shop')['ok']);
        expect(0, $db->assignment['aktiv']);
        expect([], (new VisibilityQueue($db, 7))->pending());
    },
    'full_queue_keeps_assignment' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->assignment = ['aktiv' => 1, 'last_article_hash' => 'unchanged'];
        $entries = array_fill_keys(range(20, 2020), ['sku' => 'EXISTING']);
        $db->config['woocommerce_visibility_7'] = json_encode($entries);
        $response = assignmentCommand($page, 'toggle_shop');
        expect(false, $response['ok']);
        expect(true, str_contains($response['error'], 'Sichtbarkeitsqueue ist voll'));
        expect(['aktiv' => 1, 'last_article_hash' => 'unchanged'], $db->assignment);
        expect($entries, (new VisibilityQueue($db, 7))->pending());
    },
    'readd_cancels_hide' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->assignment = ['aktiv' => 1];
        $queue = new VisibilityQueue($db, 7);
        expect(true, assignmentCommand($page, 'toggle_shop')['ok']);
        expect(true, isset($queue->pending()[9]));
        expect(true, assignmentCommand($page, 'toggle_shop', ['enabled' => '1'])['ok']);
        expect(1, $db->assignment['aktiv']);
        expect([], $queue->pending());
    },
    'soldout_mirrors_ausverkauft' => function (): void {
        [$page, $db] = assignmentSetup();
        expect(true, assignmentCommand($page, 'toggle_soldout', ['enabled' => '1'])['ok']);
        expect(1, $db->article['ausverkauft']);
        expect(true, assignmentCommand($page, 'toggle_soldout')['ok']);
        expect(0, $db->article['ausverkauft']);
    },
    'soldout_and_onrequest_exclude_each_other' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $db->assignment = ['aktiv' => 1, 'last_article_hash' => 'old'];
        expect(['ok' => true, 'error' => null, 'article' => 9], assignmentCommand($page, 'toggle_onrequest', ['enabled' => '1']));
        // Setting "nicht mehr lieferbar" clears "auf Nachfrage lieferbar" in the same transaction.
        expect(['ok' => true, 'error' => null, 'article' => 9, 'cleared' => 'toggle_onrequest'],
            assignmentCommand($page, 'toggle_soldout', ['enabled' => '1']));
        expect(1, $db->article['ausverkauft']);
        expect(false, $store->isOnRequest(9));
        expect('', $db->assignment['last_article_hash']);
        // And the other way round.
        expect(['ok' => true, 'error' => null, 'article' => 9, 'cleared' => 'toggle_soldout'],
            assignmentCommand($page, 'toggle_onrequest', ['enabled' => '1']));
        expect(0, $db->article['ausverkauft']);
        expect(true, $store->isOnRequest(9));
        // Switching one off leaves the other alone; "im Shop" plus "nicht mehr lieferbar" stays allowed.
        expect(['ok' => true, 'error' => null, 'article' => 9], assignmentCommand($page, 'toggle_soldout', ['enabled' => '0']));
        expect(true, $store->isOnRequest(9));
        expect(['ok' => true, 'error' => null, 'article' => 9, 'cleared' => 'toggle_onrequest'],
            assignmentCommand($page, 'toggle_soldout', ['enabled' => '1']));
        expect(['ok' => true, 'error' => null, 'article' => 9], assignmentCommand($page, 'toggle_soldout', ['enabled' => '0']));
        expect(false, $store->isOnRequest(9));
        expect(0, $db->article['ausverkauft']);
        expect(1, $db->assignment['aktiv']);
    },
    'mutual_exclusion_rolls_back_both_flags_on_failure' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        expect(true, assignmentCommand($page, 'toggle_onrequest', ['enabled' => '1'])['ok']);
        // The second write fails: neither flag may change.
        $db->failWrite = static fn (string $sql, array $params): bool => str_contains($params['wert'] ?? '', '"onRequest":false');
        $result = assignmentCommand($page, 'toggle_soldout', ['enabled' => '1']);
        expect(false, $result['ok']);
        expect(0, $db->article['ausverkauft']);
        expect(true, $store->isOnRequest(9));
        $db->failWrite = null;
        expect(true, assignmentCommand($page, 'toggle_soldout', ['enabled' => '1'])['ok']);
        $db->failWrite = static fn (string $sql, array $params): bool => str_starts_with($sql, 'UPDATE artikel SET ausverkauft') && $params['enabled'] === 0;
        expect(false, assignmentCommand($page, 'toggle_onrequest', ['enabled' => '1'])['ok']);
        expect(1, $db->article['ausverkauft']);
        expect(false, $store->isOnRequest(9));
    },
    'category_commands_require_token' => function (): void {
        [$page, $db] = assignmentSetup();
        foreach (['cat_create', 'cat_rename', 'cat_move', 'cat_delete', 'cat_assign', 'cat_unassign'] as $command) {
            $response = assignmentCommand($page, $command, ['csrf_token' => 'invalid']);
            expect(false, $response['ok']);
            expect(true, str_contains($response['error'], 'Formular abgelaufen'));
        }
        expect([], $db->config);
    },
    'shop_and_article_project_rights_are_independent' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $app->erp->projects = [3];
        expect(false, assignmentCommand($page, 'toggle_soldout', ['enabled' => '1'])['ok']);
        $app->erp->projects = [4];
        expect(false, assignmentCommand($page, 'cat_create', ['name' => 'Hotends'])['ok']);
        $app->erp->projects = [3, 4];
        $app->erp->rights = ['artikel'];
        expect(false, assignmentCommand($page, 'cat_create', ['name' => 'Hotends'])['ok']);
        expect(0, $db->article['ausverkauft']);
        expect([], $db->config);
    },
    'non_empty_delete_returns_error' => function (): void {
        [$page, , $store] = assignmentSetup();
        $category = $store->create('Hotends');
        $store->assign(9, [$category]);
        expect(['ok' => false, 'error' => 'Kategorie ist nicht leer.'], assignmentCommand($page, 'cat_delete', ['category' => $category]));
        expect([9], $store->articlesIn($category));
    },
    'changes_invalidate_export_hash' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $category = $store->create('Hotends');
        $second = $store->create('Ersatzteile');
        $store->assign(9, [$second]);
        foreach (['cat_assign', 'cat_rename', 'cat_move', 'cat_unassign', 'toggle_onrequest', 'toggle_soldout'] as $command) {
            $db->assignment = ['aktiv' => 1, 'last_article_hash' => 'previous-hash'];
            $response = assignmentCommand($page, $command, [
                'category' => $category, 'name' => 'Hotend-Ersatzteile', 'parent' => $second, 'sort' => 1,
                'enabled' => '1',
            ]);
            expect(true, $response['ok']);
            expect('', $db->assignment['last_article_hash']);
        }
        expect([$second], $store->categoriesOf(9));
    },
    'empty_tree_opens_category_creator_and_populated_tree_adds_row_assign_select' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $emptyHtml = $page->render();
        expect(true, str_contains($emptyHtml, '<details class="wc-assignment-panel" open>'));
        expect(true, str_contains($emptyHtml, '+ Neue Kategorie'));
        expect(false, str_contains($emptyHtml, 'class="wc-assignment-category-select"'));

        $parent = $store->create('Ersatzteile');
        $child = $store->create('Hotends', $parent);
        $populatedHtml = assignmentRender($db, ['category' => '0']);
        expect(false, str_contains($populatedHtml, '<details class="wc-assignment-panel" open>'));
        expect(true, str_contains($populatedHtml, 'Kategorie zuordnen'));
        expect(true, str_contains($populatedHtml, 'class="wc-assignment-category-select" data-command="cat_assign"'));
        expect(true, str_contains($populatedHtml, '<option value="' . $child . '">&nbsp;&nbsp;Hotends</option>'));
    },
    'stock_column_shows_inline_form_for_single_place' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        $html = $page->render();
        expect(true, str_contains($html, '<th scope="col" class="wc-col-name"><a class="wc-sort" href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all&amp;sort=name&amp;dir=asc">Name</a></th>'
            . '<th scope="col" class="wc-col-stock"><a class="wc-sort" href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all&amp;sort=stock&amp;dir=asc">Lagerbestand</a></th>'));
        expect(true, str_contains($html, '<form class="wc-stock-inline" data-command="stock_set">'));
        expect(true, str_contains($html, 'data-place="1" data-expected="7.0000" value="7"'));
        expect(false, str_contains($html, 'data-stock-dialog'));
    },
    'stock_column_without_places_offers_standard_storage_input' => function (): void {
        [$page] = assignmentSetup();
        expect(true, str_contains($page->render(), 'data-place="0" data-expected="0" value="0"'));
    },
    'stock_column_opens_dialog_for_multiple_places' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->addStock(9, 1, '5.0000');
        $db->addStock(9, 2, '2.5000');
        $html = $page->render();
        expect(true, str_contains($html, '<span class="wc-stock-total">7,5</span>'));
        expect(true, str_contains($html, 'data-stock-dialog'));
        expect(true, str_contains($html, '<template class="wc-stock-template">'));
        expect(true, str_contains($html, 'data-place="1" data-expected="5.0000" value="5"'));
        expect(true, str_contains($html, 'data-place="2" data-expected="2.5000" value="2,5"'));
        expect(false, str_contains($html, 'wc-stock-inline'));
    },
    'stock_column_is_read_only_for_tracked_non_stock_and_missing_rights' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '4.0000');
        $db->article['seriennummern'] = 'eigene';
        $html = $page->render();
        expect(true, str_contains($html, 'Korrektur im Lager-Modul'));
        expect(false, str_contains($html, 'data-command="stock_set"'));
        $db->article['seriennummern'] = 'keine';
        $db->article['lagerartikel'] = '0';
        // Non-stock articles outside the shop are only listed on request.
        $html = (new AssignmentPage(assignmentFixtureApp($db, ['nostock' => 1])))->render();
        expect(true, str_contains($html, '<td class="wc-col-stock">&ndash;</td>'));
        expect(false, str_contains($html, 'data-command="stock_set"'));
        $db->article['lagerartikel'] = '1';
        $app->erp->rights = ['artikel', 'onlineshops', 'lager/bucheneinlagern'];
        $html = $page->render();
        expect(true, str_contains($html, '<td class="wc-col-stock"><span class="wc-stock-total">4</span></td>'));
        expect(false, str_contains($html, 'data-command="stock_set"'));
    },
    'stock_query_runs_once_per_page' => function (): void {
        [$page, $db] = assignmentSetup();
        foreach ([21, 22, 23] as $id) {
            $db->catalog[$id] = array_merge($db->article, ['id' => (string) $id, 'nummer' => 'ERP-' . $id, 'in_shop' => 0]);
        }
        $html = $page->render();
        expect(1, $db->stockQueries);
        expect(3, substr_count($html, 'class="wc-col-stock"><form'));
    },
    'stock_set_books_difference_and_returns_new_cell' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:5']);
        expect(true, $result['ok']);
        expect(9, $result['article']);
        expect([['aus', 9, 1, 2.0, 4, StockCorrection::REASON]], $app->erp->bookings);
        expect(true, str_starts_with($result['cell'], '<td class="wc-col-stock">'));
        expect(true, str_contains($result['cell'], 'data-place="1" data-expected="5.0000" value="5"'));
    },
    'stock_set_requires_token_and_lager_rights' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        expect(false, assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:5', 'csrf_token' => 'wrong'])['ok']);
        $app->erp->rights = ['artikel', 'onlineshops', 'lager/buchenauslagern'];
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:5']);
        expect(false, $result['ok']);
        expect('Keine Berechtigung fuer Lagerbuchungen.', $result['error']);
        expect([], $app->erp->bookings);
    },
    'stock_set_respects_article_project_right' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        $app->erp->projects = [3];
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:5']);
        expect(false, $result['ok']);
        expect('Artikel nicht vorhanden oder nicht freigegeben.', $result['error']);
        expect([], $app->erp->bookings);
    },
    'stock_set_rejects_malformed_counts' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        foreach (['', '1:7', 'x:7:5', '1:7:5;;2:1:1', '1:7:5:9', str_repeat('1:7:5;', 50) . '1:7:5'] as $counts) {
            $result = assignmentCommand($page, 'stock_set', ['counts' => $counts]);
            expect(false, $result['ok']);
            expect('Ungueltige Eingabe.', $result['error']);
        }
        expect([], $app->erp->bookings);
    },
    'stock_set_does_not_open_a_database_transaction' => function (): void {
        [$page, $db] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        expect(true, assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:6,5'])['ok']);
        expect(0, $db->transactions);
    },
    'stock_set_accepts_unchanged_negative_place_from_dialog' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '5.0000');
        $db->addStock(9, 2, '-2.0000');
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:5.0000:4;2:-2.0000:-2']);
        expect(true, $result['ok']);
        expect([['aus', 9, 1, 1.0, 4, StockCorrection::REASON]], $app->erp->bookings);
    },
    'stock_set_explains_empty_or_partial_numbers' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        foreach (['1:7.0000:', '1:7.0000:,5', '1:7.0000:abc'] as $counts) {
            $result = assignmentCommand($page, 'stock_set', ['counts' => $counts]);
            expect('Bitte eine Menge >= 0 mit hoechstens 4 Nachkommastellen eingeben.', $result['error']);
        }
        expect([], $app->erp->bookings);
    },
    'stock_set_hides_and_logs_technical_errors' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '7.0000');
        $app->erp->failAt = 1;
        $app->erp->failure = 'SQLSTATE[42S22]: Column not found';
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:7.0000:5']);
        expect('Die WooCommerce-Shopzuordnung konnte nicht verarbeitet werden.', $result['error']);
        expect(1, count($db->logged));
        expect(true, str_contains($db->logged[0], 'SQLSTATE[42S22]'));
    },
    'stock_set_logs_partial_failures' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '5.0000');
        $db->addStock(9, 2, '3.0000');
        $app->erp->failAt = 2;
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:5.0000:4;2:3.0000:1']);
        expect(true, str_starts_with($result['error'], 'Teilweise gebucht (A-01).'));
        expect(1, count($db->logged));
        expect(true, str_starts_with($db->logged[0], 'WooCommerce-Lagerkorrektur Artikel 9: Teilweise gebucht (A-01).'));
    },
    'stock_column_checks_project_right_once_per_project' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        foreach ([21, 22, 23] as $id) {
            $db->catalog[$id] = array_merge($db->article, ['id' => (string) $id, 'nummer' => 'ERP-' . $id, 'in_shop' => 0]);
        }
        $page->render();
        // One check from the project filter in articles(), one cached check for the stock cells.
        expect(2, count(array_keys($app->erp->projectChecks, 4, true)));
    },
    'text_filters_match_substrings_case_insensitively_and_html_entities' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, 'HB-100', ['name_de' => 'Heizblock']),
            2 => assignmentArticle(2, 'hb-200', ['name_de' => 'Volcano D&uuml;se']),
            3 => assignmentArticle(3, 'NZ-300', ['name_de' => 'Duese 0.4']),
        ];
        expect([1, 2], assignmentRowIds(assignmentRender($db, ['q_nr' => 'Hb-'])));
        expect([2], assignmentRowIds(assignmentRender($db, ['q_name' => "D\u{00FC}se"])));
        expect([3], assignmentRowIds(assignmentRender($db, ['q_name' => 'duese'])));
        $html = assignmentRender($db, ['q_nr' => 'hb', 'q_name' => 'block']);
        expect([1], assignmentRowIds($html));
        expect(true, str_contains($html, 'name="q_nr" form="wc-assignment-filter" maxlength="100" value="hb" placeholder="Suchen" aria-label="Filter Nr."'));
    },
    'search_terms_are_bound_and_like_wildcards_escaped' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, '5%_A'),
            2 => assignmentArticle(2, '5abA'),
            3 => assignmentArticle(3, 'X!Y'),
        ];
        expect([1], assignmentRowIds(assignmentRender($db, ['q_nr' => '5%_'])));
        foreach ($db->articleQueries as [$sql, $params]) {
            expect(false, str_contains($sql, '5%_'));
            expect('%5!%!_%', $params['q_nr']);
        }
        expect([3], assignmentRowIds(assignmentRender($db, ['q_nr' => 'x!y'])));
        $db->articleQueries = [];
        assignmentRender($db, ['q_name' => "' OR 1=1 -- \u{00FC}"]);
        expect(false, str_contains($db->articleQueries[0][0], 'OR 1=1'));
        expect('%&#039; OR 1=1 -- &uuml;%', $db->articleQueries[0][1]['q_name_html'] ?? null);
        // Overlong input is cut to 100 characters.
        assignmentRender($db, ['q_nr' => str_repeat('a', 150)]);
        expect('%' . str_repeat('a', 100) . '%', end($db->articleQueries)[1]['q_nr']);
    },
    'stock_and_flag_filters_apply_in_sql' => function (): void {
        [, $db, $store] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, 'A1', ['in_shop' => 1]),
            2 => assignmentArticle(2, 'A2', ['ausverkauft' => 1]),
            3 => assignmentArticle(3, 'A3', ['lagerartikel' => 0, 'in_shop' => 1]),
            4 => assignmentArticle(4, 'A4'),
        ];
        $db->addStock(1, 1, '3.0000');
        $db->addStock(2, 1, '-1.0000');
        $db->addStock(4, 1, '5.0000');
        $db->addStock(4, 3, '-5.0000');
        $store->setOnRequest(4, true);
        expect([1], assignmentRowIds(assignmentRender($db, ['f_stock' => 'pos'])));
        $db->places[3]['sperrlager'] = '1';
        // Blocked storage does not count, like StockCorrection::places().
        expect([1, 4], assignmentRowIds(assignmentRender($db, ['f_stock' => 'pos'])));
        $db->places[3]['sperrlager'] = '0';
        expect([2, 4], assignmentRowIds(assignmentRender($db, ['f_stock' => 'zero'])));
        expect([3], assignmentRowIds(assignmentRender($db, ['f_stock' => 'none'])));
        expect([1, 3], assignmentRowIds(assignmentRender($db, ['f_shop' => '1'])));
        expect([2, 4], assignmentRowIds(assignmentRender($db, ['f_shop' => '0'])));
        expect([2], assignmentRowIds(assignmentRender($db, ['f_soldout' => '1'])));
        expect([1, 3, 4], assignmentRowIds(assignmentRender($db, ['f_soldout' => '0'])));
        expect([4], assignmentRowIds(assignmentRender($db, ['f_onrequest' => '1'])));
        expect([1, 2, 3], assignmentRowIds(assignmentRender($db, ['f_onrequest' => '0'])));
        $html = assignmentRender($db, ['f_shop' => '1', 'f_soldout' => '1']);
        expect([], assignmentRowIds($html));
        expect(true, str_contains($html, 'Keine Artikel passen zum Filter.'));
        expect(true, str_contains($html, '<select name="f_shop" form="wc-assignment-filter" aria-label="Filter im Shop"><option value="">alle</option><option value="1" selected>ja</option>'));
        expect(false, (bool) preg_match('/<select[^>]+data-command[^>]+form=|<select[^>]+form=[^>]+data-command/', $html));
        // Unknown choices are ignored.
        expect([1, 2, 3, 4], assignmentRowIds(assignmentRender($db, ['f_stock' => 'all', 'f_shop' => 'yes'])));
    },
    'sorting_by_columns_with_direction_and_aria_sort' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, 'B', ['name_de' => 'Zange', 'in_shop' => 1]),
            2 => assignmentArticle(2, 'A', ['name_de' => 'Mutter', 'ausverkauft' => 1]),
            3 => assignmentArticle(3, 'C', ['name_de' => 'Bolzen']),
        ];
        $db->addStock(3, 1, '9.0000');
        $db->addStock(1, 1, '2.0000');
        $html = assignmentRender($db, []);
        expect([2, 1, 3], assignmentRowIds($html));
        expect(true, str_contains($html, '<th scope="col" class="wc-col-number" aria-sort="ascending"><a class="wc-sort" href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all&amp;sort=nr&amp;dir=desc">Nr. <span aria-hidden="true">&#9650;</span></a></th>'));
        expect(true, str_contains(end($db->articleQueries)[0], ' ORDER BY a.nummer, a.id'));
        expect([3, 1, 2], assignmentRowIds(assignmentRender($db, ['sort' => 'nr', 'dir' => 'desc'])));
        expect([3, 2, 1], assignmentRowIds(assignmentRender($db, ['sort' => 'name'])));
        $html = assignmentRender($db, ['sort' => 'name', 'dir' => 'desc']);
        expect([1, 2, 3], assignmentRowIds($html));
        expect(true, str_contains($html, '<th scope="col" class="wc-col-name" aria-sort="descending"><a class="wc-sort" href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all&amp;sort=name&amp;dir=asc">Name <span aria-hidden="true">&#9660;</span></a></th>'));
        expect([3, 1, 2], assignmentRowIds(assignmentRender($db, ['sort' => 'stock', 'dir' => 'desc'])));
        expect([1, 2, 3], assignmentRowIds(assignmentRender($db, ['sort' => 'shop', 'dir' => 'desc'])));
        expect([2, 1, 3], assignmentRowIds(assignmentRender($db, ['sort' => 'soldout', 'dir' => 'desc'])));
        expect([1, 3, 2], assignmentRowIds(assignmentRender($db, ['sort' => 'soldout'])));
    },
    'invalid_sort_and_dir_fall_back_to_the_default_order' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [1 => assignmentArticle(1, 'B'), 2 => assignmentArticle(2, 'A')];
        $html = assignmentRender($db, ['sort' => 'a.id; DROP TABLE artikel', 'dir' => 'sideways']);
        expect([2, 1], assignmentRowIds($html));
        foreach ($db->articleQueries as [$sql]) {
            expect(false, str_contains($sql, 'DROP') || str_contains($sql, 'sideways'));
        }
        expect(true, str_contains(end($db->articleQueries)[0], ' ORDER BY a.nummer, a.id'));
        expect(true, str_contains($html, 'class="wc-col-number" aria-sort="ascending"'));
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7"'));
        expect([2, 1], assignmentRowIds(assignmentRender($db, ['sort' => 'nr', 'dir' => 'DESC ; x'])));
    },
    'filter_and_sort_state_survives_paging_toggles_tree_and_reloads' => function (): void {
        [, $db, $store] = assignmentSetup();
        $parts = $store->create('Parts');
        for ($id = 1; $id <= 120; $id++) {
            $db->catalog[$id] = assignmentArticle($id, sprintf('P%03d', $id));
        }
        $state = '&amp;q_nr=P&amp;f_soldout=0&amp;sort=name&amp;dir=desc';
        // Explicit category=0 keeps the "ohne Kategorie" view.
        $html = assignmentRender($db, ['q_nr' => 'P', 'f_soldout' => '0', 'sort' => 'name', 'dir' => 'desc', 'inactive' => 1, 'page' => 2, 'category' => '0']);
        $base = 'index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;inactive=1';
        expect(true, str_contains($html, 'data-url="' . $base . $state . '"'));
        expect(true, str_contains($html, 'Seite 2 von 3'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=0&amp;page=3">Weiter</a>'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=0&amp;page=1">Zur&uuml;ck</a>'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=' . $parts . '"'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=0&amp;unassigned=1"'));
        expect(true, str_contains($html, 'href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=0' . $state . '">Inaktive Artikel ausblenden</a>'));
        expect(true, str_contains($html, 'href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=0&amp;inactive=1&amp;nostock=1' . $state . '">Artikel ohne Lagerf&uuml;hrung einblenden</a>'));
        // The filter form keeps scope and sort, and drops the page; the reset link keeps the sort.
        expect(true, str_contains($html, '<form id="wc-assignment-filter" class="wc-assignment-filter-form" method="get" action="index.php">'
            . '<input type="hidden" name="module" value="artikel"><input type="hidden" name="action" value="woocommerce">'
            . '<input type="hidden" name="shop" value="7"><input type="hidden" name="category" value="0">'
            . '<input type="hidden" name="inactive" value="1"><input type="hidden" name="sort" value="name"><input type="hidden" name="dir" value="desc">'
            . '<button type="submit" class="wc-btn wc-btn-secondary wc-btn-sm">Filtern</button>'
            . '<a class="wc-btn wc-btn-secondary wc-btn-sm" href="' . $base . '&amp;category=0&amp;sort=name&amp;dir=desc">Filter zur&uuml;cksetzen</a>'
            . '<label for="wc-assignment-per-page">Pro Seite</label>'));
        expect(false, str_contains($html, '<form id="wc-assignment-filter" class="wc-assignment-filter-form" method="get" action="index.php" data-command'));
        // Sort links keep the filters and start on page 1.
        expect(true, str_contains($html, 'href="' . $base . '&amp;q_nr=P&amp;f_soldout=0&amp;category=0&amp;sort=nr&amp;dir=asc"'));
        expect(true, str_contains($html, 'href="' . $base . '&amp;q_nr=P&amp;f_soldout=0&amp;category=0&amp;sort=name&amp;dir=asc"'));
        $plain = assignmentRender($db, []);
        expect(false, str_contains($plain, 'Filter zur&uuml;cksetzen'));
        expect(true, str_contains($plain, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7"'));
    },
    'articles_without_stock_management_outside_the_shop_are_hidden_by_default' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, 'A1'),
            2 => assignmentArticle(2, 'A2', ['lagerartikel' => 0]),
            3 => assignmentArticle(3, 'A3', ['lagerartikel' => 0, 'in_shop' => 1]),
        ];
        $html = assignmentRender($db, []);
        expect([1, 3], assignmentRowIds($html));
        expect(true, str_contains($html, 'Artikel ohne Lagerf&uuml;hrung einblenden'));
        $count = $db->articleQueries[0];
        expect(true, str_starts_with($count[0], 'SELECT COUNT(DISTINCT '));
        expect(7, $count[1]['shop']);
        $html = assignmentRender($db, ['nostock' => 1]);
        expect([1, 2, 3], assignmentRowIds($html));
        expect(true, str_contains($html, 'Artikel ohne Lagerf&uuml;hrung ausblenden'));
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;nostock=1"'));
        expect(true, str_contains($html, '<input type="hidden" name="nostock" value="1">'));
        // The stock filter "kein Lagerartikel" lists them without the toggle.
        expect([2, 3], assignmentRowIds(assignmentRender($db, ['f_stock' => 'none'])));
    },
    'variants_are_grouped_under_their_main_article_regardless_of_number' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            1 => assignmentArticle(1, 'A100'),
            2 => assignmentArticle(2, 'M200', ['in_shop' => 1, 'lagerartikel' => 0]),
            3 => assignmentArticle(3, 'B300'),
            4 => assignmentArticle(4, 'ZZ-9', ['variante' => 1, 'variante_von' => 2, 'in_shop' => 1, 'main_nummer' => 'M200']),
            5 => assignmentArticle(5, '0001', ['variante' => 1, 'variante_von' => 2, 'in_shop' => 1, 'main_nummer' => 'M200']),
            // Main article not visible (project without right): the variant is its own group.
            6 => assignmentArticle(6, 'X600', ['projekt' => 5]),
            7 => assignmentArticle(7, 'C700', ['variante' => 1, 'variante_von' => 6]),
        ];
        $html = assignmentRender($db, []);
        expect([1, 3, 7, 2, 5, 4], assignmentRowIds($html));
        expect(true, str_contains($html, '<tr data-article="2" id="wc-article-2" class="wc-row-main">'));
        expect(true, str_contains($html, '<tr data-article="4" id="wc-article-4" class="wc-row-variant">'));
        expect(true, str_contains($html, '<tr data-article="7" id="wc-article-7">'));
        // The count is the number of groups, not of rows.
        expect(4, $db->fetchValue($db->articleQueries[0][0], $db->articleQueries[0][1]));
        // Groups sort by their main article; variants inside by the same column and direction.
        expect([2, 4, 5, 7, 3, 1], assignmentRowIds(assignmentRender($db, ['sort' => 'nr', 'dir' => 'desc'])));
    },
    'groups_are_never_split_across_pages_and_pagination_counts_groups' => function (): void {
        [, $db] = assignmentSetup();
        for ($id = 1; $id <= 49; $id++) {
            $db->catalog[$id] = assignmentArticle($id, sprintf('A%03d', $id));
        }
        $db->catalog[100] = assignmentArticle(100, 'M000', ['in_shop' => 1]);
        for ($id = 101; $id <= 105; $id++) {
            $db->catalog[$id] = assignmentArticle($id, 'Z' . $id, ['variante' => 1, 'variante_von' => 100, 'in_shop' => 1, 'main_nummer' => 'M000']);
        }
        $db->catalog[200] = assignmentArticle(200, 'Z900');
        $html = assignmentRender($db, []);
        expect([...range(1, 49), 100, 101, 102, 103, 104, 105], assignmentRowIds($html));
        expect(true, str_contains($html, 'Seite 1 von 2'));
        expect(51, $db->fetchValue($db->articleQueries[0][0], $db->articleQueries[0][1]));
        $html = assignmentRender($db, ['page' => 2]);
        expect([200], assignmentRowIds($html));
        expect(true, str_contains($html, 'Seite 2 von 2'));
    },
    'a_filter_hit_in_a_variant_shows_the_main_article_as_context' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [
            2 => assignmentArticle(2, 'M200', ['name_de' => 'Hotend', 'in_shop' => 1]),
            4 => assignmentArticle(4, 'M200-1', ['name_de' => 'Hotend Duese 0.4', 'variante' => 1, 'variante_von' => 2, 'in_shop' => 1]),
            5 => assignmentArticle(5, 'M200-2', ['name_de' => 'Hotend Duese 0.6', 'variante' => 1, 'variante_von' => 2, 'in_shop' => 1]),
            6 => assignmentArticle(6, 'S1', ['name_de' => 'Schraube']),
        ];
        $html = assignmentRender($db, ['q_name' => '0.6']);
        expect([2, 5], assignmentRowIds($html));
        expect(true, str_contains($html, '<tr data-article="2" id="wc-article-2" class="wc-row-main wc-row-context">'));
        expect(true, str_contains($html, 'Hauptartikel passt nicht zum Filter (nur Kontext)'));
        $html = assignmentRender($db, ['q_name' => 'Hotend']);
        expect([2, 4, 5], assignmentRowIds($html));
        expect(false, str_contains($html, 'wc-row-context'));
        // A main article hit shows only the matching variants.
        $db->catalog[5]['ausverkauft'] = 1;
        expect([2, 4, 6], assignmentRowIds(assignmentRender($db, ['f_soldout' => '0'])));
        $db->catalog[5]['ausverkauft'] = 0;
        // Inactive variants stay hidden unless inactive=1; an inactive main hides the whole group.
        $db->catalog[5]['inaktiv'] = 1;
        expect([2, 4], assignmentRowIds(assignmentRender($db, ['q_name' => 'Hotend'])));
        expect([2, 4, 5], assignmentRowIds(assignmentRender($db, ['q_name' => 'Hotend', 'inactive' => 1])));
        $db->catalog[2]['inaktiv'] = 1;
        expect([], assignmentRowIds(assignmentRender($db, ['q_name' => 'Hotend'])));
    },
    'variants_follow_the_shop_category_of_their_main_article' => function (): void {
        [, $db, $store] = assignmentSetup();
        $hotends = $store->create('Hotends');
        $spares = $store->create('Ersatzteile');
        $db->catalog = [
            2 => assignmentArticle(2, 'M200', ['in_shop' => 1]),
            4 => assignmentArticle(4, 'M200-1', ['variante' => 1, 'variante_von' => 2, 'in_shop' => 1, 'main_nummer' => 'M200']),
            5 => assignmentArticle(5, 'M200-2', ['variante' => 1, 'variante_von' => 2, 'in_shop' => 1, 'main_nummer' => 'M200']),
            6 => assignmentArticle(6, 'S1'),
        ];
        $store->assign(2, [$hotends]);
        // A stale own category of a variant is ignored for display and filtering, but kept.
        $store->assign(5, [$spares]);
        expect([6], assignmentRowIds(assignmentRender($db, ['category' => 0])));
        $html = assignmentRender($db, ['category' => $hotends]);
        expect([2, 4, 5], assignmentRowIds($html));
        expect(1, substr_count($html, 'data-command="cat_unassign"'));
        expect(2, substr_count($html, '<td class="wc-col-category wc-flag-variant">folgt Hauptartikel</td>'));
        expect([], assignmentRowIds(assignmentRender($db, ['category' => $spares])));
        expect([$spares], $store->categoriesOf(5));
        // Category-0 view: no assign select for variants.
        $store->assign(2, []);
        $html = assignmentRender($db, ['category' => 0]);
        expect([2, 4, 5, 6], assignmentRowIds($html));
        expect(2, substr_count($html, 'data-command="cat_assign"'));
    },
    'category_commands_reject_variants_by_id_and_number' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $category = $store->create('Hotends');
        $db->article = array_replace($db->article, ['variante' => 1, 'variante_von' => 6]);
        $db->catalog = [6 => assignmentArticle(6, '1000004')];
        foreach (['cat_assign', 'cat_unassign'] as $command) {
            $response = assignmentCommand($page, $command, ['category' => $category]);
            expect(['ok' => false, 'error' => 'Die Kategorie der Variante folgt dem Hauptartikel 1000004.'], $response);
        }
        $db->catalog = [];
        $response = assignmentCommand($page, 'cat_assign', ['category' => $category, 'number' => 'ERP-ARTICLE', 'article' => '']);
        expect(['ok' => false, 'error' => 'Die Kategorie der Variante folgt dem Hauptartikel.'], $response);
        expect([], $store->categoriesOf(9));
        $db->article['variante'] = 0;
        $db->article['variante_von'] = 0;
        expect(true, assignmentCommand($page, 'cat_assign', ['category' => $category])['ok']);
        expect([$category], $store->categoriesOf(9));
    },
    'page_size_is_whitelisted_and_limits_the_group_query' => function (): void {
        [, $db] = assignmentSetup();
        $db->catalog = [1 => assignmentArticle(1, 'A1')];
        foreach (['' => 50, '100' => 100, '250' => 250, '500' => 500, '2000' => 2000, '75' => 50, '5000' => 50, 'abc' => 50, '-1' => 50] as $value => $limit) {
            $db->articleQueries = [];
            $html = assignmentRender($db, ['per_page' => $value]);
            expect(true, str_ends_with($db->articleQueries[1][0], ' LIMIT ' . $limit . ' OFFSET 0'));
            expect(true, str_contains($html, '<option value="' . $limit . '" selected>' . $limit . '</option>'));
            expect(1, substr_count($html, ' selected>'));
        }
        $html = assignmentRender($db, ['per_page' => '100']);
        expect(true, str_contains($html, '<label for="wc-assignment-per-page">Pro Seite</label><select id="wc-assignment-per-page" name="per_page"'
            . ' form="wc-assignment-filter" aria-label="Artikelgruppen pro Seite"><option value="50">50</option><option value="100" selected>100</option>'));
        // No hidden duplicate: the select carries the value, and no data-command collides with the AJAX handlers.
        expect(false, str_contains($html, 'type="hidden" name="per_page"'));
        expect(false, (bool) preg_match('/<select[^>]+name="per_page"[^>]+data-command/', $html));
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;per_page=100"'));
        $html = assignmentRender($db, ['per_page' => '75']);
        expect(false, str_contains($html, 'per_page=75'));
        expect(true, str_contains($html, 'data-url="index.php?module=artikel&amp;action=woocommerce&amp;shop=7"'));
    },
    'page_size_survives_paging_toggles_tree_sorting_reset_and_main_link' => function (): void {
        [, $db, $store] = assignmentSetup();
        $parts = $store->create('Parts');
        for ($id = 1; $id <= 300; $id++) {
            $db->catalog[$id] = assignmentArticle($id, sprintf('P%03d', $id));
        }
        $db->catalog[400] = assignmentArticle(400, '1000004', ['in_shop' => 1, 'projekt' => 5]);
        $db->catalog[401] = assignmentArticle(401, 'P999', ['variante' => 1, 'variante_von' => 400, 'main_nummer' => '1000004']);
        $html = assignmentRender($db, ['per_page' => '250', 'q_nr' => 'P', 'nostock' => 1]);
        $base = 'index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;nostock=1';
        $state = '&amp;q_nr=P&amp;per_page=250';
        expect(range(1, 250), assignmentRowIds($html));
        expect(true, str_contains($html, 'Seite 1 von 2'));
        expect(true, str_contains($html, 'data-url="' . $base . $state . '"'));
        // Default view "Alle" (category=all) carries the state like every other view.
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=all&amp;page=2">Weiter</a>'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=' . $parts . '"'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=0"'));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=all&amp;unassigned=1"'));
        expect(true, str_contains($html, 'href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all&amp;inactive=1&amp;nostock=1' . $state . '">Inaktive Artikel einblenden</a>'));
        expect(true, str_contains($html, 'href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all' . $state . '">Artikel ohne Lagerf&uuml;hrung ausblenden</a>'));
        expect(true, str_contains($html, 'href="' . $base . '&amp;q_nr=P&amp;category=all&amp;sort=name&amp;dir=asc&amp;per_page=250"'));
        expect(true, str_contains($html, 'href="' . $base . '&amp;category=all&amp;per_page=250">Filter zur&uuml;cksetzen</a>'));
        expect(true, str_contains($html, '<input type="hidden" name="category" value="all">'));
        expect(true, str_contains($html, 'data-category="all"'));
        expect(true, str_contains($html, '<input type="hidden" name="nostock" value="1"><button type="submit"'));
        $html = assignmentRender($db, ['per_page' => '250', 'q_nr' => 'P', 'nostock' => 1, 'page' => 2]);
        expect([...range(251, 300), 401], assignmentRowIds($html));
        expect(true, str_contains($html, 'href="' . $base . $state . '&amp;category=all&amp;page=1">Zur&uuml;ck</a>'));
        // The main article of variant 401 is not visible here (project 5), so the note has no link.
        expect(true, str_contains($html, '<td class="wc-col-flag wc-flag-variant">folgt Hauptartikel</td>'));
        $db->catalog[400]['projekt'] = 4;
        $html = assignmentRender($db, ['per_page' => '100', 'q_nr' => 'P999']);
        expect([400, 401], assignmentRowIds($html));
        expect(true, str_contains($html, '&amp;category=all&amp;q_nr=1000004&amp;per_page=100#wc-article-400"'));
    },
    'groups_are_not_split_with_a_larger_page_size' => function (): void {
        [, $db] = assignmentSetup();
        for ($id = 1; $id <= 99; $id++) {
            $db->catalog[$id] = assignmentArticle($id, sprintf('A%03d', $id));
        }
        $db->catalog[500] = assignmentArticle(500, 'M000', ['in_shop' => 1]);
        foreach ([501 => 'ZZ1', 502 => '0000', 503 => 'Q5'] as $id => $number) {
            $db->catalog[$id] = assignmentArticle($id, $number, ['variante' => 1, 'variante_von' => 500, 'in_shop' => 1, 'main_nummer' => 'M000']);
        }
        $db->catalog[600] = assignmentArticle(600, 'Z900');
        $html = assignmentRender($db, ['per_page' => '100']);
        expect([...range(1, 99), 500, 502, 503, 501], assignmentRowIds($html));
        expect(true, str_contains($html, 'Seite 1 von 2'));
        expect(101, $db->fetchValue($db->articleQueries[0][0], $db->articleQueries[0][1]));
        expect([600], assignmentRowIds(assignmentRender($db, ['per_page' => '100', 'page' => 2])));
    },
    'all_categories_is_the_default_view_and_lists_every_category' => function (): void {
        [, $db, $store] = assignmentSetup();
        $hotends = $store->create('Hotends');
        $spares = $store->create('Ersatzteile');
        $db->catalog = [
            1 => assignmentArticle(1, 'A1', ['name_de' => 'Duese']),
            2 => assignmentArticle(2, 'A2', ['name_de' => 'Block']),
            3 => assignmentArticle(3, 'A3', ['name_de' => 'Schraube']),
            4 => assignmentArticle(4, 'A4', ['name_de' => 'Heizpatrone']),
            5 => assignmentArticle(5, 'M5', ['name_de' => 'Hotend', 'in_shop' => 1]),
            6 => assignmentArticle(6, '0006', ['name_de' => 'Hotend 0.4', 'variante' => 1, 'variante_von' => 5, 'in_shop' => 1, 'main_nummer' => 'M5']),
        ];
        $store->assign(1, [$hotends]);
        $store->assign(2, [$spares]);
        $store->assign(4, [$hotends, $spares]);
        $store->assign(5, [$hotends]);
        $html = assignmentRender($db, []);
        expect([1, 2, 3, 4, 5, 6], assignmentRowIds($html));
        expect(true, str_contains($html, '<h2>Alle Artikel</h2>'));
        expect(true, str_contains($html, '<div class="wc-assignment-tree-root"><a href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=all" aria-current="page">Alle Kategorien</a></div>'
            . '<div class="wc-assignment-tree-root"><a href="index.php?module=artikel&amp;action=woocommerce&amp;shop=7&amp;category=0">ohne Kategorie</a></div>'));
        expect(true, str_contains($html, '<th scope="col" class="wc-col-category">Kategorie</th>'));
        // Category names of the group root, a select for further categories, the assign select without categories.
        expect(true, str_contains($html, '<tr data-article="1" id="wc-article-1">'));
        expect(1, preg_match('#<tr data-article="1"[^>]*>.*?<td class="wc-col-category"><span class="wc-assignment-category-names">Hotends</span> <select class="wc-assignment-category-select" data-command="cat_assign" aria-label="Weitere Kategorie f&uuml;r A1 zuordnen"><option value="">\+ weitere Kategorie &hellip;</option><option value="' . $spares . '">Ersatzteile</option></select></td></tr>#', $html));
        expect(1, preg_match('#<tr data-article="4"[^>]*>.*?<td class="wc-col-category"><span class="wc-assignment-category-names">Hotends, Ersatzteile</span></td></tr>#', $html));
        expect(1, preg_match('#<tr data-article="3"[^>]*>.*?<td class="wc-col-category"><select class="wc-assignment-category-select" data-command="cat_assign" aria-label="Kategorie f&uuml;r A3 zuordnen"><option value="">Kategorie w&auml;hlen &hellip;</option>#', $html));
        expect(1, preg_match('#<tr data-article="6"[^>]*>.*?<td class="wc-col-category wc-flag-variant">folgt Hauptartikel</td></tr>#', $html));
        // Category edits and "+ Artikel zuordnen" are hidden; creating a category stays.
        foreach (['data-command="cat_rename"', 'data-command="cat_move"', 'data-command="cat_delete"', 'wc-assignment-assign-form', 'data-command="cat_unassign"'] as $control) {
            expect(false, str_contains($html, $control));
        }
        expect(true, str_contains($html, '+ Neue Kategorie'));
        expect($html, assignmentRender($db, ['category' => 'all']));
        // Explicit category=0 and unknown values keep "ohne Kategorie".
        foreach (['0', '999', 'abc', '-1'] as $value) {
            $other = assignmentRender($db, ['category' => $value]);
            expect([3], assignmentRowIds($other));
            expect(true, str_contains($other, '<h2>Artikel ohne Kategorie</h2>'));
        }
        // Filters, sorting and grouping work in "Alle".
        expect([5, 6], assignmentRowIds(assignmentRender($db, ['q_name' => 'Hotend'])));
        expect([3, 5, 6, 4, 1, 2], assignmentRowIds(assignmentRender($db, ['sort' => 'name', 'dir' => 'desc'])));
        expect([5, 6], assignmentRowIds(assignmentRender($db, ['q_nr' => '0006'])));
        expect(true, str_contains(assignmentRender($db, ['q_nr' => '0006']), 'wc-row-main wc-row-context'));
        $count = $db->articleQueries[count($db->articleQueries) - 3];
        expect(false, isset($count[1]['category_id']));
        expect(false, str_contains($count[0], 'JSON_LENGTH(grp_wc.wert'));
    },
    'category_commands_return_the_new_cell_for_an_in_place_update' => function (): void {
        [$page, $db, $store] = assignmentSetup();
        $hotends = $store->create('Hotends');
        $spares = $store->create('Ersatzteile');
        // From "Alle": the row stays, its cell lists the category and offers the remaining one.
        $result = assignmentCommand($page, 'cat_assign', ['category' => $hotends, 'view' => 'all']);
        expect(true, $result['ok']);
        expect([$hotends], $store->categoriesOf(9));
        expect('<td class="wc-col-category"><span class="wc-assignment-category-names">Hotends</span> <select class="wc-assignment-category-select"'
            . ' data-command="cat_assign" aria-label="Weitere Kategorie f&uuml;r ERP-ARTICLE zuordnen"><option value="">+ weitere Kategorie &hellip;</option>'
            . '<option value="' . $spares . '">Ersatzteile</option></select></td>', $result['cell']);
        // From "ohne Kategorie" the same cell (the JS marks the row instead of removing it).
        $result = assignmentCommand($page, 'cat_assign', ['category' => $spares, 'view' => '0']);
        expect('<td class="wc-col-category"><span class="wc-assignment-category-names">Hotends, Ersatzteile</span></td>', $result['cell']);
        // In a category view: unassigning marks the row as removed, assigning (by number) offers removal.
        $result = assignmentCommand($page, 'cat_unassign', ['category' => $hotends, 'view' => (string) $hotends]);
        expect('<td class="wc-col-category"><small class="wc-flag-note">aus Kategorie entfernt</small></td>', $result['cell']);
        expect([$spares], $store->categoriesOf(9));
        $result = assignmentCommand($page, 'cat_assign', ['category' => $hotends, 'number' => 'ERP-ARTICLE', 'article' => '', 'view' => (string) $hotends]);
        expect(9, $result['article']);
        expect(true, str_contains($result['cell'], 'data-command="cat_unassign"'));
        // Toggles return no cell and never need a reload.
        expect(['ok' => true, 'error' => null, 'article' => 9], assignmentCommand($page, 'toggle_shop', ['enabled' => '1']));
    },
    'stock_set_reports_partial_failure_text' => function (): void {
        [$page, $db, , $app] = assignmentSetup();
        $db->addStock(9, 1, '5.0000');
        $db->addStock(9, 2, '3.0000');
        $app->erp->failAt = 2;
        $result = assignmentCommand($page, 'stock_set', ['counts' => '1:5.0000:4;2:3.0000:1']);
        expect(false, $result['ok']);
        expect(true, str_starts_with($result['error'], 'Teilweise gebucht (A-01). Fehler bei B-01:'));
    },
];

function expect(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assignmentSetup(): array
{
    if (!class_exists(AssignmentPage::class)) {
        throw new RuntimeException('AssignmentPage is not implemented.');
    }
    $db = new AssignmentFixtureDatabase();
    $app = assignmentFixtureApp($db);
    return [new AssignmentPage($app), $db, new ShopCategoryStore($db, 7), $app];
}

function assignmentArticle(int $id, string $number, array $fields = []): array
{
    return $fields + ['id' => $id, 'nummer' => $number, 'name_de' => 'Artikel ' . $number, 'projekt' => 4, 'ausverkauft' => 0,
        'variante' => 0, 'variante_von' => 0, 'in_shop' => 0, 'lagerartikel' => 1];
}

function assignmentRender(AssignmentFixtureDatabase $db, array $get): string
{
    return (new AssignmentPage(assignmentFixtureApp($db, $get)))->render();
}

/** @return list<int> article ids of the table rows in display order */
function assignmentRowIds(string $html): array
{
    preg_match_all('/<tr data-article="(\d+)"/', $html, $rows);
    return array_map('intval', $rows[1]);
}

function assignmentCommand(AssignmentPage $page, string $command, array $post = []): array
{
    return $page->handle($command, $post + ['shop' => '7', 'article' => '9', 'enabled' => '0', 'csrf_token' => 'assignment-token']);
}

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        echo "FAIL $name: {$error->getMessage()}\n";
        $failed++;
    }
}
echo 'Assignment tests: ' . (count($tests) - $failed) . '/' . count($tests) . " passed\n";
exit($failed === 0 ? 0 : 1);
