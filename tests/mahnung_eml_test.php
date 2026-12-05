<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';

use Xentral\Modules\Verzugskosten\Service\MahnungEmlService as Eml;
use Xentral\Components\Mailer\Config\SmtpMailerConfig;
use Xentral\Components\Mailer\Data\EmailMessage;
use Xentral\Components\Mailer\Data\EmailRecipient;
use Xentral\Components\Mailer\Transport\PhpMailerTransport;
use PHPMailer\PHPMailer\PHPMailer;

$passed = 0;
$failed = 0;
function check($expected, $actual, string $label): void {
    global $passed, $failed;
    if ($expected === $actual) { $passed++; }
    else { $failed++; echo 'FAIL '.$label.': '.var_export($actual, true).PHP_EOL; }
}
function rejects(callable $fn, string $label): void {
    try { $fn(); check(true, false, $label); }
    catch (RuntimeException $e) { check(true, true, $label); }
}
$body = "--pdf-boundary\r\nContent-Type: application/pdf\r\nContent-Transfer-Encoding: base64\r\n\r\nJVBERi0xLjQK\r\n--pdf-boundary--\r\n";
$mime = "From: Buchhaltung <sender@example.org>\r\n"
    ."To: \"Kunde, Anton\" <a@example.org>,\r\n\t=?UTF-8?Q?M=C3=BCller?= <b@example.org>\r\n"
    ."Cc: c@example.org, A@example.org\r\nSubject: =?UTF-8?Q?Mahnung_f=C3=BCr_Rechnung_123?=\r\n"
    ."Date: old\r\n\tdate continuation\r\nMessage-ID: <old@example.org>\r\n old continuation\r\n"
    ."X-Preserved: value\r\n folded\r\nContent-Type: multipart/mixed; boundary=pdf-boundary\r\n\r\n".$body;
$new = Eml::refreshHeaders($mime, 'Sat, 05 Dec 2026 10:00:00 +0100', '<new@example.org>');
check($body, explode("\r\n\r\n", $new, 2)[1], 'PDF body bytegleich');
check(false, strpos($new, 'continuation'), 'Alte gefaltete Header entfernt');
check(1, substr_count($new, 'Date:'), 'Date genau einmal');
check(1, substr_count($new, 'Message-ID:'), 'Message-ID genau einmal');
check(true, strpos($new, "X-Preserved: value\r\n folded") !== false, 'Andere Header bytegleich');
check(['a@example.org','b@example.org','c@example.org'], Eml::addresses($mime), 'To/Cc Namen encoded words dedupliziert');
check(['sender@example.org'], Eml::addresses($mime, ['From']), 'Envelope From');
check('Mahnung f'."\xc3\xbc".'r Rechnung 123', Eml::decodedHeader($mime, 'Subject'), 'Subject dekodiert');
check('20261205_RE123_Mahnung.eml', Eml::filename('123', 'Mahnung 3', '20261205'), 'Mahn-Dateiname');
check('20261205_RE123_Zahlungserinnerung.eml', Eml::filename('123', ' Zahlungserinnerung', '20261205'), 'Erinnerungs-Dateiname');
check('20261205_RE.._.._123_Mahnung.eml', Eml::filename('../../123', 'Mahnung', '20261205'), 'Keine Pfadtraversierung');
$lf = "From: a@example.org\nSubject: Mahnung\n\nraw\x00body\n";
check("raw\x00body\n", explode("\n\n", Eml::refreshHeaders($lf, 'new date', '<new@example.org>'), 2)[1], 'LF body unveraendert');
rejects(static function () { Eml::refreshHeaders('not mime', 'date', '<new@example.org>'); }, 'Kaputte MIME abweisen');
rejects(static function () use ($mime) { Eml::refreshHeaders($mime, "date\r\nBcc: attacker@example.org", '<new@example.org>'); }, 'Header-Injection abweisen');
check(1, substr_count(Eml::refreshHeaders($lf, 'date', '<new@example.org>'), 'Message-ID:'), 'Fehlenden Header ergaenzen');

$withCcFold = str_replace('Cc: c@example.org, A@example.org', "Cc: c@example.org,\r\n\tA@example.org", $mime);
$redirected = Eml::refreshHeaders($withCcFold, 'new date', '<new@example.org>', ' new@example.org ');
check('new@example.org', Eml::header($redirected, 'To'), 'Gefaltetes To durch eine Adresse ersetzen');
check('', Eml::header($redirected, 'Cc'), 'Gefaltetes Cc entfernen');
check(false, strpos($redirected, 'A@example.org'), 'Cc Folgezeilen entfernen');
check(false, strpos($redirected, 'b@example.org'), 'To Folgezeilen entfernen');
check($body, explode("\r\n\r\n", $redirected, 2)[1], 'Empfaengerwechsel erhaelt PDF Body bytegleich');
check(true, strpos($redirected, "X-Preserved: value\r\n folded") !== false, 'Empfaengerwechsel erhaelt sonstige Header');
check(Eml::refreshHeaders($mime, 'date', '<new@example.org>'),
    Eml::refreshHeaders($mime, 'date', '<new@example.org>', ''), 'Leerer Empfaenger behaelt bisherigen Versand');
check(['new@example.org'], Eml::addresses(Eml::refreshHeaders($lf, 'date', '<new@example.org>', 'new@example.org')),
    'Fehlendes To bei LF ergaenzen');
check(null, Eml::recipientOverride(null), 'Fehlender Empfaenger optional');
check(null, Eml::recipientOverride(''), 'Leerer Empfaenger optional');
check(null, Eml::recipientOverride('   '), 'Nur Leerzeichen optional');
check('new@example.org', Eml::recipientOverride(' new@example.org '), 'Empfaenger trimmen');
foreach (['invalid', 'a@example.org, b@example.org', 'a@example.org; b@example.org',
    'Name <a@example.org>', "a@example.org\r\nBcc: attacker@example.org", "a@example.org\n",
    "\ra@example.org", str_repeat('a', 243).'@example.org', ['a@example.org']] as $invalid) {
    rejects(static function () use ($invalid) { Eml::recipientOverride($invalid); }, 'Ungueltigen Empfaenger abweisen');
}
rejects(static function () use ($mime) {
    Eml::refreshHeaders($mime, 'date', '<new@example.org>', "a@example.org\r\nCc: attacker@example.org");
}, 'Empfaengerheader vor Injection schuetzen');

class EmlSmtpDouble {
    public $calls = [];
    public $fail = '';
    public $data = null;
    public function connect($host, $port, $timeout) { $this->calls[] = ['connect', $host, $port]; return $this->fail !== 'connect'; }
    public function hello($host) { $this->calls[] = ['hello']; return true; }
    public function startTLS() { $this->calls[] = ['tls']; return $this->fail !== 'tls'; }
    public function authenticate($user, $password) { $this->calls[] = ['auth']; return $this->fail !== 'auth'; }
    public function mail($sender) { $this->calls[] = ['mail', $sender]; return true; }
    public function recipient($address) { $this->calls[] = ['recipient', $address]; return $this->fail !== 'recipient'; }
    public function data($mime) { $this->data = $mime; return true; }
    public function quit() { $this->calls[] = ['quit']; }
    public function close() { $this->calls[] = ['close']; }
}
$account = ['smtp'=>'smtp.example.org', 'smtp_extra'=>1, 'smtp_authtype'=>'smtp', 'smtp_ssl'=>1,
    'smtp_port'=>587, 'smtp_frommail'=>'sender@example.org', 'benutzername'=>'test', 'passwort'=>'test'];
$smtp = new EmlSmtpDouble();
Eml::sendRaw($new, $account, ['copy@example.org', 'a@example.org', ''], $smtp);
check($new, $smtp->data, 'Exakte MIME an SMTP DATA');
check([['recipient','a@example.org'], ['recipient','b@example.org'], ['recipient','c@example.org'], ['recipient','copy@example.org']],
    array_values(array_filter($smtp->calls, static function ($c) { return $c[0] === 'recipient'; })), 'To Cc Bcc Envelope');
check(true, in_array(['tls'], $smtp->calls, true), 'STARTTLS aktiv');
check(['close'], end($smtp->calls), 'Verbindung geschlossen');
$smtp = new EmlSmtpDouble();
Eml::sendRaw($new, $account, ['copy@example.org', 'NEW@example.org', 'copy@example.org', ''], $smtp, 'new@example.org');
check([['recipient','new@example.org'], ['recipient','copy@example.org']],
    array_values(array_filter($smtp->calls, static function ($c) { return $c[0] === 'recipient'; })),
    'Abweichender Envelope nur neuer Empfaenger und deduplizierte Firmen Bcc');
check($new, $smtp->data, 'Expliziter Envelope veraendert MIME nicht');
$smtp = new EmlSmtpDouble();
Eml::sendRaw($redirected, $account, ['copy@example.org'], $smtp, 'new@example.org');
check($redirected, $smtp->data, 'Umadressierte MIME exakt versenden');
$smtp = new EmlSmtpDouble();
rejects(static function () use ($new, $account, $smtp) {
    Eml::sendRaw($new, $account, [], $smtp, 'a@example.org, b@example.org');
}, 'Ungueltiger Envelope vor SMTP abweisen');
check([], $smtp->calls, 'Keine SMTP-Verbindung bei ungueltigem Empfaenger');
foreach (['connect','tls','auth','recipient'] as $fail) {
    $smtp = new EmlSmtpDouble(); $smtp->fail = $fail;
    rejects(static function () use ($new, $account, $smtp) { Eml::sendRaw($new, $account, [], $smtp); }, 'SMTP '.$fail);
    check(null, $smtp->data, 'Kein DATA nach '.$fail);
    check(['close'], end($smtp->calls), 'Close nach '.$fail);
}
$smtp = new EmlSmtpDouble();
Eml::sendRaw($new, array_replace($account, ['smtp_ssl'=>2, 'smtp_port'=>465]), [], $smtp);
check(['connect','ssl://smtp.example.org',465], $smtp->calls[0], 'SSL Port 465');
check(false, in_array(['tls'], $smtp->calls, true), 'Kein STARTTLS bei SSL');
rejects(static function () use ($new, $account) { Eml::sendRaw($new, array_replace($account, ['smtp_frommail'=>'other@example.org'])); }, 'Falsches Konto abweisen');

class EmlPhpMailerDouble extends PHPMailer {
    public $ok = true;
    public function send() { return $this->ok && $this->preSend(); }
}
$phpMailer = new EmlPhpMailerDouble(true);
$transport = new PhpMailerTransport($phpMailer, new SmtpMailerConfig(['sender_email'=>'sender@example.org']));
$email = new EmailMessage('Mahnung', 'Original body', [new EmailRecipient('a@example.org')]);
check(true, $transport->sendEmail($email), 'Transport erfolgreich');
check($phpMailer->getSentMIMEMessage(), $transport->getLastMimeMessage(), 'Tatsaechliche Transport-MIME');
check(true, strpos($transport->getLastMimeMessage(), 'Original body') !== false, 'Transport Body enthalten');
$phpMailer->ok = false;
check(false, $transport->sendEmail($email), 'Zweiter Versand fehlgeschlagen');
check('', $transport->getLastMimeMessage(), 'Kein veralteter MIME-Puffer nach Fehler');

class EmlArchiveDb {
    public $valid = true;
    public function Select($sql) { return strpos($sql, 'SELECT belegnr') === 0 ? '123' : ($this->valid ? 42 : false); }
}
class EmlArchiveErp {
    public $tmp;
    public $stored;
    public $name;
    public $keyword;
    public $copy = true;
    public function GetTMP() { return sys_get_temp_dir(); }
    public function CreateDatei($name, $subject, $description, $number, $tmp, $user) {
        $this->tmp = $tmp; $this->name = $name;
        if ($this->copy) { copy($tmp, $this->stored); }
        return 42;
    }
    public function GetDateiPfad($id) { return $this->stored; }
    public function GetDateiName($id) { return $this->name; }
    public function AddDateiStichwort(...$args) { $this->keyword = $args; }
}
$app = (object)['DB'=>new EmlArchiveDb(), 'erp'=>new EmlArchiveErp(),
    'User'=>new class { public function GetName() { return 'Tester'; } }];
$app->erp->stored = tempnam(sys_get_temp_dir(), 'eml_test_');
try {
    check(42, Eml::archive($app, 123, $mime, 'Mahnung'), 'DMS Datei angelegt');
    check($mime, Eml::load($app, 123, 42), 'Archiv vollstaendig bytegleich');
    check([42,'mahnung','rechnung',123], $app->erp->keyword, 'Rechnungs-Stichwort');
    check(false, is_file($app->erp->tmp), 'Tempdatei geloescht');
    $app->DB->valid = false;
    rejects(static function () use ($app) { Eml::load($app, 999, 42); }, 'Fremde Datei abweisen');
    $app->DB->valid = true;
    $app->erp->name = 'mahnung.pdf';
    rejects(static function () use ($app) { Eml::load($app, 123, 42); }, 'PDF statt EML abweisen');
    $app->erp->copy = false;
    file_put_contents($app->erp->stored, 'truncated');
    rejects(static function () use ($app, $mime) { Eml::archive($app, 123, $mime, 'Mahnung'); }, 'DMS Kopierfehler erkennen');
    check(false, is_file($app->erp->tmp), 'Tempdatei auch bei Fehler geloescht');
} finally {
    unlink($app->erp->stored);
}

echo "PASS $passed FAIL $failed\n";
exit($failed ? 1 : 0);
