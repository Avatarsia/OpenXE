<?php
// SPDX-License-Identifier: AGPL-3.0-only

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/www/lib/ShopimporterBase.php';
require_once dirname(__DIR__, 3) . '/www/pages/shopimporter_woocommerce.php';

use Automattic\WooCommerce\HttpClient\HttpClientException;
use Automattic\WooCommerce\HttpClient\Request;
use Automattic\WooCommerce\HttpClient\Response;
use Xentral\Components\WooCommerce\ShopCategoryStore;

/**
 * Products and attributes of a shop. Like WooCommerce, it replaces whole attribute lists, stores term names encoded
 * and finds an existing term without regard to case and accents.
 */
final class ProductFilterClient
{
    public array $attributes = [];
    public array $products = [];
    public array $variations = [];
    public array $categories = [];
    /** @var array<int,array<int,string>> Encoded names by attribute and term ID, completed from the products */
    public array $terms = [];
    public array $reads = [];
    public array $writes = [];
    public bool $paged = false;
    /** @var array<string,int> HTTP status by "METHOD endpoint" */
    public array $failures = [];
    /** Runs before the attribute is created, like a parallel export. */
    public ?Closure $beforeAttributePost = null;
    private int $nextId = 900;
    private int $nextTermId = 5000;

    public function get(string $endpoint, array $query = []): object|array
    {
        $this->reads[] = [$endpoint, $query];
        $this->failIfRequested('GET', $endpoint);
        if (preg_match('#^products/(\d+)$#', $endpoint, $match)) {
            return self::decoded($this->products[(int) $match[1]]);
        }
        if ($endpoint === 'products/attributes') {
            return self::decoded($this->paged
                ? array_slice($this->attributes, ($query['page'] - 1) * $query['per_page'], $query['per_page'])
                : $this->attributes);
        }
        if (preg_match('#^products/attributes/(\d+)/terms$#', $endpoint, $match)) {
            $this->collectTerms();
            $rows = [];
            foreach ($this->terms[(int) $match[1]] ?? [] as $id => $name) {
                $rows[] = ['id' => $id, 'name' => $name];
            }
            return self::decoded(array_slice($rows, ($query['page'] - 1) * $query['per_page'], $query['per_page']));
        }
        if ($endpoint === 'products') {
            return self::decoded(array_values(array_filter(
                [...$this->products, ...$this->variations],
                static fn (array $row): bool => $row['sku'] === $query['sku']
            )));
        }
        if (preg_match('#^products/(\d+)/variations$#', $endpoint, $match)) {
            return self::decoded(array_values(array_filter(
                $this->variations, static fn (array $row): bool => $row['parent_id'] === (int) $match[1]
            )));
        }
        if ($endpoint === 'products/categories') {
            return self::decoded($this->categories);
        }
        same('orders', $endpoint);
        return [];
    }

    /** Number of open orders for the order import */
    public function getLastResponse(): object
    {
        return new class {
            public function getHeader(string $name): int { return 2; }
        };
    }

    public function post(string $endpoint, array $payload): object
    {
        $this->writes[] = ['POST', $endpoint, $payload];
        $this->failIfRequested('POST', $endpoint);
        $id = ++$this->nextId;
        if ($endpoint === 'products/attributes') {
            $this->beforeAttributePost?->__invoke();
            $slug = 'pa_' . preg_replace('/^pa_/', '', $payload['slug']);
            if (in_array($slug, array_column($this->attributes, 'slug'), true)) {
                $this->fail(400);
            }
            $this->attributes[] = $row = ['id' => $id, 'name' => $payload['name'], 'slug' => $slug];
            return self::decoded($row);
        }
        if (preg_match('#^products/(\d+)/variations$#', $endpoint, $match)) {
            return self::decoded($this->variations[$id] = ['id' => $id, 'parent_id' => (int) $match[1]] + $payload);
        }
        if ($endpoint === 'products/categories') {
            return self::decoded($this->categories[] = ['id' => $id, 'count' => 0] + $payload);
        }
        same('products', $endpoint);
        $this->products[$id] = ['id' => $id, 'parent_id' => 0, 'sku' => $payload['sku'], 'attributes' => []];
        return $this->store($id, $payload);
    }

    public function put(string $endpoint, array $payload): object
    {
        $this->writes[] = ['PUT', $endpoint, $payload];
        $this->failIfRequested('PUT', $endpoint);
        $id = (int) basename($endpoint);
        if (preg_match('#^products/attributes/(\d+)/terms/#', $endpoint, $match)) {
            return $this->renameTerm((int) $match[1], $id, self::encoded($payload['name']));
        }
        if (str_contains($endpoint, '/variations/')) {
            return self::decoded($this->variations[$id] = $payload + $this->variations[$id]);
        }
        return $this->store($id, $payload);
    }

    /** @return list<array> Attribute lists sent to the product on their own, so not by the product export */
    public function filterWrites(int $productId): array
    {
        $writes = array_filter($this->writes, static fn (array $write): bool =>
            $write[0] === 'PUT' && $write[1] === 'products/' . $productId && array_keys($write[2]) === ['attributes']);
        return array_column(array_column($writes, 2), 'attributes');
    }

    public function requestsTo(string $endpoint): int
    {
        return count(array_filter($this->reads, static fn (array $read): bool => $read[0] === $endpoint))
            + count(array_filter($this->writes, static fn (array $write): bool => $write[1] === $endpoint));
    }

    private function collectTerms(): void
    {
        foreach ($this->products as $product) {
            foreach ($product['attributes'] ?? [] as $attribute) {
                foreach (($attribute['id'] ?? 0) > 0 ? $attribute['options'] : [] as $name) {
                    if (!in_array($name, $this->terms[$attribute['id']] ?? [], true)) {
                        $this->terms[$attribute['id']][++$this->nextTermId] = $name;
                    }
                }
            }
        }
    }

    private function renameTerm(int $attributeId, int $termId, string $name): object
    {
        $this->collectTerms();
        $old = $this->terms[$attributeId][$termId];
        $this->terms[$attributeId][$termId] = $name;
        foreach ($this->products as &$product) {
            foreach ($product['attributes'] as &$attribute) {
                if ($attribute['id'] === $attributeId) {
                    $attribute['options'] = array_map(static fn (string $option): string => $option === $old ? $name : $option, $attribute['options']);
                }
            }
            unset($attribute);
        }
        return self::decoded(['id' => $termId, 'name' => $name]);
    }

    private function term(int $attributeId, string $name): string
    {
        $name = self::encoded($name);
        $collated = static fn (string $text): string => strtolower(strtr($text, ["\u{e4}" => 'a', "\u{f6}" => 'o', "\u{fc}" => 'u', "\u{142}" => 'l']));
        foreach ($this->terms[$attributeId] ?? [] as $existing) {
            if ($collated($existing) === $collated($name)) {
                return $existing;
            }
        }
        return $this->terms[$attributeId][++$this->nextTermId] = $name;
    }

    private static function encoded(string $name): string
    {
        return htmlspecialchars($name, ENT_NOQUOTES, 'UTF-8', false);
    }

    private function store(int $id, array $payload): object
    {
        if (isset($payload['attributes'])) {
            $this->collectTerms();
            $names = array_column($this->attributes, 'name', 'id');
            $attributes = [];
            foreach ($payload['attributes'] as $attribute) {
                $attribute += ['id' => 0, 'position' => 0, 'visible' => false, 'variation' => false];
                if ($attribute['id'] > 0) {
                    $attribute['name'] = $names[$attribute['id']];
                    $attribute['options'] = array_values(array_unique(array_map(
                        fn (string $name): string => $this->term($attribute['id'], $name), $attribute['options']
                    )));
                }
                if ($attribute['options'] !== []) {
                    $attributes[] = $attribute;
                }
            }
            $payload['attributes'] = $attributes;
        }
        return self::decoded($this->products[$id] = $payload + $this->products[$id]);
    }

    private function failIfRequested(string $method, string $endpoint): void
    {
        if (isset($this->failures[$method . ' ' . $endpoint])) {
            $this->fail($this->failures[$method . ' ' . $endpoint]);
        }
    }

    private function fail(int $status): never
    {
        throw new HttpClientException('Shop answered ' . $status, $status, new Request(), new Response($status));
    }

    private static function decoded(array $value): object|array
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR));
    }
}

/** Adds the ERP categories to the configuration table. */
final class ProductFilterDatabase
{
    public array $categories = [];
    public CategoryStoreDatabase $store;

    public function __construct() { $this->store = new CategoryStoreDatabase(); }
    public function __call(string $method, array $args): mixed { return $this->store->$method(...$args); }

    public function fetchAll(string $sql, array $params = []): array
    {
        if (!str_contains($sql, 'FROM artikelkategorien')) {
            return $this->store->fetchAll($sql, $params);
        }
        $rows = [];
        foreach ($this->categories as $id => $name) {
            $rows[] = ['id' => (string) $id, 'bezeichnung' => $name, 'parent' => '1'];
        }
        return $rows;
    }
}

/** @param array<int,list<int>> $filters ERP category IDs by article */
function filterConnector(array $articles, array $categories, array $filters, bool $coupling = true): Shopimporter_Woocommerce
{
    $db = new ProductFilterDatabase();
    $db->categories = $categories;
    $store = new ShopCategoryStore($db, 7);
    foreach ($filters as $articleId => $ids) {
        $store->setFilters($articleId, $ids);
    }
    return filterConnectorFor($db, $articles, $coupling);
}

function filterConnectorFor(object $db, array $articles, bool $coupling = true): Shopimporter_Woocommerce
{
    $container = new class($db) {
        public function __construct(private object $db) {}
        public function get(string $name): object { return $this->db; }
    };
    $logger = new class {
        public array $warnings = [];
        public function debug(...$args): void {}
        public function info(...$args): void {}
        public array $errors = [];
        public function error(...$args): void { $this->errors[] = $args; }
        public function warning(...$args): void { $this->warnings[] = $args; }
    };
    $connector = (new ReflectionClass(Shopimporter_Woocommerce::class))->newInstanceWithoutConstructor();
    foreach ([
        'app' => (object) ['Container' => $container], 'client' => new ProductFilterClient(), 'shopid' => 7,
        'lastImportTimestamp' => '2025-01-01T00:00:00',
        'data' => $articles, 'logger' => $logger, 'backorders' => 0, 'dateienuebertragen' => [],
        'kategorienuebertragen' => false, 'shopCategoryTree' => true, 'categoryCoupling' => $coupling,
    ] as $name => $value) {
        if (property_exists(Shopimporter_Woocommerce::class, $name)) {
            (new ReflectionProperty(Shopimporter_Woocommerce::class, $name))->setValue($connector, $value);
        } else {
            $connector->$name = $value;
        }
    }
    return $connector;
}

function filterArticle(int $id, array $fields = []): array
{
    return $fields + ['artikel' => $id, 'nummer' => 'SKU-' . $id, 'name_de' => 'Article ' . $id, 'preis' => '10', 'restmenge' => 0];
}
