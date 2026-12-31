<?php

declare(strict_types=1);

use Xentral\Modules\DhlBilling\BillingSettings;
use Xentral\Modules\DhlBilling\BillingPage;

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../classes/Modules/DhlBilling/BillingSettings.php';
require_once __DIR__ . '/../classes/Modules/DhlBilling/BillingPage.php';
require_once __DIR__ . '/../classes/Modules/DhlBilling/SftpInbox.php';

$count = 0;
$check = static function (bool $ok, string $test) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
};
$reject = static function (callable $action, string $name) use ($check): void {
    try {
        $action();
    } catch (DomainException | InvalidArgumentException $e) {
        $check(!str_contains($e->getMessage(), 'dummy-secret'), $name);
        return;
    }
    throw new RuntimeException($name);
};

$dir = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'dhl-config-' . bin2hex(random_bytes(8));
$file = $dir . '/.env';
$known = $dir . '/known_hosts';
putenv('DHL_BILLING_CONFIG_DIR=' . $dir);
putenv('DHL_BILLING_INBOX=');
putenv('DHL_BILLING_AUTO_SEND=');
$config = new BillingSettings();
$check(!$config->view()['writable'] && $config->runtime() === null, 'unconfigured');
$reject(fn() => $config->save(['source' => 'manual']), 'no directory');
mkdir($dir, 0700);
try {
    putenv('DHL_BILLING_INBOX=' . $dir . '/legacy');
    putenv('DHL_BILLING_AUTO_SEND=true');
    $check($config->view()['external'] && !$config->runtime()['auto_send'], 'legacy strict opt-in');
    putenv('DHL_BILLING_AUTO_SEND=1');
    $legacy = $config->runtime();
    $check($legacy['directory'] === $dir . '/legacy' && $legacy['auto_send'] && $legacy['sftp'] === null, 'legacy');
    $check(!file_exists($file), 'no writes on read');

    file_put_contents($file, "OTHER_SETTING=value\n");
    chmod($file, 0600);
    $reject(fn() => $config->save(['source' => 'manual']), 'protect unrelated file');
    $reject(fn() => $config->runtime(), 'no fallback on invalid file');
    $check(file_get_contents($file) === "OTHER_SETTING=value\n", 'unrelated file unchanged');
    unlink($file);
    $before = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $_SERVER['DOCUMENT_ROOT'] = $dir;
    $reject(fn() => $config->save(['source' => 'manual']), 'webroot');
    $_SERVER['DOCUMENT_ROOT'] = $before;
    if (DIRECTORY_SEPARATOR === '/') {
        chmod($dir, 0755);
        clearstatcache();
        $reject(fn() => $config->save(['source' => 'manual']), 'public directory');
        chmod($dir, 0700);
        clearstatcache();
        symlink($dir, $file);
        $reject(fn() => $config->save(['source' => 'manual']), 'linked profile');
        unlink($file);
        symlink($dir, $dir . '/inbox');
        $reject(fn() => $config->save(['source' => 'folder', 'folder' => 'inbox']), 'linked inbox');
        unlink($dir . '/inbox');
    }

    $folder = ['source' => 'folder', 'folder' => 'inbox'];
    foreach (['../web', '.', '..', 'a/b', 'C:\web', 'known_hosts', ['nested'], str_repeat('a', 65)] as $i => $value) {
        $reject(fn() => $config->save(['folder' => $value] + $folder), 'invalid folder ' . $i);
    }
    $reject(fn() => $config->save(['source' => 'portal']), 'unknown source');
    $reject(fn() => $config->save(['auto_send' => 'on'] + $folder), 'invalid auto_send');
    $config->save($folder);
    $runtime = (new BillingSettings())->runtime();
    $check($runtime['directory'] === $dir . DIRECTORY_SEPARATOR . 'inbox' && is_dir($runtime['directory']), 'inbox created');
    $check(!$runtime['auto_send'] && $runtime['sftp'] === [] && !$config->view()['external'], 'no env mix');
    if (DIRECTORY_SEPARATOR === '/') {
        $check((fileperms($file) & 0777) === 0600, 'private profile');
        chmod($file, 0644);
        clearstatcache();
        $reject(fn() => $config->runtime(), 'open permissions');
        chmod($file, 0600);
        clearstatcache();
    }

    $secret = ' dummy-secret !"#$%&\'()*+,-./:=?[]\\ ';
    $sftp = [
        'source' => 'sftp', 'folder' => 'inbox', 'auto_send' => '1',
        'url' => 'sftp://sftp.example:2222/bills/', 'username' => 'demo', 'password' => $secret,
    ];
    $reject(fn() => $config->save($sftp), 'no host key');
    file_put_contents($known, "example.invalid test-fixture\n");
    $reject(fn() => $config->save(['password' => ''] + $sftp), 'initial password');
    $reject(fn() => $config->save(['url' => 'sftp://demo:pw@host/'] + $sftp), 'no embedded credentials');
    $reject(fn() => $config->save(['username' => "bad\nvalue"] + $sftp), 'newline');
    $reject(fn() => $config->save(['fingerprint' => 'SHA256:bad'] + $sftp), 'bad pin');
    $check($config->runtime() === $runtime, 'invalid changes do not replace old profile');

    // Exercise the real form, file and job settings together. No network request.
    $app = new class {
        public $Location, $Tpl;
        public string $redirect = '';
        public array $values = [];
        public function execute($url) { $this->redirect = $url; }
        public function Set($key, $value) { $this->values[$key] = $value; }
        public function Parse($key, $template) {
            $this->values[$key] = preg_replace_callback('/\[(\w+)\]/', fn($m) => $this->values[$m[1]],
                file_get_contents(__DIR__ . '/../www/pages/content/' . $template));
        }
    };
    $app->Tpl = $app->Location = $app;
    $page = new BillingPage();
    $_GET = ['settings' => '1'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $page->render($app);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['token' => $app->values['DHL_TOKEN'], 'operation' => 'settings'] + $sftp;
    $page->render($app);
    $check(str_ends_with($app->redirect, '&settings=1&saved=1'), 'redirect on save');
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $page->render($app);
    $check(!str_contains($app->values['PAGE'], 'dummy-secret')
        && str_contains($app->values['PAGE'], 'Passwort gespeichert'), 'password hidden on reload');
    session_start();
    session_destroy();
    $view = $config->view();
    $check($view['has_password'] && $view['known_hosts'] && $view['auto_send'] && !isset($view['password']), 'safe view');
    $runtime = (new BillingSettings())->runtime();
    $check($runtime['sftp']['PASSWORD'] === $secret && $runtime['sftp']['KNOWN_HOSTS'] === $known, 'literal secret');
    $check($runtime['auto_send'] && $runtime['sftp']['URL'] === $sftp['url'], 'job settings');
    $same = ['password' => '', 'auto_send' => '0'] + $sftp;
    $config->save($same);
    $check($config->runtime()['sftp']['PASSWORD'] === $secret && !$config->runtime()['auto_send'], 'retain password');
    foreach (['url' => 'sftp://other.example/', 'username' => 'bob', 'fingerprint' => 'SHA256:' . str_repeat('A', 43)] as $key => $value) {
        $reject(fn() => $config->save([$key => $value] + $same), 'reject password reuse ' . $key);
    }
    if ($view['supports_pin']) {
        $pin = 'SHA256:' . str_repeat('A', 43);
        $config->save(['fingerprint' => $pin] + $sftp);
        $options = $config->runtime()['sftp'];
        $check($options['HOSTKEY_SHA256'] === $pin && $options['KNOWN_HOSTS'] === '', 'pin only');
    }
    $config->save($folder + $sftp);
    $check(!$config->view()['has_password'] && !str_contains(file_get_contents($file), 'dummy-secret'), 'forget password');
    $config->save(['source' => 'manual'] + $sftp);
    $check($config->runtime() === null && !$config->view()['auto_send'], 'manual overrides legacy job');
    require __DIR__ . '/../cronjobs/dhl_billing.php';
    $check($billingErrors === [], 'disabled job needs no application bootstrap');
    $check(glob($dir . '/.env-*') === [], 'no temporary files');
} finally {
    foreach ([$file, $known, $dir . '/inbox'] as $entry) {
        if (is_link($entry) || is_file($entry)) {
            unlink($entry);
        } elseif (is_dir($entry)) {
            rmdir($entry);
        }
    }
    rmdir($dir);
}
echo $count . " checks passed\n";
