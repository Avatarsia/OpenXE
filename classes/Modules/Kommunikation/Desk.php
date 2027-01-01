<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Xentral\Components\Database\Database;

final class Desk
{
    public const ACTIONS = ['list', 'write', 'remind', 'mail', 'phone', 'consent'];
    private Customers $customers;
    private Crm $crm;
    private Mail $mail;
    private ?MailCustomer $mailCustomer;
    private Calls $calls;

    public function __construct(private readonly Database $db, private readonly Access $access, ?object $app = null)
    {
        $this->customers = new Customers($db, $access);
        $this->crm = new Crm($db, $access);
        $this->mailCustomer = $app ? new MailCustomer($db, $access, $app) : null;
        $this->mail = new Mail($db, $access, $this->mailCustomer);
        $this->calls = new Calls($db, $access);
    }

    public function dispatch(array $input): array
    {
        $op = $input['op'] ?? '';
        $this->access->requireDesk(match ($op) {
            'day', 'search', 'record' => 'list',
            'save' => 'write',
            'consent' => 'consent',
            'postpone', 'complete' => 'remind',
            'assign', 'answer', 'mailPage', 'mailPreview', 'mailLabel', 'mailTake', 'mailCustomer' => 'mail',
            'poll', 'dismiss' => 'phone',
            default => throw new DomainException('Unbekannte Aktion.'),
        });
        if ($op === 'day') {
            return $this->day();
        }
        if ($op === 'poll') {
            return $this->poll();
        }
        if ($op === 'mailCustomer') {
            return $this->mailCustomer?->confirm($input) ?? throw new DomainException('Kundenanlage nicht verfügbar.');
        }
        if (in_array($op, ['mailPage', 'mailPreview', 'mailLabel', 'mailTake'], true)) {
            return (new Mailbox($this->db, $this->access))->dispatch($input);
        }
        if ($op === 'search') {
            $query = $input['query'] ?? null;
            if (!is_string($query) || strlen($query) > 400) {
                throw new DomainException('Bitte den Suchbegriff prüfen.');
            }
            return $this->customers->search($query);
        }
        $address = $input['address'] ?? null;
        if (!is_int($address) || $address < 1) {
            throw new DomainException('Bitte eine Adresse auswählen.');
        }
        $this->access->requireAddress($address);
        switch ($op) {
            case 'record':
                return $this->record($address);
            case 'save':
                return $this->save($address, $input);
            case 'consent':
                $this->access->consent($address, $input);
                break;
            case 'complete':
                $this->crm->complete($input);
                break;
            case 'postpone':
                $this->crm->postpone($input);
                break;
            case 'assign':
                $this->mail->assign($input);
                break;
            case 'answer':
                $this->mail->answer($input);
                break;
            case 'dismiss':
                if (!is_int($input['id'] ?? null)) {
                    throw new DomainException('Ungültiger Anruf.');
                }
                $this->calls->close($input['id'], $address);
                break;
        }
        return [];
    }

    private function day(): array
    {
        $rights = [];
        foreach (array_slice(self::ACTIONS, 1) as $action) {
            $rights[$action] = $this->access->can('kommunikation', $action);
        }
        $rights['createAddress'] = $rights['mail'] && $this->access->can('adresse', 'create');
        $tasks = array_merge($this->calls->tasks(), $this->crm->tasks(), $this->mail->tasks());
        usort($tasks, static function ($a, $b) {
            $rank = static fn ($v) => [$v['type'] !== 'call', empty($v['urgent']), $v['at'], $v['id']];
            return $rank($a) <=> $rank($b);
        });
        return [
            'tasks' => $tasks, 'owners' => $this->crm->owners(), 'employee' => $this->access->employeeId(),
            'rights' => $rights, 'now' => self::now()->format('Y-m-d H:i:s'),
        ];
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    }

    private function poll(): array
    {
        $cards = [];
        foreach ($this->calls->tasks(90) as $call) {
            $jobs = $this->customers->jobs($call['address']);
            $call['context'] = implode(' · ', array_slice(array_column($jobs, 'title'), 0, 3));
            $cards[] = $call;
        }
        return $cards;
    }

    private function record(int $address): array
    {
        $history = array_merge(
            $this->customers->history($address),
            $this->crm->history($address),
            $this->mail->history($address)
        );
        usort($history, static fn ($a, $b) => strcmp($b['at'], $a['at']));
        return [
            'customer' => $this->customers->customer($address),
            'jobs' => $this->customers->jobs($address),
            'allowed' => $this->access->permissions($address),
            'history' => $history,
        ];
    }

    private function save(int $address, array $input): array
    {
        if (($input['channel'] ?? '') === 'wa' && !$this->access->allowed('wa', $address)) {
            throw new DomainException('WhatsApp ist für diese Adresse nicht freigegeben.');
        }
        $call = $input['call'] ?? 0;
        if ($call === 0) {
            return $this->crm->save($input);
        }
        $this->access->requireDesk('phone');
        if (!is_int($call) || $call < 1 || !is_string($input['key'] ?? null)) {
            throw new DomainException('Ungültiger Anruf.');
        }

        // The card, CRM note and optional reminder must all change together.
        $this->db->beginTransaction();
        try {
            $exists = $this->db->fetchValue(
                'SELECT 1 FROM kommunikation_crm WHERE call_id = :call AND user_id = :user AND draft = :draft',
                ['call' => $call, 'user' => $this->access->userId(), 'draft' => $input['key']]
            );
            if (!$exists) {
                $this->calls->close($call, $address);
            }
            // Also validates the content fingerprint on a retry.
            $result = $this->crm->save($input);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
