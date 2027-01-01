<?php

/*
 * Verzugskosten UI-Modul (Basiszinssaetze nach Par. 247 BGB)
 */

use Xentral\Components\Http\Session\SessionHandler;
use Xentral\Modules\Verzugskosten\Bootstrap;
use Xentral\Modules\Verzugskosten\Service\BasiszinssatzService;

class Verzugskosten
{
    /** @var Application */
    public $app;

    private const CSRF_KEY = 'verzugskosten_basiszins';

    public function __construct($app, $intern = false)
    {
        $this->app = $app;
        if ($intern) {
            return;
        }

        $this->app->ActionHandlerInit($this);
        $this->app->ActionHandler('basiszins', 'verzugskosten_basiszins');
        $this->app->DefaultActionHandler('basiszins');
        $this->app->ActionHandlerListen($app);
    }

    public function Install()
    {
    }

    public function CheckRights(): bool
    {
        if ($this->app->User->GetType() === 'admin') {
            return true;
        }

        return $this->app->erp->RechteVorhanden('mahnwesen', 'einstellungen')
            || $this->app->erp->RechteVorhanden('mahnwesen', 'list');
    }

    public function verzugskosten_basiszins(): void
    {
        if (!$this->CheckRights()) {
            return;
        }

        $this->app->erp->MenuEintrag('index.php?module=verzugskosten&action=basiszins', 'Basiszinss&auml;tze');
        $this->app->erp->MenuEintrag('index.php?module=mahnwesen&action=einstellungen', 'Zur&uuml;ck');
        $this->app->erp->Headlines('Verzugskosten', 'Basiszinss&auml;tze');

        $service = $this->getBasiszinssatzService();
        $session = $this->app->Container->get('Session');

        $message = '';
        $gueltigAbValue = '';
        $satzValue = '';

        $isAbrufen = $this->app->Secure->GetPOST('bundesbank_abrufen', '', '', 1) != '';
        $isManuell = $this->app->Secure->GetPOST('manuell_speichern', '', '', 1) != '';

        if ($isAbrufen || $isManuell) {
            $token = (string)$this->app->Secure->GetPOST('csrf_token', '', '', 1);
            if (!$session->isCsrfTokenValid(self::CSRF_KEY, $token, true)) {
                $message = '<div class="error">Ung&uuml;ltiges Sicherheitstoken. Bitte erneut versuchen.</div>';
                if ($isManuell) {
                    $gueltigAbValue = trim((string)$this->app->Secure->GetPOST('gueltig_ab', '', '', 1));
                    $satzValue = trim((string)$this->app->Secure->GetPOST('satz', '', '', 1));
                }
            } elseif ($isAbrufen) {
                try {
                    $inserted = $service->abrufen();
                    $message = '<div class="success">' . (int)$inserted . ' neue S&auml;tze &uuml;bernommen.</div>';
                } catch (\Throwable $e) {
                    $message = '<div class="error">Abruf fehlgeschlagen: '
                        . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
                }
            } elseif ($isManuell) {
                $gueltigAbRaw = trim((string)$this->app->Secure->GetPOST('gueltig_ab', '', '', 1));
                $satzRaw = trim((string)$this->app->Secure->GetPOST('satz', '', '', 1));
                $gueltigAbValue = $gueltigAbRaw;
                $satzValue = $satzRaw;

                $gueltigAb = $gueltigAbRaw;
                if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $gueltigAbRaw, $m)) {
                    $gueltigAb = $m[3] . '-' . $m[2] . '-' . $m[1];
                }
                $satzNormalized = str_replace(',', '.', $satzRaw);

                if ($gueltigAb === '' || $satzNormalized === '' || !is_numeric($satzNormalized)) {
                    $message = '<div class="error">Bitte ein g&uuml;ltiges Datum und einen numerischen Zinssatz angeben.</div>';
                } else {
                    try {
                        $user = (string)$this->app->User->GetName();
                        $service->manuellErfassen($gueltigAb, (float)$satzNormalized, $user);
                        $message = '<div class="success">Basiszinssatz wurde eingetragen.</div>';
                        $gueltigAbValue = '';
                        $satzValue = '';
                    } catch (\Throwable $e) {
                        $message = '<div class="error">'
                            . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
                    }
                }
            }
        }

        $csrfToken = $session->createCsrfToken(self::CSRF_KEY);
        SessionHandler::commitSession($session);

        $rows = $this->loadBasiszinssatzRows();
        $this->app->Tpl->Set('TABTEXT1', 'Basiszinss&auml;tze');
        $this->app->Tpl->Set('MESSAGE', $message);
        $this->app->Tpl->Set('CSRF_TOKEN', htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'));
        $this->app->Tpl->Set('GUELTIG_AB', htmlspecialchars($gueltigAbValue, ENT_QUOTES, 'UTF-8'));
        $this->app->Tpl->Set('SATZ', htmlspecialchars($satzValue, ENT_QUOTES, 'UTF-8'));
        $this->app->Tpl->Set('BASISZINS_ROWS', $this->renderBasiszinssatzRows($rows));
        $this->app->Tpl->Set('BASISZINS_COUNT', (string)count($rows));

        $this->app->Tpl->Parse('PAGE', 'verzugskosten_basiszins.tpl');
    }

    private function getBasiszinssatzService(): BasiszinssatzService
    {
        if ($this->app->Container->has('BasiszinssatzService')) {
            return $this->app->Container->get('BasiszinssatzService');
        }

        return Bootstrap::onInitBasiszinssatzService($this->app->Container);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadBasiszinssatzRows(): array
    {
        $db = $this->app->Container->get('Database');

        return $db->fetchAll(
            'SELECT gueltig_ab, satz, quelle, abgerufen_am, manuell, erfasst_von
             FROM mahnwesen_basiszinssatz
             ORDER BY gueltig_ab DESC'
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function renderBasiszinssatzRows(array $rows): string
    {
        if (empty($rows)) {
            return '<tr><td colspan="6"><i>Noch keine Basiszinss&auml;tze gespeichert. Bitte &uuml;ber &bdquo;Bei Bundesbank abrufen&ldquo; laden oder manuell erfassen.</i></td></tr>';
        }

        $html = '';
        foreach ($rows as $row) {
            $gueltigAb = $this->formatDate((string)($row['gueltig_ab'] ?? ''));
            $satz = $this->formatPercent((float)($row['satz'] ?? 0.0));
            $quelle = htmlspecialchars((string)($row['quelle'] ?? ''), ENT_QUOTES, 'UTF-8');
            $abgerufenAm = $this->formatDateTime((string)($row['abgerufen_am'] ?? ''));
            $manuell = !empty($row['manuell']) ? 'Ja' : 'Nein';
            $erfasstVonRaw = trim((string)($row['erfasst_von'] ?? ''));
            $erfasstVon = $erfasstVonRaw !== ''
                ? htmlspecialchars($erfasstVonRaw, ENT_QUOTES, 'UTF-8')
                : '-';

            $html .= '<tr>'
                . '<td style="white-space:nowrap;">' . $gueltigAb . '</td>'
                . '<td class="verzugskosten-num">' . $satz . '</td>'
                . '<td>' . $quelle . '</td>'
                . '<td style="white-space:nowrap;">' . $abgerufenAm . '</td>'
                . '<td>' . $manuell . '</td>'
                . '<td>' . $erfasstVon . '</td>'
                . '</tr>' . "\r\n";
        }

        return $html;
    }

    private function formatDate(string $date): string
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt && $dt->format('Y-m-d') === $date) {
            return $dt->format('d.m.Y');
        }

        return htmlspecialchars($date, ENT_QUOTES, 'UTF-8');
    }

    private function formatDateTime(string $dateTime): string
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTime);
        if ($dt) {
            return $dt->format('d.m.Y H:i');
        }

        return htmlspecialchars($dateTime, ENT_QUOTES, 'UTF-8');
    }

    private function formatPercent(float $rate): string
    {
        $decimals = abs(round($rate, 2) - round($rate, 3)) > 0.0001 ? 3 : 2;

        return number_format($rate, $decimals, ',', '.') . ' %';
    }
}
