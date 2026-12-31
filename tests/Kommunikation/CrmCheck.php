<?php

declare(strict_types=1);

// Standalone: php -d extension=pdo_sqlite tests/Kommunikation/CrmCheck.php
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Crm;
use Xentral\Modules\Kommunikation\OwnerAccess;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

final class CrmDatabase extends PDO
{
    public function perform(string $sql, array $params = []): PDOStatement
    {
        $sql = str_replace([' FOR UPDATE', 'ON DUPLICATE KEY UPDATE id = id'], ['', 'ON CONFLICT DO NOTHING'], $sql);
        if (isset($params['ids'])) {
            $sql = str_replace(':ids', implode(',', array_map('intval', $params['ids'])), $sql);
            unset($params['ids']);
        }
        $statement = $this->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->perform($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchRow(string $sql, array $params): array
    {
        return $this->fetchAll($sql, $params)[0] ?? [];
    }

    public function fetchValue(string $sql, array $params = []): mixed
    {
        return $this->perform($sql, $params)->fetchColumn();
    }

    public function fetchCol(string $sql, array $params = []): array
    {
        return $this->perform($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }
}

final class CrmSession
{
    public function __construct(private int $id, private array $blocked) {}
    public function GetID(): int { return $this->id; }
    public function GetType(): string { return 'user'; }
    public function Firmendaten(string $field): bool { return true; }
    public function RechteVorhanden(string $module, string $action): bool
    {
        return !in_array("$module/$action", $this->blocked, true);
    }
}

class_alias(CrmDatabase::class, Xentral\Components\Database\Database::class);
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/Access.php';
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/Customers.php';
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/OwnerAccess.php';
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/Crm.php';
$db = new CrmDatabase('sqlite::memory:');
$db->sqliteCreateFunction('CURDATE', static fn() => '2026-12-30');
$db->sqliteCreateFunction('TIMESTAMP', static fn($day, $time) => "$day $time");
$db->sqliteCreateFunction('MAKETIME', static fn() => '00:00:00');
$db->exec(<<<'SQL'
    CREATE TABLE adresse (id INTEGER, name, geloescht, projekt INTEGER, mitarbeiternummer);
    INSERT INTO adresse VALUES (1,'Kunde',0,1,''),(2,'Sven',0,1,'MA2'),(3,'Alt',0,1,'MA3'),(4,'Fremd',0,2,'MA4'),
        (5,'Kollege',0,1,'MA5');
    CREATE TABLE user (id INTEGER, adresse INTEGER, activ, type);
    INSERT INTO user VALUES (11,2,1,'user'),(12,3,0,'user'),(13,4,1,'admin'),(14,5,1,'user');
    CREATE TABLE userrights (user INTEGER, module, action, permission);
    INSERT INTO userrights VALUES (14,'adresse','list',1),(14,'adresse','brief',1),(14,'kommunikation','list',1);
    CREATE TABLE adresse_rolle (adresse INTEGER, objekt, subjekt, parameter, von, bis);
    INSERT INTO adresse_rolle VALUES (2,'projekt','Mitarbeiter','1',NULL,NULL),(5,'projekt','Kunde','1',NULL,NULL);
    CREATE TABLE projekt (id INTEGER, oeffentlich);
    CREATE TABLE angebot (id INTEGER, adresse INTEGER, projekt INTEGER);
    INSERT INTO angebot VALUES (12,1,1);
    CREATE TABLE module_action (module, action);
    CREATE TABLE module_status (module, active);
    CREATE TABLE firmendaten_werte (name, wert);
    INSERT INTO firmendaten_werte VALUES ('onlyemployeeprojects','1');
    CREATE TABLE dokumente (id INTEGER PRIMARY KEY, adresse_from, adresse_to INTEGER, typ, von, firma, an, email_an,
        firma_an, adresse, plz, ort, land, datum, betreff, content, signatur, send_as, email, printer, fax,
        created, bearbeiter, uhrzeit, projekt INTEGER, internebezeichnung, deleted DEFAULT 0);
    INSERT INTO dokumente (adresse_to, typ, datum, betreff, content, projekt) VALUES
        (1,'notiz','2020-01-01','Alt','<p>Text</p>',1),(1,'telefon','2020-01-01','Fremd','Privat',2);
    CREATE TABLE wiedervorlage (id INTEGER PRIMARY KEY, adresse INTEGER, projekt INTEGER, bezeichnung,
        beschreibung, ergebnis, module, action, bearbeiter INTEGER, adresse_mitarbeiter, datum_angelegt,
        zeit_angelegt, datum_erinnerung, zeit_erinnerung, erinnerung, abgeschlossen DEFAULT 0, datum_abschluss);
    CREATE TABLE wiedervorlage_protokoll (wiedervorlageid, adresse_mitarbeiter, erinnerung_alt, erinnerung_neu,
        bezeichnung, beschreibung, ergebnis);
    CREATE TABLE kommunikation_crm (id INTEGER PRIMARY KEY, user_id, draft, fingerprint, call_id UNIQUE,
        address_id INTEGER, job, channel, note_id INTEGER UNIQUE, due_id INTEGER UNIQUE,
        protected_title, protected_text, UNIQUE(user_id,draft));
    SQL);

$count = 0;
function checkCrm(bool $ok, string $test): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
}

function rejectCrm(callable $operation, string $test): void
{
    try {
        $operation();
    } catch (DomainException $e) {
        checkCrm(true, $test);
        return;
    }
    throw new RuntimeException($test);
}

$session = static function (int $id = 11, array $blocked = []) use ($db): Crm {
    $app = new CrmSession($id, $blocked);
    return new Crm($db, new Access($db, (object)['User' => $app, 'erp' => $app]));
};
$crm = $session();
foreach (['2026-12-29', '2026-12-31'] as $limit) {
    $db->beginTransaction();
    $db->perform('UPDATE adresse_rolle SET bis = :limit WHERE adresse = 2', ['limit' => $limit]);
    rejectCrm(fn() => $session()->history(1), 'Befristete Rolle ausserhalb gemeinsamer ACL ' . $limit);
    $db->rollBack();
}
$text = "A&B </textarea><img src=x> [TEST] \u{1f4de}\n'Zweite Zeile'";
$draft = ['address' => 1, 'job' => 'angebot:12', 'channel' => 'wa', 'text' => $text,
    'key' => str_repeat('a', 32), 'due' => '2099-03-01 10:25', 'owner' => 2];
checkCrm($crm->owners() === [['id' => 2, 'name' => 'Sven']], 'Aktive Mitarbeiter im erlaubten Projekt');
foreach (['owner' => 3, 'job' => 'angebot:9', 'address' => 4, 'text' => str_repeat('x', 851),
          'due' => '2099-02-29 12:00', 'key' => 'bad', 'channel' => 'email'] as $field => $value) {
    rejectCrm(fn() => $crm->save([$field => $value] + $draft), $field);
}
checkCrm(!$db->fetchValue('SELECT COUNT(*) FROM kommunikation_crm'), 'Rollback');
$db->exec("UPDATE adresse SET name = '' WHERE id = 2");
rejectCrm(fn() => $crm->save($draft), 'Fehlender Mitarbeitername');
$db->exec("UPDATE adresse SET name = 'Sven' WHERE id = 2");
checkCrm(!$db->fetchValue('SELECT COUNT(*) FROM wiedervorlage'), 'Kein Rueckruf nach Fehler beim Notizspeichern');
$handoff = ['owner' => 5] + $draft;
rejectCrm(fn() => $crm->save($handoff), 'Empfaenger ohne Rueckrufrecht');
$db->exec("INSERT INTO userrights VALUES (14,'kommunikation','remind',1),(14,'kommunikation','phone',1)");
rejectCrm(fn() => $crm->save($handoff), 'Empfaenger ohne Projektrolle');
rejectCrm(fn() => OwnerAccess::requirePhone($db, 14, 1), 'Telefon ohne Projektrolle');
$db->exec("UPDATE adresse_rolle SET subjekt = 'Mitarbeiter' WHERE adresse = 5");
rejectCrm(fn() => $crm->save($handoff), 'Empfaenger ohne Belegrecht');
$db->exec("INSERT INTO userrights VALUES (14,'angebot','list',1),(14,'angebot','edit',1)");
OwnerAccess::requirePhone($db, 14, 1);
$db->beginTransaction();
$db->exec("INSERT INTO module_status VALUES ('kommunikation',0)");
rejectCrm(fn() => OwnerAccess::requirePhone($db, 14), 'Deaktiviertes Modul');
$db->rollBack();
$db->beginTransaction();
$db->exec("INSERT INTO adresse_rolle VALUES (2,'projekt','Mitarbeiter','2',NULL,NULL)");
$db->exec("INSERT INTO angebot VALUES (13,1,2)");
$otherProject = ['job' => 'angebot:13'] + $handoff;
rejectCrm(fn() => $session()->save($otherProject), 'Empfaenger ohne Belegprojekt trotz freiem Kundenprojekt');
$session()->save(['owner' => 2, 'key' => str_repeat('d', 32)] + $otherProject);
$db->rollBack();
$db->beginTransaction();
$assigned = $crm->save($handoff);
checkCrm($crm->save($handoff) === $assigned, 'Uebergabe wiederholbar');
$crm->save(['key' => str_repeat('c', 32)] + $handoff);
$db->exec("UPDATE wiedervorlage SET datum_erinnerung = '2020-01-01'");
checkCrm(!$crm->tasks() && count($session(14)->tasks()) === 2, 'Zwei Aufgaben eines Kunden nur beim Empfaenger');
$manual = ['due' => '', 'channel' => 'note'] + $draft;
foreach (['e', 'f'] as $key) {
    $crm->save(['key' => str_repeat($key, 32)] + $manual);
}
checkCrm((int)$db->fetchValue('SELECT COUNT(*) FROM kommunikation_crm WHERE due_id IS NULL AND call_id IS NULL') === 2,
    'Mehrere manuelle Notizen ohne Rueckruf oder Anruf');
$db->rollBack();
$call = ['channel' => 'phone', 'call' => 51, 'text' => str_repeat('x', 850)] + $draft;
$db->beginTransaction();
$crm->save($call);
rejectCrm(fn() => $crm->save(['key' => str_repeat('b', 32)] + $call), 'Anruf doppelt');
checkCrm($db->inTransaction(), 'Transaktionsgrenze des Anrufhandlers');
$db->rollBack();
checkCrm(count($crm->history(1)) === 1, 'Rollback des Anrufhandlers');
$saved = $crm->save($draft);
checkCrm($crm->save($draft) === $saved && count($crm->history(1)) === 2, 'Idempotenz');
rejectCrm(fn() => $crm->save(['text' => 'anders'] + $draft), 'Entwurf geaendert');
checkCrm(!str_contains($db->fetchValue('SELECT beschreibung FROM wiedervorlage'), '<'), 'HTML-Escaping');
checkCrm(!str_contains($db->fetchValue('SELECT content FROM dokumente WHERE id = :id', ['id' => $saved['note']]), 'TEST')
    && !str_contains($db->fetchValue('SELECT beschreibung FROM wiedervorlage'), 'TEST'), 'Keine Vorgangsdetails im Adress-CRM');
checkCrm(!str_contains($db->fetchValue('SELECT betreff FROM dokumente WHERE id = :id', ['id' => $saved['note']]), '2099'),
    'Kein Rueckruftermin in der Adressvorschau');
checkCrm($crm->history(1)[0]['text'] === $text && $crm->history(1)[1]['text'] === 'Text', 'CRM-Roundtrip');
checkCrm(!$crm->tasks(), 'Morgen');
$db->exec("UPDATE wiedervorlage SET datum_erinnerung = '2020-01-01'");
$task = $crm->tasks()[0];
checkCrm($task['urgent'] && $task['text'] === $text, 'Ueberfaellig');
$change = ['address' => 1, 'id' => (int)$saved['due'], 'expected' => $task['at'], 'due' => '2099-03-02 12:00'];
$limited = $session(11, ['angebot/edit']);
checkCrm(!$limited->tasks() && count($limited->history(1)) === 1, 'Vorgangsrecht');
rejectCrm(fn() => $limited->complete($change), 'Gesperrter Vorgang');
rejectCrm(fn() => $session(14)->postpone($change), 'Fremder Rueckruf');
$crm->postpone($change);
$change['text'] = 'Geschuetzte Details';
rejectCrm(fn() => $crm->complete($change), 'Veralteter Tab');
$change['expected'] = '2099-03-02 12:00:00';
$crm->complete($change);
checkCrm($crm->history(1)[0]['text'] === $change['text']
    && !$db->fetchValue("SELECT COUNT(*) FROM wiedervorlage_protokoll WHERE ergebnis LIKE '%Geschuetzte%'")
    && !$db->fetchValue("SELECT COUNT(*) FROM wiedervorlage WHERE ergebnis LIKE '%Geschuetzte%'")
    && !$db->fetchValue("SELECT COUNT(*) FROM dokumente WHERE content LIKE '%Geschuetzte%'"),
    'Ergebnis bleibt durch Vorgangsrechte geschuetzt');
rejectCrm(fn() => $crm->complete($change), 'Doppelter Abschluss');
checkCrm($db->fetchValue('SELECT COUNT(*) FROM wiedervorlage_protokoll') === 2, 'Protokoll');
checkCrm($crm->history(1)[0]['channel'] === 'due', 'Abschluss im Verlauf');
$crm = $session(11, ['kommunikation/remind']);
checkCrm(count($crm->history(1)) === 2 && !$crm->owners(), 'Keine Rueckrufrechte');
checkCrm(!str_contains($crm->history(1)[0]['title'], '2099'), 'Kein Termin im Betreff');
$crm = $session(11, ['adresse/brief']);
checkCrm(!$crm->history(1), 'Kein CRM-Recht');
rejectCrm(fn() => $crm->save($draft), 'Schreibschutz');
echo "CRM: $count OK\n";
