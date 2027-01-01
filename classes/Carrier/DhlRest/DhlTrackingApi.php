<?php

// SPDX-License-Identifier: LicenseRef-EGPL-3.1

namespace Xentral\Carrier\DhlRest;

use RuntimeException;
use Xentral\Modules\ShippingMethod\Model\ShipmentStatus;

class DhlTrackingApi
{
    private const URL = 'https://api-eu.dhl.com/track/shipments';
    private bool $suspended = false;
    private ?string $issue = null;

    public function lastIssue(): ?string
    {
        return $this->issue;
    }

    public function __construct(private readonly string $apiKey)
    {
    }

    public function quotaId(): string
    {
        return hash('sha256', $this->apiKey);
    }

    public function isSuspended(): bool
    {
        return $this->suspended;
    }

    public function getStatus(string $tracking): ?ShipmentStatus
    {
        $this->issue = 'request';
        if ($this->suspended) {
            return null;
        }

        $query = http_build_query(['trackingNumber' => $tracking, 'service' => 'parcel-de']);
        $ch = curl_init(self::URL . '?' . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['DHL-API-Key: ' . $this->apiKey, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $this->suspended = in_array($httpCode, [401, 403, 429], true);
        if ($body === false) {
            throw new RuntimeException('cURL error ' . curl_errno($ch));
        }
        if ($httpCode === 404) {
            $this->issue = 'pending';
            return null;
        }
        if ($httpCode !== 200) {
            $this->issue = match ($httpCode) {
                401, 403 => 'access',
                429 => 'limit',
                default => 'request',
            };
            throw new RuntimeException('HTTP ' . $httpCode);
        }

        $response = json_decode($body, true);
        if (!is_array($response['shipments'] ?? null)) {
            throw new RuntimeException('Invalid shipment tracking response');
        }

        $matches = array_values(array_filter($response['shipments'], static function ($shipment) use ($tracking) {
            return ($shipment['id'] ?? null) === $tracking;
        }));
        if (count($matches) !== 1) {
            $this->issue = !$response['shipments'] ? 'pending' : 'ambiguous';
            return null;
        }
        if (($matches[0]['returnFlag'] ?? false) !== false) {
            $this->issue = $matches[0]['returnFlag'] === true ? 'return' : 'ambiguous';
            return null;
        }

        $code = $matches[0]['status']['statusCode'] ?? null;
        $status = match ($code) {
            'pre-transit' => ShipmentStatus::Announced,
            'transit', 'out-for-delivery' => ShipmentStatus::EnRoute,
            'delivered' => ShipmentStatus::Delivered,
            default => null,
        };
        $this->issue = $status !== null ? null : match ($code) {
            'failure' => 'failure',
            null => 'request',
            default => 'unknown',
        };
        return $status;
    }
}
