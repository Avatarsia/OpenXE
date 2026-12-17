<?php

use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\Database;
use Xentral\Components\Database\DatabaseConfig;
use Xentral\Components\Database\SqlQuery\QueryFactory;

// Run with API_TEST_DB_HOST, API_TEST_DB_PORT, API_TEST_DB_USER,
// API_TEST_DB_PASSWORD and API_TEST_DB_NAME for a disposable MariaDB database.
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

const SHOP_ASSIGNMENT_TABLES = [
    'artikel', 'artikel_onlineshops', 'artikelnummer_fremdnummern', 'konfiguration', 'shopexport',
    'shopexport_artikeluebertragen',
];

function expectSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

function apiTestDatabase(): Database
{
    $dbName = getenv('API_TEST_DB_NAME');
    if (!$dbName) {
        throw new RuntimeException('Set API_TEST_DB_NAME to a disposable database.');
    }
    return new Database(new MysqliAdapter(new DatabaseConfig(
        getenv('API_TEST_DB_HOST') ?: '127.0.0.1',
        getenv('API_TEST_DB_USER') ?: 'root',
        getenv('API_TEST_DB_PASSWORD'),
        $dbName,
        'utf8mb4',
        (int)(getenv('API_TEST_DB_PORT') ?: 3306)
    )), new QueryFactory('mysql'));
}

/** Creates the real tables as temporary tables of this connection. */
function createTemporaryTables(Database $db, array $tables): void
{
    createTables($db, $tables, 'CREATE TEMPORARY TABLE');
}

/** Permanent tables are visible to a second connection. Creating them fails if the database already has them. */
function createTables(Database $db, array $tables, string $create = 'CREATE TABLE'): void
{
    // The wide artikel table needs the same relaxed setting as a regular installation.
    $db->exec('SET SESSION innodb_strict_mode = OFF');
    $schema = file_get_contents(dirname(__DIR__, 3) . '/database/struktur.sql');
    foreach ($tables as $table) {
        if (!preg_match('/^CREATE TABLE `' . $table . '` \([\s\S]*?^\) ENGINE=[^;]+;/m', $schema, $match)) {
            throw new RuntimeException('Missing schema for ' . $table);
        }
        $db->exec(str_replace('CREATE TABLE', $create, $match[0]));
    }
}

/**
 * Shop 2: WooCommerce hiding unassigned products, shop 3: WooCommerce without it, shop 4: other module,
 * shop 5: deleted. Article 10 is assigned to the shops 2 and 3, article 11 is its variant,
 * article 12 is assigned to shop 2 but has no number.
 */
function resetShopAssignments(Database $db): void
{
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach (SHOP_ASSIGNMENT_TABLES as $table) {
        $db->exec("DELETE FROM `$table`");
    }
    $db->exec("SET SESSION sql_mode = ''");
    $db->exec("INSERT INTO artikel (id, nummer, name_de, variante, variante_von) VALUES
        (10, 'A-10', 'Hauptartikel', 0, 0), (11, 'A-11', 'Variante', 1, 10), (12, '', 'Ohne Nummer', 0, 0)");
    $db->exec("INSERT INTO shopexport (id, bezeichnung, aktiv, geloescht, cronjobaktiv, modulename, einstellungen_json, passwort) VALUES
        (2, 'Woocommerce', 1, 0, 1, 'shopimporter_woocommerce', '{\"felder\":{\"visibilitySync\":\"1\",\"secret\":\"geheim\"}}', 'geheim'),
        (3, 'B2B', 1, 0, 1, 'shopimporter_woocommerce', '{\"felder\":{\"visibilitySync\":\"\"}}', 'geheim'),
        (4, 'Shopware', 0, 0, 0, 'shopimporter_shopware6', '{\"felder\":{\"visibilitySync\":\"1\"}}', 'geheim'),
        (5, 'Alt', 1, 1, 1, 'shopimporter_woocommerce', '{\"felder\":{\"visibilitySync\":\"1\"}}', 'geheim')");
    $db->exec("INSERT INTO artikel_onlineshops (id, artikel, shop, aktiv, pseudolager, lieferzeitmanuell, last_article_hash) VALUES
        (100, 10, 2, 1, '', '', 'hash'), (101, 10, 3, 1, '', '', 'hash'), (102, 12, 2, 1, '', '', 'hash')");
    $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
}

function shopQueue(Database $db, int $shopId): array
{
    return (new Xentral\Components\WooCommerce\VisibilityQueue($db, $shopId))->pending();
}

function assignmentActive(Database $db, int $id): int
{
    return (int)$db->fetchValue('SELECT aktiv FROM artikel_onlineshops WHERE id = :id', ['id' => $id]);
}

function runApiTests(array $tests): never
{
    $failures = 0;
    foreach ($tests as $name => $test) {
        try {
            $test();
            echo "PASS: $name\n";
        } catch (Throwable $exception) {
            ++$failures;
            fwrite(STDERR, "FAIL: $name: " . $exception->getMessage() . "\n");
        }
    }
    printf("PHP %s: %d passed, %d failed\n", PHP_VERSION, count($tests) - $failures, $failures);
    exit($failures > 0 ? 1 : 0);
}
