<?php
// SPDX-License-Identifier: AGPL-3.0-only

use Xentral\Components\Http\Session\Session;
use Xentral\Components\WooCommerce\ShopAssignment;

require_once __DIR__ . '/stock.php';

$root = dirname(__DIR__, 3);
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'Xentral\\Components\\')) {
        $path = $root . '/classes/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

final class AssignmentFixtureDatabase
{
    use StockFixtureRows;

    public array $config = [];
    public int $transactions = 0;
    public array $logged = [];
    public array $shop = ['id' => '7', 'bezeichnung' => 'WooCommerce Testshop', 'projekt' => '3',
        'einstellungen_json' => '{"felder":{"visibilitySync":true,"shopCategoryTree":true}}'];
    public array $article = ['id' => '9', 'nummer' => 'ERP-ARTICLE', 'name_de' => 'Heizblock V1', 'projekt' => '4',
        'ausverkauft' => 0, 'variante' => 0, 'variante_von' => 0, 'shop' => 0, 'shop2' => 0, 'shop3' => 0,
        'lagerartikel' => '1', 'chargenverwaltung' => '0', 'mindesthaltbarkeitsdatum' => '0', 'seriennummern' => 'keine',
        'lager_platz' => ''];
    public array $catalog = [];
    /** @var list<array{0:string, 1:array}> article list queries with their bound parameters */
    public array $articleQueries = [];
    public array $batchArticleIds = [];
    public bool $rejectAssignmentWritesAfterTreeLock = false;
    public bool $failAssignmentWrites = false;
    public ?Closure $concurrentConfigWrite = null;
    /** Returns true for the write (sql, params) that should fail. */
    public ?Closure $failWrite = null;
    public array $advisoryLocks = [];
    private bool $treeLocked = false;
    public ?array $assignment = null;
    private ?array $snapshot = null;

    public function inTransaction(): bool { return $this->snapshot !== null; }
    public function beginTransaction(): void { $this->transactions++; $this->snapshot = [$this->config, $this->article, $this->assignment]; }
    public function commit(): void { $this->snapshot = null; $this->treeLocked = false; }
    public function rollBack(): void
    {
        [$this->config, $this->article, $this->assignment] = $this->snapshot;
        $this->commit();
    }

    public function fetchRow(string $sql, array $params): array|false
    {
        if (str_contains($sql, 'FROM artikel_onlineshops')) {
            return $this->assignment === null ? false : $this->assignment + ['id' => 10];
        }
        if (str_contains($sql, 'FROM shopexport WHERE id = :shop')) {
            return $this->shop + ['modulename' => 'shopimporter_woocommerce', 'geloescht' => 0];
        }
        if (str_contains($sql, 'FROM lager_platz ')) {
            return $this->stockPlace($params);
        }
        if (str_contains($sql, 'FROM artikel ')) {
            if (str_contains($sql, 'SELECT CASE WHEN variante')) {
                if ((int) $this->article['id'] !== $params['article'] && $params['article'] !== 10) {
                    throw new LogicException('Unexpected product/variant identity.');
                }
                if (!$this->inTransaction() || !str_ends_with($sql, 'FOR UPDATE')) {
                    throw new LogicException('Product owner must be locked.');
                }
            }
            return $this->article;
        }
        throw new LogicException($sql);
    }

    public function fetchValue(string $sql, array $params): int|string|false
    {
        if (str_contains($sql, 'GET_LOCK')) {
            if (isset($this->advisoryLocks[$params['name']])) {
                return 0;
            }
            $this->advisoryLocks[$params['name']] = true;
            return 1;
        }
        if (str_contains($sql, 'RELEASE_LOCK')) {
            unset($this->advisoryLocks[$params['name']]);
            return 1;
        }
        if (str_contains($sql, 'FROM konfiguration')) {
            if (str_contains($sql, 'FOR UPDATE') && str_starts_with($params['name'], 'woocommerce_category_tree_')) {
                $this->treeLocked = true;
            }
            return $this->config[$params['name']] ?? false;
        }
        if (str_starts_with($sql, 'SELECT COUNT(DISTINCT ') && str_contains($sql, ' FROM artikel AS a')) {
            $this->articleQueries[] = [$sql, $params];
            return count($this->catalogGroups($sql, $params));
        }
        if (str_starts_with($sql, 'SELECT nummer FROM artikel WHERE id = :article')) {
            return $this->catalog[$params['article']]['nummer'] ?? false;
        }
        if (str_contains($sql, 'FROM artikel_onlineshops')) {
            return !empty($this->assignment['aktiv']) ? 10 : false;
        }
        if (str_starts_with($sql, 'SELECT ausverkauft FROM artikel')) {
            return (int) $this->article['id'] === $params['article'] ? $this->article['ausverkauft'] : 0;
        }
        if (str_contains($sql, 'FROM artikelnummer_fremdnummern')) {
            return 'WC-ARTICLE';
        }
        throw new LogicException($sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'FROM shopexport')) {
            return [$this->shop];
        }
        // Article list queries may contain a stock subquery, so they are matched before the stock queries.
        if (str_contains($sql, ' AS root_id FROM artikel AS a') && preg_match('/LIMIT (\d+) OFFSET (\d+)$/', $sql, $page)) {
            $this->articleQueries[] = [$sql, $params];
            $roots = array_slice($this->catalogGroups($sql, $params), (int) $page[2], (int) $page[1]);
            return array_map(static fn (int $root): array => ['root_id' => (string) $root], $roots);
        }
        if (str_contains($sql, ' AS filter_match FROM artikel AS a')) {
            $this->articleQueries[] = [$sql, $params];
            return $this->groupRows($sql, $params);
        }
        if (str_contains($sql, 'FROM lager_platz_inhalt')) {
            return $this->stockRows($sql);
        }
        if ($sql === 'SELECT id FROM projekt') {
            return [['id' => 3], ['id' => 4], ['id' => 5]];
        }
        if (str_contains($sql, 'FROM artikel ')) {
            return $this->catalog ?: [array_merge($this->article, ['in_shop' => $this->assignment['aktiv'] ?? 0])];
        }
        if (str_contains($sql, 'FROM konfiguration WHERE name IN (')) {
            $this->batchArticleIds = array_map(static fn (string $name): int => (int) substr($name, strrpos($name, '_') + 1), array_values($params));
            $rows = [];
            foreach ($params as $name) {
                if (isset($this->config[$name])) {
                    $rows[] = ['name' => $name, 'wert' => $this->config[$name]];
                }
            }
            return $rows;
        }
        if (str_contains($sql, 'FROM konfiguration')) {
            $prefix = str_replace('!_', '_', substr($params['prefix'], 0, -1));
            $rows = [];
            foreach ($this->config as $name => $value) {
                if (str_starts_with($name, $prefix)) {
                    $rows[] = ['name' => $name, 'wert' => $value];
                }
            }
            return $rows;
        }
        throw new LogicException($sql);
    }

    /**
     * Emulates the grouped article list: a variant belongs to the group of its visible main article.
     * @return array<int, array{root:array, rows:list<array>}> groups in SQL order, keyed by root id
     */
    private function filteredGroups(string $sql, array $params): array
    {
        $legacyOnly = !$this->assignment && str_contains($sql, 'assignment_owner.shop2')
            && in_array(7, [$this->article['shop'], $this->article['shop2'], $this->article['shop3']], true);
        $catalog = $this->catalog ?: [array_merge($this->article,
            ['in_shop' => ($this->assignment['aktiv'] ?? 0) || $legacyOnly, 'legacy_only' => $legacyOnly])];
        $byId = [];
        foreach ($catalog as $article) {
            // Fixture rows without the column are stock articles, like the default article.
            $byId[(int) $article['id']] = $article + ['lagerartikel' => '1', 'variante_von' => 0, 'ausverkauft' => 0];
        }
        preg_match('/a\.projekt IN \(([0-9,]+)\)/', $sql, $projects);
        $visibleProject = static fn (array $article): bool => (int) $article['projekt'] <= 0
            || in_array((string) $article['projekt'], explode(',', $projects[1] ?? ''), true);
        $groups = [];
        foreach ($byId as $id => $article) {
            $main = $byId[(int) $article['variante_von']] ?? null;
            if (!$visibleProject($article)) {
                continue;
            }
            if (str_contains($sql, 'COALESCE(a.inaktiv, 0) = 0 AND COALESCE(main.inaktiv, 0) = 0')
                && (!empty($article['inaktiv']) || !empty($article['main_inaktiv']) || !empty($main['inaktiv']))) {
                continue;
            }
            $root = $main !== null && empty($main['variante_von']) && $visibleProject($main) ? (int) $main['id'] : $id;
            $categories = json_decode($this->config[$params['group_prefix'] . $root] ?? '{}', true)['categories'] ?? [];
            // "Alle Kategorien" has neither condition.
            if (isset($params['category_id']) ? !in_array((int) $params['category_id'], $categories, true)
                : str_contains($sql, "JSON_LENGTH(grp_wc.wert, '$.categories'), 0) = 0") && $categories !== []) {
                continue;
            }
            $article['filter_match'] = $this->matchesFilters($article, $sql, $params) ? '1' : '0';
            $article['root_id'] = (string) $root;
            $groups[$root]['rows'][] = $article;
            $groups[$root]['root'] = $byId[$root];
        }
        return $groups;
    }

    private function matchesFilters(array $article, string $sql, array $params): bool
    {
        $membership = ShopAssignment::assignedSql('assignment_owner', ':shop');
        $inShop = !empty($article['in_shop']);
        $stock = $this->stockTotal((int) $article['id']);
        $stockArticle = (string) $article['lagerartikel'] === '1';
        $onRequest = json_decode($this->config[$params['article_prefix'] . $article['id']] ?? '{}', true)['onRequest'] ?? false;
        // A positive membership condition (f_shop=1), not the in_shop column, sort term or the no-stock alternative.
        $positiveShop = preg_match('/(?<!NOT )(?<!OR )(?<!MAX\()(?<!BY )' . preg_quote($membership, '/') . '(?! AS in_shop)/', $sql) === 1;
        $checks = [
            'NOT ' . $membership => !$inShop,
            '(COALESCE(a.lagerartikel, 0) = 1 OR ' . $membership . ')' => $stockArticle || $inShop,
            'COALESCE(a.lagerartikel, 0) <> 1' => !$stockArticle,
            'lpi.artikel = a.id) > 0' => $stockArticle && $stock > 0,
            'lpi.artikel = a.id) <= 0' => $stockArticle && $stock <= 0,
            'COALESCE(a.ausverkauft, 0) = 1' => (int) $article['ausverkauft'] === 1,
            'COALESCE(a.ausverkauft, 0) = 0' => (int) $article['ausverkauft'] === 0,
            "')), '') = 'true'" => $onRequest === true,
            "')), '') <> 'true'" => $onRequest !== true,
        ];
        foreach ($checks as $fragment => $passes) {
            if (str_contains($sql, $fragment) && !$passes) {
                return false;
            }
        }
        if ($positiveShop && !$inShop) {
            return false;
        }
        if (isset($params['q_nr']) && !self::likeMatches($params['q_nr'], (string) $article['nummer'])) {
            return false;
        }
        return !isset($params['q_name']) || self::likeMatches($params['q_name'], (string) $article['name_de'])
            || (isset($params['q_name_html']) && self::likeMatches($params['q_name_html'], (string) $article['name_de']));
    }

    /** LIKE with ESCAPE '!' and a case-insensitive collation. */
    private static function likeMatches(string $pattern, string $value): bool
    {
        $regex = '';
        for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '!' && $i + 1 < $length) {
                $regex .= preg_quote($pattern[++$i], '/');
            } else {
                $regex .= match ($char) { '%' => '.*', '_' => '.', default => preg_quote($char, '/') };
            }
        }
        return preg_match('/^' . $regex . '$/isu', $value) === 1;
    }

    private function stockTotal(int $article): float
    {
        $sum = 0.0;
        foreach ($this->stock as $row) {
            if ($row['artikel'] === $article && ($this->places[$row['lager_platz']]['sperrlager'] ?? '1') !== '1') {
                $sum += (float) $row['menge'];
            }
        }
        return $sum;
    }

    /** Sort value of the first ORDER BY term (group query: grp.*, row query: a.*). */
    private function sortValue(string $order, array $article): int|float|string
    {
        return match (true) {
            str_contains($order, 'name_de') && !str_starts_with($order, 'MIN(grp.nummer)') && !str_starts_with($order, 'a.nummer') => strtolower((string) $article['name_de']),
            str_contains($order, 'lpi.artikel') => $this->stockTotal((int) $article['id']),
            str_starts_with($order, 'MAX(') || str_starts_with($order, '(EXISTS') => (int) !empty($article['in_shop']),
            str_starts_with($order, 'MIN(grp.ausverkauft)') || str_starts_with($order, 'a.ausverkauft') => (int) $article['ausverkauft'],
            default => strtolower((string) $article['nummer']),
        };
    }

    private function compareArticles(string $order, array $left, array $right): int
    {
        $direction = str_contains($order, ' DESC') ? -1 : 1;
        $primary = $direction * ($this->sortValue($order, $left) <=> $this->sortValue($order, $right));
        $byNumberDesc = str_starts_with($order, 'MIN(grp.nummer) DESC') || str_starts_with($order, 'a.nummer DESC');
        return $primary ?: (($byNumberDesc ? -1 : 1) * ([strtolower((string) $left['nummer']), (int) $left['id']]
            <=> [strtolower((string) $right['nummer']), (int) $right['id']]));
    }

    /** @return list<int> root ids of matching groups in SQL order */
    private function catalogGroups(string $sql, array $params): array
    {
        $groups = array_filter($this->filteredGroups($sql, $params), static fn (array $group): bool
            => in_array('1', array_column($group['rows'], 'filter_match'), true));
        $order = preg_match('/ ORDER BY (.+?)(?: LIMIT|$)/', $sql, $match) ? $match[1] : 'MIN(grp.nummer)';
        uasort($groups, fn (array $left, array $right): int => $this->compareArticles($order, $left['root'], $right['root']));
        return array_keys($groups);
    }

    private function groupRows(string $sql, array $params): array
    {
        preg_match('/ IN \(([0-9,]+)\) AND \(a\.id = /', $sql, $ids);
        $roots = array_map('intval', explode(',', $ids[1]));
        $rows = [];
        foreach ($this->filteredGroups($sql, $params) as $root => $group) {
            if (in_array($root, $roots, true)) {
                foreach ($group['rows'] as $row) {
                    if ((int) $row['id'] === $root || $row['filter_match'] === '1') {
                        $rows[] = $row;
                    }
                }
            }
        }
        preg_match('/ ORDER BY (.+)$/', $sql, $order);
        usort($rows, fn (array $left, array $right): int => $this->compareArticles($order[1], $left, $right));
        return $rows;
    }

    public function perform(string $sql, array $params): void
    {
        if ($this->failWrite !== null && ($this->failWrite)($sql, $params)) {
            throw new RuntimeException('Write failed.');
        }
        if (str_starts_with($sql, 'DELETE FROM konfiguration')) {
            if (($this->config[$params['name']] ?? null) === $params['revision']) {
                unset($this->config[$params['name']]);
            }
            return;
        }
        if (!$this->inTransaction() && !str_starts_with($params['name'] ?? '', 'woocommerce_category_sync_budget_')) {
            throw new LogicException('Writes require a transaction.');
        }
        if (str_starts_with($sql, 'INSERT INTO konfiguration') || str_starts_with($sql, 'UPDATE konfiguration')) {
            if (!str_contains($sql, 'UPDATE name = VALUES(name)') || !isset($this->config[$params['name']])) {
                $this->config[$params['name']] = $params['wert'];
            }
        } elseif (str_starts_with($sql, 'INSERT INTO artikel_onlineshops')) {
            if (!preg_match("/pseudolager, lieferzeitmanuell, last_article_hash\) VALUES \(:article, :shop, :enabled, '', '', ''\)/", $sql)) {
                throw new LogicException('Missing or uninitialized NOT NULL columns');
            }
            $this->assignment = ['aktiv' => $params['enabled'], 'pseudolager' => '', 'lieferzeitmanuell' => '', 'last_article_hash' => ''];
        } elseif (str_starts_with($sql, 'UPDATE artikel_onlineshops')) {
            if ($this->concurrentConfigWrite !== null) {
                ($this->concurrentConfigWrite)();
                // A committed write on a second connection survives our transaction rollback.
                $this->snapshot[0] = $this->config;
            }
            if ($this->failAssignmentWrites) {
                throw new RuntimeException('Assignment writes unavailable.');
            }
            if ($this->rejectAssignmentWritesAfterTreeLock && $this->treeLocked) {
                throw new LogicException('Assignment write after acquiring the tree lock.');
            }
            if ($this->assignment !== null) {
                if (isset($params['enabled'])) {
                    $this->assignment['aktiv'] = $params['enabled'];
                }
                if (str_contains($sql, "last_article_hash = ''")) {
                    $this->assignment['last_article_hash'] = '';
                }
            }
        } elseif (str_starts_with($sql, 'UPDATE artikel SET shop =')) {
            foreach (['shop', 'shop2', 'shop3'] as $slot) {
                if ($this->article[$slot] === $params[$slot]) {
                    $this->article[$slot] = 0;
                }
            }
        } elseif (str_starts_with($sql, 'UPDATE artikel SET ausverkauft')) {
            $this->article['ausverkauft'] = $params['enabled'];
        } else {
            throw new LogicException($sql);
        }
    }
}

function assignmentFixtureApp(AssignmentFixtureDatabase $db, array $get = []): object
{
    return (object) [
        'Container' => new class ($db) {
            public function __construct(private $db) {}
            public function get(string $key): object
            {
                return match ($key) {
                    'Database' => $this->db,
                    'Session' => new class extends Session {
                        public function isCsrfTokenValid($tokenKey, $tokenValue, $remove = false)
                        {
                            return $tokenKey === 'woocommerce_admin' && $tokenValue === 'assignment-token';
                        }
                        public function createCsrfToken($tokenKey) { return 'assignment-token'; }
                    },
                    'Logger' => new class ($this->db) {
                        public function __construct(private $db) {}
                        public function error(string $message): void { $this->db->logged[] = $message; error_log($message); }
                    },
                };
            }
        },
        'erp' => new class ($db) {
            use StockFixtureBookings;

            public array $projects = [3, 4];
            public array $rights = ['artikel', 'onlineshops', 'lager/bucheneinlagern', 'lager/buchenauslagern'];
            public function __construct(private AssignmentFixtureDatabase $db) {}
            private function stockDb(): AssignmentFixtureDatabase { return $this->db; }
            public function RechteVorhanden(string $module, string $action): bool
            {
                return ($action === 'edit' && in_array($module, $this->rights, true))
                    || in_array($module . '/' . $action, $this->rights, true);
            }
            public array $projectChecks = [];
            public function UserProjektRecht(int $project): bool
            {
                $this->projectChecks[] = $project;
                return in_array($project, $this->projects, true);
            }
        },
        'Secure' => new class ($get) {
            public function __construct(private array $get) {}
            public function GetGET(string $key): string { return (string) ($this->get[$key] ?? ''); }
        },
    ];
}
