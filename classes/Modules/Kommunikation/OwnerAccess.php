<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Xentral\Components\Database\Database;

// Read-only adapter for Access. Never change the current OpenXE session or
// return a second user's Access object to a caller.
final class OwnerAccess
{
    private function __construct(
        private readonly Database $db,
        private readonly int $user,
        private readonly string $type,
        private readonly ?Access $sender
    ) {
    }

    private function access(): Access
    {
        return new Access($this->db, (object)['User' => $this, 'erp' => $this]);
    }

    public function GetID(): int
    {
        return $this->user;
    }

    public function GetType(): string
    {
        return $this->type;
    }

    public function Firmendaten(string $field): bool
    {
        return $field === 'onlyemployeeprojects' && ($this->sender?->onlyEmployeeProjects()
            ?? (bool)$this->db->fetchValue("SELECT MAX(CAST(wert AS UNSIGNED)) FROM firmendaten_werte
                                           WHERE name = 'onlyemployeeprojects'"));
    }

    // ERPApi::RechteVorhanden is session-bound. Reuse its module/action gate
    // through the sender and check the recipient's own grants independently.
    public function RechteVorhanden(string $module, string $action): bool
    {
        if ($this->sender !== null) {
            if (!$this->sender->can($module, $action)) {
                return false;
            }
        } elseif (!in_array($module, ['adresse', 'kommunikation'], true)
            || !is_file(dirname(__DIR__, 3) . "/www/pages/$module.php")
            || $this->db->fetchValue(
                'SELECT 1 WHERE EXISTS (SELECT 1 FROM module_status WHERE module = :module AND active = 0)
                 OR (EXISTS (SELECT 1 FROM module_action WHERE module = :module)
                 AND NOT EXISTS (SELECT 1 FROM module_action WHERE module = :module AND action = :action))',
                compact('module', 'action')
            )) {
            return false;
        }
        return $this->type === 'admin' || (bool)$this->db->fetchValue(
            'SELECT 1 FROM userrights WHERE user = :user AND module = :module AND action = :action AND permission = 1',
            ['user' => $this->user, 'module' => $module, 'action' => $action]
        );
    }

    private static function owner(Database $db, int $userId): Access
    {
        $type = $db->fetchValue('SELECT type FROM user WHERE id = :id AND activ = 1', ['id' => $userId]);
        return (new self($db, $userId, (string)$type, null))->access();
    }

    public static function requireMail(Database $db, int $userId, ?int $address): void
    {
        $access = self::owner($db, $userId);
        $access->requireDesk('mail');
        if ($address !== null) {
            $access->requireAddress($address);
            if (!$access->allowed('mail', $address)) {
                throw new DomainException('Keine Mailfreigabe.');
            }
        }
    }

    public static function canPromote(Database $db, int $userId, int $address): bool
    {
        return MailCustomer::promotable($db, self::owner($db, $userId), $address);
    }

    public static function requirePhone(Database $db, int $userId, ?int $address = null): void
    {
        $access = self::owner($db, $userId);
        $access->requireDesk('phone');
        if ($address !== null) {
            $access->requireAddress($address);
        }
    }

    public static function requireReminder(Database $db, Access $sender, int $owner, int $address, string $job): void
    {
        $projects = $sender->projectSql('a.projekt');
        $users = $db->fetchAll(
            "SELECT u.id, u.type FROM user u JOIN adresse a ON a.id = u.adresse
             WHERE a.id = :owner AND a.geloescht = 0 AND a.mitarbeiternummer <> '' AND ($projects)
               AND u.activ = 1 FOR UPDATE",
            ['owner' => $owner]
        );
        foreach ($users as $user) {
            $id = (int)$user['id'];
            $recipient = $id === $sender->userId()
                ? $sender
                : (new self($db, $id, (string)$user['type'], $sender))->access();
            if ($recipient->employeeId() !== $owner) {
                continue;
            }
            try {
                $recipient->requireDesk('remind');
                $recipient->requireJob($address, $job);
                return;
            } catch (DomainException $e) {
                // Multiple accounts can share one employee address.
            }
        }
        throw new DomainException('Bitte einen aktiven Mitarbeiter mit Zugriff auf Rückruf, Kunde und Vorgang wählen.');
    }
}
