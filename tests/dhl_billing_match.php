<?php

// Standalone: php -d extension=pdo_sqlite tests/dhl_billing_match.php
namespace Xentral\Components\Database;

use PDO;
use RuntimeException;
use Xentral\Components\Database\Parser\MysqliArrayValueParser;
use Xentral\Components\Database\Parser\MysqliNamedParameterParser;
use Xentral\Modules\DhlBilling\ShipmentMatcher;

require __DIR__ . '/../classes/Components/Database/Parser/ParserInterface.php';
require __DIR__ . '/../classes/Components/Database/Parser/MysqliArrayValueParser.php';
require __DIR__ . '/../classes/Components/Database/Parser/MysqliNamedParameterParser.php';
require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingIssues.php';
require __DIR__ . '/../classes/Modules/DhlBilling/ShipmentMatcher.php';

final class Database
{
    public int $calls = 0;

    public function __construct(private PDO $pdo)
    {
    }

    public function fetchAll($query, array $values): array
    {
        $this->calls++;
        $expanded = (new MysqliArrayValueParser())->rebuild($query, $values);
        $parsed = (new MysqliNamedParameterParser())->rebuild($expanded['statement'], $expanded['values']);
        $statement = $this->pdo->prepare($parsed['statement']);
        $statement->execute($parsed['values']);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function line(string $tracking, ?int $weightGrams = 1250, ?int $amountCents = 500,
              string $product = 'Paket', string $service = ''): array
{
    return compact('tracking', 'weightGrams', 'amountCents', 'product', 'service');
}

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite fehlt. Test starten mit php -d extension=pdo_sqlite tests/dhl_billing_match.php\n");
    exit(1);
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec("
    CREATE TABLE versandpakete (id INTEGER, tracking TEXT, gewicht TEXT, status TEXT, lieferschein_ohne_pos INTEGER);
    CREATE TABLE versandpaket_lieferschein_position (versandpaket INTEGER, lieferschein_position INTEGER);
    CREATE TABLE lieferschein_position (id INTEGER, lieferschein INTEGER);
    CREATE TABLE lieferschein (id INTEGER, belegnr TEXT, auftragid INTEGER);
    CREATE TABLE auftrag (id INTEGER, belegnr TEXT);
    INSERT INTO versandpakete VALUES
        (1,'00123','1,250','versendet',11), (2,'abc ','1.25','storniert',11),
        (3,'123','1.25','neu',12), (4,'123','1.25','neu',12),
        (5,'X','0','neu',NULL), (6,'Y','1.25 kg','neu',14),
        (7,'Z','1.2500','abgeschlossen',0);
    INSERT INTO versandpaket_lieferschein_position VALUES (1,21),(1,22),(1,23),(1,24),(7,21);
    INSERT INTO lieferschein_position VALUES (21,11),(22,12),(23,12),(24,13);
    INSERT INTO lieferschein VALUES (11,'L1',31),(12,'L2',31),(13,'L3',32),(14,'L4',0);
    INSERT INTO auftrag VALUES (31,'A1'),(32,'A2');
    CREATE TABLE versandarten (type TEXT, modul TEXT);
    INSERT INTO versandarten VALUES ('parcel', 'dhl_rest'), ('other', 'other');
    ALTER TABLE versandpakete ADD COLUMN versandart TEXT DEFAULT 'parcel';
    INSERT INTO versandpakete VALUES (8,'00123','1.25','neu',12,'other'), (9,'404','1.25','neu',12,'other');
");
$db = new Database($pdo);
$matcher = new ShipmentMatcher($db);
check($matcher->match([]) === [] && !$db->calls, 'Keine Abfrage ohne Daten');
$results = $matcher->match([
    line('00123', null, 25, '', 'Zuschlag'), line('00123'), line('00123', 1250, -5, 'Paket', 'Rabatt'),
    line('AbC', 1500), line('123'), line('404'), line('X'), line('Y'), line('Z'),
]);
check(count($results) === 7 && $db->calls === 2, 'Zwei Abfragen je Batch mit Treffern');
[$ok, $cancelled, $ambiguous, $unknown, $zero, $invalid, $linked] = $results;
check($ok['packageId'] === 1 && $ok['tracking'] === '00123' && $ok['issues'] === [], 'Fuehrende Nullen');
check($ok['amountCents'] === 520 && $ok['service'] === 'Zuschlag, Rabatt' && $ok['product'] === 'Paket', 'Kosten genau einmal');
check($ok['weightGrams'] === 1250 && $ok['localGrams'] === 1250, 'Komma und wiederholtes Gewicht');
check($ok['deliveries'] === [11 => 'L1', 12 => 'L2', 13 => 'L3'], 'Beide Lieferscheinwege ohne Duplikate');
check($ok['orders'] === [31 => 'A1', 32 => 'A2'], 'Mehrere Auftraege');
check($cancelled['issues'] === ['Paket storniert', 'Gewicht weicht ab'], 'Storno und Gewichtsabweichung');
check($ambiguous['packageId'] === null && !$ambiguous['orders'] && $ambiguous['issues'], 'Keine willkuerliche Zuordnung');
check($unknown['issues'] === ['Sendungsnummer unbekannt'], 'Fremder Versanddienstleister ist kein DHL-Treffer');
check($zero['issues'] === ['Lieferschein fehlt', 'Paketgewicht in OpenXE fehlt'], 'Kein Beleg und Nullgewicht');
check($invalid['issues'] === ['Auftrag fehlt', 'Paketgewicht in OpenXE fehlt'], 'Ungueltiges Gewicht und Auftrag fehlt');
check($linked['orders'] === [31 => 'A1'] && !$linked['issues'], 'Nur Positionsverknuepfung');
[$esn] = $matcher->match([line('Z', 1250, null)]);
check(!$esn['issues'] && $esn['amountCents'] === null, 'ESN ohne Preis');
[$service] = $matcher->match([line('Z', null, 0, '', 'Zuschlag')]);
check(!$service['issues'] && $service['amountCents'] === 0, 'Service ohne Gewicht');
[$duplicate] = $matcher->match([line('Z'), line('Z')]);
check($duplicate['issues'] === ['Identische Position mehrfach berechnet'] && $duplicate['amountCents'] === 1000,
    'Gleiche Position melden und Rechnungssumme erhalten');
[$partial] = $matcher->match([line('Z'), line('Z', 1500, null)]);
check($partial['issues'] === ['Unterschiedliche DHL-Gewichte', 'Betrag fehlt'] && $partial['amountCents'] === null, 'Unvollstaendige Kosten');
check($matcher->match([line('Z', null)])[0]['issues'] === ['DHL-Gewicht fehlt'], 'Fehlendes DHL-Gewicht');
check(count($matcher->match([line(''), line('')])) === 2, 'Fehlende Nummern getrennt');
$db->calls = 0;
$many = array_map(static fn($n) => line((string)$n), range(1000, 1500));
check(count($matcher->match($many)) === 501 && $db->calls === 2, 'Batchgrenze und keine Dokumentabfrage ohne Treffer');
