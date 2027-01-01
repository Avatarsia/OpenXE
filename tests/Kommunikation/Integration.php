<?php

declare(strict_types=1);

use Xentral\Components\Database\Database;
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Calls;
use Xentral\Modules\Kommunikation\Desk;
use Xentral\Modules\Kommunikation\MailImport;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

// No device key, message or DB parameters in exception traces.
ini_set('zend.exception_ignore_args', '1');
require __DIR__ . '/Fixtures.php';
$registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
$db = $registry->get('Database');

function guardKz(Database $db): void
{
    if ($db->fetchValue('SELECT DATABASE()') !== 'openxe_kz_test') {
        throw new RuntimeException('Integrationstest nur mit openxe_kz_test erlaubt.');
    }
}

$checks = 0;
function verifyKz(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException("Fehlgeschlagen: $test");
    }
    ++$checks;
}

function deniedKz(callable $action, string $test): void
{
    try {
        $action();
    } catch (DomainException $e) {
        verifyKz(true, $test);
        return;
    }
    throw new RuntimeException("Keine Ablehnung: $test");
}

guardKz($db);
$db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
guardKz($db);
seedKommunikation($db);
verifyKz(str_contains($db->fetchValue('SELECT @@SESSION.sql_mode'), 'STRICT_TRANS_TABLES'), 'Strict SQL nach Seed');

// New Access per dispatch, as in separate HTTP requests. Deny selected permissions
// independently of ownership, also for the second member of the project.
$dispatch = static function (array $input, array $deny = [], int $user = 710) use ($db) {
    guardKz($db);
    $stub = new class($user, $deny) {
        public function __construct(private int $user, private array $deny) {}
        public function GetID(): int { return $this->user; }
        public function GetType(): string { return 'benutzer'; }
        public function Firmendaten(string $field): bool { return false; }
        public function RechteVorhanden(string $module, string $action): bool
        {
            return !in_array("$module/$action", $this->deny, true);
        }
    };
    $access = new Access($db, (object)['User' => $stub, 'erp' => $stub]);
    return (new Desk($db, $access))->dispatch($input);
};
$record = static fn(array $deny = []) => $dispatch(['op' => 'record', 'address' => 720], $deny);
$tasks = static fn(array $deny = [], int $user = 710) =>
    array_column($dispatch(['op' => 'day'], $deny, $user)['tasks'], null, 'id');
$token = bin2hex(random_bytes(16));
$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
$tomorrow = $now->modify('+1 day')->format('Y-m-d') . ' 12:00';
$later = $now->modify('+2 days')->format('Y-m-d') . ' 12:30';

deniedKz(fn() => $dispatch(['op' => 'day'], ['kommunikation/list']), 'Modul gesperrt');
deniedKz(fn() => $record(['adresse/brief']), 'CRM gesperrt');
deniedKz(fn() => $dispatch(['op' => 'record', 'address' => 722]), 'Fremdes Projekt');
guardKz($db);
$db->beginTransaction();
try {
    foreach (['2099-12-30', '2025-12-30'] as $limit) {
        $db->perform('UPDATE adresse_rolle SET bis = :limit WHERE adresse = 710', ['limit' => $limit]);
        deniedKz(fn() => $record(), 'Projektrolle ohne gemeinsame Berechtigung');
    }
} finally {
    $db->rollBack();
}
foreach (['Nora', '03023125000', 'AN-071', 'R-218'] as $query) {
    $matches = $dispatch(['op' => 'search', 'query' => $query]);
    verifyKz(in_array(720, array_column($matches, 'id'), true), "Suche $query");
}
verifyKz(!$dispatch(['op' => 'search', 'query' => 'AN-073']), 'Fremder Beleg nicht suchbar');
$jobs = array_column($record()['jobs'], 'id');
verifyKz(!array_diff(['angebot:730', 'auftrag:733', 'ticket:740'], $jobs), 'Offene Vorgaenge');
verifyKz(!array_intersect(['angebot:731', 'angebot:732'], $jobs), 'Kunden- und Projektgrenze');
verifyKz(!in_array('angebot:730', array_column($record(['angebot/edit'])['jobs'], 'id'), true), 'Belegrechte');
if ($db->fetchValue("SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'seriennummern_beleg_position'")) {
    $serial = ['op' => 'search', 'query' => 'NATIVE-753'];
    verifyKz(array_column($dispatch($serial), 'id') === [720], 'Native Seriennummer am Lieferschein');
    verifyKz(!$dispatch($serial, ['seriennummern/list']) && !$dispatch($serial, ['lieferschein/edit']),
        'Native Seriennummer geschuetzt');
    verifyKz(str_contains(json_encode($record()['history']), 'NATIVE-753')
        && !str_contains(json_encode($record(['seriennummern/list'])['history']), 'NATIVE-753'),
        'Native Seriennummer im Verlauf');
}
if ($db->fetchValue("SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'ticket_repair_details'")) {
    foreach (['Bambu A1', 'A1-4826'] as $query) {
        $input = ['op' => 'search', 'query' => $query];
        verifyKz(array_column($dispatch($input), 'id') === [720], "Reparatursuche $query");
        verifyKz(!$dispatch($input, ['repairintegration/list']), 'Keine Seriennummer ohne Reparaturrecht');
        verifyKz(!$dispatch($input, ['ticket/edit']), 'Kein Reparaturfall ohne Ticketrecht');
    }
    $job = array_column($record()['jobs'], null, 'id')['ticket:740'];
    verifyKz(str_contains($job['detail'], 'A1-4826')
        && $job['url'] === 'index.php?module=ticket&action=edit&id=740', 'Link zum Reparaturfall');
}

$consent = static fn(bool $allow) => [
    'op' => 'consent', 'address' => 720, 'phone' => $allow, 'mail' => $allow,
    'wa' => $allow, 'version' => $record()['allowed']['version'],
];
$dispatch($consent(false));
$grant = $consent(true);
$note = [
    'op' => 'save', 'address' => 720, 'job' => 'angebot:730', 'channel' => 'wa', 'call' => 0,
    'text' => "KZ-$token </textarea> A&B \u{1f4de}", 'key' => $token, 'owner' => 710, 'due' => $tomorrow,
];
deniedKz(fn() => $dispatch($note), 'WhatsApp ohne Freigabe');
deniedKz(fn() => $dispatch($grant, ['kommunikation/consent']), 'Keine Freigaberechte');
$dispatch($grant);
deniedKz(fn() => $dispatch($grant), 'Veraltete Freigabe');
$allowed = $record()['allowed'];
verifyKz($allowed['phone'] && $allowed['mail'] && $allowed['wa'], 'Drei aktive Kanaele');
guardKz($db);
$db->exec("UPDATE adresse SET mobil = '+493023125002' WHERE id = 720");
try {
    $changed = $record()['allowed'];
    verifyKz(!$changed['phone'] && !$changed['wa'] && $changed['mail'], 'Geaenderte Nummer');
    deniedKz(fn() => $dispatch($note), 'WhatsApp nach Nummernwechsel');
    deniedKz(fn() => $dispatch(['version' => $allowed['version']] + $grant), 'Alter Kontaktstand');
} finally {
    guardKz($db);
    $db->exec("UPDATE adresse SET mobil = '+493023125000' WHERE id = 720");
}

foreach (['kommunikation/write', 'kommunikation/remind', 'angebot/edit'] as $right) {
    deniedKz(fn() => $dispatch($note, [$right]), "Notiz ohne $right");
}
foreach (['angebot:731', 'angebot:732'] as $job) {
    deniedKz(fn() => $dispatch(['job' => $job] + $note), "Fremder Vorgang $job");
}
deniedKz(fn() => $dispatch(['owner' => 711] + $note), 'Empfaenger ohne Rueckrufrecht');
$saved = $dispatch($note);
verifyKz($saved === $dispatch($note) && $saved['note'] > 0 && $saved['due'] > 0, 'Identische IDs bei Wiederholung');
deniedKz(fn() => $dispatch(['text' => 'Anders'] + $note), 'Entwurf bereits verwendet');
$rows = $db->fetchAll(
    'SELECT d.content, d.betreff, w.beschreibung, w.id, w.bearbeiter FROM kommunikation_crm c
     JOIN dokumente d ON d.id = c.note_id AND d.adresse_to = 720
     JOIN wiedervorlage w ON w.id = c.due_id AND w.adresse = 720
     WHERE c.user_id = 710 AND c.draft = :token', ['token' => $token]
);
verifyKz(count($rows) === 1 && (int)$rows[0]['bearbeiter'] === 710, 'Native CRM-Notiz mit Wiedervorlage');
verifyKz(!str_contains($rows[0]['beschreibung'], $token) && !str_contains($rows[0]['betreff'], '12:00'),
    'Kein geschuetzter Text oder Termin in der Vorschau');
verifyKz((int)$db->fetchValue('SELECT COUNT(*) FROM dokumente WHERE adresse_to = 720 AND content LIKE :text',
    ['text' => "%$token%"]) === 0, 'Vorgangsdetails nicht ueber Adressdokument sichtbar');
$plain = ['job' => '', 'due' => '', 'channel' => 'note', 'key' => bin2hex(random_bytes(16))] + $note;
$plainId = $dispatch($plain)['note'];
verifyKz($dispatch($plain)['note'] === $plainId && (int)$db->fetchValue(
    "SELECT COUNT(*) FROM dokumente WHERE adresse_to = 720 AND content LIKE :text AND content NOT LIKE '%</textarea>%'",
    ['text' => "%$token%"]) === 1, 'Adressnotiz einmal im CRM mit Escaping');
verifyKz(in_array($note['text'], array_column($record()['history'], 'text'), true), 'WhatsApp im Verlauf');
verifyKz(count(array_filter($record(['angebot/edit'])['history'], static fn($e) => $e['text'] === $note['text'])) === 1,
    'Nur die Adressnotiz ohne Vorgangsrecht');
$id = (int)$rows[0]['id'];
$task = "due:$id";
verifyKz(!isset($tasks()[$task]), 'Kuenftiger Rueckruf');
guardKz($db);
$db->perform('UPDATE wiedervorlage SET datum_erinnerung = :day WHERE id = :id',
    ['day' => $now->modify('-1 day')->format('Y-m-d'), 'id' => $id]);
$due = $tasks()[$task] ?? [];
verifyKz(($due['urgent'] ?? false) && $due['job'] === 'angebot:730', 'Ueberfaelliger Rueckruf');
verifyKz(!isset($tasks([], 711)[$task]) && !isset($tasks(['angebot/edit'])[$task]), 'Verantwortlicher und Beleg');
$move = ['op' => 'postpone', 'id' => $id, 'address' => 720, 'due' => $later, 'expected' => $due['at'], 'text' => $token];
deniedKz(fn() => $dispatch($move, [], 711), 'Fremder Rueckruf');
$dispatch($move);
deniedKz(fn() => $dispatch(['op' => 'complete'] + $move), 'Veralteter Termin');
$finish = ['op' => 'complete', 'expected' => "$later:00", 'text' => "Erledigt $token", 'due' => ''] + $move;
$dispatch($finish);
deniedKz(fn() => $dispatch($finish), 'Doppelter Abschluss');
verifyKz($db->fetchValue('SELECT ergebnis FROM wiedervorlage WHERE id = :id AND abgeschlossen = 1',
    ['id' => $id]) !== $finish['text'] && in_array($finish['text'], array_column($record()['history'], 'text'), true),
    'Rueckrufergebnis nur bei Vorgangsrecht');
verifyKz(!in_array($finish['text'], array_column($record(['kommunikation/remind'])['history'], 'text'), true)
    && !(int)$db->fetchValue('SELECT COUNT(*) FROM wiedervorlage_protokoll WHERE ergebnis LIKE :text',
        ['text' => "%$token%"]), 'Rueckrufdetails vor der nativen Vorschau geschuetzt');
verifyKz((int)$db->fetchValue('SELECT COUNT(*) FROM wiedervorlage_protokoll WHERE wiedervorlageid = :id',
    ['id' => $id]) === 2, 'Verschiebung und Abschluss protokolliert');

$mailbox = "kz-$token@example.org";
$raw = "Message-ID: <$token@example.org>\r\nFrom: Nora <nora@example.org>\r\nTo: $mailbox\r\n"
    . "Importance: high\r\nSubject: Abholung\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nWann ist die Abholung?";
$import = static function () use ($db, $mailbox, $raw, $now): bool {
    guardKz($db);
    return MailImport::store($db, 710, $mailbox, 'in', $raw, $now->format('Y-m-d H:i:s'));
};
verifyKz($import() && !$import(), 'Mailimport idempotent');
$mailId = (int)$db->fetchValue('SELECT id FROM kommunikation_mail WHERE user_id = 710 AND mailbox = :mailbox',
    ['mailbox' => $mailbox]);
$mailTask = "mail:$mailId";
$known = $tasks()[$mailTask];
verifyKz($known['type'] === 'reply' && $known['address'] === 720 && $known['job'] === ''
    && $known['canLink'], 'Kundenmail automatisch ohne Beleg zugeordnet');
verifyKz(in_array($mailbox, array_column($record()['history'], 'source'), true), 'Automatisch in Kundenakte');
verifyKz(!isset($tasks([], 711)[$mailTask]) && !isset($tasks(['kommunikation/mail'])[$mailTask]), 'Postfachrechte');
$assign = ['op' => 'assign', 'address' => 720, 'job' => 'angebot:730', 'id' => $mailId];
$answer = ['op' => 'answer'] + $assign;
deniedKz(fn() => $dispatch($answer), 'Antwort mit noch nicht zugeordnetem Beleg');
deniedKz(fn() => $dispatch($assign, [], 711), 'Fremde Mail');
deniedKz(fn() => $dispatch(['job' => 'angebot:732'] + $assign), 'Mail mit fremdem Vorgang');
$dispatch($assign);
deniedKz(fn() => $dispatch(['job' => 'auftrag:733'] + $assign), 'Vorgang nur einmal ergaenzbar');
verifyKz(($tasks()[$mailTask]['type'] ?? '') === 'reply', 'Antwort nach Zuordnung noch offen');
verifyKz($tasks()[$mailTask]['urgent'] === true, 'Dringende Antwort nach Zuordnung');
deniedKz(fn() => $dispatch($answer, ['kommunikation/mail']), 'Antwort ohne Recht');
$dispatch($answer);
verifyKz(!isset($tasks()[$mailTask]) && in_array($mailbox, array_column($record()['history'], 'source'), true),
    'Bestaetigte Antwort bleibt im Verlauf');

$unknown = "neu-$token@example.org";
$external = static function (string $mode, string $key) use ($db, $token, $unknown, $mailbox, $now) {
    guardKz($db);
    $raw = "Message-ID: <$key-$token@example.org>\r\nFrom: $unknown\r\nTo: $mailbox\r\n"
        . "Subject: AN-071\r\nX-Label: OpenXE\r\n\r\nTest";
    return MailImport::store($db, 710, $mailbox, 'in', $raw, $now->format('Y-m-d H:i:s'), $mode);
};
deniedKz(fn() => $external('', 'archive'), 'Unbekannter ohne Serveretikett');
verifyKz(!$db->fetchValue('SELECT 1 FROM kommunikation_mail WHERE peer = :unknown', compact('unknown')),
    'Keine fremde Vorschau oder Metadaten gespeichert');
foreach (['archive', 'open'] as $mode) {
    verifyKz($external($mode, $mode) && !$external($mode, $mode), "Einmalige etikettierte Mail $mode");
    $id = (int)$db->fetchValue('SELECT id FROM kommunikation_mail WHERE peer = :unknown AND message_id = :message',
        ['unknown' => $unknown, 'message' => "<$mode-$token@example.org>"]);
    $task = $tasks()["mail:$id"];
    verifyKz($task['type'] === 'assign' && $task['address'] === 0 && !$task['job']
        && $task['archive'] === ($mode === 'archive'), "Unbekannter trotz Belegnummer erst zuordnen $mode");
    deniedKz(fn() => $dispatch(['id' => $id] + $assign), 'Fremder Kontakt trotz Label');
}
guardKz($db);
$db->perform('DELETE FROM kommunikation_mail WHERE peer = :unknown AND mailbox = :mailbox',
    compact('unknown', 'mailbox'));

$calls = new Calls($db, new Access($db, null));
guardKz($db);
deniedKz(fn() => $calls->provision(711), 'Keine Kopplung ohne Telefonrecht');
$device = $calls->provision(710);
try {
    $key = hex2bin($device['secret']);
    $caller = hash_hmac('sha256', "caller\n$token\n+493023125000", $key);
    $body = json_encode(['event' => $token, 'caller' => $caller, 'at' => time()], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', "openxe-call-v1\n" . $device['device'] . "\n" . $body, $key);
    for ($i = 0; $i < 2; ++$i) {
        guardKz($db);
        $calls->receive($device['device'], $signature, $body);
    }
    $events = $db->fetchCol('SELECT id FROM kommunikation_call WHERE device = :device',
        ['device' => $device['device']]);
    verifyKz(count($events) === 1, 'Anruf nur einmal erfasst');
    $callId = (int)$events[0];
    $poll = static fn(int $user = 710) => array_column($dispatch(['op' => 'poll'], [], $user), null, 'id');
    $card = "call:$callId";
    verifyKz(($poll()[$card]['address'] ?? null) === 720 && !isset($poll(711)[$card]), 'Anruf nur beim Empfaenger');
    $save = ['channel' => 'phone', 'key' => bin2hex(random_bytes(16)), 'call' => $callId, 'due' => '',
        'text' => "Telefon $token"] + $note;
    deniedKz(fn() => $dispatch(['text' => ''] + $save), 'Anruf mit ungueltiger Notiz');
    verifyKz(!$db->inTransaction() && isset($poll()[$card]), 'Rollback erhaelt Anrufkarte');
    $result = $dispatch($save);
    verifyKz($result === $dispatch($save) && $result['note'] > 0, 'Erneuter Anruf-Save nach geschlossener Karte');
    verifyKz(!isset($poll()[$card]) && in_array($save['text'], array_column($record()['history'], 'text'), true),
        'Anruf geschlossen und Telefonnotiz im CRM');
} finally {
    guardKz($db);
    $calls->revoke($device['device']);
}

echo "Kommunikation Integration: $checks OK\n";
