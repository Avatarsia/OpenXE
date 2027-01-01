<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;

final class RepairMobileImageService
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private RepairImageExchangeService $images;

    public function __construct(private readonly Database $db, RepairConfigService $config, ?string $dmsRoot = null)
    {
        $this->images = new RepairImageExchangeService($db, $config, $dmsRoot);
    }

    public function upload(int $ticketId, array $file, ?string $caption, ?string $uuid): array
    {
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new \InvalidArgumentException('IMAGE_UPLOAD_INVALID');
        }
        $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('IMAGE_SIZE_INVALID');
        }
        return $this->store($ticketId, (string)$file['name'], $bytes, $caption, $uuid);
    }

    public function store(int $ticketId, string $name, string $bytes, ?string $caption, ?string $uuid): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('IMAGE_SIZE_INVALID');
        }
        // The shared import also accepts videos; the mobile image list does not.
        if (@getimagesizefromstring($bytes) === false) {
            throw new \InvalidArgumentException('IMAGE_TYPE_INVALID');
        }
        $hash = hash('sha256', $bytes);
        // Older clients omit the request UUID. Identical uploads already share a DMS file.
        $key = substr(hash('sha256', $ticketId . ':' . ($uuid ?? $hash)), 0, 32);
        $origin = 'openxe:' . vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($key, 4)) . ':' . $ticketId . ':0';
        $image = ['origin_id' => $origin, 'sha256' => $hash, 'file_name' => $name];
        $this->images->import($ticketId, $image, $bytes, function (int $fileId) use ($ticketId, $origin, $caption): void {
            $this->db->perform('INSERT INTO repair_mobile_image (ticket_id,file_id,origin_id,caption)
                VALUES (:t,:f,:o,:c) ON DUPLICATE KEY UPDATE file_id=VALUES(file_id)',
                ['t' => $ticketId, 'f' => $fileId, 'o' => $origin, 'c' => $caption]);
            $this->db->perform('INSERT INTO repair_exchange_pending (ticket_id) VALUES (:t)
                ON DUPLICATE KEY UPDATE next_retry_at=UTC_TIMESTAMP(), generation=generation+1', ['t' => $ticketId]);
        });
        $row = $this->db->fetchRow('SELECT m.file_id,m.caption,e.uploaded_at_utc FROM repair_media_exchange e
            JOIN repair_mobile_image m ON m.ticket_id=e.ticket_id AND m.file_id=e.file_id
            WHERE e.ticket_id=:t AND e.origin_id=:o', ['t' => $ticketId, 'o' => $origin]);
        return $this->payload($row);
    }

    public function merge(int $ticketId, array $wpImages): array
    {
        $byHash = [];
        foreach ($wpImages as $index => $image) {
            if (isset($image['sha256'])) {
                $byHash[$image['sha256']][] = $index;
            }
        }
        $rows = $this->db->fetchAll('SELECT m.file_id,m.caption,e.sha256,e.uploaded_at_utc FROM repair_mobile_image m
            JOIN repair_media_exchange e ON e.ticket_id=m.ticket_id AND e.origin_id=m.origin_id
            JOIN datei d ON d.id=m.file_id AND d.geloescht=0
            WHERE m.ticket_id=:t ORDER BY m.file_id', ['t' => $ticketId]);
        foreach ($rows as $row) {
            if (!isset($byHash[$row['sha256']])) {
                $wpImages[] = $this->payload($row);
            } elseif ($row['caption'] !== null) {
                foreach ($byHash[$row['sha256']] as $index) {
                    $wpImages[$index]['caption'] = $row['caption'];
                }
            }
        }
        return $wpImages;
    }

    public function download(int $ticketId, int $fileId): void
    {
        $row = $this->db->fetchRow('SELECT e.version_id,e.sha256 FROM repair_mobile_image m
            JOIN repair_media_exchange e ON e.ticket_id=m.ticket_id AND e.origin_id=m.origin_id
            WHERE m.ticket_id=:t AND m.file_id=:f', ['t' => $ticketId, 'f' => $fileId]);
        if (!$row) {
            throw new \RuntimeException('IMAGE_NOT_FOUND');
        }
        $image = $this->images->mobileContent($ticketId, $fileId, (int)$row['version_id'], $row['sha256']);
        header('Content-Type: ' . $image['mime_type']);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($image['content']));
        echo $image['content'];
    }

    private function payload(array $row): array
    {
        $id = (int)$row['file_id'];
        $url = 'repair/image?file_id=' . $id;
        return ['id' => -$id, 'url' => $url, 'thumb_url' => $url, 'uploaded_at' => $row['uploaded_at_utc'], 'caption' => $row['caption']];
    }
}
