<?php

declare(strict_types=1);

// Standalone: php -d extension=pdo_sqlite tests/Kommunikation/CustomersCheck.php
use Xentral\Modules\Kommunikation\Customers;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

final class CustomerTestDatabase
{
    public function __construct(private PDO $pdo)
    {
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchRow(string $sql, array $params): array
    {
        return $this->fetchAll($sql, $params)[0] ?? [];
    }

    public function fetchValue(string $sql, array $params = []): mixed
    {
        return array_values($this->fetchRow($sql, $params))[0] ?? false;
    }
}

final class CustomerTestAccess
{
    public array $rights = ['adresse', 'ticket', 'angebot', 'lieferschein', 'repairintegration', 'seriennummern'];

    public function can(string $module, string $action): bool
    {
        return in_array($module, $this->rights, true);
    }

    public function projectSql(string $column): string
    {
        return "$column = 1";
    }

    public function address(int $id): bool
    {
        return in_array($id, [1, 2], true) && $this->can('adresse', 'list');
    }

    public function requireAddress(int $id): void
    {
        if (!$this->address($id)) {
            throw new DomainException();
        }
    }
}

class_alias(CustomerTestDatabase::class, Xentral\Components\Database\Database::class);
class_alias(CustomerTestAccess::class, Xentral\Modules\Kommunikation\Access::class);
require dirname(__DIR__, 2) . '/classes/Modules/Kommunikation/Customers.php';
$pdo = PHP_VERSION_ID >= 80400 ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$register = $pdo instanceof Pdo\Sqlite ? 'createFunction' : 'sqliteCreateFunction';
$pdo->$register('DATABASE', static fn() => 'test');
$pdo->$register('CONCAT_WS', static fn($sep, ...$args) => implode($sep, array_filter($args)));
$db = new CustomerTestDatabase($pdo);
$pdo->exec(<<<'SQL'
    ATTACH ':memory:' AS information_schema;
    CREATE TABLE information_schema.tables (table_schema, table_name);
    CREATE TABLE adresse (id INTEGER, name, kundennummer, mobil, telefon, email, projekt, geloescht);
    INSERT INTO adresse VALUES
      (1,'Testkunde','KD_1','+49 (0)151-111 222','012/9876','eins@example.test',1,0),
      (2,'Testkunde','KDX1',NULL,'0151 111 222','zwei@example.test',1,0),
      (3,'Testkunde','KD3',NULL,NULL,'',2,0), (4,'Testkunde','KD4',NULL,NULL,'',1,1);
    CREATE TABLE angebot (id INTEGER, adresse INTEGER, projekt, belegnr, datum, status);
    INSERT INTO angebot VALUES (3,1,1,'AN-01','2026-01-02','offen'), (4,1,2,'AN-02','2026-02-01','offen');
    CREATE TABLE lieferschein (id INTEGER, adresse INTEGER, projekt, belegnr, datum, status);
    INSERT INTO lieferschein VALUES (7,1,1,'LS-07','2026-01-01','versendet');
    CREATE TABLE lieferschein_position (id INTEGER, lieferschein INTEGER, projekt, bezeichnung, seriennummer, artikel);
    INSERT INTO lieferschein_position VALUES (1,7,1,'Drucker','SN-4711',10), (2,7,2,'Gesperrt','SN-4712',10);
    CREATE TABLE beleg_chargesnmhd (pos, doctype, doctypeid, type, wert);
    INSERT INTO beleg_chargesnmhd VALUES (1,'lieferschein',7,'sn','ABC987');
    CREATE TABLE ticket (id INTEGER, adresse INTEGER, projekt, schluessel, zeit, status, betreff, privat, dsgvo);
    INSERT INTO ticket VALUES (8,1,1,'T08','2026-01-03 14:25:00','neu','Defekt',0,0),
      (9,1,1,'T09','2026-01-03','neu','Privat',1,0), (10,1,1,'T10','2026-01-03','neu','DSGVO',0,1);
    SQL);
$access = new CustomerTestAccess();
$service = new Customers($db, $access);
$count = 0;
$check = static function (bool $ok, string $case) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException("Fehler: $case");
    }
    ++$count;
};
$ids = static fn(string $term) => array_column($service->search($term), 'id');
$check($ids('Testkunde') === [1, 2], 'Projekt und Loeschung');
$check($ids('0151111222') === [1, 2], 'Mehrfachtreffer');
$check($ids('+49 151 111222') === [1, 2], 'Landesvorwahl');
$check($service->customer(2)['phone'] === '0151 111 222', 'Festnetz');
$check($service->customer(1)['numbers'] === ['+49 (0)151-111 222', '012/9876'], 'Mobil und Festnetz');
foreach (['KD_1', 'eins@', 'AN-01', 'Drucker', 'SN-4711', 'ABC987', 'T08', '0129876'] as $term) {
    $check($ids($term) === [1], $term);
}
foreach (['', '%%', "' OR 1=1 --", 'AN-02', 'SN-4712', 'Privat', 'DSGVO'] as $term) {
    $check($ids($term) === [], $term);
}
foreach (['ticket:9', 'ticket:10', 'angebot:4', 'angebot:03', "angebot:3\n", 'adresse:1', 'rechnung:1'] as $job) {
    $check(!$service->validJob(1, $job), $job);
}
$check(!$service->validJob(2, 'angebot:3') && $service->validJob(1, 'angebot:3'), 'Adressbindung');
$check(array_column($service->jobs(1), 'id') === ['ticket:8', 'angebot:3'], 'Nur offene ohne Repair');
$pdo->exec(<<<'SQL'
    INSERT INTO information_schema.tables VALUES ('test','ticket_repair_details');
    INSERT INTO information_schema.tables VALUES ('test','ticket_status_config');
    CREATE TABLE ticket_status_config (slug, label_de, is_terminal);
    INSERT INTO ticket_status_config VALUES ('neu','Neu',0), ('beendet','Beendet',1);
    INSERT INTO ticket VALUES (11,1,1,'T11','2025-12-01 10:00:00','beendet','Archiv',0,0);
    CREATE TABLE rechnung (id INTEGER, adresse INTEGER, projekt, belegnr, datum, status, zahlungsstatus);
    INSERT INTO rechnung VALUES (12,1,1,'R12','2025-12-01','versendet','bezahlt');
    CREATE TABLE ticket_repair_details (ticket_id, service_type, wp_request_number, manufacturer, model, serial_number);
    INSERT INTO ticket_repair_details VALUES (8,'reparatur','WP-008','Marke','AB1','XYZ-123');
    SQL);
$access->rights[] = 'rechnung';
$service = new Customers($db, $access);
foreach (['WP-008', 'Marke AB1', 'XYZ-123'] as $term) {
    $check($ids($term) === [1], $term);
}
$history = $service->history(1);
$check(array_column($history, 'job') === ['ticket:8', 'angebot:3', 'lieferschein:7', 'ticket:11', 'rechnung:12'], 'Verlauf');
$check(array_column($service->jobs(1), 'id') === ['ticket:8', 'angebot:3'], 'Nur offene mit Repair');
$check($service->jobs(1)[0]['status'] === 'Neu', 'Status aus Konfiguration');
$check($history[0]['channel'] === 'repair' && str_contains($history[0]['text'], 'XYZ-123'), 'Seriennummer');
$check(str_contains($history[2]['text'], 'ABC987') && !str_contains($history[2]['text'], 'SN-4712'), 'Position');
$pdo->exec(<<<'SQL'
    INSERT INTO information_schema.tables VALUES ('test','seriennummern_beleg_position');
    CREATE TABLE seriennummern_beleg_position (beleg_typ, beleg_position, seriennummer);
    INSERT INTO lieferschein VALUES (13,1,2,'LS-13','2026-01-01','versendet'), (14,2,1,'LS-14','2026-01-01','versendet');
    INSERT INTO lieferschein_position VALUES (3,13,1,'Drucker','',10), (4,14,1,'Drucker','',10);
    INSERT INTO seriennummern_beleg_position VALUES
      ('lieferschein',1,21), ('lieferschein',2,22), ('wareneingang',1,23),
      ('lieferschein',3,24), ('lieferschein',4,25), ('lieferschein',1,26);
    SQL);
$check(!$ids('NAT-21') && $ids('ABC987') === [1], 'Fehlende Seriennummerntabelle');
$pdo->exec(<<<'SQL'
    INSERT INTO information_schema.tables VALUES ('test','seriennummern');
    CREATE TABLE seriennummern (id INTEGER, artikel, seriennummer);
    INSERT INTO seriennummern VALUES
      (21,10,'NAT-21'), (22,10,'NAT-22'), (23,10,'NAT-23'), (24,10,'NAT-24'), (25,10,'NAT-25'), (26,11,'NAT-26');
    SQL);
$service = new Customers($db, $access);
$check($ids('NAT-21') === [1] && $ids('NAT-25') === [2], 'Native Seriennummer pro Lieferadresse');
$delivery = array_column($service->history(1), 'text', 'job')['lieferschein:7'];
$check(str_contains($delivery, 'NAT-21') && str_contains($delivery, 'ABC987') && !str_contains($delivery, 'NAT-25'),
    'Native und bisherige Seriennummern im Verlauf');
foreach (['NAT-22', 'NAT-23', 'NAT-24', 'NAT-26'] as $term) {
    $check(!$ids($term) && !str_contains($delivery, $term), 'Position, Typ, Beleg und Artikel ' . $term);
}
$access->rights = ['adresse', 'lieferschein'];
$service = new Customers($db, $access);
$check(!$ids('NAT-21') && !str_contains($service->history(1)[0]['text'], 'NAT-21'), 'Kein Seriennummernrecht');
$access->rights = ['adresse', 'seriennummern'];
$check(!$ids('NAT-21') && !(new Customers($db, $access))->history(1), 'Kein Lieferscheinrecht');
$access->rights = ['adresse', 'ticket'];
$service = new Customers($db, $access);
$check($ids('XYZ-123') === [] && $ids('AN-01') === [], 'Keine Rechte');
$check(count($service->history(1)) === 2 && !$service->validJob(1, 'angebot:3'), 'Entzogenes Recht');
$access->rights = ['adresse', 'angebot', 'ticket', 'repairintegration'];
$pdo->exec(<<<'SQL'
    WITH RECURSIVE seq(i) AS (SELECT 101 UNION ALL SELECT i+1 FROM seq WHERE i<200)
    INSERT INTO angebot SELECT i,1,1,'AN-'||i,'2026-03-01','bestellt' FROM seq;
    INSERT INTO ticket SELECT id,1,1,'T'||id,datum,'beendet','Archiv',0,0 FROM angebot WHERE id>=101;
    SQL);
$service = new Customers($db, $access);
$check(array_column($service->jobs(1), 'id') === ['ticket:8', 'angebot:3'], 'Offen trotz 100 neuerer Abschluesse');
$check($service->validJob(1, 'ticket:8') && $service->validJob(1, 'angebot:3'), 'Alte offene Auswahl');
$check(count($service->history(1)) === 202, 'Je 100 aktuelle und alle weiteren offenen Vorgaenge');
$pdo->exec("UPDATE angebot SET status='offen' WHERE id>=101");
$check(count((new Customers($db, $access))->jobs(1)) === 102, 'Mehr als 100 offene Angebote');
$access->rights = [];
$check(!$service->search('Testkunde') && !$service->validJob(1, 'ticket:8'), 'Kein Adressrecht');
echo "$count Kundenchecks bestanden.\n";
