<?php

use Xentral\Components\Database\Database;
use Xentral\Components\Http\Request;
use Xentral\Components\WooCommerce\ShopCategoryStore;
use Xentral\Modules\Api\Converter\Converter;
use Xentral\Modules\Api\Converter\JsonConverter;
use Xentral\Modules\Api\Converter\XmlConverter;
use Xentral\Modules\Api\Engine\ApiApplication;
use Xentral\Modules\Api\Engine\ApiContainer;
use Xentral\Modules\Api\Resource\ResourceManager;
use Xentral\Modules\Api\Router\Router;
use Xentral\Modules\Api\Validator\Validator;

require_once __DIR__ . '/category_coupling.php';

const CATEGORY_API_TABLES = [...COUPLING_TABLES, 'api_account'];
const CATEGORY_API_PERMISSIONS = ['list_shop_categories', 'edit_shop_categories', 'edit_article_categories'];

/** All response bodies of this process. */
final class ApiResponses
{
    public static array $bodies = [];
}

/**
 * Sends a request through routing, permission check, controller and resource. Only the login is replaced.
 *
 * @return array{status:int,data:mixed,error:?array}
 */
function callApi(Database $db, string $method, string $path, array $query = [], array|string|null $body = null): array
{
    $container = new ApiContainer();
    $container->add('Database', $db);
    $container->add('Converter', new Converter(new XmlConverter(), new JsonConverter()));
    $container->add('ResourceManager', new ResourceManager($db, new Validator(), null));
    $container->add('ApiRouter', new Router());
    $container->add('LegacyApi', new stdClass());
    $container->add('DigestAuth', new class {
        public function checkLogin(): void {}
        public function getApiAccountId(): int { return 1; }
        public function generateAuthenticationString(): string { return 'Digest'; }
    });
    $request = new Request(array_map('strval', $query), [], [], [
        'REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'PATH_INFO' => $path, 'HTTP_HOST' => 'erp.test',
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], [], is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : (string) $body);
    $response = (new ApiApplication($container))->handle($request);
    expectSame(false, $db->inTransaction(), "Open transaction after $method $path");
    ApiResponses::$bodies[] = $response->getContent();
    $content = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    return ['status' => $response->getStatusCode(), 'data' => $content['data'] ?? null, 'error' => $content['error'] ?? null];
}

function apiData(Database $db, string $method, string $path, array $query = [], ?array $body = null, int $status = 200): array
{
    $response = callApi($db, $method, $path, $query, $body);
    expectSame($status, $response['status'], "$method $path " . json_encode($response['error']));
    return $response['data'];
}

/** The request must fail and leave the whole database as it was. */
function expectApiError(Database $db, int $status, string $text, string $method, string $path, array $query = [], array|string|null $body = null): void
{
    $before = databaseContent($db);
    $response = callApi($db, $method, $path, $query, $body);
    expectSame($status, $response['status'], "$method $path " . json_encode($response));
    expectSame(true, str_contains($response['error']['message'], $text), 'Message "' . $response['error']['message'] . '"');
    expectSame($before, databaseContent($db), "Database after $method $path");
}

function articleCategories(Database $db, int $articleId, array $body): array
{
    return apiData($db, 'PUT', "/v1/artikel/$articleId/kategorien", [], $body + ['shop' => 2]);
}

function databaseContent(Database $db): array
{
    $content = [];
    foreach (CATEGORY_API_TABLES as $table) {
        $content[$table] = $db->fetchAll("SELECT * FROM `$table` ORDER BY 1");
    }
    return $content;
}

function grantPermissions(Database $db, array $permissions): void
{
    $db->exec('DELETE FROM api_account');
    relaxed($db, "INSERT INTO api_account (id, permissions) VALUES (1, '" . json_encode($permissions) . "')");
}

/** Coupled shop 2 with all permissions. The shop category Achsen exists in WooCommerce. */
function apiShop(Database $db): array
{
    $shop = coupledShop($db);
    $shop[1]->setWcId($shop[2]['achsen'], 501, 'achsen');
    grantPermissions($db, CATEGORY_API_PERMISSIONS);
    return $shop;
}

/** @return array{erp:list<int>,typ:string,haupt:list<int>} */
function erpSide(Database $db, int $articleId): array
{
    $rows = $db->fetchPairs('SELECT kategorie, haupt FROM artikelbaum_artikel WHERE artikel = :id ORDER BY kategorie', ['id' => $articleId]);
    return [
        'erp' => array_keys($rows),
        'typ' => $db->fetchValue('SELECT typ FROM artikel WHERE id = :id', ['id' => $articleId]),
        'haupt' => array_keys(array_filter($rows)),
    ];
}

/** @return array{0:list<int>,1:list<int>} Shop categories and filter values */
function shopSide(ShopCategoryStore $store, int $articleId): array
{
    return [$store->categoriesOf($articleId), $store->filtersOf($articleId)];
}
