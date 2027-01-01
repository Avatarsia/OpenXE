<?php

// Standalone: php tests/dhl_billing_page.php
namespace Xentral\Modules\DhlBilling;

require __DIR__ . '/../www/pages/lexwareoffice.php';
require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingIssues.php';
require __DIR__ . '/../classes/Modules/DhlBilling/BillingPage.php';

final class BillingSettings
{
    public static array $data = [
        'source' => 'sftp', 'folder' => 'inbox', 'url' => 'sftp://server.example/rechnungen',
        'username' => '"<b>[PAGE]', 'fingerprint' => 'SHA256:test', 'has_password' => true,
        'directory' => '/var/<a>', 'writable' => true, 'external' => false, 'auto_send' => true,
        'known_hosts' => false, 'supports_sftp' => true, 'supports_pin' => true,
    ];
    public static array $saved = [];
    public static ?\Throwable $failure = null;

    public function view(): array
    {
        return self::$data;
    }

    public function save(array $input): void
    {
        if (self::$failure) {
            throw self::$failure;
        }
        self::$saved = $input;
    }
}

final class BillingService
{
    public int $sent = 0;
    public string $state = 'ready';
    public bool $pdf = true;

    public static function fromContainer($container): self
    {
        return $container;
    }

    public function invoices(int $offset, int $limit): array
    {
        return array_fill(0, $limit, $this->detail(1));
    }

    public function detail(int $id): array
    {
        $row = [
            'tracking' => 'ABC&123', 'product' => '<a>[PAGE]', 'service' => 'Sperrgut',
            'weightGrams' => 1300, 'localGrams' => 1100, 'amountCents' => 2100,
            'packageId' => 2, 'deliveries' => [3 => 'LS'], 'orders' => [4 => 'AU'],
        ];
        return [
            'id' => $id, 'number' => '0012', 'has_pdf' => $this->pdf, 'format' => 'CSV',
            'seller' => 'DHL', 'sumCents' => 2100, 'net_cents' => '2000', 'state' => $this->state,
            'voucher_id' => null, 'created_at' => '2026-01-01',
            'shipments' => array_merge([$row + ['issues' => []]], array_fill(0, 51, $row + ['issues' => ['Gewicht weicht ab']])),
        ];
    }

    public function send(int $id): void
    {
        $this->sent = $id;
        throw new \RuntimeException('SECRET');
    }
}

$app = new class {
    public array $values = [];
    public string $type = 'admin';
    public $User, $Container, $Tpl, $erp, $Location;
    public array $menu = [];
    public string $redirect = '';
    public function GetType() { return $this->type; }
    public function MenuEintrag($url, $label) { $this->menu[$label] = $url; }
    public function execute($url) { $this->redirect = $url; }
    public function Set($key, $value) { $this->values[$key] = $value; }
    public function Parse($key, $template) {
        $this->values[$key] = preg_replace_callback('/\[(\w+)\]/', fn($m) => $this->values[$m[1]],
            file_get_contents(__DIR__ . '/../www/pages/content/' . $template));
    }
};
$app->User = $app->Tpl = $app->erp = $app->Location = $app;
$billing = $app->Container = new BillingService();
$module = new \Lexwareoffice($app, true);
$render = static function () use ($module, $app) {
    $module->LexwareOfficeDhl();
    return $app->values['PAGE'];
};
$checks = 0;
$check = static function (bool $ok, string $test) use (&$checks) {
    if (!$ok) {
        throw new \RuntimeException($test);
    }
    $checks++;
};

$_SERVER['REQUEST_METHOD'] = 'GET';
$app->type = 'user';
$check($render() === 'Keine Berechtigung.', 'admin only');
$app->type = 'admin';
$html = $render();
$check(substr_count($html, '>0012</a>') === 50 && str_contains($html, 'p=2'), 'overview pagination');
$portal = 'https://geschaeftskunden.dhl.de/billing/invoice/overview?billing-q=PAKET';
$check(str_contains($html, $portal) && str_contains($html, 'rel="noopener noreferrer"'), 'manual download link');
$token = $app->values['DHL_TOKEN'];
$_GET = ['id' => '1', 'issues' => '1'];
$html = $render();
$check(!str_contains($html, '[PAGE]') && str_contains($html, '&lt;a&gt;&#91;PAGE&#93;'), 'template escaping');
$check(str_contains($html, 'issues=1&amp;p=2') && !str_contains($html, '>OK<'), 'filter pagination');
foreach (['piececode=ABC%26123', 'versandpakete&amp;action=edit&amp;id=2', 'lieferschein&amp;action=edit&amp;id=3',
          'auftrag&amp;action=edit&amp;id=4', 'Summe weicht ab', 'Sperrgut', 'value="send"'] as $label) {
    $check(str_contains($html, $label), $label);
}
$_GET['p'] = 2;
$check(substr_count($render(), 'Gewicht weicht ab') === 1, 'last page');
foreach (['sent', 'sending', 'uncertain', 'rejected'] as $state) {
    $billing->state = $state;
    $check(str_contains($render(), 'value="send"') === ($state === 'rejected'), $state);
}
$billing->pdf = false;
$check(!str_contains($render(), 'value="send"'), 'missing PDF');
$billing->pdf = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['operation' => 'send', 'token' => 'invalid'];
$check(str_contains($render(), 'Sitzung abgelaufen') && !$billing->sent, 'CSRF');
$_POST['token'] = $token;
$html = $render();
$check($billing->sent === 1 && !str_contains($html, 'SECRET'), 'session persistence and error masking');
$_POST['operation'] = 'import';
foreach ([UPLOAD_ERR_PARTIAL, UPLOAD_ERR_OK] as $code) {
    $_FILES['pdf'] = ['error' => $code, 'tmp_name' => __FILE__];
    $check(str_contains($render(), 'Upload fehlgeschlagen'), 'invalid upload');
}
$_GET = ['settings' => '1'];
$_POST = ['operation' => 'settings', 'source' => 'folder', 'token' => $token, 'password' => 'SECRET'];
$app->type = 'user';
$check($render() === 'Keine Berechtigung.' && !BillingSettings::$saved, 'settings admin only');
$app->type = 'admin';
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = $render();
$url = 'index.php?module=lexwareoffice&action=dhl&settings=1';
$check($app->menu['DHL-Einstellungen'] === $url && !BillingSettings::$saved, 'settings menu and read only GET');
$check(str_contains($html, $portal), 'settings link to the invoice portal');
foreach (['value="sftp" selected', 'value="1" checked', 'value="' . $token . '"', 'value="inbox"',
          '&quot;&lt;b&gt;&#91;PAGE&#93;', '/var/&lt;a&gt;', 'SHA256:test', 'Passwort gespeichert',
          'DHL_BILLING_CONFIG_DIR', 'DHL Abrechnungsimport', 'HTTPS'] as $label) {
    $check(str_contains($html, $label), $label);
}
$check(!preg_match('/<input[^>]*name="password"[^>]*value=/', $html), 'password never prefilled');
BillingSettings::$data['writable'] = false;
BillingSettings::$data['external'] = true;
BillingSettings::$data['supports_sftp'] = false;
$html = $render();
$check(str_contains($html, 'fieldset disabled') && str_contains($html, 'Umgebungsvariablen')
    && str_contains($html, 'cURL mit SFTP'), 'configuration warnings');
$check(!str_contains($html, '&#91;PAGE&#93;') && !str_contains($html, 'SHA256:test')
    && !str_contains($html, 'Passwort gespeichert'), 'no external credentials');
BillingSettings::$data['writable'] = true;
BillingSettings::$data['external'] = false;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['token'] = 'invalid';
$check(str_contains($render(), 'Sitzung abgelaufen') && !BillingSettings::$saved, 'settings CSRF');
$_POST['token'] = $token;
$_POST['operation'] = 'import';
$check(str_contains($render(), 'Ungültige Aktion') && !BillingSettings::$saved, 'settings action isolation');
$_POST['operation'] = 'settings';
BillingSettings::$failure = new \DomainException('Fehler <b>[PAGE]');
$html = $render();
$check(str_contains($html, 'Fehler &lt;b&gt;&#91;PAGE&#93;') && !str_contains($html, 'SECRET'), 'validation errors escaped');
BillingSettings::$failure = new \RuntimeException('SECRET');
$html = $render();
$check(str_contains($html, 'nicht verarbeitet') && !str_contains($html, 'SECRET'), 'settings error masking');
BillingSettings::$failure = null;
$render();
$check($app->redirect === $url . '&saved=1' && BillingSettings::$saved === $_POST, 'settings save and redirect');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['saved'] = '1';
$check(str_contains($render(), 'DHL-Einstellungen gespeichert'), 'settings confirmation');
session_start();
session_destroy();
echo $checks . " checks passed\n";
