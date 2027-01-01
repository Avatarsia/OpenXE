<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Calls;
use Xentral\Modules\Kommunikation\Crm;
use Xentral\Modules\Kommunikation\Desk;
use Xentral\Modules\Kommunikation\Indexes;
use Xentral\Modules\Kommunikation\Mail;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Keep installation separate from web requests. DDL can implicitly commit in MariaDB.
try {
    $registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
    $db = $registry->get('Database');
    if ((int)$db->fetchValue("SELECT GET_LOCK('openxe_kommunikation_install', 10)") !== 1) {
        throw new RuntimeException('Installationssperre');
    }
    Access::install($db);
    Crm::install($db);
    Calls::install($db);
    Mail::install($db);
    Indexes::restore($db);

    // Standard OpenXE hook registries. Preserve disabled entries and existing rights on upgrade.
    $db->beginTransaction();
    foreach (Desk::ACTIONS as $action) {
        $db->perform(
            "INSERT INTO module_action (module, action)
             SELECT 'kommunikation', :action FROM DUAL WHERE NOT EXISTS
             (SELECT 1 FROM module_action WHERE module = 'kommunikation' AND action = :action)",
            ['action' => $action]
        );
    }
    foreach (['parse_menu' => ['AddressMenu', 2], 'eproosystem_ende' => ['CallCard', 1]] as $name => [$method, $count]) {
        $hook = $db->fetchValue(
            'SELECT id FROM hook WHERE name = :name OR alias = :name ORDER BY id LIMIT 1', ['name' => $name]
        );
        if (!$hook) {
            $db->perform(
                "INSERT INTO hook (name, alias, aktiv, parametercount, description)
                 VALUES (:name, '', 1, :count, '')", compact('name', 'count')
            );
            $hook = $db->lastInsertId();
        }
        $db->perform(
            "INSERT INTO hook_register (hook, module, `function`, aktiv, position)
             SELECT :hook, 'kommunikation', :method, 1, 100 FROM DUAL WHERE NOT EXISTS
             (SELECT 1 FROM hook_register WHERE hook = :hook AND module = 'kommunikation' AND module_parameter = 0)",
            compact('hook', 'method')
        );
    }
    $db->exec("INSERT INTO hook_navigation (module, action, `first`, sec, aftersec, aktiv, position)
               SELECT 'kommunikation', 'list', 'Kommunikation', 'Mein Tag', '', 1, 0 FROM DUAL WHERE NOT EXISTS
               (SELECT 1 FROM hook_navigation WHERE module = 'kommunikation' AND action = 'list')");
    $db->commit();
    $db->fetchValue("SELECT RELEASE_LOCK('openxe_kommunikation_install')");
    echo "Kommunikation installiert. Benutzerrechte in OpenXE pruefen.\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Installation fehlgeschlagen: ' . get_class($e) . ' (' . $e->getCode()
        . ') in ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL);
    exit(1);
}
