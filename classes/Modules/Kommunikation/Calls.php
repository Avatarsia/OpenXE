<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;
use Xentral\Components\Database\Database;

final class Calls
{
    private const RETENTION = 900;
    private const ACTIVE_USER = 'JOIN user u ON u.id = d.user_id AND u.activ = 1 AND u.adresse = d.employee_id';

    public function __construct(private readonly Database $db, private readonly Access $access)
    {
    }

    public static function install(Database $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS kommunikation_call_device (
            device CHAR(32) PRIMARY KEY,
            user_id INT NOT NULL,
            employee_id INT NOT NULL,
            KEY owner_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS kommunikation_call (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            device CHAR(32) NOT NULL,
            event_id CHAR(32) NOT NULL,
            occurred_at BIGINT NOT NULL,
            address_id INT NULL,
            caller CHAR(64) NULL,
            UNIQUE KEY device_event (device, event_id),
            KEY expiry (occurred_at),
            FOREIGN KEY (device) REFERENCES kommunikation_call_device (device) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function provision(int $userId): array
    {
        OwnerAccess::requirePhone($this->db, $userId);
        $device = bin2hex(random_bytes(16));
        $secret = bin2hex(CallRequest::deviceKey($device));
        if ($userId < 1 || $this->db->fetchAffected(
            'INSERT INTO kommunikation_call_device (device, user_id, employee_id)
             SELECT :device, id, adresse FROM user WHERE id = :user AND activ = 1',
            ['device' => $device, 'user' => $userId]
        ) !== 1) {
            throw new DomainException('Kein aktiver OpenXE-Benutzer mit dieser ID.');
        }

        return ['device' => $device, 'secret' => $secret];
    }

    public function revoke(string $device): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $device) || $this->db->fetchAffected(
            'DELETE FROM kommunikation_call_device WHERE device = :device',
            ['device' => $device]
        ) !== 1) {
            throw new DomainException('Geraet nicht gefunden.');
        }
    }

    public function purge(): int
    {
        return $this->db->fetchAffected(
            'DELETE FROM kommunikation_call WHERE occurred_at <= :cutoff',
            ['cutoff' => time() - self::RETENTION]
        );
    }

    public function receive(string $device, string $signature, string $body): void
    {
        $data = CallRequest::verify($device, $signature, $body, time());
        $this->purge();
        $this->db->beginTransaction();
        try {
            // Serialize retries with revocation and check that the user binding still holds.
            $user = (int)$this->db->fetchValue(
                'SELECT d.user_id FROM kommunikation_call_device d ' . self::ACTIVE_USER . '
                 WHERE d.device = :device FOR UPDATE',
                ['device' => $device]
            );
            if (!$user) {
                throw new DomainException('Geraet nicht aktiv.');
            }
            OwnerAccess::requirePhone($this->db, $user);
            $ids = ['device' => $device, 'event' => $data['event']];
            if (!$this->db->fetchValue(
                'SELECT id FROM kommunikation_call WHERE device = :device AND event_id = :event',
                $ids
            )) {
                $this->matchIncoming($user, $ids, $data['caller'], $data['at']);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function matchIncoming(int $user, array $ids, string $caller, int $at): void
    {
        $key = CallRequest::deviceKey($ids['device']);
        $contacts = $this->db->yieldAll(
            "SELECT a.id, a.land, a.telefon, a.mobil FROM kommunikation_consent p
             JOIN adresse a ON a.id = p.address_id
             WHERE p.channel = 'phone' AND p.enabled = 1 AND a.geloescht = 0"
        );
        foreach ($contacts as $row) {
            $number = CallRequest::match($row, $key, $ids['event'], $caller);
            if ($number === null) {
                continue;
            }
            $address = (int)$row['id'];
            if ($this->unambiguous($address, $number) && $this->access->allowed('phone', $address)) {
                try {
                    OwnerAccess::requirePhone($this->db, $user, $address);
                } catch (DomainException $e) {
                    // Out-of-scope numbers are indistinguishable from unknown callers on the device.
                    return;
                }
                $this->db->perform(
                    'INSERT INTO kommunikation_call (device, event_id, occurred_at, address_id, caller)
                     VALUES (:device, :event, :at, :address, :caller)',
                    $ids + ['at' => $at, 'address' => $address, 'caller' => $caller]
                );
            }

            return;
        }
    }

    private function unambiguous(int $address, string $number): bool
    {
        // Include hidden projects and contacts without consent. Only a yes/no result leaves SQL.
        $digits = substr($number, 1);
        $forms = [$digits, '00' . $digits];
        if (str_starts_with($number, '+49')) {
            $national = '0' . substr($digits, 2);
            array_push($forms, $national, '49' . $national, '0049' . $national);
        }
        $hashes = array_map(static fn(string $form): string => hash('sha256', $form), $forms);

        return !$this->db->fetchValue(
            "SELECT 1 FROM adresse WHERE id <> :address AND geloescht = 0
             AND (SHA2(REGEXP_REPLACE(telefon, '[^0-9]', ''), 256) IN (:hashes)
               OR SHA2(REGEXP_REPLACE(mobil, '[^0-9]', ''), 256) IN (:hashes)) LIMIT 1",
            ['address' => $address, 'hashes' => $hashes]
        );
    }

    public function tasks(int $maxAge = self::RETENTION): array
    {
        $tasks = [];
        foreach ($this->visible(null, $maxAge) as $row) {
            $at = (new DateTimeImmutable('@' . $row['occurred_at']))->setTimezone(new DateTimeZone('Europe/Berlin'));
            $tasks[] = [
                'id' => 'call:' . $row['id'], 'type' => 'call', 'address' => (int)$row['address_id'],
                'name' => $row['name'], 'at' => $at->format('Y-m-d H:i:s'), 'job' => '',
                'text' => 'Eingehender Mobilfunkanruf', 'urgent' => true,
            ];
        }

        return $tasks;
    }

    private function visible(?int $id = null, int $maxAge = self::RETENTION): array
    {
        $user = $this->access->userId();
        if ($user < 1 || !$this->access->can('kommunikation', 'list') || !$this->access->can('kommunikation', 'phone')
            || !$this->access->can('adresse', 'list') || !$this->access->can('adresse', 'brief')) {
            return [];
        }
        $projects = $this->access->projectSql('a.projekt');
        $params = ['user' => $user, 'cutoff' => time() - min($maxAge, self::RETENTION)];
        if ($id !== null) {
            $params['id'] = $id;
        }
        $events = $this->db->fetchAll(
            'SELECT c.id, c.address_id, c.occurred_at, c.device, c.event_id, c.caller
             FROM kommunikation_call c JOIN kommunikation_call_device d ON d.device = c.device '
            . self::ACTIVE_USER . " JOIN adresse a ON a.id = c.address_id
             WHERE d.user_id = :user AND c.occurred_at > :cutoff AND a.geloescht = 0 AND ($projects)"
            . ($id === null ? ' ORDER BY c.occurred_at DESC, c.id DESC' : ' AND c.id = :id'),
            $params
        );
        $visible = [];
        foreach ($events as $event) {
            $address = (int)$event['address_id'];
            if (!$this->access->address($address) || !$this->access->allowed('phone', $address)) {
                continue;
            }
            $row = $this->db->fetchRow(
                "SELECT a.name, a.land, a.telefon, a.mobil FROM adresse a
                 WHERE a.id = :address AND a.geloescht = 0 AND ($projects)",
                ['address' => $address]
            );
            if ($row) {
                $key = CallRequest::deviceKey($event['device']);
                $number = CallRequest::match($row, $key, $event['event_id'], $event['caller']);
                if ($number !== null && $this->unambiguous($address, $number)) {
                    $visible[] = $event + ['name' => $row['name']];
                }
            }
        }

        return $visible;
    }

    public function close(int $id, int $address): void
    {
        // Keep only the retry marker. A replay must never reopen a closed card.
        if ($id < 1 || $address < 1 || (int)($this->visible($id)[0]['address_id'] ?? 0) !== $address
            || $this->db->fetchAffected(
                'UPDATE kommunikation_call SET address_id = NULL, caller = NULL
                 WHERE id = :id AND address_id = :address AND occurred_at > :cutoff
                 AND device IN (SELECT d.device FROM kommunikation_call_device d '
                . self::ACTIVE_USER . " WHERE d.user_id = :user)
                 AND EXISTS (SELECT 1 FROM kommunikation_consent
                             WHERE address_id = :address AND channel = 'phone' AND enabled = 1)",
                ['id' => $id, 'address' => $address, 'user' => $this->access->userId(), 'cutoff' => time() - self::RETENTION]
            ) !== 1) {
            throw new DomainException('Diese Anrufkarte ist nicht mehr verfuegbar.');
        }
    }
}
