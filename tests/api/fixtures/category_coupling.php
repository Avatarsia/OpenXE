<?php

use Xentral\Components\Database\Database;
use Xentral\Components\WooCommerce\CategoryCoupling;
use Xentral\Components\WooCommerce\ShopCategoryStore;

require_once __DIR__ . '/shop_assignment.php';

const COUPLING_TABLES = [...SHOP_ASSIGNMENT_TABLES, 'artikelkategorien', 'artikelbaum_artikel'];

/** Runs a hook before the next statement containing the given text. */
final class InterceptingDatabase
{
    public array $hooks = [];

    public function __construct(private object $database)
    {
    }

    public function before(string $statement, callable $hook, int $times = 1): void
    {
        $this->hooks[] = [$statement, $hook, $times];
    }

    public function __call(string $method, array $arguments): mixed
    {
        foreach ($this->hooks as $index => [$statement, $hook, $times]) {
            if ($times > 0 && str_contains((string) ($arguments[0] ?? ''), $statement)) {
                $this->hooks[$index][2]--;
                $hook();
            }
        }
        return $this->database->$method(...$arguments);
    }
}

/** Runs inserts that leave out the many columns without a default value. */
function relaxed(Database $db, string ...$statements): void
{
    $db->exec("SET SESSION sql_mode = ''");
    foreach ($statements as $statement) {
        $db->exec($statement);
    }
    $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
}

function erpCategory(Database $db, int $id, string $name, int $parent = 0): void
{
    relaxed($db, "INSERT INTO artikelkategorien (id, bezeichnung, parent) VALUES ($id, '$name', $parent)");
}

/** A main article that is visible in shop 2 unless stated otherwise. */
function couplingArticle(Database $db, int $id, array $erpIds = [], string $type = '', int $inactive = 0, int $shop = 2): void
{
    relaxed($db, "INSERT INTO artikel (id, nummer, name_de, typ, inaktiv) VALUES ($id, 'A-$id', 'Artikel $id', '$type', '$inactive')");
    if ($shop > 0) {
        relaxed($db, "INSERT INTO artikel_onlineshops (artikel, shop, aktiv, last_article_hash) VALUES ($id, $shop, 1, 'hash')");
    }
    foreach ($erpIds as $erpId) {
        assignErp($db, $id, $erpId);
    }
}

function assignErp(Database $db, int $articleId, int $erpId): void
{
    $db->perform('INSERT INTO artikelbaum_artikel (artikel, kategorie) VALUES (:article, :category)',
        ['article' => $articleId, 'category' => $erpId]);
}

function unassignErp(Database $db, int $articleId, int $erpId): void
{
    $db->perform('DELETE FROM artikelbaum_artikel WHERE artikel = :article AND kategorie = :category',
        ['article' => $articleId, 'category' => $erpId]);
}

/**
 * Shop 2 has the categories Druckkopf, Achsen and Sonstiges, shop 3 has no coupling.
 * Articles: 100 in 15, 101 in 22, 102 in 37, 103 in 15 and 22, 104 in none; 105 is a variant of 100.
 *
 * @return array{druckkopf:int,achsen:int,sonstiges:int}
 */
function resetCoupling(Database $db): array
{
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach (COUPLING_TABLES as $table) {
        $db->exec("DELETE FROM `$table`");
    }
    $settings = '{"felder":{"shopCategoryTree":"1","categorySyncMode":"replace","leer":{},"secret":"geheim","preis":1.0,"name":"D\\\\u00fcsen"}}';
    relaxed($db, "INSERT INTO shopexport (id, bezeichnung, aktiv, geloescht, cronjobaktiv, modulename, einstellungen_json) VALUES
        (2, 'Woocommerce', 1, 0, 1, 'shopimporter_woocommerce', '$settings'),
        (3, 'B2B', 1, 0, 1, 'shopimporter_woocommerce', '$settings')");
    foreach ([
        [14, 'Duesen', 0], [15, 'Volcano', 14], [20, 'Hotends', 0], [22, 'Heatbreaks', 20], [36, 'Mechanik', 0],
        [37, 'Riemen', 36], [10, 'Einmalartikel', 0], [51, 'Bambu', 10], [70, 'Software', 0], [80, 'Platten', 0], [81, 'Acryl', 80],
    ] as [$id, $name, $parent]) {
        erpCategory($db, $id, $name, $parent);
    }
    foreach ([100 => [15], 101 => [22], 102 => [37], 103 => [15, 22], 104 => []] as $id => $erpIds) {
        couplingArticle($db, $id, $erpIds);
    }
    relaxed($db, "INSERT INTO artikel (id, nummer, name_de, variante, variante_von) VALUES (105, 'A-105', 'Variante', 1, 100)");

    $store = new ShopCategoryStore($db, 2);
    $nodes = ['druckkopf' => $store->create('Druckkopf'), 'achsen' => $store->create('Achsen'), 'sonstiges' => $store->create('Sonstiges')];
    foreach ([100, 101, 103] as $id) {
        $store->assign($id, [$nodes['druckkopf']]);
    }
    $store->assign(102, [$nodes['achsen']]);
    return $nodes;
}

/** Adds articles 1000 to 1299, more than one run handles, and mirrors them. */
function manyArticles(Database $db, CategoryCoupling $coupling, array $erpIds, string $type = ''): void
{
    $db->beginTransaction();
    for ($id = 1000; $id < 1300; $id++) {
        couplingArticle($db, $id, $erpIds, $type);
    }
    $db->commit();
    reconcileAll($coupling);
}

function reconcileAll(CategoryCoupling $coupling): void
{
    do {
        $result = $coupling->reconcile();
        expectSame([], $result['fehler'], 'Errors');
    } while ($result['offen'] > 0);
}

/** @return array<string,int> Number of the articles 1000 to 1299 by shop categories and filters */
function articleTally(ShopCategoryStore $store): array
{
    $tally = [];
    foreach ($store->articleStates(range(1000, 1299)) as $entry) {
        $key = json_encode([$entry['categories'], $entry['filters'] ?? []]);
        $tally[$key] = ($tally[$key] ?? 0) + 1;
    }
    ksort($tally);
    return $tally;
}

/** Enables the coupling of shop 2 as confirmed by the user and returns it with its nodes. */
function coupledShop(Database $db): array
{
    $nodes = resetCoupling($db);
    $coupling = new CategoryCoupling($db, 2);
    $coupling->enable([14 => $nodes['druckkopf'], 20 => $nodes['druckkopf'], 36 => $nodes['achsen']], [70, 80], [10]);
    return [$coupling, new ShopCategoryStore($db, 2), $nodes];
}

function couplingConfig(Database $db): array
{
    return $db->fetchPairs('SELECT name, wert FROM konfiguration ORDER BY name');
}

function transfers(Database $db, int $shopId = 2): array
{
    return array_map('intval', $db->fetchCol('SELECT artikel FROM shopexport_artikeluebertragen WHERE shop = :shop ORDER BY artikel, id', ['shop' => $shopId]));
}

function articleHash(Database $db, int $articleId): string
{
    return (string) $db->fetchValue('SELECT last_article_hash FROM artikel_onlineshops WHERE artikel = :article AND shop = 2', ['article' => $articleId]);
}

function nodeNames(ShopCategoryStore $store): array
{
    return array_column($store->tree(), 'name', 'id');
}

function expectNote(string $text, array $notes): void
{
    foreach ($notes as $note) {
        if (str_contains($note, $text)) {
            return;
        }
    }
    throw new RuntimeException("Missing note \"$text\" in " . var_export($notes, true));
}

function expectDomainException(callable $call, string $text): void
{
    try {
        $call();
    } catch (DomainException $error) {
        expectSame(true, str_contains($error->getMessage(), $text), 'Message "' . $error->getMessage() . '"');
        return;
    }
    throw new RuntimeException('Missing DomainException: ' . $text);
}
