<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Xentral\Components\Database\Database;

final class Access
{
    private array $rights = [];
    private ?array $projects = null;
    private int $user = 0;
    private int $employee = 0;

    // A background import has no session. It can check opt-ins, never open a record.
    public function __construct(private readonly Database $db, private readonly ?object $app)
    {
        if ($app !== null) {
            $id = (int)$app->User->GetID();
            $user = $db->fetchRow('SELECT id, adresse FROM user WHERE id = :id AND activ = 1', ['id' => $id]);
            $this->user = (int)($user['id'] ?? 0);
            $this->employee = (int)($user['adresse'] ?? 0);
        }
    }

    public function userId(): int
    {
        return $this->user;
    }

    public function employeeId(): int
    {
        return $this->employee;
    }

    public function can(string $module, string $action): bool
    {
        if ($this->user <= 0) {
            return false;
        }
        if ($module === 'kommunikation' && $action === 'remind'
            && is_file(dirname(__DIR__, 3) . '/www/pages/wiedervorlage.php')
            && !$this->can('wiedervorlage', 'list')) {
            return false;
        }
        return $this->rights[$module][$action] ??= (bool)$this->app->erp->RechteVorhanden($module, $action);
    }

    public function requireDesk(string $action = 'list'): void
    {
        if (!$this->can('kommunikation', 'list') || !$this->can('kommunikation', $action)
            || !$this->can('adresse', 'list') || !$this->can('adresse', 'brief')) {
            throw new DomainException('Keine Berechtigung für diese Aktion.');
        }
    }

    public function onlyEmployeeProjects(): bool
    {
        return (bool)$this->app->erp->Firmendaten('onlyemployeeprojects');
    }

    // Intersect valid roles with ERPApi::UserProjektRecht. Its bis <= CURDATE()
    // must not grant an expired role or let us use a grant the core rejects.
    // Some legacy tables store foreign keys as strings. Never coerce malformed values to zero.
    private function projects(): array
    {
        if ($this->projects !== null) {
            return $this->projects;
        }
        if ($this->user <= 0) {
            return [];
        }
        if ($this->app->User->GetType() === 'admin') {
            return $this->projects = ['*'];
        }
        $roles = $this->employee > 0 ? $this->db->fetchCol(
            "SELECT DISTINCT parameter FROM adresse_rolle WHERE adresse = :employee AND objekt = 'projekt'
             AND (von IS NULL OR von <= CURDATE()) AND (bis IS NULL OR bis = '0000-00-00' OR bis = CURDATE())"
            . ($this->onlyEmployeeProjects() ? " AND subjekt = 'Mitarbeiter'" : ''),
            ['employee' => $this->employee]
        ) : [];
        $ids = $this->db->fetchCol('SELECT id FROM projekt WHERE oeffentlich = 1');
        foreach ($roles as $role) {
            if ($role === '' || (string)$role === '0') {
                return $this->projects = ['*'];
            }
            if ((string)(int)$role === (string)$role && (int)$role > 0) {
                $ids[] = (int)$role;
            }
        }
        return $this->projects = array_unique(array_map('intval', $ids));
    }

    public function projectSql(string $column): string
    {
        if (!preg_match('/^[a-z_]+(?:\.[a-z_]+)?$/D', $column)) {
            throw new \InvalidArgumentException('Invalid project column');
        }
        $ids = $this->projects();
        if ($ids === ['*']) {
            return '1';
        }
        return $ids ? "CAST($column AS CHAR) IN ('" . implode("','", $ids) . "')" : '0';
    }

    public function project(int $id): bool
    {
        return $this->projects() === ['*'] || in_array($id, $this->projects(), true);
    }

    public function address(int $id): bool
    {
        return $id > 0 && $this->can('adresse', 'list') && $this->can('adresse', 'brief')
            && (bool)$this->db->fetchValue(
                'SELECT 1 FROM adresse a WHERE a.id = :id AND a.geloescht = 0 AND ' . $this->projectSql('a.projekt'),
                ['id' => $id]
            );
    }

    public function requireAddress(int $id): void
    {
        if (!$this->address($id)) {
            throw new DomainException('Adresse nicht verfügbar.');
        }
    }

    public function requireJob(int $address, string $job): void
    {
        $this->requireAddress($address);
        if ($job !== '' && !(new Customers($this->db, $this))->validJob($address, $job)) {
            throw new DomainException('Vorgang nicht verfügbar.');
        }
    }

    public static function install(Database $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS kommunikation_consent (
            address_id INT NOT NULL,
            channel VARCHAR(8) NOT NULL,
            contact_hash CHAR(64) NOT NULL,
            enabled TINYINT NOT NULL,
            changed_by INT NOT NULL,
            changed_at DATETIME NOT NULL,
            PRIMARY KEY (address_id, channel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function contact(int $id, bool $lock = false): array
    {
        $row = $this->db->fetchRow(
            'SELECT telefon, mobil, land, email FROM adresse WHERE id = :id AND geloescht = 0'
            . ($lock ? ' FOR UPDATE' : ''), ['id' => $id]
        );
        if (!$row) {
            return [];
        }
        $numbers = trim((string)$row['telefon']) . "\n" . trim((string)$row['mobil']);
        $phone = trim($numbers) === '' ? '' : hash('sha256', $row['land'] . "\n" . $numbers);
        $email = strtolower(trim((string)$row['email']));
        return ['phone' => $phone, 'wa' => $phone, 'mail' => $email === '' ? '' : hash('sha256', $email)];
    }

    public function allowed(string $channel, int $address): bool
    {
        $hash = $this->contact($address)[$channel] ?? '';
        return $hash !== '' && (bool)$this->db->fetchValue(
            'SELECT 1 FROM kommunikation_consent WHERE address_id = :address AND channel = :channel
             AND enabled = 1 AND contact_hash = :hash', compact('address', 'channel', 'hash')
        );
    }

    private function state(int $address, array $contact): array
    {
        $rows = $this->db->fetchAll(
            'SELECT channel, contact_hash, enabled FROM kommunikation_consent WHERE address_id = :address ORDER BY channel',
            ['address' => $address]
        );
        $flags = ['phone' => false, 'mail' => false, 'wa' => false];
        foreach ($rows as $row) {
            $key = $row['channel'];
            $flags[$key] = $row['enabled'] && !empty($contact[$key]) && $contact[$key] === $row['contact_hash'];
        }
        $flags['version'] = hash('sha256', serialize([$address, $contact, $rows]));
        return $flags;
    }

    public function permissions(int $address): array
    {
        $this->requireAddress($address);
        return $this->state($address, $this->contact($address));
    }

    public function consent(int $address, array $input): void
    {
        $this->requireDesk('consent');
        $this->db->beginTransaction();
        try {
            $contact = $this->contact($address, true);
            $this->requireAddress($address);
            $previous = $this->state($address, $contact);
            if (($input['version'] ?? null) !== $previous['version']) {
                throw new DomainException('Kontakt wurde geändert. Bitte öffne die Akte erneut.');
            }
            foreach ($contact as $channel => $hash) {
                $enabled = $input[$channel] ?? null;
                if (!is_bool($enabled) || ($enabled && !$hash)) {
                    throw new DomainException('Bitte die Kontaktdaten prüfen.');
                }
                if ($previous[$channel] === $enabled) {
                    continue;
                }
                $this->db->perform(
                    'INSERT INTO kommunikation_consent (address_id, channel, contact_hash, enabled, changed_by, changed_at)
                     VALUES (:address, :channel, :hash, :enabled, :user, NOW())
                     ON DUPLICATE KEY UPDATE contact_hash = VALUES(contact_hash), enabled = VALUES(enabled),
                     changed_by = VALUES(changed_by), changed_at = NOW()',
                    compact('address', 'channel', 'hash') + ['user' => $this->user, 'enabled' => (int)$enabled]
                );
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
