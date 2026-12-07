<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\Database;
use Xentral\Components\Database\DatabaseConfig;
use Xentral\Components\Database\SqlQuery\QueryFactory;
use Xentral\Modules\Api\Resource\SalesPriceResource;
use Xentral\Modules\Api\Validator\Validator;
use Xentral\Modules\Api\Auth\PermissionGuard;
use Xentral\Modules\Api\Http\Exception\HttpException;

// Only connect to an explicitly configured disposable test database.
if (!getenv('API_TEST_DB_NAME')) { throw new RuntimeException('Set API_TEST_DB_NAME'); }
$db = new Database(new MysqliAdapter(new DatabaseConfig(
    getenv('API_TEST_DB_HOST') ?: '127.0.0.1', getenv('API_TEST_DB_USER') ?: 'root',
    getenv('API_TEST_DB_PASSWORD'), getenv('API_TEST_DB_NAME'), 'utf8mb4',
    (int)(getenv('API_TEST_DB_PORT') ?: 3306)
)), new QueryFactory('mysql'));
$db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
$db->exec('CREATE TEMPORARY TABLE verkaufspreise (id INT PRIMARY KEY, gueltig_bis DATE, geloescht INT, preis DECIMAL(10,2), artikel INT)');
$db->exec("INSERT INTO verkaufspreise VALUES (1, '2026-12-01', 0, 12.34, 123), (2, '2026-12-01', 0, 23.45, 123), (3, '2026-12-01', 1, 34.56, 123)");
$db->exec('CREATE TEMPORARY TABLE api_account (id INT PRIMARY KEY, permissions TEXT)');
$db->perform('INSERT INTO api_account VALUES (1, :permissions)', ['permissions' => '[]']);
$resource = new SalesPriceResource($db, new Validator());
$tests = [];
function same($expected, $actual) { if ($expected !== $actual) { throw new RuntimeException(var_export([$expected, $actual], true)); } }
function status($expected, callable $call) {
    try { $call(); } catch (HttpException $e) { same($expected, $e->getStatusCode()); return; }
    throw new RuntimeException('Expected HTTP error ' . $expected);
}
$tests['only selected validity changes; decimal and sibling preserved'] = function () use ($resource, $db) {
    $resource->editValidity(1, ['gueltig_bis' => '2024-02-29']);
    same(['gueltig_bis' => '2024-02-29', 'preis' => '12.34', 'artikel' => 123], $db->fetchRow('SELECT gueltig_bis, preis, artikel FROM verkaufspreise WHERE id=1'));
    same('2026-12-01', $db->fetchValue('SELECT gueltig_bis FROM verkaufspreise WHERE id=2'));
};
$tests['idempotent and null and date boundaries'] = function () use ($resource, $db) {
    foreach (['2024-02-29', null, null, '1000-01-01', '9999-12-31'] as $date) {
        $result = $resource->editValidity(1, ['gueltig_bis' => $date]);
        same($date === null ? '0000-00-00' : $date, $result->getData()['gueltig_bis']);
    }
};
foreach ([[], ['preis'=>1], ['gueltig_bis'=>null, 'preis'=>1], ['gueltig_bis'=>'0000-00-00'], ['gueltig_bis'=>'0999-12-31'], ['gueltig_bis'=>'2025-02-29'], ['gueltig_bis'=>'2026-1-01'], ['gueltig_bis'=>false], ['gueltig_bis'=>20261201], ['gueltig_bis'=>[]], ['gueltig_bis'=>'']] as $i => $input) {
    $tests['invalid input ' . $i] = function () use ($resource, $input) { status(400, function () use ($resource, $input) { $resource->editValidity(1, $input); }); };
}
foreach ([3, 999] as $id) { $tests['missing/deleted ' . $id] = function () use ($resource, $id) { status(404, function () use ($resource, $id) { $resource->editValidity($id, ['gueltig_bis'=>null]); }); }; }
$tests['permission denied and explicit grant'] = function () use ($db) {
    $guard = new PermissionGuard($db, 1);
    status(401, function () use ($guard) { $guard->check('edit_sales_price_validity'); });
    $db->perform('UPDATE api_account SET permissions=:permissions WHERE id=1', ['permissions'=>'["edit_sales_price_validity"]']);
    $guard->check('edit_sales_price_validity');
};
class CapturedValidityRoute extends RuntimeException
{
    public $route;
    public function __construct($route) { $this->route = $route; }
}
class ValidityTestRouter extends \Xentral\Modules\Api\Router\Router
{
    public function dispatch($method, $uri) { throw new CapturedValidityRoute(parent::dispatch($method, $uri)); }
}
class ValidityTestApplication extends \Xentral\Modules\Api\Engine\ApiApplication
{
    public function __construct() {}
    protected function get($name) { return new ValidityTestRouter(); }
    public function route($method, $uri) { return $this->handleApiRequest($method, $uri); }
}
$tests['registered route selects narrow permission and dedicated controller'] = function () {
    try { (new ValidityTestApplication())->route('PUT', '/v1/verkaufspreise/1/gueltigkeit'); }
    catch (CapturedValidityRoute $captured) {
        same('edit_sales_price_validity', $captured->route->getPermission());
        same('validityAction', $captured->route->getControllerAction());
        same(SalesPriceResource::class, $captured->route->getResourceClass());
        same(\Xentral\Modules\Api\Controller\Version1\SalesPriceController::class, $captured->route->getControllerClass());
        return;
    }
    throw new RuntimeException('Route not captured');
};
$tests['controller JSON contract and HTTP 200'] = function () use ($db) {
    $converter = new \Xentral\Modules\Api\Converter\Converter(
        new \Xentral\Modules\Api\Converter\XmlConverter(), new \Xentral\Modules\Api\Converter\JsonConverter()
    );
    $manager = new \Xentral\Modules\Api\Resource\ResourceManager($db, new Validator(), null);
    $call = function ($body, $type = 'application/json') use ($db, $converter, $manager) {
        $request = new \Xentral\Components\Http\Request([], [], [], [
            'REQUEST_METHOD'=>'PUT', 'REQUEST_URI'=>'/v1/verkaufspreise/1/gueltigkeit',
            'CONTENT_TYPE'=>$type, 'HTTP_ACCEPT'=>'application/json',
        ], [], $body);
        $request->attributes->set('id', 1);
        $controller = new \Xentral\Modules\Api\Controller\Version1\SalesPriceController(null, $db, $converter, $request, $manager);
        $controller->setResourceClass(SalesPriceResource::class);
        return $controller->dispatch('validityAction');
    };
    same(200, $call('{"gueltig_bis":null}')->getStatusCode());
    same(200, $call('{"gueltig_bis":null}')->getStatusCode());
    foreach (['null', 'true', '1', '[]', '{}', '{', '{"gueltig_bis":"2025-02-29"}'] as $body) {
        status(400, function () use ($call, $body) { $call($body); });
    }
    status(400, function () use ($call) { $call('<gueltig_bis/>', 'application/xml'); });
};
$failed = 0;
foreach ($tests as $name => $test) { try { $test(); echo "PASS $name\n"; } catch (Throwable $e) { ++$failed; echo "FAIL $name: {$e->getMessage()}\n"; } }
printf("%d passed, %d failed\n", count($tests)-$failed, $failed);
exit($failed ? 1 : 0);
