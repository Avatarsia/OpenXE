<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use DomainException;
use InvalidArgumentException;
use LengthException;
use RuntimeException;
use Throwable;
use Xentral\Components\Http\Session\SessionHandler;

final class AssignmentPage
{
    private const URL = 'index.php?module=artikel&action=woocommerce';
    private const EDIT_URL = 'index.php?module=artikel&action=edit&id=';
    private const PAGE_SIZE = 50;
    // Selectable groups per page; the first is the default.
    private const PAGE_SIZES = [50, 100, 250, 500, 2000];
    private const EXPORT_INVALIDATION_WARNING = 'Kategorie gespeichert. Die Aktualisierung der Artikel-Export-Hashes steht noch aus.';
    private const FILTER_FORM = 'wc-assignment-filter';
    // "Alle Kategorien": internal value and its GET representation.
    private const ALL_CATEGORIES = -1;
    private const ALL_PARAM = 'all';
    private const SEARCH_LENGTH = 100;
    private const ON_REQUEST_SQL = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(wc.wert, '$.onRequest')), '')";
    // Sort keys and their article columns; stock and shop membership are computed (see sortSql()).
    private const SORTS = ['nr' => 'nummer', 'name' => 'name_de', 'stock' => '', 'shop' => '', 'soldout' => 'ausverkauft'];
    private const CHOICES = [
        'f_stock' => ['pos', 'zero', 'none'],
        'f_shop' => ['1', '0'],
        'f_soldout' => ['1', '0'],
        'f_onrequest' => ['1', '0'],
    ];
    private $db;
    /** @var array<int, bool> */
    private array $projectRights = [];

    public function __construct(private $app)
    {
        $this->db = $app->Container->get('Database');
    }

    public function render(): string
    {
        try {
            $this->requireRights();
            return $this->renderAuthorized();
        } catch (Throwable $error) {
            return '<div class="error" role="alert">' . AdminView::e($this->errorMessage($error)) . '</div>';
        }
    }

    private function renderAuthorized(): string
    {
        $shops = $this->shops();
        if ($shops === []) {
            return '<div class="info">Kein aktiver WooCommerce-Shop verf&uuml;gbar.</div>';
        }
        $secure = $this->app->Secure;
        $shopId = (int) $secure->GetGET('shop');
        $shopId = $shopId === 0 ? array_key_first($shops) : $shopId;
        $shop = $shops[$shopId] ?? null;
        if ($shop === null) {
            throw new DomainException('WooCommerce-Shop nicht vorhanden oder nicht freigegeben.');
        }

        $store = new ShopCategoryStore($this->db, $shopId);
        $tree = $store->tree();
        $categories = $this->categoryOptions($tree);
        $category = self::viewCategory($secure->GetGET('category'), $categories);
        $categoryParam = self::categoryParam($category);
        $onlyUnassigned = $secure->GetGET('unassigned') === '1';
        // Inactive articles are private in the shop; hide them unless explicitly requested.
        $showInactive = $secure->GetGET('inactive') === '1';
        // Non-stock articles outside the shop are bought on demand; hide them unless requested.
        $showNoStock = $secure->GetGET('nostock') === '1';
        $view = $this->viewState();
        [$rows, $page, $lastPage] = $this->articles($store, $shopId, $category, $onlyUnassigned, $showInactive, $showNoStock, $view, (int) $secure->GetGET('page'));
        $shopUrl = self::URL . '&shop=' . $shopId;
        $inactiveQuery = $showInactive ? '&inactive=1' : '';
        $noStockQuery = $showNoStock ? '&nostock=1' : '';
        $filterQuery = $this->viewQuery($view, true);
        $sortQuery = $this->viewQuery($view, false);
        $url = $shopUrl . $inactiveQuery . $noStockQuery . $filterQuery . $sortQuery;
        $categoryUrl = $url . '&category=' . $categoryParam;
        $viewUrl = $categoryUrl . ($onlyUnassigned ? '&unassigned=1' : '');
        $session = $this->app->Container->get('Session');
        $token = $session->createCsrfToken('woocommerce_admin');
        SessionHandler::commitSession($session);

        $shopOptions = '';
        foreach ($shops as $id => $option) {
            $shopOptions .= '<option value="' . $id . '"' . ($id === $shopId ? ' selected' : '') . '>'
                . AdminView::e($option['bezeichnung']) . '</option>';
        }
        $shopPicker = count($shops) > 1
            ? '<form class="wc-admin-search wc-assignment-shop-form" method="get" action="index.php"><input type="hidden" name="module" value="artikel">'
                . '<input type="hidden" name="action" value="woocommerce"><label for="wc-assignment-shop">Shop</label>'
                . '<select id="wc-assignment-shop" name="shop">' . $shopOptions . '</select>'
                . '<button type="submit" class="wc-btn wc-btn-secondary">Anzeigen</button></form>'
            : '<p class="wc-assignment-shop-label">Shop: <strong>' . AdminView::e($shop['bezeichnung']) . '</strong></p>';
        $categoryNotice = empty($this->settings($shop)['shopCategoryTree'])
            ? '<p class="info">Der Export des Shop-Kategorienbaums ist in den Shop-Einstellungen deaktiviert.</p>' : '';

        $categoryLabel = match ($category) {
            self::ALL_CATEGORIES => 'Alle Artikel',
            0 => 'Artikel ohne Kategorie',
            default => 'Artikel in &bdquo;' . AdminView::e(ltrim($categories[$category]['label'])) . '&ldquo;',
        };
        $treeUrl = $url . ($onlyUnassigned ? '&unassigned=1' : '');
        $errors = $this->categoryErrors($store);
        $filter = '<a class="wc-btn wc-btn-secondary wc-assignment-filter' . ($onlyUnassigned ? ' is-active' : '') . '" href="'
            . AdminView::e($categoryUrl . ($onlyUnassigned ? '' : '&unassigned=1')) . '">'
            . ($onlyUnassigned ? 'Alle Artikel anzeigen' : 'Nur Artikel anzeigen, die nicht im Shop sind') . '</a>'
            . '<a class="wc-btn wc-btn-secondary wc-assignment-filter' . ($showInactive ? ' is-active' : '') . '" href="'
            . AdminView::e($shopUrl . '&category=' . $categoryParam . ($onlyUnassigned ? '&unassigned=1' : '') . ($showInactive ? '' : '&inactive=1')
                . $noStockQuery . $filterQuery . $sortQuery) . '">'
            . ($showInactive ? 'Inaktive Artikel ausblenden' : 'Inaktive Artikel einblenden') . '</a>'
            . '<a class="wc-btn wc-btn-secondary wc-assignment-filter' . ($showNoStock ? ' is-active' : '') . '" href="'
            . AdminView::e($shopUrl . '&category=' . $categoryParam . ($onlyUnassigned ? '&unassigned=1' : '') . $inactiveQuery
                . ($showNoStock ? '' : '&nostock=1') . $filterQuery . $sortQuery) . '">'
            . ($showNoStock ? 'Artikel ohne Lagerf&uuml;hrung ausblenden' : 'Artikel ohne Lagerf&uuml;hrung einblenden') . '</a>';
        $listState = [
            'view' => $view,
            'shop' => $shopId,
            'category' => $category,
            'unassigned' => $onlyUnassigned,
            'inactive' => $showInactive,
            'nostock' => $showNoStock,
            'baseUrl' => $shopUrl . $inactiveQuery . $noStockQuery,
            'scopeQuery' => '&category=' . $categoryParam . ($onlyUnassigned ? '&unassigned=1' : ''),
            'filterQuery' => $filterQuery,
            'sortQuery' => $sortQuery,
        ];
        $pagination = '';
        if ($lastPage > 1) {
            $pagination = '<nav class="wc-admin-pages" aria-label="Artikelseiten">'
                . ($page > 1 ? '<a class="wc-btn wc-btn-secondary" href="' . AdminView::e($viewUrl . '&page=' . ($page - 1)) . '">Zur&uuml;ck</a>' : '')
                . '<span>Seite ' . $page . ' von ' . $lastPage . '</span>'
                . ($page < $lastPage ? '<a class="wc-btn wc-btn-secondary" href="' . AdminView::e($viewUrl . '&page=' . ($page + 1)) . '">Weiter</a>' : '')
                . '</nav>';
        }

        return '<div class="wc-admin wc-assignment" data-shop="' . $shopId . '" data-category="' . $categoryParam . '" data-url="'
            . AdminView::e($url) . '" data-unassigned="' . (int) $onlyUnassigned . '" data-token="' . AdminView::e($token) . '">'
            . '<div class="wc-assignment-header">' . $shopPicker . '</div>'
            . $categoryNotice . '<p class="error" role="alert" data-wc-assignment-error hidden></p>'
            . '<p class="info" role="status" data-wc-assignment-status hidden></p>'
            . '<div class="wc-assignment-layout">'
            . '<section class="wc-assignment-sidebar"><h2>Shop-Kategorien</h2>'
            . '<nav class="wc-assignment-tree-nav" aria-label="Shop-Kategorien">'
            . '<div class="wc-assignment-tree-root">' . $this->treeLink($treeUrl, self::ALL_CATEGORIES, $category, 'Alle Kategorien') . '</div>'
            . '<div class="wc-assignment-tree-root">' . $this->treeLink($treeUrl, 0, $category, 'ohne Kategorie') . '</div>'
            . $this->treeLinks($tree, $treeUrl, $category)
            . '</nav>'
            // Category edits need one selected category; "Alle" only offers creating one.
            . $this->categoryControls($categories, max(0, $category)) . $errors . '</section>'
            . '<section class="wc-assignment-main">'
            . '<div class="wc-assignment-toolbar"><h2>' . $categoryLabel . '</h2>'
            . '<div class="wc-admin-actions">' . $filter . '</div></div>'
            . ($category <= 0 ? '' : '<form class="wc-admin-search wc-assignment-assign-form" data-command="cat_assign">'
                . '<label for="wc-assignment-article">Artikelnr.</label><input id="wc-assignment-article" name="number" placeholder="Artikelnummer eingeben" required>'
                . '<button type="submit" class="wc-btn wc-btn-primary">+ Artikel zuordnen</button></form>')
            . $this->articleTable($store, $rows, $category, $categories, $listState) . $pagination . '</section></div></div>';
    }

    private function categoryOptions(array $nodes, int $depth = 0): array
    {
        $categories = [];
        foreach ($nodes as $node) {
            $categories[$node['id']] = ['label' => str_repeat('  ', $depth) . $node['name']] + $node;
            $categories += $this->categoryOptions($node['children'], $depth + 1);
        }
        return $categories;
    }

    private function treeLink(string $url, int $id, int $selected, string $label): string
    {
        return '<a href="' . AdminView::e($url . '&category=' . self::categoryParam($id)) . '"'
            . ($id === $selected ? ' aria-current="page"' : '') . '>' . AdminView::e($label) . '</a>';
    }

    /** Without a category parameter all articles are listed; unknown categories fall back to "ohne Kategorie". */
    private static function viewCategory(mixed $raw, array $categories): int
    {
        $raw = is_string($raw) || is_int($raw) ? (string) $raw : '';
        if ($raw === '' || $raw === self::ALL_PARAM) {
            return self::ALL_CATEGORIES;
        }
        return isset($categories[(int) $raw]) ? (int) $raw : 0;
    }

    private static function categoryParam(int $category): string
    {
        return $category === self::ALL_CATEGORIES ? self::ALL_PARAM : (string) $category;
    }

    private function treeLinks(array $nodes, string $url, int $selected): string
    {
        if ($nodes === []) {
            return '';
        }
        $html = '<ul class="wc-assignment-tree">';
        foreach ($nodes as $node) {
            $html .= '<li>' . $this->treeLink($url, $node['id'], $selected, $node['name'])
                . $this->treeLinks($node['children'], $url, $selected) . '</li>';
        }
        return $html . '</ul>';
    }

    private function categoryControls(array $categories, int $selected): string
    {
        $nameField = static fn (string $id, string $name): string => '<label for="' . $id . '">Name</label>'
            . '<input id="' . $id . '" name="name" maxlength="200" value="' . AdminView::e($name) . '" required>';
        $parentField = static function (string $id, int $parent, int $exclude) use ($categories): string {
            $html = '<label for="' . $id . '">Elternkategorie</label><select id="' . $id
                . '" name="parent"><option value="0">Oberste Ebene</option>';
            foreach ($categories as $category => $node) {
                for ($ancestor = $category; $ancestor !== 0; $ancestor = $categories[$ancestor]['parent']) {
                    if ($ancestor === $exclude) {
                        continue 2;
                    }
                }
                $html .= '<option value="' . $category . '"' . ($category === $parent ? ' selected' : '') . '>'
                    . str_replace('  ', '&nbsp;&nbsp;', AdminView::e($node['label'])) . '</option>';
            }
            return $html . '</select>';
        };

        $create = '<details class="wc-assignment-panel"' . ($categories === [] ? ' open' : '') . '>'
            . '<summary class="wc-assignment-summary wc-assignment-summary--primary">+ Neue Kategorie</summary>'
            . '<form class="wc-assignment-fields" data-command="cat_create">'
            . $nameField('wc-assignment-create-name', '') . $parentField('wc-assignment-create-parent', $selected, 0)
            . '<button type="submit" class="wc-btn wc-btn-primary">Kategorie anlegen</button></form></details>';
        if ($selected === 0) {
            return '<div class="wc-assignment-controls">' . $create . '</div>';
        }
        $node = $categories[$selected];
        return '<div class="wc-assignment-controls">' . $create
            . '<details class="wc-assignment-panel"><summary class="wc-assignment-summary">Umbenennen</summary><form class="wc-assignment-fields" data-command="cat_rename">'
            . $nameField('wc-assignment-rename-name', $node['name'])
            . '<button type="submit" class="wc-btn wc-btn-secondary">Namen speichern</button></form></details>'
            . '<details class="wc-assignment-panel"><summary class="wc-assignment-summary">Verschieben</summary><form class="wc-assignment-fields" data-command="cat_move">'
            . $parentField('wc-assignment-move-parent', $node['parent'], $selected)
            . '<label for="wc-assignment-sort">Sortierwert (aufsteigend)</label>'
            . '<input id="wc-assignment-sort" type="number" name="sort" min="0" required value="' . $node['sort'] . '">'
            . '<button type="submit" class="wc-btn wc-btn-secondary">Kategorie verschieben</button></form></details>'
            . '<button type="button" class="wc-btn wc-btn-danger" data-command="cat_delete">Kategorie l&ouml;schen</button></div>';
    }

    private function categoryErrors(ShopCategoryStore $store): string
    {
        $html = '';
        if ($store->treeSyncBudgetExhaustions() >= 3) {
            $html .= '<p class="warning" role="status">Die Synchronisierung des Kategorienbaums hat mindestens dreimal in Folge das Zeitbudget erreicht.</p>';
        }
        if ($store->hasPendingExportInvalidations()) {
            $html .= '<p class="warning" role="status">' . self::EXPORT_INVALIDATION_WARNING . '</p>';
        }
        foreach ($store->skipReasons() as $id => $reason) {
            $html .= '<p class="warning" role="status">Kategorie ' . (int) $id . ': ' . AdminView::e($reason) . '</p>';
        }
        $reasons = $store->pendingDeletionReasons();
        foreach ($store->pendingDeletions() as $id => $slug) {
            $html .= '<p class="warning" role="status">Shop-L&ouml;schung vorgemerkt: ' . AdminView::e($slug)
                . (isset($reasons[$id]) ? ' &ndash; ' . AdminView::e($reasons[$id]) : '') . '</p>';
        }
        return $html;
    }

    private function articles(ShopCategoryStore $store, int $shopId, int $category, bool $onlyUnassigned, bool $showInactive,
        bool $showNoStock, array $view, int $requestedPage): array
    {
        $projectIds = [];
        foreach ($this->db->fetchAll('SELECT id FROM projekt') as $project) {
            $id = (int) $project['id'];
            if ($this->app->erp->UserProjektRecht($id)) {
                $projectIds[] = $id;
            }
        }
        $projectSql = static fn (string $alias): string => '(COALESCE(' . $alias . '.projekt, 0) <= 0'
            . ($projectIds === [] ? '' : ' OR ' . $alias . '.projekt IN (' . implode(',', $projectIds) . ')') . ')';
        $membership = ShopAssignment::assignedSql('assignment_owner', ':shop');
        // A variant belongs to the group of its main article if the user can see that one; otherwise it is its own group.
        $root = '(CASE WHEN a.variante_von > 0 AND main.id IS NOT NULL AND main.geloescht = 0'
            . ' AND COALESCE(main.variante_von, 0) = 0 AND ' . $projectSql('main') . ' THEN main.id ELSE a.id END)';
        $from = ' FROM artikel AS a' . ShopAssignment::ownerJoinSql()
            . ' LEFT JOIN konfiguration AS wc ON wc.name = CONCAT(:article_prefix, a.id)'
            . ' LEFT JOIN artikel AS main ON main.id = a.variante_von AND a.variante_von > 0'
            . ' LEFT JOIN artikel AS grp ON grp.id = ' . $root
            . ' LEFT JOIN konfiguration AS grp_wc ON grp_wc.name = CONCAT(:group_prefix, grp.id)'
            . ' WHERE a.geloescht = 0 AND ' . $projectSql('a');
        $params = ['article_prefix' => $store->articleConfigPrefix(), 'group_prefix' => $store->articleConfigPrefix()];
        if (!$showInactive) {
            // A variant of an inactive main article is private in the shop as well.
            $from .= ' AND COALESCE(a.inaktiv, 0) = 0 AND COALESCE(main.inaktiv, 0) = 0';
        }
        // Variants follow the shop categories of their main article, the group root.
        if ($category === 0) {
            $from .= " AND COALESCE(JSON_LENGTH(grp_wc.wert, '$.categories'), 0) = 0";
        } elseif ($category !== self::ALL_CATEGORIES) {
            $from .= " AND JSON_CONTAINS(grp_wc.wert, :category_id, '$.categories') = 1";
            $params['category_id'] = (string) $category;
        }
        // Row filters: a group is listed when its root or one of its variants matches.
        $match = [];
        if ($onlyUnassigned) {
            $match[] = 'NOT ' . $membership;
            $params['shop'] = $shopId;
        }
        // The stock filter "kein Lagerartikel" asks for exactly these articles, so it shows them as well.
        if (!$showNoStock && $view['f_stock'] !== 'none') {
            $match[] = '(COALESCE(a.lagerartikel, 0) = 1 OR ' . $membership . ')';
            $params['shop'] = $shopId;
        }
        if ($view['q_nr'] !== '') {
            $match[] = "a.nummer LIKE :q_nr ESCAPE '!'";
            $params['q_nr'] = self::likePattern($view['q_nr']);
        }
        if ($view['q_name'] !== '') {
            // name_de partly stores umlauts as HTML entities (D&uuml;se); match both spellings.
            $params['q_name'] = self::likePattern($view['q_name']);
            $encoded = htmlentities($view['q_name'], ENT_QUOTES | ENT_HTML401, 'UTF-8');
            if ($encoded !== $view['q_name']) {
                $match[] = "(a.name_de LIKE :q_name ESCAPE '!' OR a.name_de LIKE :q_name_html ESCAPE '!')";
                $params['q_name_html'] = self::likePattern($encoded);
            } else {
                $match[] = "a.name_de LIKE :q_name ESCAPE '!'";
            }
        }
        if ($view['f_stock'] === 'none') {
            $match[] = 'COALESCE(a.lagerartikel, 0) <> 1';
        } elseif ($view['f_stock'] !== '') {
            $match[] = 'COALESCE(a.lagerartikel, 0) = 1 AND ' . self::stockSql('a') . ($view['f_stock'] === 'pos' ? ' > 0' : ' <= 0');
        }
        if ($view['f_shop'] !== '') {
            $match[] = ($view['f_shop'] === '1' ? '' : 'NOT ') . $membership;
            $params['shop'] = $shopId;
        }
        if ($view['f_soldout'] !== '') {
            $match[] = 'COALESCE(a.ausverkauft, 0) = ' . ($view['f_soldout'] === '1' ? '1' : '0');
        }
        if ($view['f_onrequest'] !== '') {
            $match[] = self::ON_REQUEST_SQL . ($view['f_onrequest'] === '1' ? " = 'true'" : " <> 'true'");
        }
        $matchSql = $match === [] ? '1 = 1' : implode(' AND ', $match);

        // Pagination counts groups: first the root ids of the page, then their rows.
        $count = (int) $this->db->fetchValue('SELECT COUNT(DISTINCT ' . $root . ')' . $from . ' AND ' . $matchSql, $params);
        $pageSize = $view['per_page'];
        $lastPage = max(1, (int) ceil($count / $pageSize));
        $page = max(1, min($lastPage, $requestedPage));
        $direction = $view['dir'] === 'desc' ? ' DESC' : '';
        $groupOrder = $view['sort'] === 'nr' ? 'MIN(grp.nummer)' . $direction . ', root_id' . $direction
            : ($view['sort'] === 'shop' ? 'MAX(' : 'MIN(') . $this->sortSql($view['sort'], 'grp', $membership) . ')' . $direction
                . ', MIN(grp.nummer), root_id';
        $rootIds = array_map('intval', array_column($this->db->fetchAll(
            'SELECT ' . $root . ' AS root_id' . $from . ' AND ' . $matchSql . ' GROUP BY root_id ORDER BY ' . $groupOrder
            . ' LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
            $view['sort'] === 'shop' ? $params + ['shop' => $shopId] : $params
        ), 'root_id'));
        if ($rootIds === []) {
            return [[], $page, $lastPage];
        }
        $inShop = $onlyUnassigned ? '0' : $membership;
        $legacyOnly = $onlyUnassigned ? '0' : '(' . ShopAssignment::legacySql('assignment_owner', ':shop')
            . ' AND NOT ' . ShopAssignment::activeSql('assignment_owner', ':shop') . ')';
        $rowOrder = $view['sort'] === 'nr' ? 'a.nummer' . $direction . ', a.id' . $direction
            : $this->sortSql($view['sort'], 'a', $membership) . $direction . ', a.nummer, a.id';
        // The root is always shown (as context row if it does not match); variants only if they match.
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.nummer, a.name_de, a.ausverkauft, a.variante, a.variante_von, a.projekt, a.lagerartikel, a.inaktiv,'
            . ' main.nummer AS main_nummer, main.name_de AS main_name, main.inaktiv AS main_inaktiv, main.lagerartikel AS main_lagerartikel,'
            . ' a.chargenverwaltung, a.mindesthaltbarkeitsdatum, a.seriennummern, ' . $inShop . ' AS in_shop, '
            . $legacyOnly . ' AS legacy_only, ' . $root . ' AS root_id, (' . $matchSql . ') AS filter_match' . $from
            . ' AND ' . $root . ' IN (' . implode(',', $rootIds) . ') AND (a.id = ' . $root . ' OR (' . $matchSql . '))'
            . ' ORDER BY ' . $rowOrder,
            $params + ['shop' => $shopId]
        );
        $groups = array_fill_keys($rootIds, []);
        foreach ($rows as $row) {
            $rootId = (int) $row['root_id'];
            if ((int) $row['id'] === $rootId) {
                array_unshift($groups[$rootId], $row);
            } else {
                $groups[$rootId][] = $row;
            }
        }
        $ordered = [];
        foreach ($groups as $rootId => $members) {
            foreach ($members as $row) {
                $isRoot = (int) $row['id'] === $rootId;
                $row['group_role'] = $isRoot ? (count($members) > 1 ? 'main' : '') : 'variant';
                $row['context'] = $isRoot && empty($row['filter_match']);
                $ordered[] = $row;
            }
        }
        return [$ordered, $page, $lastPage];
    }

    // Same stock as StockCorrection::places(): all places except blocked storage.
    private static function stockSql(string $alias): string
    {
        return '(SELECT COALESCE(SUM(lpi.menge), 0) FROM lager_platz_inhalt AS lpi'
            . ' INNER JOIN lager_platz AS lp ON lp.id = lpi.lager_platz AND lp.sperrlager != 1 WHERE lpi.artikel = ' . $alias . '.id)';
    }

    private function sortSql(string $sort, string $alias, string $membership): string
    {
        return match ($sort) {
            'stock' => self::stockSql($alias),
            'shop' => $membership,
            default => $alias . '.' . self::SORTS[$sort],
        };
    }

    /** @return array{q_nr:string,q_name:string,f_stock:string,f_shop:string,f_soldout:string,f_onrequest:string,sort:string,dir:string} */
    private function viewState(): array
    {
        // Raw values (no SQL escaping by Secure): they are only bound as parameters or escaped for HTML.
        $get = function (string $key): string {
            $value = $this->app->Secure->GetGET($key, '', '', 1);
            return is_string($value) ? $value : '';
        };
        $view = [];
        foreach (['q_nr', 'q_name'] as $key) {
            $view[$key] = mb_substr(trim($get($key)), 0, self::SEARCH_LENGTH, 'UTF-8');
        }
        foreach (self::CHOICES as $key => $allowed) {
            $value = $get($key);
            $view[$key] = in_array($value, $allowed, true) ? $value : '';
        }
        $sort = $get('sort');
        $view['sort'] = isset(self::SORTS[$sort]) ? $sort : 'nr';
        $view['dir'] = $get('dir') === 'desc' ? 'desc' : 'asc';
        $perPage = (int) $get('per_page');
        $view['per_page'] = in_array($perPage, self::PAGE_SIZES, true) ? $perPage : self::PAGE_SIZE;
        return $view;
    }

    /** Filters, or with $filters = false the presentation state (sort and page size). */
    private function viewQuery(array $view, bool $filters): string
    {
        $query = $filters
            ? array_filter(array_intersect_key($view, ['q_nr' => 1, 'q_name' => 1] + self::CHOICES), static fn (string $value): bool => $value !== '')
            : ($view['sort'] === 'nr' && $view['dir'] === 'asc' ? [] : ['sort' => $view['sort'], 'dir' => $view['dir']]);
        return ($query === [] ? '' : '&' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)) . ($filters ? '' : self::perPageQuery($view));
    }

    private static function perPageQuery(array $view): string
    {
        return $view['per_page'] === self::PAGE_SIZE ? '' : '&per_page=' . $view['per_page'];
    }

    private static function likePattern(string $value): string
    {
        return '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function articleTable(ShopCategoryStore $store, array $rows, int $category, array $categories, array $list): string
    {
        if ($rows === [] && $list['filterQuery'] === '') {
            return '<p class="info">Keine Artikel in dieser Auswahl.</p>';
        }
        $columns = [
            'toggle_shop' => 'im Shop',
            'toggle_soldout' => 'nicht mehr lieferbar',
            'toggle_onrequest' => 'auf Nachfrage lieferbar',
        ];
        $sorts = ['toggle_shop' => 'shop', 'toggle_soldout' => 'soldout'];
        $filters = ['toggle_shop' => 'f_shop', 'toggle_soldout' => 'f_soldout', 'toggle_onrequest' => 'f_onrequest'];
        // "ohne Kategorie" and "Alle" offer the assign select; a selected category offers removal.
        $showAssignSelect = $category <= 0 && $categories !== [];
        $categoryColumn = $category > 0 || $showAssignSelect;
        $categoryOptions = $this->categoryOptionHtml($categories);
        $html = $this->filterForm($list) . '<div class="wc-admin-scroll" role="region" aria-label="Shop-Artikel" tabindex="0">'
            . '<table class="wc-assignment-table"><thead><tr>' . $this->sortHeader('nr', 'Nr.', 'wc-col-number', $list)
            . $this->sortHeader('name', 'Name', 'wc-col-name', $list) . $this->sortHeader('stock', 'Lagerbestand', 'wc-col-stock', $list);
        foreach ($columns as $cmd => $label) {
            $html .= isset($sorts[$cmd]) ? $this->sortHeader($sorts[$cmd], $label, 'wc-col-flag', $list)
                : '<th scope="col" class="wc-col-flag">' . $label . '</th>';
        }
        if ($categoryColumn) {
            $html .= '<th scope="col" class="wc-col-category">' . ($category === 0 ? 'Kategorie zuordnen' : 'Kategorie') . '</th>';
        }
        $view = $list['view'];
        $html .= '</tr><tr class="wc-assignment-filter-row">'
            . '<td class="wc-col-number">' . $this->filterInput('q_nr', 'Nr.', $view) . '</td>'
            . '<td class="wc-col-name">' . $this->filterInput('q_name', 'Name', $view) . '</td>'
            . '<td class="wc-col-stock">' . $this->filterSelect('f_stock', 'Lagerbestand',
                ['pos' => '&gt; 0', 'zero' => '&le; 0', 'none' => 'kein Lagerartikel'], $view) . '</td>';
        foreach ($columns as $cmd => $label) {
            $html .= '<td class="wc-col-flag">' . $this->filterSelect($filters[$cmd], $label, ['1' => 'ja', '0' => 'nein'], $view) . '</td>';
        }
        $html .= ($categoryColumn ? '<td class="wc-col-category"></td>' : '') . '</tr></thead><tbody>';
        if ($rows === []) {
            $html .= '<tr><td class="wc-assignment-empty" colspan="' . ($categoryColumn ? 7 : 6)
                . '">Keine Artikel passen zum Filter.</td></tr>';
        }
        $articleIds = array_map('intval', array_column($rows, 'id'));
        // Group roots are always on the page, so this batch also holds the categories shown in "Alle".
        $states = $store->articleStates($articleIds);
        $places = (new StockCorrection($this->db, $this->app->erp))->places($articleIds);
        $canBook = $this->canBookStock();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $checked = [
                'toggle_shop' => (bool) $row['in_shop'],
                'toggle_soldout' => (bool) $row['ausverkauft'],
                'toggle_onrequest' => $states[$id]['onRequest'],
            ];
            $number = AdminView::e($row['nummer']);
            $editUrl = AdminView::e(self::EDIT_URL . $id);
            $classes = trim((($row['group_role'] ?? '') !== '' ? 'wc-row-' . $row['group_role'] : '') . (!empty($row['context']) ? ' wc-row-context' : ''));
            $html .= '<tr data-article="' . $id . '" id="wc-article-' . $id . '"' . ($classes !== '' ? ' class="' . $classes . '"' : '') . '>'
                . '<th scope="row" class="wc-col-number"><a href="' . $editUrl . '">' . $number . '</a></th>'
                . '<td class="wc-col-name"><a href="' . $editUrl . '">' . AdminView::e($row['name_de']) . '</a>'
                . (!empty($row['inaktiv']) ? ' <small class="wc-flag-note">inaktiv</small>' : '')
                . (!empty($row['context']) ? ' <small class="wc-flag-note">Hauptartikel passt nicht zum Filter (nur Kontext)</small>' : '') . '</td>'
                . $this->stockCell($row, $places[$id] ?? [], $canBook);
            foreach ($columns as $cmd => $label) {
                if ($cmd === 'toggle_shop' && ArticleFieldCatalog::isVariant($row)) {
                    $html .= '<td class="wc-col-flag wc-flag-variant">' . $this->mainArticleNote($row, $list) . '</td>';
                    continue;
                }
                $html .= '<td class="wc-col-flag"><input type="checkbox" data-command="' . $cmd . '" aria-label="' . $label . ' (' . $number . ')"'
                    . ($checked[$cmd] ? ' checked' : '') . '>'
                    . ($cmd === 'toggle_shop' && !empty($row['legacy_only']) ? ' <small class="wc-flag-note">ueber Artikelstamm zugeordnet</small>' : '')
                    . '</td>';
            }
            if ($categoryColumn) {
                $html .= $this->categoryCell($row, $category, $categories, $categoryOptions, $states[$id]['categories'] ?? []);
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    /**
     * Category cell of one row for the given view; also returned after cat_assign/cat_unassign for an in-place update.
     * @param array<int,string> $options rendered <option> per category id
     */
    private function categoryCell(array $row, int $view, array $categories, array $options, array $assignedIds): string
    {
        if (ArticleFieldCatalog::isVariant($row)) {
            // Variants follow the shop categories of their main article.
            return '<td class="wc-col-category wc-flag-variant">folgt Hauptartikel</td>';
        }
        $number = AdminView::e((string) $row['nummer']);
        $assigned = [];
        foreach ($assignedIds as $assignedId) {
            if (isset($categories[(int) $assignedId])) {
                $assigned[(int) $assignedId] = AdminView::e($categories[(int) $assignedId]['name']);
            }
        }
        if ($view > 0) {
            return isset($assigned[$view])
                ? '<td class="wc-col-category"><button type="button" class="wc-btn wc-btn-danger wc-btn-sm" data-command="cat_unassign" aria-label="Kategoriezuordnung f&uuml;r '
                    . $number . ' entfernen">Entfernen</button></td>'
                : '<td class="wc-col-category"><small class="wc-flag-note">aus Kategorie entfernt</small></td>';
        }
        // "ohne Kategorie" and "Alle": the assigned names plus a select for (further) categories.
        $names = $assigned === [] ? '' : '<span class="wc-assignment-category-names">' . implode(', ', $assigned) . '</span>';
        $more = implode('', array_diff_key($options, $assigned));
        if ($more === '') {
            return '<td class="wc-col-category">' . $names . '</td>';
        }
        return '<td class="wc-col-category">' . $names . ($names === '' ? '' : ' ')
            . '<select class="wc-assignment-category-select" data-command="cat_assign" aria-label="' . ($names === '' ? 'Kategorie' : 'Weitere Kategorie')
            . ' f&uuml;r ' . $number . ' zuordnen"><option value="">' . ($names === '' ? 'Kategorie w&auml;hlen &hellip;' : '+ weitere Kategorie &hellip;')
            . '</option>' . $more . '</select></td>';
    }

    /** @return array<int,string> */
    private function categoryOptionHtml(array $categories): array
    {
        $options = [];
        foreach ($categories as $catId => $node) {
            $options[$catId] = '<option value="' . $catId . '">' . str_replace('  ', '&nbsp;&nbsp;', AdminView::e($node['label'])) . '</option>';
        }
        return $options;
    }

    private function mainArticleNote(array $row, array $list): string
    {
        $mainId = (int) ($row['variante_von'] ?? 0);
        $mainNumber = (string) ($row['main_nummer'] ?? '');
        // Only link a main article that heads this group, i.e. one the user can see in this list.
        if ($mainId <= 0 || $mainNumber === '' || (int) ($row['root_id'] ?? 0) !== $mainId) {
            return 'folgt Hauptartikel';
        }
        // Jump to the main article row in "Alle", filtered by its number.
        $url = self::URL . '&shop=' . $list['shop']
            . ($list['inactive'] || !empty($row['main_inaktiv']) ? '&inactive=1' : '')
            . ($list['nostock'] || (int) ($row['main_lagerartikel'] ?? 1) !== 1 ? '&nostock=1' : '')
            . '&category=' . self::ALL_PARAM . '&q_nr=' . rawurlencode($mainNumber) . self::perPageQuery($list['view'])
            . '#wc-article-' . $mainId;
        return 'folgt Hauptartikel <a href="' . AdminView::e($url) . '" title="' . AdminView::e((string) ($row['main_name'] ?? ''))
            . '" aria-label="Hauptartikel ' . AdminView::e($mainNumber) . ' in dieser Liste anzeigen">' . AdminView::e($mainNumber) . '</a>';
    }

    private function sortHeader(string $key, string $label, string $class, array $list): string
    {
        $view = $list['view'];
        $active = $view['sort'] === $key;
        $ascending = $view['dir'] === 'asc';
        $href = $list['baseUrl'] . $list['filterQuery'] . $list['scopeQuery'] . '&sort=' . $key . '&dir=' . ($active && $ascending ? 'desc' : 'asc')
            . self::perPageQuery($view);
        return '<th scope="col" class="' . $class . '"' . ($active ? ' aria-sort="' . ($ascending ? 'ascending' : 'descending') . '"' : '') . '>'
            . '<a class="wc-sort" href="' . AdminView::e($href) . '">' . $label
            . ($active ? ' <span aria-hidden="true">' . ($ascending ? '&#9650;' : '&#9660;') . '</span>' : '') . '</a></th>';
    }

    private function filterForm(array $list): string
    {
        $fields = ['module' => 'artikel', 'action' => 'woocommerce', 'shop' => $list['shop'], 'category' => self::categoryParam($list['category'])];
        foreach (['unassigned', 'inactive', 'nostock'] as $flag) {
            if ($list[$flag]) {
                $fields[$flag] = '1';
            }
        }
        if ($list['view']['sort'] !== 'nr' || $list['view']['dir'] !== 'asc') {
            $fields['sort'] = $list['view']['sort'];
            $fields['dir'] = $list['view']['dir'];
        }
        $html = '<form id="' . self::FILTER_FORM . '" class="wc-assignment-filter-form" method="get" action="index.php">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . $name . '" value="' . AdminView::e((string) $value) . '">';
        }
        $html .= '<button type="submit" class="wc-btn wc-btn-secondary wc-btn-sm">Filtern</button>';
        if ($list['filterQuery'] !== '') {
            $html .= '<a class="wc-btn wc-btn-secondary wc-btn-sm" href="'
                . AdminView::e($list['baseUrl'] . $list['scopeQuery'] . $list['sortQuery']) . '">Filter zur&uuml;cksetzen</a>';
        }
        // The page size travels with the form (no hidden field); a change submits it and starts on page 1.
        $html .= '<label for="wc-assignment-per-page">Pro Seite</label><select id="wc-assignment-per-page" name="per_page" form="'
            . self::FILTER_FORM . '" aria-label="Artikelgruppen pro Seite">';
        foreach (self::PAGE_SIZES as $size) {
            $html .= '<option value="' . $size . '"' . ($size === $list['view']['per_page'] ? ' selected' : '') . '>' . $size . '</option>';
        }
        return $html . '</select></form>';
    }

    private function filterInput(string $name, string $label, array $view): string
    {
        return '<input type="search" name="' . $name . '" form="' . self::FILTER_FORM . '" maxlength="' . self::SEARCH_LENGTH
            . '" value="' . AdminView::e($view[$name]) . '" placeholder="Suchen" aria-label="Filter ' . $label . '">';
    }

    private function filterSelect(string $name, string $label, array $options, array $view): string
    {
        $html = '<select name="' . $name . '" form="' . self::FILTER_FORM . '" aria-label="Filter ' . $label . '"><option value="">alle</option>';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . $value . '"' . ($view[$name] === (string) $value ? ' selected' : '') . '>' . $text . '</option>';
        }
        return $html . '</select>';
    }

    private function stockCell(array $row, array $places, bool $canBook): string
    {
        if ((int) ($row['lagerartikel'] ?? 0) !== 1) {
            return '<td class="wc-col-stock">&ndash;</td>';
        }
        $total = '<span class="wc-stock-total">' . AdminView::e(StockCorrection::format(StockCorrection::total($places))) . '</span>';
        if (StockCorrection::isTracked($row)) {
            return '<td class="wc-col-stock">' . $total . ' <small class="wc-flag-note">Korrektur im Lager-Modul</small></td>';
        }
        if (!$canBook || !$this->projectRight((int) ($row['projekt'] ?? 0))) {
            return '<td class="wc-col-stock">' . $total . '</td>';
        }
        $number = AdminView::e($row['nummer']);
        if (count($places) <= 1) {
            return '<td class="wc-col-stock"><form class="wc-stock-inline" data-command="stock_set">'
                . $this->stockInput($places[0] ?? ['id' => 0, 'menge' => '0'], 'Lagerbestand (' . $number . ')')
                . '<button type="submit" class="wc-btn wc-btn-secondary wc-btn-sm">Buchen</button></form></td>';
        }
        $rows = '';
        foreach ($places as $place) {
            $name = AdminView::e($place['name']);
            $rows .= '<tr><th scope="row">' . $name . '</th><td>' . AdminView::e($place['lager']) . '</td><td>'
                . AdminView::e(StockCorrection::format($place['menge'])) . '</td><td>'
                . $this->stockInput($place, 'Ist-Menge ' . $name) . '</td></tr>';
        }
        return '<td class="wc-col-stock">' . $total
            . ' <button type="button" class="wc-btn wc-btn-secondary wc-btn-sm" data-stock-dialog>Korrigieren</button>'
            . '<template class="wc-stock-template"><form class="wc-stock-places" data-command="stock_set">'
            . '<h3>Lagerbestand ' . $number . '</h3><table><thead><tr><th scope="col">Lagerplatz</th><th scope="col">Lager</th>'
            . '<th scope="col">Bestand</th><th scope="col">Ist-Menge</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<button type="submit" class="wc-btn wc-btn-primary">Buchen</button> '
            . '<button type="button" class="wc-btn wc-btn-secondary" data-stock-close>Abbrechen</button></form></template></td>';
    }

    private function stockInput(array $place, string $label): string
    {
        return '<input name="target" inputmode="decimal" autocomplete="off" data-place="' . (int) $place['id']
            . '" data-expected="' . AdminView::e($place['menge']) . '" value="' . AdminView::e(StockCorrection::format($place['menge']))
            . '" aria-label="' . $label . '">';
    }

    private function projectRight(int $project): bool
    {
        return $this->projectRights[$project] ??= (bool) $this->app->erp->UserProjektRecht($project);
    }

    private function canBookStock(): bool
    {
        return $this->app->erp->RechteVorhanden('lager', 'bucheneinlagern')
            && $this->app->erp->RechteVorhanden('lager', 'buchenauslagern');
    }

    public function handle(string $cmd, array $post): array
    {
        try {
            $this->requireRights();
            $token = $post['csrf_token'] ?? null;
            if (!is_string($token) || !$this->app->Container->get('Session')->isCsrfTokenValid('woocommerce_admin', $token)) {
                throw new DomainException('Formular abgelaufen. Seite neu laden und erneut speichern.');
            }
            $shopId = $this->integer($post['shop'] ?? null, 1);
            $shop = $this->shops()[$shopId] ?? null;
            if ($shop === null) {
                throw new DomainException('WooCommerce-Shop nicht vorhanden oder nicht freigegeben.');
            }
            if ($cmd === 'stock_set') {
                // Stock bookings run on the legacy connection; never wrap them in a Database transaction.
                return ['ok' => true, 'error' => null] + $this->setStock($post);
            }

            $store = new ShopCategoryStore($this->db, $shopId);
            $result = $this->transactional(fn (): array => match ($cmd) {
                'cat_create', 'cat_rename', 'cat_move', 'cat_delete' => $this->editTree($store, $cmd, $post),
                'toggle_shop', 'toggle_soldout', 'toggle_onrequest', 'cat_assign', 'cat_unassign'
                    => $this->editArticle($store, $shop, $cmd, $post),
                default => throw new DomainException('Unbekannte Aktion.'),
            });
            if ($cmd === 'cat_rename' || $cmd === 'cat_move') {
                // The tree change is already committed. Keep the export work pending on failure.
                try {
                    $store->drainExportInvalidations();
                    if ($store->hasPendingExportInvalidations()) {
                        $result['warning'] = self::EXPORT_INVALIDATION_WARNING;
                    }
                } catch (Throwable $error) {
                    $result['warning'] = self::EXPORT_INVALIDATION_WARNING;
                    try {
                        $this->errorMessage($error);
                    } catch (Throwable) {
                        // A failed log cannot change the outcome of the committed edit.
                    }
                }
            }
            return ['ok' => true, 'error' => null] + $result;
        } catch (Throwable $error) {
            return ['ok' => false, 'error' => $this->errorMessage($error)];
        }
    }

    private function setStock(array $post): array
    {
        if (!$this->canBookStock()) {
            throw new DomainException('Keine Berechtigung fuer Lagerbuchungen.');
        }
        $id = $this->integer($post['article'] ?? null, 1);
        $counts = $this->parseCounts($post['counts'] ?? null);
        $row = $this->db->fetchRow(
            'SELECT id, nummer, projekt, lagerartikel, chargenverwaltung, mindesthaltbarkeitsdatum, seriennummern'
            . ' FROM artikel WHERE id = :article AND geloescht = 0',
            ['article' => $id]
        );
        if (!$row || !$this->app->erp->UserProjektRecht((int) $row['projekt'])) {
            throw new DomainException('Artikel nicht vorhanden oder nicht freigegeben.');
        }
        try {
            $result = (new StockCorrection($this->db, $this->app->erp))->correct($id, $counts);
        } catch (StockCorrectionPartialFailure $error) {
            // Some places are already booked: keep a trace of the inconsistent state, including the technical cause.
            $cause = $error->getPrevious();
            $this->app->Container->get('Logger')->error('WooCommerce-Lagerkorrektur Artikel ' . $id . ': '
                . RefundStatusService::sanitizeError($error->getMessage() . ($cause ? ' Ursache: ' . $cause->getMessage() : '')));
            throw $error;
        }
        return ['article' => $id, 'cell' => $this->stockCell($row, $result['places'], true)];
    }

    /**
     * @return list<array{place:int, expected:string, target:string}>
     */
    private function parseCounts(mixed $raw): array
    {
        $entries = is_string($raw) && $raw !== '' ? explode(';', $raw) : [];
        if ($entries === [] || count($entries) > 50) {
            throw new DomainException('Ungueltige Eingabe.');
        }
        $counts = [];
        foreach ($entries as $entry) {
            // The target is only delimited here; StockCorrection validates it with a user-facing message.
            if (!preg_match('/^(\d+):(-?\d+(?:\.\d+)?):([^:]{0,30})$/D', $entry, $match)) {
                throw new DomainException('Ungueltige Eingabe.');
            }
            $counts[] = ['place' => (int) $match[1], 'expected' => $match[2], 'target' => $match[3]];
        }
        return $counts;
    }

    private function transactional(callable $write): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $write();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function editTree(ShopCategoryStore $store, string $cmd, array $post): array
    {
        if ($cmd === 'cat_create') {
            $category = $store->create($this->name($post), $this->integer($post['parent'] ?? null, 0));
        } else {
            $category = $this->integer($post['category'] ?? null, 1);
            if ($cmd === 'cat_delete') {
                $store->delete($category);
                $category = 0;
            } elseif ($cmd === 'cat_rename') {
                $store->rename($category, $this->name($post));
            } else {
                $store->move($category, $this->integer($post['parent'] ?? null, 0), $this->integer($post['sort'] ?? null, 0));
            }
        }
        $store->markTreeSyncPending();
        if ($cmd === 'cat_rename' || $cmd === 'cat_move') {
            $store->markExportInvalidationPending($category);
        }
        return ['category' => $category];
    }

    private function editArticle(ShopCategoryStore $store, array $shop, string $cmd, array $post): array
    {
        $shopId = (int) $shop['id'];
        $number = $post['number'] ?? '';
        if ($cmd === 'cat_assign' && is_string($number) && trim($number) !== '') {
            $matches = $this->db->fetchAll(
                'SELECT id, nummer, projekt, variante, variante_von FROM artikel WHERE nummer = :number AND geloescht = 0 AND intern_gesperrt != 1 LIMIT 2 FOR UPDATE',
                ['number' => trim($number)]
            );
            if (count($matches) !== 1) {
                throw new DomainException('Artikelnr. nicht eindeutig. Bitte eine eindeutige Artikelnr. eingeben.');
            }
            $article = $matches[0];
        } else {
            $article = $this->db->fetchRow(
                'SELECT id, nummer, projekt, variante, variante_von, ausverkauft, shop, shop2, shop3 FROM artikel WHERE id = :article AND geloescht = 0 FOR UPDATE',
                ['article' => $this->integer($post['article'] ?? null, 1)]
            );
        }
        if (!$article || !$this->app->erp->UserProjektRecht((int) $article['projekt'])) {
            throw new DomainException('Artikel nicht vorhanden oder nicht freigegeben.');
        }

        $id = (int) $article['id'];
        $enabled = str_starts_with($cmd, 'toggle_') ? $this->integer($post['enabled'] ?? null, 0, 1) : 0;
        if ($cmd === 'toggle_shop' && ArticleFieldCatalog::isVariant($article)) {
            throw new DomainException('Die Shop-Zuordnung der Variante folgt dem Hauptartikel.');
        }
        if (($cmd === 'cat_assign' || $cmd === 'cat_unassign') && ArticleFieldCatalog::isVariant($article)) {
            $mainNumber = (int) ($article['variante_von'] ?? 0) > 0 ? $this->db->fetchValue(
                'SELECT nummer FROM artikel WHERE id = :article',
                ['article' => (int) $article['variante_von']]
            ) : false;
            throw new DomainException('Die Kategorie der Variante folgt dem Hauptartikel'
                . (is_string($mainNumber) && $mainNumber !== '' ? ' ' . $mainNumber : '') . '.');
        }
        // Invalidate first so article edits also take assignment locks before the tree lock.
        $store->invalidateArticleExport($id);
        $result = ['article' => $id];
        switch ($cmd) {
            case 'toggle_shop':
                $hadLegacyAssignment = ShopAssignment::hasLegacyReference($article, $shopId);
                $this->toggleShop($shopId, $id, $enabled, !empty($this->settings($shop)['visibilitySync']), $hadLegacyAssignment);
                break;
            case 'toggle_soldout':
                $this->db->perform('UPDATE artikel SET ausverkauft = :enabled WHERE id = :article',
                    ['enabled' => $enabled, 'article' => $id]);
                // "nicht mehr lieferbar" and "auf Nachfrage lieferbar" exclude each other; switching off leaves the other alone.
                if ($enabled === 1 && $store->isOnRequest($id, true)) {
                    $store->setOnRequest($id, false);
                    $result['cleared'] = 'toggle_onrequest';
                }
                break;
            case 'toggle_onrequest':
                $store->setOnRequest($id, (bool) $enabled);
                if ($enabled === 1 && (int) ($article['ausverkauft'] ?? 0) === 1) {
                    $this->db->perform('UPDATE artikel SET ausverkauft = :enabled WHERE id = :article', ['enabled' => 0, 'article' => $id]);
                    $result['cleared'] = 'toggle_soldout';
                }
                break;
            default:
                $category = $this->integer($post['category'] ?? null, 1);
                $categories = $store->categoriesOf($id);
                $store->assign($id, $cmd === 'cat_assign' ? [...$categories, $category] : array_diff($categories, [$category]));
                // Rendered cell for an in-place update of the row in the current view (no page reload).
                $tree = $this->categoryOptions($store->tree());
                $result['cell'] = $this->categoryCell($article, self::viewCategory($post['view'] ?? '', $tree), $tree,
                    $this->categoryOptionHtml($tree), $store->categoriesOf($id));
                break;
        }
        return $result;
    }

    private function toggleShop(int $shopId, int $articleId, int $enabled, bool $visibilitySync, bool $hadLegacyAssignment): void
    {
        $params = ['shop' => $shopId, 'article' => $articleId];
        // Lock the assignment before the visibility queue, in the same order as its drain.
        $assignment = $this->db->fetchRow(
            'SELECT id, aktiv FROM artikel_onlineshops WHERE artikel = :article AND shop = :shop'
            . ' ORDER BY aktiv DESC, id LIMIT 1 FOR UPDATE',
            $params
        );
        $queue = new VisibilityQueue($this->db, $shopId);
        if ($enabled === 0) {
            if ($assignment) {
                $this->db->perform('UPDATE artikel_onlineshops SET aktiv = :enabled WHERE artikel = :article AND shop = :shop',
                    $params + ['enabled' => 0]);
            } elseif ($hadLegacyAssignment && $visibilitySync) {
                // Keep an explicit unassignment after clearing the only legacy reference.
                $this->insertAssignment($params, 0);
            }
            if ($hadLegacyAssignment) {
                $this->db->perform(
                    'UPDATE artikel SET shop = IF(shop = :shop, 0, shop), shop2 = IF(shop2 = :shop2, 0, shop2),'
                    . ' shop3 = IF(shop3 = :shop3, 0, shop3) WHERE id = :article',
                    $params + ['shop2' => $shopId, 'shop3' => $shopId]
                );
            }
            if ($visibilitySync && ((int) ($assignment['aktiv'] ?? 0) === 1 || $hadLegacyAssignment)) {
                $sku = $this->db->fetchValue(
                    'SELECT ' . ArticleDataRepository::SHOP_SKU_SQL . ' FROM artikel AS a WHERE a.id = :article',
                    $params
                );
                $queue->enqueue($articleId, (string) $sku);
            }
        } else {
            if ($assignment) {
                $this->db->perform('UPDATE artikel_onlineshops SET aktiv = :enabled WHERE id = :id',
                    ['enabled' => 1, 'id' => (int) $assignment['id']]);
            } else {
                $this->insertAssignment($params, 1);
            }
            $queue->cancel($articleId);
        }
    }

    private function insertAssignment(array $params, int $enabled): void
    {
        $this->db->perform(
            'INSERT INTO artikel_onlineshops (artikel, shop, aktiv, pseudolager, lieferzeitmanuell, last_article_hash)'
            . " VALUES (:article, :shop, :enabled, '', '', '')",
            $params + ['enabled' => $enabled]
        );
    }

    private function shops(): array
    {
        $shops = [];
        foreach ($this->db->fetchAll(
            "SELECT id, bezeichnung, projekt, einstellungen_json FROM shopexport WHERE aktiv = 1 AND geloescht = 0"
            . " AND modulename = 'shopimporter_woocommerce' ORDER BY bezeichnung, id"
        ) as $shop) {
            if ($this->app->erp->UserProjektRecht((int) $shop['projekt'])) {
                $shops[(int) $shop['id']] = $shop;
            }
        }
        return $shops;
    }

    private function settings(array $shop): array
    {
        $settings = json_decode((string) $shop['einstellungen_json'], true)['felder'] ?? null;
        return is_array($settings) ? $settings : [];
    }

    private function requireRights(): void
    {
        if (!$this->app->erp->RechteVorhanden('artikel', 'edit') || !$this->app->erp->RechteVorhanden('onlineshops', 'edit')) {
            throw new DomainException('Keine Berechtigung zur Artikel- und Shopbearbeitung.');
        }
    }

    private function integer(mixed $value, int $min, int $max = PHP_INT_MAX): int
    {
        $number = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;
        if ($number === false) {
            throw new DomainException('Ungueltige Eingabe.');
        }
        return $number;
    }

    private function name(array $post): string
    {
        $raw = $post['name'] ?? '';
        $name = is_string($raw) ? trim($raw) : '';
        if (!preg_match('/^.{1,200}$/usD', $name)) {
            throw new DomainException('Bitte einen Kategorienamen mit 1 bis 200 Zeichen eingeben.');
        }
        return $name;
    }

    private function errorMessage(Throwable $error): string
    {
        if ($error instanceof DomainException || $error instanceof InvalidArgumentException || $error instanceof LengthException
            || ($error instanceof RuntimeException && $error->getMessage() === 'Kategorie ist nicht leer.')) {
            return $error->getMessage();
        }
        $this->app->Container->get('Logger')->error('WooCommerce-Shopzuordnung: ' . RefundStatusService::sanitizeError($error->getMessage()));
        return 'Die WooCommerce-Shopzuordnung konnte nicht verarbeitet werden.';
    }
}
