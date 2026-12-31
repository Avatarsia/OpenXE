<?php

declare(strict_types=1);

use Laminas\Mail\Protocol\Imap;
use Xentral\Modules\Kommunikation\MailImap;
use Xentral\Modules\Kommunikation\MailLabelCheck;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 3 || !in_array($argv[1], ['check', 'labels', 'sync'], true)
    || basename($argv[2]) !== '.env' || !is_file($argv[2]) || !is_readable($argv[2])) {
    fwrite(STDERR, "Aufruf: php tools/kommunikation/mail.php check|labels|sync /pfad/zur/.env\n");
    exit(2);
}

try {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
    $mailConfig = MailImap::configuration(@parse_ini_file($argv[2], false, INI_SCANNER_RAW) ?: []);
    $registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
    $db = $registry->get('Database');
    if ($argv[1] === 'check') {
        MailImap::authorize($db, $mailConfig);
        echo "Lokale Konfiguration und Benutzerbindung geprueft. Kein IMAP-Zugriff.\n";
        exit(0);
    }
    if ($argv[1] === 'labels') {
        MailImap::authorize($db, $mailConfig);
        $result = MailLabelCheck::run(new Imap($mailConfig['host'], 993, 'ssl'), $mailConfig);
    } else {
        $result = MailImap::sync($db, $mailConfig);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (DomainException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    // Protocol and SQL exception messages can contain credentials or mail content.
    $action = $argv[1] === 'labels' ? 'Labeltest' : 'Mailimport';
    fwrite(STDERR, $action . ' fehlgeschlagen. ' . get_class($e) . ' (' . $e->getCode() . ")\n");
    exit(1);
}
