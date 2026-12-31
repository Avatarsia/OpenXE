<?php

declare(strict_types=1);

use Xentral\Modules\DhlBilling\BillingInbox;
use Xentral\Modules\DhlBilling\BillingService;
use Xentral\Modules\DhlBilling\BillingSettings;
use Xentral\Modules\DhlBilling\SftpInbox;

if (PHP_SAPI !== 'cli') {
    return;
}

try {
    // Keep credentials local when the scheduler includes multiple jobs.
    $billingErrors = (static function ($app): array {
        if (!class_exists(BillingSettings::class, false)) {
            require_once dirname(__DIR__) . '/classes/Modules/DhlBilling/BillingSettings.php';
        }
        if (!class_exists(SftpInbox::class, false)) {
            require_once dirname(__DIR__) . '/classes/Modules/DhlBilling/SftpInbox.php';
        }
        $settings = (new BillingSettings())->runtime();
        if ($settings === null) {
            return [];
        }
        if (!($app instanceof ApplicationCore)) {
            require_once dirname(__DIR__) . '/xentral_autoloader.php';
            require_once dirname(__DIR__) . '/vendor/autoload.php';
            $app = new ApplicationCore();
        }
        $inbox = new BillingInbox(BillingService::fromContainer($app->Container), new SftpInbox($settings['sftp']));
        return $inbox->run($settings['directory'], $settings['auto_send']);
    })($app ?? null);
} catch (Throwable) {
    $billingErrors = ['DHL-Abrechnungsimport konnte nicht ausgefuehrt werden.'];
}

foreach ($billingErrors as $billingError) {
    if (isset($logger)) {
        $logger->error($billingError);
    } else {
        fwrite(STDERR, $billingError . PHP_EOL);
    }
}
