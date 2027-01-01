<?php

// SPDX-License-Identifier: LicenseRef-EGPL-3.1

namespace Xentral\Carrier\DhlRest;

use DateTimeImmutable;
use DateTimeZone;
use Xentral\Components\Database\Database;
use Xentral\Modules\ShippingMethod\Model\ShipmentStatus;

final class DhlTrackingRun
{
    public function __construct(private readonly Database $db)
    {
    }

    // Local noon and evening, with two hours for the serial process starter to drain each queue.
    public static function slot(int $timestamp): ?string
    {
        $now = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Europe/Berlin'));
        return match ((int)$now->format('G')) {
            12, 13 => $now->format('Ymd') . '12',
            18, 19 => $now->format('Ymd') . '18',
            default => null,
        };
    }

    public static function plan(array $ids, array $state, string $slot): array
    {
        if (($state['slot'] ?? '') >= $slot) {
            return $state;
        }
        sort($ids, SORT_NUMERIC);
        $cursor = $state['cursor'] ?? 0;
        // Freeze the upper bound of a rotation so new arrivals cannot starve older packets.
        $end = $state['end'] ?? 0;
        $remaining = array_filter($ids, static fn($id) => $id > $cursor && $id <= $end);
        if (count($remaining) < 125) {
            $remaining = array_merge($remaining, array_diff($ids, $remaining));
            $end = end($ids);
        }
        return ['slot' => $slot, 'end' => $end, 'cursor' => $cursor,
            'queue' => array_slice($remaining, 0, 125), 'next' => $state['next'] ?? 0];
    }

    public function run(string $key, array $packets): void
    {
        $lock = ['name' => 'dhl_' . substr($key, 0, 60)];
        if ((int)$this->db->fetchValue('SELECT GET_LOCK(:name, 0)', $lock) !== 1) {
            return;
        }
        try {
            $slot = self::slot(time());
            if ($slot === null) {
                return;
            }
            $raw = $this->db->fetchValue('SELECT wert FROM konfiguration WHERE name = :name', $lock);
            $state = self::plan(array_keys($packets), $raw === false ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $slot);
            $deadline = microtime(true) + 21;
            $issues = new DhlTrackingIssues($this->db);
            while ($state['queue'] && $state['slot'] === $slot && empty($state['blocked'])) {
                if ($state['next'] > $deadline) {
                    break;
                }
                $wait = $state['next'] - microtime(true);
                if ($wait > 0) {
                    usleep((int)ceil($wait * 1000000));
                }
                if (microtime(true) >= $deadline || self::slot(time()) !== $slot) {
                    break;
                }
                $id = array_shift($state['queue']);
                $state['cursor'] = $id;
                if (!isset($packets[$id])) {
                    $this->save($lock, $state);
                    continue;
                }
                [$module, $vp] = $packets[$id];
                $params = ['id' => $id, 'tracking' => $vp['tracking']];
                $where = "id = :id AND tracking = :tracking AND status IN ('neu', 'versendet')";
                if (!$this->db->fetchValue("SELECT id FROM versandpakete WHERE $where", $params)) {
                    $this->save($lock, $state);
                    continue;
                }
                // Reserve before I/O. A crash or rate limit closes this slot for the entire key.
                $state['blocked'] = true;
                $this->save($lock, $state);
                $status = $module->GetShipmentStatus($vp['tracking']);
                $state['blocked'] = $module->trackingClient()->isSuspended();
                $state['next'] = microtime(true) + 5;
                $this->save($lock, $state);
                if ($status === ShipmentStatus::Delivered) {
                    $this->db->perform("UPDATE versandpakete SET status = 'abgeschlossen' WHERE $where", $params);
                } elseif ($status === ShipmentStatus::EnRoute) {
                    $this->db->perform("UPDATE versandpakete SET status = 'versendet' WHERE $where AND status = 'neu'", $params);
                }
                $issues->record($id, $vp['tracking'], $module->trackingClient()->lastIssue());
            }
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:name)', $lock);
        }
    }

    private function save(array $lock, array $state): void
    {
        $this->db->perform(
            'INSERT INTO konfiguration (name, wert, adresse, firma) VALUES (:name, :value, 0, 0)
             ON DUPLICATE KEY UPDATE wert = VALUES(wert)',
            $lock + ['value' => json_encode($state, JSON_THROW_ON_ERROR)]
        );
    }
}
