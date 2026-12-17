<?php
// SPDX-License-Identifier: AGPL-3.0-only

require_once dirname(__DIR__, 3) . '/www/lib/ShopimporterBase.php';
require_once dirname(__DIR__, 3) . '/www/pages/shopimporter_woocommerce.php';

/** Configuration table of an order import. The coupling fails with its first query for the shop. */
final class CouplingImportDatabase
{
    public array $config = [];
    public array $queries = [];
    private bool $transaction = false;

    public function inTransaction(): bool { return $this->transaction; }
    public function beginTransaction(): void { $this->transaction = true; }
    public function commit(): void { $this->transaction = false; }
    public function rollBack(): void { $this->transaction = false; }

    public function fetchRow(string $sql, array $params): array
    {
        $this->queries[] = $sql;
        throw new RuntimeException('Coupling unavailable');
    }

    public function fetchValue(string $sql, array $params): mixed
    {
        $this->queries[] = $sql . ' ' . $params['name'];
        return str_contains($sql, '_LOCK(') ? 1 : $this->config[$params['name']] ?? false;
    }

    public function perform(string $sql, array $params): void
    {
        $this->queries[] = $sql . ' ' . $params['name'];
        if (str_starts_with($sql, 'DELETE')) {
            unset($this->config[$params['name']]);
        } elseif (str_contains($sql, 'UPDATE name = VALUES(name)')) {
            $this->config[$params['name']] ??= $params['wert'];
        } else {
            $this->config[$params['name']] = $params['wert'];
        }
    }
}

/** Serves two open orders in addition to the categories. */
final class CouplingImportClient
{
    public CategoryExportClient $categories;
    private bool $orders = false;

    public function __construct() { $this->categories = new CategoryExportClient(); }

    public function get(string $endpoint, array $params = []): object|array
    {
        $this->orders = $endpoint === 'orders';
        return $this->orders ? [] : $this->categories->get($endpoint, $params);
    }

    public function getLastResponse(): object
    {
        return !$this->orders ? $this->categories->getLastResponse() : new class {
            public function getHeader(string $name): int { return 2; }
        };
    }

    public function post(string $endpoint, array $payload): object { return $this->categories->post($endpoint, $payload); }
}

final class CouplingImportLogger
{
    public array $errors = [];
    public function error(...$args): void { $this->errors[] = $args; }
    public function warning(...$args): void {}
}

function couplingConnector(CouplingImportDatabase $db, bool $coupling): Shopimporter_Woocommerce
{
    $connector = (new ReflectionClass(Shopimporter_Woocommerce::class))->newInstanceWithoutConstructor();
    $container = new class($db) {
        public function __construct(private object $db) {}
        public function get(string $name): object { return $this->db; }
    };
    $client = new CouplingImportClient();
    foreach ([
        'app' => (object) ['Container' => $container], 'client' => $client, 'categorySyncClient' => null, 'shopid' => 7,
        'logger' => new CouplingImportLogger(), 'lastImportTimestamp' => '2025-01-01T00:00:00',
        'shopCategoryTree' => true, 'categoryCoupling' => $coupling,
    ] as $name => $value) {
        (new ReflectionProperty(Shopimporter_Woocommerce::class, $name))->setValue($connector, $value);
    }
    return $connector;
}
