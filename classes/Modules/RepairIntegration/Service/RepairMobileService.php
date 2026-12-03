<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use Xentral\Components\Database\Database;
use Xentral\Modules\RepairIntegration\Enum\ServiceType;
use Xentral\Modules\RepairIntegration\Gateway\RepairStatusConfigGateway;

final class RepairMobileService
{
    public function __construct(
        private readonly Database $db,
        private readonly RepairImageExchangeService $tickets,
        private readonly RepairStatusConfigGateway $statuses,
        private readonly RepairStatusService $statusService,
        private readonly RepairStatusExchangeService $exchange,
    ) {}

    // Serialize snapshot rotation/revocation with QR reads, uploads and offline retries.
    public function locked(int $id, callable $operation): mixed
    {
        $name = 'repair_qr_' . $id;
        if ((int)$this->db->fetchValue('SELECT GET_LOCK(:n,10)', ['n'=>$name]) !== 1) {
            throw new \RuntimeException('MOBILE_LOCK_TIMEOUT');
        }
        try {
            return $operation();
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:n)', ['n'=>$name]);
        }
    }

    public function sync(array $input): array
    {
        $number = $input['request_number'] ?? '';
        $hash = $input['token_hash'] ?? null;
        $detail = $input['detail'] ?? null;
        $revision = $input['revision'] ?? null;
        $ack = $input['ack_note_ids'] ?? [];
        $history = $input['history'] ?? [];
        if (!is_string($number) || !array_key_exists('token_hash', $input) || !is_int($revision) || $revision < 1
            || ($hash !== null && (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)))
            || ($detail === null && $hash !== null)
            || ($detail !== null && (!is_array($detail) || ($detail['request_number'] ?? null) !== $number
                || !is_int($detail['id'] ?? null) || $detail['id'] < 1 || !is_array($detail['notes'] ?? null)
                || !is_array($detail['images'] ?? null) || !is_string($detail['status'] ?? null)
                || !is_string($detail['status_label'] ?? null) || !is_array($detail['available_status_transitions'] ?? null)))
            || !is_array($history) || count($history)>50 || !is_array($ack) || count($ack)>50) {
            throw new \InvalidArgumentException('INVALID_MOBILE_SNAPSHOT');
        }
        try {
            $id = $this->tickets->ticketId($number);
        } catch (\RuntimeException $e) {
            if ($detail === null && $e->getMessage() === 'TICKET_NOT_FOUND') return ['success'=>true,'notes'=>[]];
            throw $e;
        }
        return $this->locked($id, function () use ($id,$revision,$detail,$hash,$ack,$history) {
            $this->db->beginTransaction();
            try {
                if ($this->db->fetchValue('SELECT anonymized_at FROM ticket_repair_details WHERE ticket_id=:id FOR UPDATE',['id'=>$id])) {
                    $this->db->commit();
                    return ['success'=>true,'notes'=>[]];
                }
                $previous = $this->db->fetchValue('SELECT revision FROM repair_mobile_token WHERE ticket_id=:id',['id'=>$id]);
                if ($revision > (int)$previous) {
                    $params = ['id'=>$id,'revision'=>$revision,'detail'=>json_encode($detail,JSON_THROW_ON_ERROR),'hash'=>$hash];
                    if (!$previous) {
                        $this->db->perform('INSERT INTO repair_mobile_token(ticket_id,revision,detail,token_hash) VALUES(:id,:revision,:detail,:hash)', $params);
                    } else {
                        $this->db->perform('UPDATE repair_mobile_token SET revision=:revision,detail=:detail,token_hash=:hash WHERE ticket_id=:id', $params);
                    }
                    foreach (array_merge($history, $detail['notes'] ?? []) as $note) {
                        $this->importWpNote($id,$note);
                    }
                }
                foreach ($ack as $noteId) {
                    if (!is_int($noteId) || $noteId < 1) throw new \InvalidArgumentException('INVALID_MOBILE_ACK');
                    $this->db->perform('UPDATE repair_mobile_note SET acknowledged=1 WHERE id=:n AND ticket_id=:t AND wp_id IS NULL',['n'=>$noteId,'t'=>$id]);
                }
                $notes = $detail === null ? [] : $this->pending($id);
                $this->db->commit();
                return ['success'=>true,'notes'=>$notes];
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        });
    }

    private function importWpNote(int $ticketId, array $note): void
    {
        if (!empty($note['openxe_note_id'])) return;
        if (!is_int($note['id'] ?? null) || $note['id'] < 1 || !is_string($note['text'] ?? null)
            || !is_string($note['ts'] ?? null) || !in_array($note['entry_type'] ?? '', ['note','status_change'], true)) {
            throw new \InvalidArgumentException('INVALID_WP_NOTE');
        }
        $key = ['ticket'=>$ticketId,'wp'=>$note['id']];
        if ($this->db->fetchValue('SELECT id FROM repair_mobile_note WHERE ticket_id=:ticket AND wp_id=:wp',$key)) return;
        $time = (new \DateTimeImmutable($note['ts']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $protocol = $this->protocol($ticketId,$note['text'],(string)(($note['author'] ?? '') ?: 'WordPress'),$time);
        $this->db->perform('INSERT INTO repair_mobile_note(ticket_id,wp_id,entry_type,text,created_at,acknowledged,protocol_id)
            VALUES(:ticket,:wp,:type,:text,:time,1,:protocol)', $key+['protocol'=>$protocol,'type'=>$note['entry_type'],'text'=>$note['text'],'time'=>$time]);

    }

    private function protocol(int $id,string $text,string $author,string $utc): int
    {
        // The Core protocol view renders stored HTML. Store plain-text user input as entities.
        $this->db->perform('INSERT INTO ticket_protokoll(ticket,zeit,bearbeiter,grund)
            VALUES(:id,FROM_UNIXTIME(:ts),:author,:text)', [
            'id'=>$id,'ts'=>strtotime($utc.' UTC'),'author'=>htmlspecialchars(mb_substr($author,0,80),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
            'text'=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
        ]);
        return (int)$this->db->lastInsertId();
    }

    private function pending(int $id): array
    {
        $notes = $this->db->fetchAll("SELECT id,text,entry_type,old_status,new_status,
            DATE_FORMAT(created_at,'%Y-%m-%dT%H:%i:%sZ') ts FROM repair_mobile_note
            WHERE ticket_id=:t AND acknowledged=0 AND wp_id IS NULL ORDER BY id LIMIT 50",['t'=>$id]);
        foreach ($notes as &$note) {
            $note['id'] = (int)$note['id'];
            $note['source'] = 'mobile_app';
            $note['author'] = 'Werkstatt-App';
        }
        return $notes;
    }

    public function identify(string $token): int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$token)) return 0;
        return (int)$this->db->fetchValue('SELECT m.ticket_id FROM repair_mobile_token m JOIN ticket_repair_details r ON r.ticket_id=m.ticket_id WHERE token_hash=:h AND r.anonymized_at IS NULL',['h'=>hash('sha256',$token)]);
    }

    public function authorize(int $id,string $token): array
    {
        $row = $this->db->fetchRow('SELECT m.detail,m.rate_window,m.rate_count FROM repair_mobile_token m JOIN ticket_repair_details r ON r.ticket_id=m.ticket_id WHERE m.ticket_id=:id AND m.token_hash=:h AND r.anonymized_at IS NULL',
            ['id'=>$id,'h'=>hash('sha256',$token)]);
        if (!$row) throw new \DomainException('invalid_token',401);
        try {
            $ticket = $this->tickets->ticket($id);
        } catch (\RuntimeException $e) {
            if (!in_array($e->getMessage(),['AMBIGUOUS_TICKET','TICKET_NOT_EXPORTABLE'],true)) throw $e;
            throw new \DomainException('invalid_token',401);
        }
        $detail = json_decode($row['detail'],true,512,JSON_THROW_ON_ERROR);
        if (($detail['request_number'] ?? null) !== $ticket['wp_request_number']) throw new \DomainException('invalid_token',401);
        $window = intdiv(time(),60);
        $count = (int)$row['rate_window'] === $window ? (int)$row['rate_count'] : 0;
        if ($count >= 60) throw new \DomainException('rate_limited',429);
        $this->db->perform('UPDATE repair_mobile_token SET rate_window=:w,rate_count=:c WHERE ticket_id=:id',['w'=>$window,'c'=>$count+1,'id'=>$id]);
        return $detail;
    }

    private function current(int $id): array
    {
        return $this->db->fetchRow('SELECT t.status,r.service_type,r.quote_decision FROM ticket t JOIN ticket_repair_details r ON r.ticket_id=t.id WHERE t.id=:id FOR UPDATE',['id'=>$id]);
    }

    private function labels(array $detail): array
    {
        $labels = array_column($detail['available_status_transitions'], 'label','key');
        $labels[$detail['status']] = $detail['status_label'];
        return $labels;
    }

    public function detail(int $id,array $detail): array
    {
        $ticket = $this->current($id);
        $labels = $this->labels($detail);
        $status = $this->statuses->getWpMapping($ticket['status']);
        if ($status !== null) {
            $detail['status'] = $status;
            $detail['status_label'] = $labels[$status] ?? $status;
            $detail['available_status_transitions'] = [];
            foreach ($labels as $key=>$label) {
                if ($key !== $status) $detail['available_status_transitions'][] = ['key'=>$key,'label'=>$label];
            }
        }
        $detail['quote_decision'] = RepairStatusModel::nativeDecision($ticket['status']) ?? $ticket['quote_decision'];
        $seen = array_column($detail['notes'],'openxe_note_id');
        $pending = $this->db->fetchAll("SELECT id,text,entry_type,old_status,new_status,DATE_FORMAT(created_at,'%Y-%m-%dT%H:%i:%sZ') ts
            FROM repair_mobile_note WHERE ticket_id=:id AND acknowledged=0 AND wp_id IS NULL ORDER BY id DESC LIMIT 50",['id'=>$id]);
        foreach ($pending as $note) {
            if (in_array($note['id'],$seen)) continue;
            $note['id'] = -(int)$note['id'];
            $detail['notes'][] = $note + ['source'=>'mobile_app','author'=>'Werkstatt-App'];
        }
        usort($detail['notes'],static fn($a,$b)=>strtotime($b['ts']) <=> strtotime($a['ts']) ?: abs($b['id']) <=> abs($a['id']));
        $detail['notes'] = array_slice($detail['notes'],0,50);
        return $detail;
    }

    public function changeStatus(int $id,array $detail,array $input): array
    {
        $ticket = $this->current($id);
        $old = $this->statuses->getWpMapping($ticket['status']);
        $status = $input['new_status'] ?? '';
        $labels = $this->labels($detail);
        if (!is_string($status) || !isset($labels[$status])) throw new \InvalidArgumentException('invalid_status');
        $category = ServiceType::from($ticket['service_type'])->statusCategory();
        $target = $this->statuses->getByWpMapping($status,$category,$ticket['status']);
        if (!$target) throw new \InvalidArgumentException('invalid_status');
        $decision = $input['quote_decision'] ?? null;
        if ($decision === null && $old === 'quote_sent') {
            $decision = $status === 'in_progress' ? 'approved' : (in_array($status,['completed','closed'],true) ? 'declined' : null);
        }
        if ($decision !== null && !in_array($decision,['approved','declined'],true)) throw new \InvalidArgumentException('invalid_quote_decision');
        $decisionChanged = $decision !== null && $decision !== $ticket['quote_decision'];
        if ($decision !== null) RepairStatusModel::apply($this->db,$id,['quote_decision'=>$decision]);
        if ($old !== $status || $decisionChanged) {
            // Freigabe/Ablehnung has a distinct native stage for several service types.
            if ($decision !== null) {
                $nativeDecision = RepairStatusModel::nativeDecision($target['slug']);
                if ($nativeDecision !== null && $nativeDecision !== $decision) {
                    $target = $this->statuses->getByWpMapping($status,$category);
                }
                foreach ($this->statuses->getActiveStatuses($category) as $candidate) {
                    if ($candidate['wp_status_mapping'] === $status && RepairStatusModel::nativeDecision($candidate['slug']) === $decision) {
                        $target = $candidate;
                        break;
                    }
                }
            }
            $text = $this->inputText($input['note'] ?? '',false);
            $note = $this->addNote($id,$text !== '' ? $text : 'Status: '.$labels[$status],$old,$status);
            $this->statusService->changeStatus($id,$target['slug'],-$note['id']);
            if ($decisionChanged && $target['slug'] === $ticket['status']) {
                $this->exchange->publishDecision($id,-$note['id']);
            }
        }
        return ['ok'=>true,'status'=>$status,'status_label'=>$labels[$status],'note_id'=>$note['id'] ?? null];
    }

    public function inputText(mixed $text,bool $required=true): string
    {
        if (!is_string($text) || ($required && trim($text)==='') || strlen($text)>16000) throw new \InvalidArgumentException('invalid_note');
        return trim($text);
    }

    public function addNote(int $id,string $text,?string $old=null,?string $new=null): array
    {
        $time = gmdate('Y-m-d H:i:s');
        $type = $new === null ? 'note' : 'status_change';
        $protocol = $this->protocol($id,$text,'Werkstatt-App',$time);
        $this->db->perform('INSERT INTO repair_mobile_note(ticket_id,entry_type,text,old_status,new_status,created_at,protocol_id)
            VALUES(:id,:type,:text,:old,:new,:time,:protocol)',compact('id','type','text','old','new','time','protocol'));
        return ['id'=>-(int)$this->db->lastInsertId(),'text'=>$text,'source'=>'mobile_app','author'=>'Werkstatt-App',
            'ts'=>str_replace(' ','T',$time).'Z','entry_type'=>$type,'old_status'=>$old,'new_status'=>$new];
    }
}
