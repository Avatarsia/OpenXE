<?php

namespace Xentral\Modules\DhlBilling;

use DomainException;
use InvalidArgumentException;
use Throwable;
use Xentral\Carrier\DhlRest\DhlTrackingIssues;

final class BillingPage
{
    private const URL = 'index.php?module=lexwareoffice&action=dhl';
    private const SIZE = 50;
    private const STATES = [
        'ready' => 'Nicht gesendet',
        'sending' => 'Übertragung läuft',
        'uncertain' => 'Übertragung unklar',
        'sent' => 'Übertragen – in Lexware prüfen',
        'rejected' => 'Abgelehnt',
    ];

    public function render($app): void
    {
        $message = $content = $number = $token = '';
        try {
            // The ACL releases the session lock before dispatching the page.
            if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
                throw new DomainException('Bitte melden Sie sich erneut an.');
            }
            $token = $_SESSION['dhl_billing_token'] ??= bin2hex(random_bytes(32));
            session_write_close();

            if (($_GET['settings'] ?? '') === '1') {
                $this->settings($app, $token);
                return;
            }

            $billing = BillingService::fromContainer($app->Container);
            $id = max(0, (int)($_GET['id'] ?? 0));
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                try {
                    $target = $this->submit($billing, $token);
                    $app->Location->execute(self::URL . '&id=' . $target);
                    return;
                } catch (Throwable $e) {
                    $message = self::error($e);
                }
            }

            $page = min(1000000, max(1, (int)($_GET['p'] ?? 1)));
            if ($id) {
                $invoice = $billing->detail($id);
                $number = $invoice['number'];
                $content = $this->detail($invoice, $token, $page, ($_GET['issues'] ?? '') === '1');
            } else {
                $rows = $billing->invoices(($page - 1) * self::SIZE, self::SIZE + 1);
                $content = $this->overview($rows, $page);
            }
        } catch (Throwable $e) {
            $message .= self::error($e);
            $content = self::link(self::URL, 'Zur Übersicht');
        }
        $app->Tpl->Set('DHL_MESSAGE', $message);
        $app->Tpl->Set('DHL_TOKEN', self::escape($token));
        $app->Tpl->Set('DHL_NUMBER', self::escape($number));
        $app->Tpl->Set('DHL_CONTENT', $content);
        $app->Tpl->Parse('PAGE', 'dhl_billing.tpl');
    }

    private function settings($app, string $token): void
    {
        $settings = new BillingSettings();
        $message = ($_GET['saved'] ?? '') === '1' ? '<div class="info">DHL-Einstellungen gespeichert.</div>' : '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                self::checkToken($token);
                if (($_POST['operation'] ?? '') !== 'settings') {
                    throw new InvalidArgumentException('Ungültige Aktion.');
                }
                $settings->save($_POST);
                $app->Location->execute(self::URL . '&settings=1&saved=1');
                return;
            } catch (Throwable $e) {
                $message = self::error($e);
            }
        }

        $view = $settings->view();
        if ($view['external']) {
            $view['url'] = $view['username'] = $view['fingerprint'] = '';
            $view['has_password'] = false;
            $message .= '<div class="warning">Der Prozessstarter nutzt bisher Umgebungsvariablen. '
                . 'Speichern ersetzt diese Konfiguration. Geben Sie alle benötigten Daten neu ein.</div>';
        }
        if (!$view['writable']) {
            $message .= '<div class="error">Das Konfigurationsverzeichnis fehlt oder ist nicht sicher beschreibbar. '
                . 'Richten Sie es wie unten beschrieben ein und laden Sie die Seite neu.</div>';
        }
        $app->Tpl->Set('DHL_MESSAGE', $message);
        $app->Tpl->Set('DHL_TOKEN', self::escape($token));
        $app->Tpl->Set('DHL_DISABLED', $view['writable'] ? '' : 'disabled');
        foreach (['manual', 'folder', 'sftp'] as $source) {
            $app->Tpl->Set('DHL_SELECT_' . strtoupper($source), $view['source'] === $source ? 'selected' : '');
        }
        foreach (['directory', 'folder', 'url', 'username', 'fingerprint'] as $key) {
            $app->Tpl->Set('DHL_' . strtoupper($key), self::escape($view[$key]));
        }
        $app->Tpl->Set('DHL_PASSWORD_HINT', $view['has_password']
            ? 'Passwort gespeichert. Bei gleicher URL, gleichem Benutzer und gleichem Fingerabdruck zum Beibehalten leer lassen. Bei Änderungen erneut eingeben.'
            : 'Für den SFTP-Abruf ist ein Passwort erforderlich.');
        $app->Tpl->Set('DHL_HOSTS', $view['known_hosts'] ? 'vorhanden' : 'fehlt');
        $app->Tpl->Set('DHL_SFTP_HINT', !$view['supports_sftp']
            ? '<div class="warning">Für SFTP benötigt PHP cURL mit SFTP-Unterstützung.</div>'
            : (!$view['supports_pin'] ? '<div class="warning">Diese cURL-Version benötigt known_hosts. Lassen Sie den Fingerabdruck leer.</div>' : ''));
        $app->Tpl->Set('DHL_AUTO_SEND', $view['auto_send'] ? 'checked' : '');
        $app->Tpl->Parse('PAGE', 'dhl_billing_settings.tpl');
    }

    private static function checkToken(string $token): void
    {
        if (!is_string($_POST['token'] ?? null) || !hash_equals($token, $_POST['token'])) {
            throw new DomainException('Sitzung abgelaufen oder Anfrage unvollständig. Bitte laden Sie die Seite neu.');
        }
    }

    private function submit(BillingService $billing, string $token): int
    {
        self::checkToken($token);
        if (($_POST['operation'] ?? '') === 'send' && (int)($_GET['id'] ?? 0) > 0) {
            $id = (int)$_GET['id'];
            $billing->send($id);
            return $id;
        }
        if (($_POST['operation'] ?? '') !== 'import') {
            throw new InvalidArgumentException('Ungültige Aktion.');
        }
        $pdf = self::upload('pdf');
        $positions = self::upload('positions');
        if (!$pdf && !$positions) {
            throw new InvalidArgumentException('Bitte wählen Sie mindestens eine Datei aus.');
        }
        $number = trim($_POST['number'] ?? '');
        if ($number !== '' && !ctype_digit($number)) {
            throw new InvalidArgumentException('Die Rechnungsnummer darf nur Ziffern enthalten.');
        }
        return $billing->import($pdf, $positions, $positions ? $_FILES['positions']['name'] : '', $number);
    }

    private static function upload(string $key): ?string
    {
        $file = $_FILES[$key] ?? null;
        if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Upload fehlgeschlagen. Bitte prüfen Sie die Datei und ihre Größe.');
        }
        return $file['tmp_name'];
    }

    private function overview(array $rows, int $page): string
    {
        $html = '<table class="mkTable" width="100%"><thead><tr><th>Rechnungsnummer</th><th>Importiert</th>'
            . '<th>PDF</th><th>Positionen</th><th>Netto</th><th>Lexware Office</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, self::SIZE) as $row) {
            $html .= '<tr><td>' . self::link(self::URL . '&id=' . (int)$row['id'], $row['number'])
                . '</td><td>' . self::escape($row['created_at']) . '</td><td>' . ($row['has_pdf'] ? 'Ja' : 'Fehlt')
                . '</td><td>' . self::escape($row['format'] ?: 'Fehlen') . '</td><td>' . self::money($row['net_cents'])
                . '</td><td>' . (self::STATES[$row['state']] ?? 'Unbekannt') . '</td></tr>';
        }
        if (!$rows) {
            $html .= '<tr><td colspan="6">Keine Rechnungen auf dieser Seite.</td></tr>';
        }
        return $html . '</tbody></table>' . self::pager(self::URL, $page, count($rows) > self::SIZE);
    }

    private function detail(array $invoice, string $token, int $page, bool $issuesOnly): string
    {
        $url = self::URL . '&id=' . (int)$invoice['id'];
        $state = $invoice['state'];
        $html = '<p>' . self::link(self::URL, 'Zur Übersicht') . '</p><h3>Rechnung '
            . self::escape($invoice['number']) . ' · ' . self::escape($invoice['seller']) . '</h3>'
            . '<p>Lexware Office &middot; ' . (self::STATES[$state] ?? 'Unbekannt')
            . ($invoice['voucher_id'] ? ' · Beleg ' . self::escape($invoice['voucher_id']) : '') . '</p>';
        if (!$invoice['has_pdf']) {
            $html .= '<div class="info">Bitte ergänzen Sie das PDF für die Übertragung an Lexware Office.</div>';
        } elseif (in_array($state, ['ready', 'rejected'], true)) {
            $html .= '<form method="post" action="' . self::escape($url) . '">'
                . '<input type="hidden" name="token" value="' . self::escape($token) . '">'
                . '<input type="hidden" name="operation" value="send">'
                . '<input class="btnBlue" type="submit" value="PDF an Lexware Office senden (Zu prüfen)"></form>';
        } elseif (in_array($state, ['sending', 'uncertain'], true)) {
            $html .= '<div class="warning">Bitte prüfen Sie den Eingang in Lexware Office. Kein erneuter Versand.</div>';
        }

        $net = $invoice['net_cents'];
        $sum = $invoice['sumCents'];
        $html .= '<p>Rechnung netto <strong>' . self::money($net) . '</strong> · Positionen '
            . self::escape($invoice['format']) . ' <strong>' . self::money($sum) . '</strong></p>';
        if (!$invoice['format']) {
            return $html . '<div class="info">Bitte ergänzen Sie die Positionsdatei für den Paketabgleich.</div>';
        }
        if ($net === null || $sum === null) {
            $html .= '<div class="info">Summenvergleich wegen fehlender Beträge nicht möglich.</div>';
        } elseif ((int)$net !== (int)$sum) {
            $html .= '<div class="warning">Summe weicht ab. Positionen minus Rechnung netto '
                . self::money($sum - $net) . '</div>';
        }

        $rows = $invoice['shipments'];
        $issues = array_filter($rows, static fn(array $row) => !empty($row['issues']));
        $html .= '<h3>Paketabgleich</h3><p>' . count($rows) . ' Einträge · ' . count($issues) . ' auffällig · '
            . ($issuesOnly ? self::link($url, 'Alle anzeigen') : self::link($url . '&issues=1', 'Nur Auffälligkeiten'))
            . '</p><p>Services und Zuschläge sind bei der jeweiligen Sendung aufgeführt. Bitte prüfen Sie diese separat.</p>';
        if ($issuesOnly) {
            $rows = $issues;
            $url .= '&issues=1';
        }
        $html .= '<div style="overflow-x:auto"><table class="mkTable" width="100%"><thead><tr>'
            . '<th>DHL-Sendung</th><th>Paket</th><th>Lieferschein</th><th>Auftrag</th><th>Produkt</th>'
            . '<th>Service / Zuschlag</th><th>DHL (g)</th><th>OpenXE (g)</th><th>Betrag</th><th>Prüfung</th>'
            . '</tr></thead><tbody>';
        foreach (array_slice($rows, ($page - 1) * self::SIZE, self::SIZE) as $row) {
            $tracking = $row['tracking'];
            $html .= '<tr><td>' . ($tracking !== '' ? self::link(DhlTrackingIssues::URL . rawurlencode($tracking), $tracking) : '–')
                . '</td><td>' . ($row['packageId'] ? self::documents('versandpakete', [$row['packageId'] => '']) : '–')
                . '</td><td>' . self::documents('lieferschein', $row['deliveries'])
                . '</td><td>' . self::documents('auftrag', $row['orders'])
                . '</td><td>' . self::escape($row['product']) . '</td><td>' . self::escape($row['service'])
                . '</td><td>' . ($row['weightGrams'] === null ? '–' : (int)$row['weightGrams'])
                . '</td><td>' . ($row['localGrams'] === null ? '–' : (int)$row['localGrams'])
                . '</td><td>' . self::money($row['amountCents']) . '</td><td>'
                . ($row['issues'] ? '<strong>' . self::escape(implode(', ', $row['issues'])) . '</strong>' : 'OK')
                . '</td></tr>';
        }
        return $html . '</tbody></table></div>' . self::pager($url, $page, count($rows) > $page * self::SIZE);
    }

    private static function documents(string $module, array $documents): string
    {
        $links = [];
        foreach ($documents as $id => $number) {
            $links[] = self::link('index.php?module=' . $module . '&action=edit&id=' . (int)$id, $number ?: '#' . $id);
        }
        return implode('<br>', $links) ?: '–';
    }

    private static function pager(string $url, int $page, bool $more): string
    {
        return '<p>' . ($page > 1 ? self::link($url . '&p=' . ($page - 1), 'Zurück') : '')
            . ' Seite ' . $page . ' ' . ($more ? self::link($url . '&p=' . ($page + 1), 'Weiter') : '') . '</p>';
    }

    private static function money($cents): string
    {
        return $cents === null ? '–' : number_format((int)$cents / 100, 2, ',', '.') . ' €';
    }

    private static function link(string $url, string $label): string
    {
        return '<a href="' . self::escape($url) . '">' . self::escape($label) . '</a>';
    }

    private static function error(Throwable $e): string
    {
        return '<div class="error">' . ($e instanceof InvalidArgumentException || $e instanceof DomainException
            ? self::escape($e->getMessage()) : 'DHL-Abrechnung konnte nicht verarbeitet werden.') . '</div>';
    }

    private static function escape(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;']);
    }
}
