<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Api;

use Xentral\Components\Database\Database;
use Xentral\Modules\RepairIntegration\Exception\AuthenticationException;
use Xentral\Modules\RepairIntegration\Exception\ForbiddenException;
use Xentral\Modules\RepairIntegration\Service\RepairMobileImageService;
use Xentral\Modules\RepairIntegration\Service\RepairMobileService;
use Xentral\Modules\RepairIntegration\Service\RepairStatusExchangeService;

final class RepairMobileApiController
{
    public function __construct(
        private readonly Database $db,
        private readonly RepairApiController $guard,
        private readonly RepairStatusExchangeService $exchange,
        private readonly RepairMobileService $mobile,
        private readonly RepairMobileImageService $images,
    ) {}

    public function sync(): void
    {
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new \DomainException('method_not_allowed',405);
            $raw = $this->body(4 * 1024 * 1024);
            $this->guard->authenticateExchange($raw);
            if (!$this->exchange->isEnabled()) throw new \DomainException('exchange_disabled',503);
            $input = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if (!is_array($input)) throw new \InvalidArgumentException('invalid_snapshot');
            $this->respond(200,$this->mobile->sync($input));
        } catch (AuthenticationException $e) {
            $this->respond(401,['success'=>false,'error'=>'invalid_auth']);
        } catch (ForbiddenException $e) {
            $this->respond($e->getCode() ?: 403,['success'=>false,'error'=>$e->getMessage()]);
        } catch (\Throwable $e) {
            [$code,$error] = $this->error($e);
            $this->respond($code,['success'=>false,'error'=>$error]);
        }
    }

    public function dispatch(string $path): void
    {
        $route = '';
        $number = null;
        $code = 500;
        try {
            if (!in_array($path,['repair','repair/status','repair/note','repair/image'],true)) throw new \DomainException('unknown_route',404);
            $route = $path;
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            $reading = $method === 'GET' && in_array($path,['repair','repair/image'],true);
            if (!$reading && ($method !== 'POST' || $path === 'repair')) throw new \DomainException('method_not_allowed',405);
            if (!$this->exchange->isEnabled()) throw new \DomainException('exchange_disabled',503);
            $token = (string)($_SERVER['HTTP_X_REPAIR_TOKEN'] ?? '');
            $id = $this->mobile->identify($token);
            if (!$id) throw new \DomainException('invalid_token',401);
            $this->mobile->locked($id,function () use ($id,$token,$reading,$path,&$number,&$code) {
                $detail = $this->mobile->authorize($id,$token);
                $number = $detail['request_number'];
                if (isset($_SERVER['HTTP_X_REPAIR_REQUEST_ID']) && $_SERVER['HTTP_X_REPAIR_REQUEST_ID'] !== (string)$detail['id']) {
                    throw new \DomainException('request_mismatch',409);
                }
                if ($reading && $path === 'repair/image') {
                    $this->images->download($id,(int)($_GET['file_id'] ?? 0));
                    $code = http_response_code() ?: 200;
                    return;
                }
                if ($reading) {
                    $detail = $this->mobile->detail($id,$detail);
                    $detail['images'] = $this->images->merge($id,$detail['images']);
                    $this->respond($code=200,$detail);
                    return;
                }
                $payload = $this->write($path,$id,$detail);
                $this->respond($code=($path === 'repair/status' ? 200 : 201),$payload);
            });
        } catch (\Throwable $e) {
            [$code,$error] = $this->error($e);
            $messages = ['invalid_token'=>'Vorgangs-Token ungültig.', 'rate_limited'=>'Zu viele Anfragen. Bitte kurz warten.',
                'request_mismatch'=>'Der Token gehört zu einem anderen Vorgang.', 'invalid_note'=>'Bitte eine gültige Notiz eingeben.',
                'invalid_status'=>'Dieser Status ist für den Vorgang nicht verfügbar.', 'upload_rejected'=>'Dateityp oder Größe unzulässig.'];
            $this->respond($code,['code'=>$error,'message'=>$messages[$error] ?? 'Anfrage konnte nicht verarbeitet werden.','data'=>['status'=>$code]]);
        } finally {
            $this->db->perform("INSERT INTO repair_sync_log(direction,ticket_schluessel,wp_request_number,action,http_code,success,ip_address)
                VALUES('mobile_in',:ticket,:number,:action,:code,:ok,:ip)", [
                'ticket'=>$number,'number'=>$number,'action'=>$route ?: 'unknown','code'=>$code,'ok'=>$code < 400 ? 1 : 0,
                'ip'=>$_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        }
    }

    private function write(string $path,int $id,array $detail): array
    {
        $image = $path === 'repair/image';
        $input = $image ? $_POST : json_decode($this->body(65536),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new \InvalidArgumentException('invalid_payload');
        $uuid = $input['client_request_id'] ?? null;
        if ($uuid !== null && (!is_string($uuid) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD',$uuid))) {
            throw new \InvalidArgumentException('invalid_request_id');
        }
        $key = ['ticket'=>$id,'route'=>$path,'uuid'=>$uuid];
        if ($uuid !== null) {
            $stored = $this->db->fetchValue('SELECT result FROM repair_mobile_result WHERE ticket_id=:ticket AND route=:route AND request_id=:uuid',$key);
            if ($stored) return json_decode($stored,true,512,JSON_THROW_ON_ERROR);
        }
        // DMS manages its own transaction and content/origin deduplication.
        if (!$image) $this->db->beginTransaction();
        try {
            $result = match ($path) {
                'repair/status' => $this->mobile->changeStatus($id,$detail,$input),
                'repair/note' => $this->mobile->addNote($id,$this->mobile->inputText($input['text'] ?? null)),
                'repair/image' => $this->images->upload($id,$_FILES['file'] ?? [],$this->mobile->inputText($input['caption'] ?? '',false),$uuid),
            };
            if ($uuid !== null) {
                $this->db->perform('INSERT INTO repair_mobile_result(ticket_id,route,request_id,result) VALUES(:ticket,:route,:uuid,:result)',
                    $key+['result'=>json_encode($result,JSON_THROW_ON_ERROR)]);
            }
            if (!$image) $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function body(int $max): string
    {
        if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'application/json')) throw new \DomainException('json_required',415);
        $raw = file_get_contents('php://input',false,null,0,$max+1);
        if ($raw === false || strlen($raw)>$max) throw new \DomainException('body_too_large',413);
        return $raw;
    }

    private function error(\Throwable $e): array
    {
        if ($e instanceof \DomainException && $e->getCode() >= 400 && $e->getCode() <= 599) return [$e->getCode(),$e->getMessage()];
        if ($e instanceof \InvalidArgumentException || $e instanceof \JsonException) return [422,$e instanceof \JsonException ? 'invalid_json' : $e->getMessage()];
        if (in_array($e->getMessage(),['TICKET_NOT_FOUND','IMAGE_NOT_FOUND'],true)) return [404,'not_found'];
        error_log('Repair mobile API: '.get_class($e).' at '.$e->getFile().':'.$e->getLine());
        return [500,'internal_error'];
    }

    private function respond(int $code,array $body): void
    {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        echo json_encode($body,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
