<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Xentral\Modules\Verzugskosten\Service\MahnwesenVerzugskostenService;
use Xentral\Modules\Verzugskosten\Service\VerzugskostenCalculator;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

$passed = 0;
$failed = 0;
function check($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) { ++$passed; return; }
    ++$failed;
    fwrite(STDERR, 'FAIL ' . $label . ': ' . var_export($actual, true) . PHP_EOL);
}
check(true, class_exists(MahnwesenVerzugskostenService::class), 'Mahnwesen service exists');
if (!class_exists(MahnwesenVerzugskostenService::class)) {
    echo "$passed passed, $failed failed\n";
    exit(1);
}
$logs = [];
$rateCalls = 0;
$missing = true;
$service = new MahnwesenVerzugskostenService(new VerzugskostenCalculator(),
    static function ($date) use (&$missing, &$rateCalls) {
        ++$rateCalls;
        if ($missing) { throw new FehlenderBasiszinssatzException($date); }
        return ['2026-07-01' => 1.27];
    },
    static fn ($id) => null,
    static function (...$args) use (&$logs) { $logs[] = $args; return count($logs); },
    static fn ($amount) => number_format($amount, 2, ',', '.')
);
$invoice = ['id' => 42, 'datum' => '2026-10-01', 'versendet_am' => '2026-10-01',
    'zahlungszieltage' => '0', 'typ' => '', 'waehrung' => 'EUR', 'offen' => 1000.0];
$stage = ['id' => 2, 'name' => 'Mahnung 1', 'verzugskosten' => '1'];
$message = $service->vorbereiten($invoice, $stage, '2026-11-30');
check('Basiszinssatz fehlt ab 2026-11-01', $message['fehler'], 'testFehlenderSatzBlockiertNurDieseRechnung');
check(null, $message['verzugskosten'], 'No result on missing rate');
$missing = false;
$message = $service->vorbereiten($invoice, $stage, '2026-11-30');
check(null, $message['fehler'], 'Following invoice can proceed');
$e = $message['verzugskosten'];
$p = $service->platzhalter($e);
check('5,15 EUR', $p['verzugszinsen'], 'testPlatzhalter interest');
check('0,00 EUR', $p['mahngebuehr'], 'B2C fee');
check('1.005,15 EUR', $p['gesamtforderung'], 'Total');
check('01.11.2026', $p['verzugsbeginn'], 'Start date');
check('6,27 %', $p['verzugszinssatz'], 'Rate');
$lookups = [];
check('Standard', $service->vorlage('Mahnung 1', 'b2c', static function ($name) use (&$lookups) {
    $lookups[] = $name; return $name === 'Mahnung 1' ? 'Standard' : '';
}), 'testPrivatVorlageFallback');
check(['Mahnung 1_Privat', 'Mahnung 1'], $lookups, 'Lookup order');
$message += ['rechnung' => ['id' => 42, 'mahnwesen' => 2, 'mahn_name' => 'Mahnung 1'],
    'stichtag' => '2026-11-30', 'frist_sql' => '2026-12-14', 'druck' => true, 'mail' => true];
$service->nachVersand($message, 99, 'Test', true, true);
check(1, count($logs), 'testEinLogBeiDruckUndMail');
check(99, $logs[0][6], 'File id in log');
$service->nachVersand($message, 99, 'Test', true, false);
check(1, count($logs), 'Mail failure despite print does not log');
$service->nachVersand($message, 99, 'Test', false, false);
check(1, count($logs), 'No delivery does not log');
$stage['verzugskosten'] = '0';
$missing = true;
$rateCalls = 0;
$free = $service->vorbereiten($invoice, $stage, '2026-11-30');
check(null, $free['fehler'], 'Free stage needs no rate');
check(0, $rateCalls, 'No rate request for free stage');
check('stufe_ohne_kosten', $free['verzugskosten']->grund, 'Free reason');
check('0,00 EUR', $service->platzhalter($free['verzugskosten'])['pauschale'], 'testZahlungserinnerungOhneKosten');
$message['verzugskosten'] = $free['verzugskosten'];
$service->nachVersand($message, 100, 'Test', true, true);
check(2, count($logs), 'Free stage logged');
$invoice['waehrung'] = 'CHF';
$stage['verzugskosten'] = '1';
$foreign = $service->vorbereiten($invoice, $stage, '2026-11-30');
check('waehrung', $foreign['verzugskosten']->grund, 'Foreign currency proceeds without costs');
check('0,00 CHF', $service->platzhalter($foreign['verzugskosten'], 'CHF')['mahngebuehr'], 'Foreign currency formatting');
check(0, $rateCalls, 'Foreign currency needs no rate');

require_once dirname(__DIR__) . '/www/pages/mahnwesen.php';
// Existing page locals outside this change are not initialized by legacy code.
set_error_handler(static function ($severity, $text) {
    return $severity === E_WARNING && preg_match('/^Undefined variable \$(sprache|_datum|projekt|cc|msg)$/', $text);
});
class IntegrationPage extends Mahnwesen { public $app; }
class IntegrationDb
{
    public array $updates = [];
    public array $invoice;
    public function __construct() {
        $this->invoice = array_fill_keys(['adresse','sprache','kundennummer','projekt','auftrag','buchhaltung',
            'lieferschein','datum_de','datum','belegnr','doppel','freitext','ustid','soll','ist','land','mahnwesen_datum',
            'zahlungsweise','zahlungsstatus','zahlungszieltage','zahlungszieltageskonto','zahlungszielskonto',
            'waehrung','mahn_name','mahn_tage','mahn_gebuehr','heute','mahn_mail','mahn_druck','email'], '');
        $this->invoice = array_replace($this->invoice, ['id' => 42, 'mahnwesen' => 2,
            'datum' => '01.10.2026', 'rechnung_datum_roh' => '2026-10-01',
            'rechnung_versendet_am' => '2026-10-01', 'rechnung_zahlungszieltage' => '0',
            'rechnung_typ' => '', 'rechnung_waehrung' => 'EUR', 'rechnung_soll' => '1400.00',
            'mahn_verzugskosten' => '1', 'mahn_gebuehr' => '99.00', 'mahn_name' => 'Mahnung 1',
            'mahn_tage' => '21', 'mahn_mail' => 1, 'mahn_druck' => 1, 'belegnr' => 'R42', 'email' => 'test@example.org']);
    }
    public function SelectArr($sql) {
        if (str_contains($sql, 'SELECT tage FROM mahnwesen')) { return [['tage' => 21], ['tage' => 35]]; }
        return str_contains($sql, 'r.*') ? [$this->invoice] : [];
    }
    public function Select($sql) { return ''; }
    public function Update($sql) { $this->updates[] = $sql; }
}
class IntegrationErp
{
    public array $lookups = [];
    public function GetGeschaeftsBriefBetreff($name, ...$args) { $this->lookups[] = $name; return '{MAHNGEBUEHR}'; }
    public function GetGeschaeftsBriefText($name, ...$args) { $this->lookups[] = $name; return '{MAHNGEBUEHR}|{VERZUGSBEGINN}|{GESAMTFORDERUNG}'; }
    public function GetSaldoDokument(...$args) { return ['betrag' => '-1000.00', 'waehrung' => 'EUR']; }
    public function EUR($value) { return number_format((float)$value, 2, ',', '.'); }
    public function ParseVars($map, $text) {
        foreach ($map as $key => $value) { $text = str_replace('{'.strtoupper($key).'}', (string)$value, $text); }
        return $text;
    }
    public function ParseUserVars($type, $id, $text) { return $text; }
    public function RechteVorhanden(...$args) { return true; }
    public function MailSend(...$args) { return true; }
    public function CreateDatei(...$args) { return 123; }
    public function __call($method, $args) { return ''; }
}
$app = (object)['DB' => new IntegrationDb(), 'erp' => new IntegrationErp(),
    'Container' => new class($service) {
        public bool $unavailable = false;
        public function __construct(public $service) {}
        public function get($key) {
            if ($this->unavailable) { throw new RuntimeException('Module unavailable'); }
            return $this->service;
        }
    },
    'Tpl' => new class {
        public array $values = [];
        public function Set($key, $value) { $this->values[$key] = $value; }
        public function Parse(...$args) {}
    },
    'Secure' => new class {
        public array $post = [];
        public function GetPOST($key) { return $this->post[$key] ?? ''; }
        public function GetGET($key) { return ''; }
    },
    'User' => new class {
        public function GetName() { return 'Test'; }
        public function GetParameter($key) { return ''; }
        public function SetParameter(...$args) {}
    },
    'YUI' => new class { public function TableSearch(...$args) {} },
    'printer' => new class { public function Drucken(...$args) {} },
];
$page = new IntegrationPage($app, true);
$missing = false;
$built = $page->MahnwesenMessage(42);
check('0,00 EUR', $built['betreff'], 'Page replaces legacy fee');
check('b2c', $built['verzugskosten']->kundentyp, 'Page uses invoice type');
check('2026-11-01', $built['verzugskosten']->verzugsbeginn, 'Page passes raw SQL date');
check(['Mahnung 1_Privat', 'Mahnung 1_Privat'], $app->erp->lookups, 'Page uses private subject and text');
$app->Container->unavailable = true;
check('99,00', $page->MahnwesenMessage(42)['betreff'], 'Container failure preserves legacy fee');
check(false, array_key_exists('verzugskosten', $page->GetInput()), 'Unavailable module does not write missing schema column');
$app->Container->unavailable = false;
$missing = true;
check('Basiszinssatz fehlt ab 2026-11-01', $page->MahnwesenMessage(42)['fehler'], 'Page exposes missing rate');
$app->Secure->post = ['verzugskosten' => '1'];
check('1', $page->GetInput()['verzugskosten'], 'Checkbox input');
$page->SetInput(['name' => '', 'tage' => 21, 'gebuehr' => '', 'mail' => 1, 'druck' => 1, 'verzugskosten' => 1]);
check('checked', $app->Tpl->values['VERZUGSKOSTEN'], 'Checkbox output');

class RechnungPDF
{
    public string $filename = 'test.pdf';
    public static array $data = [];
    private array $costs = [];
    public function __construct(...$args) {}
    public function setVerzugskosten(?array $data) { $this->costs = $data; }
    public function GetRechnung($id, ...$args) { self::$data[$id] = $this->costs; }
    public function displayTMP() { return tempnam(sys_get_temp_dir(), 'verzug_'); }
}
class IntegrationSendPage extends IntegrationPage
{
    public array $messages = [];
    public function MahnwesenMessage($id) { return $this->messages[$id]; }
    public function MahnungCRM(string $typ, array $rechnung, $betreff, $text, $fileid, $filename) {}
}
$send = new IntegrationSendPage($app, true);
$send->messages = [41 => ['fehler' => 'Basiszinssatz fehlt', 'rechnung' => ['belegnr' => 'R41']], 42 => $built];
$logs = [];
$app->Secure->post = ['sel_aktion' => 'mahnen', 'auswahl' => [41, 42], 'seldrucker' => 1];
$send->mahnwesen_list();
check([42], array_keys(RechnungPDF::$data), 'Loop skips failed invoice and sends following invoice');
check(1400.0, RechnungPDF::$data[42]['rechnungsbetrag'], 'PDF invoice amount');
check(400.0, RechnungPDF::$data[42]['bezahlt'], 'PDF partial payment');
check(1, count($logs), 'Actual loop logs once for print and mail');
check(123, $logs[0][6], 'Actual loop logs generated file id');
check(1, count($app->DB->updates), 'Actual loop updates only successful invoice');
check(true, str_contains($app->Tpl->values['MESSAGE'], 'Rechnung R41: Basiszinssatz fehlt'), 'Loop displays invoice error');
restore_error_handler();
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
