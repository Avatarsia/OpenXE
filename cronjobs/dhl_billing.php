<?php

declare(strict_types=1);

use Xentral\Modules\DhlBilling\BillingInbox;
use Xentral\Modules\DhlBilling\BillingService;
use Xentral\Modules\DhlBilling\SftpInbox;

if (PHP_SAPI !== 'cli' || (string)getenv('DHL_BILLING_INBOX') === '') {
    return;
}

try {
    if (empty($app) || !($app instanceof ApplicationCore)) {
        require_once dirname(__DIR__) . '/xentral_autoloader.php';
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $app = new ApplicationCore();
    }
    $inbox = new BillingInbox(BillingService::fromContainer($app->Container), new SftpInbox());
    $billingErrors = $inbox->run((string)getenv('DHL_BILLING_INBOX'), getenv('DHL_BILLING_AUTO_SEND') === '1');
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
