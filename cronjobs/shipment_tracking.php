<?php

// SPDX-FileCopyrightText: 2024 Andreas Palm
//
// SPDX-License-Identifier: LicenseRef-EGPL-3.1

use Xentral\Carrier\DhlRest\DhlTrackingRun;
use Xentral\Components\Database\Database;
use Xentral\Modules\ShippingMethod\Model\ShipmentStatus;

error_reporting(E_ERROR);

include_once dirname(__DIR__) . '/xentral_autoloader.php';

if(empty($app) || !($app instanceof ApplicationCore)){
  $app = new ApplicationCore();
}


/** @var Database $db */
$db = $app->Container->get('Database');

$dhlOnly = !empty($dhlTrackingOnly);
unset($dhlTrackingOnly);
if ($dhlOnly && DhlTrackingRun::slot(time()) === null) {
    return;
}
$shipments_sql = "SELECT CONCAT(va.id, ';', va.modul) module, vp.id, vp.tracking, vp.status
    FROM versandpakete vp
    JOIN versandarten va ON vp.versandart = va.type
    WHERE vp.status IN ('neu', 'versendet')" . ($dhlOnly ? " AND va.modul IN ('dhl_rest', 'versandarten_dhl_rest')" : '');
$shipments = $db->fetchGroup($shipments_sql);

$dhlGroups = [];
foreach ($shipments as $module => $vps) {
    list($moduleId, $moduleName) = explode(';', $module,2);
    $module = $app->erp->LoadVersandModul($moduleName, intval($moduleId));

    if ($module instanceof Versandart_dhl_rest) {
        $client = $module->trackingClient();
        if ($client !== null && DhlTrackingRun::slot(time()) !== null) {
            $key = $client->quotaId();
            foreach ($vps as $vp) {
                if (trim($vp['tracking']) !== '') {
                    $dhlGroups[$key][(int)$vp['id']] = [$module, $vp];
                }
            }
        }
        continue;
    }

    foreach ($vps as $vp) {
        $status = match ($module->GetShipmentStatus($vp['tracking'])) {
            ShipmentStatus::Announced => 'neu',
            ShipmentStatus::EnRoute => 'versendet',
            ShipmentStatus::Delivered => 'abgeschlossen',
            default => null,
        };
        if ($status === null || $status === $vp['status']) continue;
        $db->perform(
            'UPDATE versandpakete SET status = :status
             WHERE id = :id AND status = :previous_status AND tracking = :tracking',
            [
                'status' => $status,
                'id' => $vp['id'],
                'previous_status' => $vp['status'],
                'tracking' => $vp['tracking'],
            ]
        );
    }
}

foreach ($dhlGroups as $key => $packets) {
    (new DhlTrackingRun($db))->run($key, $packets);
}
