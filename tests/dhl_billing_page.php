<?php

// Standalone: php tests/dhl_billing_page.php
namespace Xentral\Modules\DhlBilling;

require __DIR__ . '/../www/pages/lexwareoffice.php';
require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingIssues.php';
require __DIR__ . '/../classes/Modules/DhlBilling/BillingPage.php';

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
    public $User, $Container, $Tpl, $erp;
    public function GetType() { return $this->type; }
    public function MenuEintrag($url, $label) {}
    public function Set($key, $value) { $this->values[$key] = $value; }
    public function Parse($key, $template) {
        $this->values[$key] = preg_replace_callback('/\[(\w+)\]/', fn($m) => $this->values[$m[1]],
            file_get_contents(__DIR__ . '/../www/pages/content/' . $template));
    }
};
$app->User = $app->Tpl = $app->erp = $app;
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
session_start();
session_destroy();
echo $checks . " checks passed\n";
