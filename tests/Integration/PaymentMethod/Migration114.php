<?php
// SPDX-License-Identifier: AGPL-3.0-only
// CLI only, disposable MariaDB on loopback. All fixture tables are temporary.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !getenv('OPENXE_TEST_DB_PASSWORD')) {
    exit(2);
}
define('OPENXE_PAYMENT_MIGRATION_TEST', true);
require dirname(__DIR__, 3) . '/tools/zahlungsweisen-114.php';
$db = new PDO('mysql:host=127.0.0.1;dbname=openxe_invoice_test;charset=utf8mb4', 'root',
    getenv('OPENXE_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
$checks = 0;
function check114(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$checks;
}
function rejects114(callable $fn, string $reason): void
{
    try {
        $fn();
    } catch (DomainException $e) {
        check114(str_contains($e->getMessage(), $reason), $reason);
        return;
    }
    throw new RuntimeException("Expected rejection: $reason");
}

// Use all account columns, including mandatory columns without defaults.
$schema = json_decode(file_get_contents(dirname(__DIR__, 3) . '/upgrade/data/db_schema.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($schema['tables'] as $table) {
    $name = $table['name'];
    if (!in_array($name, ['konten', 'zahlungsweisen'], true)) {
        continue;
    }
    $fields = [];
    foreach ($table['columns'] as $col) {
        if (in_array($col['Field'], ['UNTDID4461', 'konto'], true) && $name === 'zahlungsweisen') {
            continue;
        }
        $sql = $col['Field'] . ' ' . $col['Type'] . ($col['Null'] === 'NO' ? ' NOT NULL' : '');
        if ($col['Default'] !== null && $col['Default'] !== 'NULL') {
            $sql .= ' DEFAULT ' . $db->quote(trim($col['Default'], "'"));
        }
        $fields[] = $sql . ' ' . $col['Extra'];
    }
    $db->exec("CREATE TEMPORARY TABLE $name (" . implode(',', $fields) . ', PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3');
}
$db->exec('CREATE TEMPORARY TABLE firmendaten_werte (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(90), wert TEXT) ENGINE=InnoDB');
$db->exec('CREATE TEMPORARY TABLE firmendaten (id INT, zahlung_vorkasse_de TEXT, zahlung_bar_de TEXT, zahlung_kreditkarte_de TEXT, zahlung_eckarte_de TEXT)');
$db->exec('CREATE TEMPORARY TABLE uebersetzung (id INT, label VARCHAR(100))');
$db->exec("INSERT INTO firmendaten_werte(name,wert) VALUES ('footersichtbar','1'),('footer_2_2','IBAN: DE89 3704 0044 0532 0130 00')");
$types = ['eckarte', 'ratenzahlung', 'sofortueberweisung', 'secupay', 'amazon', 'kreditkarte', 'paypal', 'bar',
    'lastschrift', 'vorkasse', 'nachnahme', 'rechnung', 'amazon_bestellung', 'paypal_1'];
$insert = $db->prepare('INSERT INTO zahlungsweisen (type,bezeichnung,freitext,modul,einstellungen_json) VALUES (?,?,?,?,?)');
foreach ($types as $type) {
    $insert->execute([$type, ucfirst($type), str_starts_with($type, 'paypal') ? 'PayPal test' : '',
        $type === 'rechnung' ? 'rechnung' : '', '{"custom":1}']);
}
$m = new PaymentMigration114($db);
$first = $m->run(false, null);
check114($first['pruefwert'] === null && count($first['aenderungen']) === 7, 'Preview on old schema');
rejects114(fn() => $m->run(false, 'bad'), 'Upgrade');
$db->exec('ALTER TABLE zahlungsweisen ADD UNTDID4461 VARCHAR(5) NOT NULL, ADD konto INT NOT NULL');
$db->exec("INSERT INTO zahlungsweisen (type,bezeichnung,freitext,modul,einstellungen_json,UNTDID4461,konto,projekt)
    VALUES ('rechnung','Project','','','','',0,9),('other','Custom','','','','ZZZ',0,0)");
$base = $m->run(true, null);
$token = $base['pruefwert'];
$value = fn($sql) => $db->query($sql)->fetchColumn();
check114(count($base['offen_ids']) === 8 && count($base['aenderungen']) === 7, 'Unknown types and projects excluded');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE UNTDID4461='' AND konto=0") === 15, 'Upgrade adds empty fields');
check114((int)$value('SELECT COUNT(*) FROM konten') === 0, 'No account on preview');
rejects114(fn() => $m->run(false, $token), 'veraltet');
$db->exec("UPDATE zahlungsweisen SET automatischbezahlt=1,freitext='own' WHERE type='bar'");
rejects114(fn() => $m->run(true, $token), 'veraltet');
$db->exec("INSERT INTO uebersetzung VALUES(1,'zahlung_vorkasse_de')");
rejects114(fn() => $m->run(true, null), 'Individuelle');
$db->exec('DELETE FROM uebersetzung');
$db->exec("UPDATE zahlungsweisen SET UNTDID4461='30' WHERE type='rechnung' AND projekt=0");
rejects114(fn() => $m->run(false, null), 'abweichend');
$db->exec("UPDATE zahlungsweisen SET UNTDID4461='' WHERE type='rechnung'");
$db->exec("UPDATE zahlungsweisen SET type='PAYPAL',aktiv=0 WHERE type='other'");
rejects114(fn() => $m->run(false, null), 'doppelt');
$db->exec("UPDATE zahlungsweisen SET type='other' WHERE aktiv=0");
$db->exec("INSERT INTO firmendaten_werte(name,wert) VALUES('footer_0_1','IBAN DE89370400440532013000')");
rejects114(fn() => $m->run(false, null), 'eindeutige');
$db->exec("DELETE FROM firmendaten_werte WHERE name='footer_0_1'");
$db->exec("UPDATE firmendaten_werte SET wert='DE88370400440532013000' WHERE name='footer_2_2'");
rejects114(fn() => $m->run(false, null), 'Pruefsumme');
$db->exec("UPDATE firmendaten_werte SET wert='DE89370400440532013000' WHERE name='footer_2_2'");
$db->exec("ALTER TABLE zahlungsweisen ADD CONSTRAINT stop_test CHECK (type <> 'vorkasse' OR konto=0)");
$preview = $m->run(true, null);
try {
    $m->run(true, $preview['pruefwert']);
    throw new RuntimeException('Forced failure did not occur');
} catch (PDOException $e) {
    check114(str_contains($e->getMessage(), 'stop_test'), 'Controlled constraint failure');
}
check114((int)$value('SELECT COUNT(*) FROM konten') === 0, 'New account rolled back');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE UNTDID4461<>''") === 1, 'All earlier updates rolled back');
$db->exec('ALTER TABLE zahlungsweisen DROP CONSTRAINT stop_test');
$result = $m->run(true, $preview['pruefwert']);
check114($result['modus'] === 'gespeichert', 'Apply');
check114((int)$value("SELECT COUNT(*) FROM konten WHERE iban='DE89370400440532013000' AND aktiv=1
    AND schreibbar=0 AND hbci=0 AND cronjobaktiv=0 AND cronjobverbuchen=0 AND liveimport_online=0") === 1, 'Passive account');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen z JOIN konten k ON z.konto=k.id
    WHERE z.type IN ('vorkasse','rechnung') AND z.UNTDID4461='58' AND z.projekt=0") === 2, 'Shared account');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE type LIKE 'paypal%' AND UNTDID4461='68'
    AND konto=0 AND freitext='PayPal test'") === 2, 'PayPal variants preserved');
check114($value("SELECT freitext FROM zahlungsweisen WHERE type='vorkasse'") === 'Bezahlung per Vorkasse', 'Legacy default');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE type='bar' AND freitext='own'
    AND automatischbezahlt=1 AND UNTDID4461='10'") === 1, 'Keep custom settings');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE projekt=9 AND konto=0 AND UNTDID4461=''") === 1, 'Keep project');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE aktiv=0 AND UNTDID4461='ZZZ'") === 1, 'Keep inactive');
check114((int)$value("SELECT COUNT(*) FROM zahlungsweisen WHERE einstellungen_json='{\"custom\":1}'") === 14, 'Keep JSON');
check114($m->run(true, null)['aenderungen'] === [], 'Idempotent');
rejects114(fn() => $m->run(true, $preview['pruefwert']), 'veraltet');
$db->exec("UPDATE zahlungsweisen SET konto=0 WHERE type='vorkasse'");
$m->run(true, $m->run(true, null)['pruefwert']);
check114((int)$value('SELECT COUNT(*) FROM konten') === 1, 'Reuses the matching account');
$db->exec('UPDATE konten SET aktiv=0');
rejects114(fn() => $m->run(false, null), 'inaktiv');
$db->exec('UPDATE konten SET aktiv=1');
echo "$checks payment migration checks passed.\n";
