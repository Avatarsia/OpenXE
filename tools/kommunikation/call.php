<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Calls;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$command = $argv[1] ?? '';
$value = $argv[2] ?? '';
if (!match ($command) {
    'provision' => $argc === 3 && preg_match('/^[1-9][0-9]{0,9}$/D', $value) && (int)$value <= 2147483647,
    'revoke' => $argc === 3 && preg_match('/^[a-f0-9]{32}$/D', $value),
    'purge' => $argc === 2,
    default => false,
}) {
    fwrite(STDERR, "Aufruf: php tools/kommunikation/call.php provision BENUTZER_ID | revoke GERAET | purge\n");
    exit(2);
}

try {
    $registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
    $db = $registry->get('Database');
    $calls = new Calls($db, new Access($db, null));
    if ($command === 'provision') {
        echo json_encode($calls->provision((int)$value), JSON_THROW_ON_ERROR) . PHP_EOL;
    } elseif ($command === 'revoke') {
        $calls->revoke($value);
        echo "Geraet widerrufen.\n";
    } else {
        echo $calls->purge() . " abgelaufene Anrufmeldungen geloescht.\n";
    }
} catch (DomainException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Konfiguration und Modulinstallation pruefen. ' . get_class($e) . ' (' . $e->getCode() . ")\n");
    exit(1);
}
