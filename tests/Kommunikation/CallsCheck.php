<?php

declare(strict_types=1);

// Standalone: php -d extension=pdo_sqlite tests/Kommunikation/CallsCheck.php
use Xentral\Components\Database\Parser\MysqliArrayValueParser;
use Xentral\Modules\Kommunikation\Calls;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

final class CallDatabase
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack(): void { $this->pdo->rollBack(); }
    public function exec(string $sql): void { $this->pdo->exec($sql); }

    public function perform(string $sql, array $params = []): PDOStatement
    {
        $query = (new MysqliArrayValueParser())->rebuild(str_replace(' FOR UPDATE', '', $sql), $params);
        $stmt = $this->pdo->prepare($query['statement']);
        $stmt->execute($query['values']);
        return $stmt;
    }

    public function fetchAll(string $sql, array $params): array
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

    public function fetchAffected(string $sql, array $params): int
    {
        return $this->perform($sql, $params)->rowCount();
    }

    public function yieldAll(string $sql): iterable
    {
        return $this->perform($sql);
    }
}

final class CallAccess
{
    public int $user = 42;
    public bool $address = true;
    public bool $consent = true;
    public string $denied = '';

    public function userId(): int { return $this->user; }
    public function projectSql(string $column): string { return "$column = 1"; }
    public function can(string $module, string $action): bool { return $action !== $this->denied; }
    public function address(int $id): bool { return $this->address && $id === 8; }
    public function allowed(string $channel, int $id): bool { return $channel === 'phone' && $id === 8 && $this->consent; }
}

final class CallOwner
{
    public static bool $canSee = true;

    public static function requirePhone(CallDatabase $db, int $user, ?int $address = null): void
    {
        if ($user !== 42 || ($address !== null && !self::$canSee)) {
            throw new DomainException('Kein Zugriff');
        }
    }
}

class_alias(CallOwner::class, Xentral\Modules\Kommunikation\OwnerAccess::class);
class_alias(CallDatabase::class, Xentral\Components\Database\Database::class);
class_alias(CallAccess::class, Xentral\Modules\Kommunikation\Access::class);
$root = dirname(__DIR__, 2) . '/classes';
require $root . '/Components/Database/Parser/ParserInterface.php';
require $root . '/Components/Database/Parser/MysqliArrayValueParser.php';
require $root . '/Modules/Kommunikation/CallRequest.php';
require $root . '/Modules/Kommunikation/Calls.php';
putenv('OPENXE_CALL_KEY=' . bin2hex(random_bytes(32)));
$pdo = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$register = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
$pdo->$register('REGEXP_REPLACE', static fn($s, $re, $sub) => preg_replace("/$re/", $sub, (string)$s));
$pdo->$register('SHA2', static fn($s, $bits) => hash('sha' . $bits, $s));
$db = new CallDatabase($pdo);
$db->exec(<<<'SQL'
    PRAGMA foreign_keys = ON;
    CREATE TABLE user (id INTEGER PRIMARY KEY, activ INTEGER, adresse INTEGER);
    INSERT INTO user VALUES (42,1,77),(43,0,66);
    CREATE TABLE adresse (id INTEGER PRIMARY KEY, name, land, telefon, mobil, projekt INTEGER, geloescht INTEGER);
    INSERT INTO adresse VALUES (8,'Testwerkstatt','DE','030 2312-5000','+493023125000',1,0),
        (9,'Anderes Projekt','DE',NULL,'0049 (0)30 23125000',2,0);
    CREATE TABLE kommunikation_consent (address_id INTEGER, channel TEXT, enabled INTEGER);
    INSERT INTO kommunikation_consent VALUES (8,'phone',1);
    CREATE TABLE kommunikation_call_device (device TEXT PRIMARY KEY, user_id INTEGER, employee_id INTEGER);
    CREATE TABLE kommunikation_call (id INTEGER PRIMARY KEY AUTOINCREMENT, device TEXT, event_id TEXT,
        occurred_at INTEGER, address_id INTEGER, caller TEXT, UNIQUE(device,event_id),
        FOREIGN KEY(device) REFERENCES kommunikation_call_device(device) ON DELETE CASCADE);
    SQL);

$count = 0;
$check = static function (bool $ok, string $test) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
};
$reject = static function (callable $fn) use (&$count): void {
    try {
        $fn();
        throw new RuntimeException('Unerlaubte Aktion akzeptiert.');
    } catch (DomainException) {
        ++$count;
    }
};

$access = new CallAccess();
$calls = new Calls($db, $access);
$reject(fn() => $calls->provision(43));
['device' => $device, 'secret' => $secret] = $calls->provision(42);
$send = static function (string $number, string $event) use ($calls, $device, $secret): void {
    $at = time();
    $caller = hash_hmac('sha256', "caller\n$event\n$number", hex2bin($secret));
    $body = json_encode(compact('event', 'at', 'caller'), JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', "openxe-call-v1\n$device\n$body", hex2bin($secret));
    $calls->receive($device, $signature, $body);
};
$total = static fn() => (int)$db->fetchValue('SELECT COUNT(*) FROM kommunikation_call');
$number = '+493023125000';
$event = bin2hex(random_bytes(16));
$send($number, $event);
$check($total() === 0, 'Mehrdeutige Nummer in anderem Projekt');
$db->exec('UPDATE adresse SET geloescht = 1 WHERE id = 9');
CallOwner::$canSee = false;
$send($number, $event);
$check($total() === 0, 'Kein Projektzugriff des Empfaengers');
CallOwner::$canSee = true;
$send('+493023125001', $event);
$check($total() === 0, 'Unbekannte Nummer');
$db->exec('UPDATE kommunikation_consent SET enabled = 0');
$send($number, $event);
$check($total() === 0, 'Deaktivierte Freigabe');
$db->exec('UPDATE kommunikation_consent SET enabled = 1');
$access->consent = false;
$send($number, $event);
$check($total() === 0, 'Keine Freigabe');
$access->consent = true;
$send($number, $event);
$send($number, $event);
$tasks = $calls->tasks();
$check($total() === 1 && count($tasks) === 1 && $tasks[0]['address'] === 8 && $tasks[0]['id'] === 'call:1', 'Duplikat');
$check(!str_contains(json_encode($tasks), '23125000'), 'Keine Nummer in der Aufgabenliste');
$db->exec('UPDATE kommunikation_call SET occurred_at = occurred_at - 120');
$check(!$calls->tasks(90) && count($calls->tasks()) === 1, 'Nur frische Karten im Poll');
$db->exec('UPDATE kommunikation_call SET occurred_at = occurred_at + 120');
$reject(fn() => $calls->close(1, 9));
foreach ([['user', 43], ['user', 0], ['address', false], ['consent', false],
          ['denied', 'phone'], ['denied', 'list'], ['denied', 'brief']] as [$key, $value]) {
    $old = $access->$key;
    $access->$key = $value;
    $check($calls->tasks() === [], 'Keine Leserechte ' . $key);
    $reject(fn() => $calls->close(1, 8));
    $access->$key = $old;
}
$db->exec('UPDATE adresse SET geloescht = 0 WHERE id = 9');
$check($calls->tasks() === [], 'Nachtraeglich mehrdeutig');
$db->exec('UPDATE adresse SET geloescht = 1 WHERE id = 9');
$db->exec("UPDATE adresse SET mobil = '', telefon = '030 23125001' WHERE id = 8");
$check($calls->tasks() === [], 'Rufnummer geaendert und erneut freigegeben');
$db->exec("UPDATE adresse SET mobil = '+493023125000' WHERE id = 8");
$db->exec('UPDATE adresse SET projekt = 2 WHERE id = 8');
$check($calls->tasks() === [], 'Projekt gewechselt');
$db->exec('UPDATE adresse SET projekt = 1 WHERE id = 8');
$db->exec('UPDATE user SET activ = 0 WHERE id = 42');
$check($calls->tasks() === [], 'Deaktivierter Benutzer');
$reject(fn() => $send($number, $event));
$db->exec('UPDATE user SET activ = 1, adresse = 78 WHERE id = 42');
$reject(fn() => $send($number, $event));
$db->exec('UPDATE user SET adresse = 77 WHERE id = 42');
$db->beginTransaction();
$calls->close(1, 8);
$db->rollBack();
$check(count($calls->tasks()) === 1, 'Rollback bei fehlgeschlagener Notiz');
$calls->close(1, 8);
$reject(fn() => $calls->close(1, 8));
$send($number, $event);
$check($calls->tasks() === [] && !$db->fetchValue('SELECT caller FROM kommunikation_call'), 'Replay nach Schliessen');
$send($number, bin2hex(random_bytes(16)));
$db->exec('UPDATE kommunikation_call SET occurred_at = 1');
$check($calls->tasks() === [] && $calls->purge() === 2, 'Ablauf');
$send($number, bin2hex(random_bytes(16)));
$calls->revoke($device);
$check($total() === 0, 'Widerruf loescht Karten');
$reject(fn() => $send($number, $event));
echo "Anrufkarten: $count Tests bestanden.\n";
