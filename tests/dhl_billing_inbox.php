<?php

// Offline: php tests/dhl_billing_inbox.php
declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use RuntimeException;

require __DIR__ . '/../classes/Modules/DhlBilling/BillingInbox.php';

final class BillingSettings
{
    public static ?array $config = null;
    public static bool $fail = false;

    public function runtime(): ?array
    {
        if (self::$fail) {
            throw new RuntimeException('secret');
        }
        return self::$config;
    }
}

final class SftpInbox
{
    public static int $pulls = 0;
    public static ?array $received = null;

    public function __construct(?array $settings = null)
    {
        self::$received = $settings;
    }

    public function pull(string $directory): int
    {
        if (++self::$pulls === 1) {
            throw new RuntimeException('secret');
        }

        return 0;
    }
}

final class BillingService
{
    public array $imports = [];
    public array $sent = [];

    public static function fromContainer(self $billing): self
    {
        return $billing;
    }

    public function known(string $sha256): bool
    {
        return isset($this->imports[$sha256]);
    }

    public function import(?string $pdf, ?string $detail, string $name, string $number): int
    {
        if ($name === 'invalid.csv') {
            throw new RuntimeException('secret');
        }
        $this->imports[hash_file('sha256', $pdf ?? $detail)] = [$pdf, $detail, $name, $number];

        return count($this->imports);
    }

    public function send(int $id, bool $automatic): void
    {
        $this->sent[] = [$id, $automatic];
        throw new RuntimeException('secret');
    }
}

final class FakeApp
{
    public function __construct(public BillingService $Container)
    {
    }
}
class_alias(FakeApp::class, 'ApplicationCore');

// Creating symlinks requires elevated privileges on some Windows installations.
function is_link(string $file): bool
{
    return basename($file) === 'link.pdf' || \is_link($file);
}

function check(bool $ok, string $label): void
{
    ++$GLOBALS['checks'];
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

$checks = 0;
$billing = new BillingService();
$app = new FakeApp($billing);
$logger = new class {
    public array $errors = [];
    public function error(string $message): void
    {
        $this->errors[] = $message;
    }
};
$job = __DIR__ . '/../cronjobs/dhl_billing.php';
putenv('DHL_BILLING_INBOX');
include $job;
check(!$logger->errors && SftpInbox::$pulls === 0, 'Ohne Konfiguration inaktiv');
$inbox = new BillingInbox($billing, new SftpInbox());
foreach (['.', 'www', __DIR__ . '/../www', dirname(__DIR__)] as $invalid) {
    check(count($inbox->run($invalid, true)) === 1, 'Unsicherer Ordner');
}
check(SftpInbox::$pulls === 0, 'Kein Download in unsichere Ordner');
foreach (['database/struktur.sql', 'upgrade/data/upgrade.php'] as $source) {
    $sql = file_get_contents(dirname(__DIR__) . '/' . $source);
    check(substr_count($sql, "'cronjob', 'dhl_billing', 0, 0, 0, 1") === 1, "Inaktiver Default in $source");
}
check(str_contains($sql, "WHERE NOT EXISTS (SELECT 1 FROM prozessstarter WHERE parameter = 'dhl_billing')"),
    'Bestehenden Prozessstarter erhalten');

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dhl-inbox-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Testordner');
}
try {
    foreach (['RE-001234.PDF', 'DHL-1234567.csv', 'versand-123456.txt', '123456.xlsx',
        'invalid.csv', 'link.pdf', 'neu.pdf', 'tmp.csv.part', '.hidden.pdf', 'gross.pdf'] as $name) {
        $file = $dir . '/' . $name;
        file_put_contents($file, $name === 'gross.pdf' ? str_repeat('a', 10485761) : $name);
        if ($name !== 'neu.pdf') {
            touch($file, time() - 90);
        }
    }
    putenv('DHL_BILLING_INBOX=' . $dir);
    putenv('DHL_BILLING_AUTO_SEND=1');
    include $job;
    check(!$logger->errors && !$billing->imports && SftpInbox::$pulls === 0, 'Manuell trotz Umgebung inaktiv');
    BillingSettings::$fail = true;
    include $job;
    check(count($logger->errors) === 1 && !str_contains($logger->errors[0], 'secret')
        && !$billing->imports && SftpInbox::$pulls === 0, 'Konfigurationsfehler ohne Interna und Fallback');
    BillingSettings::$fail = false;
    $logger->errors = [];
    putenv('DHL_BILLING_INBOX');
    putenv('DHL_BILLING_SFTP_PASSWORD');
    BillingSettings::$config = ['directory' => $dir, 'auto_send' => false, 'sftp' => ['PASSWORD' => 'secret']];
    include $job;
    check(SftpInbox::$received === BillingSettings::$config['sftp'] && !isset($settings)
        && getenv('DHL_BILLING_SFTP_PASSWORD') === false, 'SFTP-Konfiguration bleibt lokal');
    check(count($logger->errors) === 2 && !str_contains(implode($logger->errors), 'secret'), 'Fehler ohne Interna');
    check(str_contains($logger->errors[1], '2 Datei'), 'Uebergrosse und ungueltige Datei');
    check(count($billing->imports) === 4, 'Lokale Dateien trotz SFTP-Fehler');
    check(!$billing->sent, 'Konfigurierter Versand aus trotz Umgebung');
    foreach (['RE-001234.PDF' => '001234', 'DHL-1234567.csv' => '1234567',
        'versand-123456.txt' => '', '123456.xlsx' => '123456'] as $name => $number) {
        $path = realpath($dir) . DIRECTORY_SEPARATOR . $name;
        $expected = str_ends_with($name, '.PDF') ? [$path, null, '', $number] : [null, $path, $name, $number];
        check($billing->imports[hash('sha256', $name)] === $expected, $name);
    }
    touch($dir . '/neu.pdf', time() - 90);
    putenv('DHL_BILLING_AUTO_SEND');
    BillingSettings::$config['auto_send'] = true;
    BillingSettings::$config['sftp'] = [];
    $logger->errors = [];
    include $job;
    check(SftpInbox::$received === [], 'Lokaler Modus ohne SFTP');
    check($billing->sent === [[5, true]], 'Nur neu importiertes PDF versenden');
    check(count($logger->errors) === 2 && !str_contains(implode($logger->errors), 'secret'), 'Versandfehler anonym');
    BillingSettings::$config['sftp'] = null;
    include $job;
    check(SftpInbox::$received === null, 'SFTP aus Umgebung');
    check($billing->sent === [[5, true]], 'Keine Wiederholung nach Versandfehler');
    check(count(scandir($dir)) === 12, 'Eingang unveraendert');
} finally {
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        unlink($dir . '/' . $name);
    }
    rmdir($dir);
}
echo "$checks PASS, 0 FAIL\n";
