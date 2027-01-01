<?php

declare(strict_types=1);

use Xentral\Components\Http\Session\Session;
use Xentral\Components\Http\Session\SessionHandler as OpenXeSession;
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Desk;
use Xentral\Modules\Kommunikation\Mailbox;

class Kommunikation
{
    private ?Access $access = null;

    public function __construct(private $app, $intern = false)
    {
        if ($intern) {
            return;
        }
        // Literal handlers are also scanned by the OpenXE user rights editor.
        $app->ActionHandlerInit($this);
        $app->ActionHandler('list', 'Workspace');
        $app->ActionHandler('phone', 'Phone');
        $app->ActionHandler('write', 'Denied');
        $app->ActionHandler('remind', 'Denied');
        $app->ActionHandler('mail', 'Denied');
        $app->ActionHandler('consent', 'Denied');
        $app->DefaultActionHandler('list');
        $app->ActionHandlerListen($app);
    }

    private function access(): Access
    {
        return $this->access ??= new Access($this->app->Container->get('Database'), $this->app);
    }

    public function Denied(): void
    {
        http_response_code(403);
        exit;
    }

    public function Workspace(): void
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->json(false);
        }
        header('Cache-Control: no-store');
        try {
            $this->access()->requireDesk();
            $address = (int)$this->app->Secure->GetGET('address');
            if ($address) {
                $this->access()->requireAddress($address);
            }
            $call = (int)$this->app->Secure->GetGET('call');
            $mail = (int)$this->app->Secure->GetGET('mail');
            $postfach = (int)$this->app->Secure->GetGET('postfach') === 1;
            $enabled = Mailbox::enabled($this->access());
            if ($postfach && !$enabled) {
                $this->Denied();
            }
            $token = $this->token();
            $this->app->Tpl->Set('UEBERSCHRIFT', 'Kommunikation');
            $this->app->erp->MenuEintrag('index.php?module=kommunikation&action=list', 'Mein Tag');
            $assets = '';
            if ($postfach) {
                $assets = self::style('kommunikation-postfach') .
                    '<script src="./js/kommunikation-postfach.js?v=' .
                    filemtime(__DIR__ . '/../js/kommunikation-postfach.js') . '"></script>';
            }
            $this->app->Tpl->Set('PAGE', self::style('kommunikation') .
                $assets .
                '<div id="kommunikation" data-token="' . $token . '" data-address="' . $address .
                '" data-mail="' . $mail . '" data-mailbox="' . (int)$enabled . '" data-postfach="' . (int)$postfach .
                '" data-call="' . $call . '"></div>');
        } catch (DomainException $e) {
            $this->Denied();
        }
    }

    public function Phone(): void
    {
        $this->json(true);
    }

    private function tokenKey(): string
    {
        return 'kommunikation_' . $this->access()->userId();
    }

    private function token(): string
    {
        // The ACL releases the session lock early. Only open it again when issuing a token.
        $key = $this->tokenKey();
        $session = new Session($_SESSION);
        $token = $session->getValue('kommunikation', 'token', '');
        if (!$session->isCsrfTokenValid($key, $token)) {
            $open = OpenXeSession::isSessionStarted();
            if (!$open) {
                $session = OpenXeSession::createSession();
            }
            $token = $session->getValue('kommunikation', 'token', '');
            if (!$session->isCsrfTokenValid($key, $token)) {
                $token = $session->createCsrfToken($key);
                $session->setValue('kommunikation', 'token', $token);
            }
            if ($open) {
                $session->dumpSession($_SESSION);
            } else {
                OpenXeSession::commitSession($session);
            }
        }
        return htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
    }

    private function json(bool $poll): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        try {
            $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $csrf === ''
                || !(new Session($_SESSION))->isCsrfTokenValid($this->tokenKey(), $csrf)) {
                $this->respond(403, ['ok' => false, 'error' => 'Sitzung abgelaufen. Bitte erneut anmelden.']);
            }
            $this->access()->requireDesk($poll ? 'phone' : 'list');
            if (!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD', $_SERVER['CONTENT_TYPE'] ?? '')) {
                throw new DomainException('Bitte die Eingabe prüfen.');
            }
            $raw = file_get_contents('php://input', false, null, 0, 65537);
            $input = strlen($raw) <= 65536 ? json_decode($raw, true, 8) : null;
            if (!is_array($input) || $poll !== (($input['op'] ?? '') === 'poll')) {
                throw new DomainException('Ungültige Anfrage.');
            }
            $desk = new Desk($this->app->Container->get('Database'), $this->access(), $this->app);
            $this->respond(200, ['ok' => true, 'data' => $desk->dispatch($input)]);
        } catch (DomainException $e) {
            $this->respond(422, ['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            self::logError($e);
            $this->respond(500, ['ok' => false, 'error' => 'Kommunikation ist derzeit nicht verfügbar.']);
        }
    }

    private function respond(int $status, array $response): void
    {
        http_response_code($status);
        echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG);
        exit;
    }

    private static function logError(Throwable $e): void
    {
        error_log('OpenXE Kommunikation: ' . get_class($e) . ' (' . $e->getCode() . ') in '
            . basename($e->getFile()) . ':' . $e->getLine());
    }

    private static function style(string $file): string
    {
        return '<link rel="stylesheet" href="./css/' . $file . '.css?v=' .
            filemtime(__DIR__ . '/../css/' . $file . '.css') . '">';
    }

    public function AddressMenu(&$menu, &$backlink): void
    {
        if ($this->app->Secure->GetGET('module') !== 'adresse') {
            return;
        }
        try {
            $id = (int)$this->app->Secure->GetGET('id');
            $this->access()->requireDesk();
            $this->access()->requireAddress($id);
            $this->app->erp->InsertMenuAfter(
                'index.php?module=kommunikation&action=list&address=' . $id, 'Kommunikation', 'adresse', 'brief'
            );
        } catch (DomainException $e) {
            return;
        } catch (Throwable $e) {
            self::logError($e);
        }
    }

    public function CallCard(&$template): void
    {
        if ($template !== 'JSSCRIPTS' || empty($this->app->User) || !isset($_SESSION)) {
            return;
        }
        try {
            $this->access()->requireDesk('phone');
            $this->app->Tpl->Add($template, self::style('kommunikation-anruf') .
                '<script data-token="' . $this->token() . '" src="./js/kommunikation-anruf.js?v=' .
                filemtime(__DIR__ . '/../js/kommunikation-anruf.js') . '"></script>');
        } catch (DomainException $e) {
            return;
        } catch (Throwable $e) {
            self::logError($e);
        }
    }
}
