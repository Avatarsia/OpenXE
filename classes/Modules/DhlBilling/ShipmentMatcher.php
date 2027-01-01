<?php

namespace Xentral\Modules\DhlBilling;

use Xentral\Carrier\DhlRest\DhlTrackingIssues;
use Xentral\Components\Database\Database;

final class ShipmentMatcher
{
    public function __construct(private Database $db)
    {
    }

    public function match(array $rows): array
    {
        $groups = [];
        $numbers = [];
        $hasAmounts = false;
        foreach ($rows as $row) {
            $hasAmounts = $hasAmounts || $row['amountCents'] !== null;
            $tracking = strtoupper(trim($row['tracking']));
            if ($tracking === '') {
                $groups[] = [$row];
                continue;
            }
            $row['tracking'] = $tracking;
            $numbers[$tracking] = $tracking;
            $groups['#' . $tracking][] = $row;
        }

        $packages = $this->findPackages(array_values($numbers));
        $result = [];
        foreach ($groups as $lines) {
            $shipment = $this->aggregate($lines, $hasAmounts);
            $tracking = $shipment['tracking'];
            $matches = $packages[$tracking] ?? [];
            if (trim($tracking) === '') {
                $shipment['issues'][] = 'Sendungsnummer fehlt';
            } elseif (!$matches) {
                $shipment['issues'][] = 'Sendungsnummer unbekannt';
            } elseif (count($matches) > 1) {
                $shipment['issues'][] = 'Mehrere Pakete zur Sendungsnummer';
            } else {
                $package = reset($matches);
                $shipment['packageId'] = (int)$package['id'];
                $shipment['deliveries'] = $package['deliveries'];
                $shipment['orders'] = $package['orders'];
                if ($package['status'] === 'storniert') {
                    $shipment['issues'][] = 'Paket storniert';
                }
                if (!$shipment['deliveries']) {
                    $shipment['issues'][] = 'Lieferschein fehlt';
                } elseif ($package['missingOrder']) {
                    $shipment['issues'][] = 'Auftrag fehlt';
                }
                $shipment['localGrams'] = $this->grams($package['gewicht']);
                if ($shipment['localGrams'] === null && $shipment['weightGrams'] !== null) {
                    $shipment['issues'][] = 'Paketgewicht in OpenXE fehlt';
                } elseif ($shipment['weightGrams'] !== null && $shipment['weightGrams'] !== $shipment['localGrams']) {
                    $shipment['issues'][] = 'Gewicht weicht ab';
                }
            }
            $result[] = $shipment;
        }

        return $result;
    }

    private function aggregate(array $lines, bool $hasAmounts): array
    {
        $issues = [];
        if (count($lines) > 1 && count(array_unique(array_map('serialize', $lines))) < count($lines)) {
            $issues[] = 'Identische Position mehrfach berechnet';
        }
        $weights = array_unique(array_filter(array_column($lines, 'weightGrams'), static fn($g) => $g > 0));
        $products = array_unique(array_filter(array_column($lines, 'product'), 'strlen'));
        $services = array_unique(array_filter(array_column($lines, 'service'), 'strlen'));
        if (!$weights && ($products || !$services)) {
            $issues[] = 'DHL-Gewicht fehlt';
        } elseif (count($weights) > 1) {
            $issues[] = 'Unterschiedliche DHL-Gewichte';
        }
        $amounts = array_column($lines, 'amountCents');
        $missingAmount = in_array(null, $amounts, true);
        if ($hasAmounts && $missingAmount) {
            $issues[] = 'Betrag fehlt';
        }

        return [
            'tracking' => trim($lines[0]['tracking']),
            'product' => implode(', ', $products),
            'service' => implode(', ', $services),
            'weightGrams' => count($weights) === 1 ? reset($weights) : null,
            'amountCents' => $missingAmount ? null : array_sum($amounts),
            'packageId' => null,
            'deliveries' => [],
            'orders' => [],
            'localGrams' => null,
            'issues' => $issues,
        ];
    }

    private function grams(?string $kg): ?int
    {
        $kg = str_replace(',', '.', trim((string)$kg));
        if (!preg_match('/^[0-9]+(?:[.][0-9]+)?$/D', $kg)) {
            return null;
        }
        $grams = (int)round((float)$kg * 1000);
        return $grams > 0 ? $grams : null;
    }

    private function findPackages(array $numbers): array
    {
        $packages = [];
        foreach (array_chunk($numbers, 500) as $batch) {
            $rows = $this->db->fetchAll(
                'SELECT v.id, UPPER(TRIM(v.tracking)) AS tracking, v.gewicht, v.status
                 FROM versandpakete v WHERE UPPER(TRIM(v.tracking)) IN (:numbers)
                   AND EXISTS (SELECT 1 FROM versandarten va WHERE va.type = v.versandart AND va.modul IN (:modules))',
                ['numbers' => $batch, 'modules' => DhlTrackingIssues::MODULES]
            );
            $numbersById = [];
            foreach ($rows as $row) {
                $numbersById[$row['id']] = $row['tracking'];
                $packages[$row['tracking']][$row['id']] = $row + [
                    'deliveries' => [], 'orders' => [], 'missingOrder' => false,
                ];
            }
            if (!$numbersById) {
                continue;
            }

            $documents = $this->db->fetchAll(
                'SELECT p.package_id, l.id AS delivery_id, l.belegnr AS delivery_number,
                        a.id AS order_id, a.belegnr AS order_number
                 FROM (
                     SELECT id AS package_id, lieferschein_ohne_pos AS delivery_id
                     FROM versandpakete WHERE id IN (:ids)
                     UNION
                     SELECT vlp.versandpaket, lp.lieferschein
                     FROM versandpaket_lieferschein_position vlp
                     JOIN lieferschein_position lp ON lp.id = vlp.lieferschein_position
                     WHERE vlp.versandpaket IN (:ids)
                 ) p
                 JOIN lieferschein l ON l.id = p.delivery_id
                 LEFT JOIN auftrag a ON a.id = l.auftragid
                 ORDER BY l.id',
                ['ids' => array_keys($numbersById)]
            );
            foreach ($documents as $doc) {
                $id = $doc['package_id'];
                $tracking = $numbersById[$id];
                $packages[$tracking][$id]['deliveries'][$doc['delivery_id']] = (string)$doc['delivery_number'];
                if ($doc['order_id']) {
                    $packages[$tracking][$id]['orders'][$doc['order_id']] = (string)$doc['order_number'];
                } else {
                    $packages[$tracking][$id]['missingOrder'] = true;
                }
            }
        }

        return $packages;
    }
}
