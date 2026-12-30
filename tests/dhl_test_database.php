<?php

// CLI only. Never load the OpenXE installation or its database configuration.
use Xentral\Components\Database\Adapter\MysqliAdapter;
use Xentral\Components\Database\Database;
use Xentral\Components\Database\DatabaseConfig;
use Xentral\Components\Database\SqlQuery\QueryFactory;

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once dirname(__DIR__).'/vendor/autoload.php';
$envPath = getenv('DHL_TEST_ENV');
$port = (int)getenv('DHL_TEST_PORT');
$config = $envPath && is_file($envPath) ? parse_ini_file($envPath, false, INI_SCANNER_RAW) : [];
if (($config['MARIADB_DATABASE'] ?? '') !== 'dhl_billing_test'
    || ($config['MARIADB_USER'] ?? '') !== 'dhl_test'
    || empty($config['MARIADB_PASSWORD']) || $port < 1 || $port > 65535) {
    throw new RuntimeException('Set DHL_TEST_ENV (.env for disposable dhl_billing_test) and DHL_TEST_PORT.');
}
$adapter = new MysqliAdapter(new DatabaseConfig(
    '127.0.0.1', 'dhl_test', $config['MARIADB_PASSWORD'], 'dhl_billing_test', 'utf8mb4', $port
));
unset($config);

return new Database($adapter, new QueryFactory('mysql'));
