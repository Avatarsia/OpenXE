<?php

// CLI only, isolated MariaDB test database supplied by dhl_test_database.php.
use Xentral\Carrier\DhlRest\DhlTrackingIssues;

if (PHP_SAPI !== 'cli') {
    exit;
}
$db = require __DIR__.'/dhl_test_database.php';
require_once __DIR__.'/../www/pages/versandpakete.php';

foreach ([
    'versandarten (type VARCHAR(30), modul VARCHAR(40))',
    'versandpakete (id INT PRIMARY KEY, datum DATE, lieferschein_ohne_pos INT, versandart VARCHAR(30),
        tracking_link VARCHAR(255), tracking VARCHAR(100), gewicht DECIMAL(8,3), versender TEXT, bemerkung TEXT, status VARCHAR(20))',
    'versandpaket_lieferschein_position (versandpaket INT, lieferschein_position INT, menge DECIMAL(8,3))',
    'lieferschein_position (id INT, lieferschein INT, artikel INT, menge DECIMAL(8,3))',
    'lieferschein (id INT, belegnr VARCHAR(20), adresse INT, name TEXT, projekt INT, versand_status INT)',
    'projekt (id INT, abkuerzung VARCHAR(30))',
    'artikel (id INT, lagerartikel INT)',
] as $definition) {
    $db->perform('CREATE TEMPORARY TABLE '.$definition);
}
$db->perform("INSERT INTO versandarten VALUES ('parcel', 'dhl_rest'), ('other', 'other'), ('old', 'dhl')");
$db->perform("INSERT INTO versandpakete (id, versandart, tracking, tracking_link, status) VALUES
    (1, 'parcel', 'ABC123', NULL, 'versendet'), (2, 'parcel', 'NEW', 'https://example.org/', 'neu'),
    (3, 'other', 'XY', 'https://example.org/track?a=1&b=2', 'neu'),
    (4, 'parcel', '<img>', 'javascript:example', 'neu'), (5, 'parcel', 'DONE', '', 'abgeschlossen'),
    (6, 'old', 'LEGACY', '', 'versendet')");

$stub = new class ($db) {
    public function __construct(private $db) {}
    public function get($name) { return $this->db; }
    public function GetGET($name) { return 0; }
    public function GetPOST($name) { return ''; }
    public function Add(...$args) {}
    public function FormatDateTimeShort($field) { return $field; }
    public function FormatMenge($field) { return $field; }
    public function IconsSQL_versandpaket() { return "''"; }
    public function IconsSQL_lieferung() { return "''"; }
    public function ConcatSQL($fields) {
        return 'CONCAT('.implode(',', array_map(static fn($v) => is_array($v) ? $v['sql'] : "'$v'", $fields)).')';
    }
};
$app = (object)['Container' => $stub, 'erp' => $stub, 'YUI' => $stub, 'Tpl' => $stub, 'Secure' => $stub,
    'Conf' => (object)['WFconf' => ['defaulttheme' => 'new']]];
$read = static function () use ($app, $db) {
    $query = Versandpakete::TableSearch($app, 'versandpakete_list', ['sql']);
    return array_column($db->fetchAll($query['sql']), 'tracking', 'id');
};
$check = static function ($condition, $label) {
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
};
$check(!array_key_exists('gewicht', (new Versandpakete($app, true))->GetInput()),
    'saving a note keeps the stored label weight');
$rows = $read();
$check(str_contains($rows[1], DhlTrackingIssues::URL.'ABC123'), 'canonical link without stored URL');
$check(str_contains($rows[6], DhlTrackingIssues::URL.'LEGACY'), 'legacy DHL fallback link');
$check(str_contains($rows[3], 'https://example.org/track?a=1&amp;b=2'), 'other carrier link');
$check($rows[4] === '&lt;img&gt;', 'invalid tracking escaped without active link');
$issues = new DhlTrackingIssues($db);
$issues->record(1, 'ABC123', 'failure');
$issues->record(2, 'OLD', 'request');
$issues->record(5, 'DONE', 'return');
$rows = $read();
$check(str_contains($rows[1], 'Sendungsproblem') && str_contains($rows[1], 'bei DHL ansehen'), 'linked delivery warning');
$db->perform("INSERT INTO lieferschein VALUES (11, 'L11', 1, 'Test', 1, 1), (12, 'L12', 1, 'Test', 1, 1)");
$db->perform('INSERT INTO artikel VALUES (31, 1)');
$db->perform('INSERT INTO lieferschein_position VALUES (21, 11, 31, 1), (22, 12, 31, 1)');
$db->perform('INSERT INTO versandpaket_lieferschein_position VALUES (1, 21, 1)');
$db->perform('UPDATE versandpakete SET lieferschein_ohne_pos = 12 WHERE id = 6');
$issues->record(6, 'LEGACY', 'return');
$deliveries = static fn() => array_column($db->fetchAll(Versandpakete::versandpakete_lieferstatus_sql($app)), 'lieferschein_link', 'id');
$links = $deliveries();
$check(str_contains($links[11], DhlTrackingIssues::URL.'ABC123') && str_contains($links[11], 'Sendungsproblem'),
    'delivery overview links directly to the affected shipment');
$check(str_contains($links[12], DhlTrackingIssues::URL.'LEGACY') && str_contains($links[12], 'Retoure'),
    'delivery overview includes packages without positions');
$db->perform('INSERT INTO lieferschein_position VALUES (19, 11, 31, 1)');
$db->perform('INSERT INTO versandpaket_lieferschein_position VALUES (5, 19, 1)');
$active = $db->fetchAll(Versandpakete::versandpakete_lieferstatus_sql($app).' WHERE !alle_abgeschlossen');
$check(str_contains(array_column($active, 'lieferschein_link', 'id')[11] ?? '', 'Sendungsproblem'),
    'partially completed delivery and warning remain visible in default filter');
$check(!str_contains($rows[2], 'fehlgeschlagen') && !str_contains($rows[5], 'Retoure'), 'stale and closed issues hidden');
$issues->record(1, 'ABC123', 'request');
$check(str_contains($read()[1], 'Abfrage fehlgeschlagen'), 'technical error replaces prior hint');
$issues->record(1, 'ABC123', null);
$issues->record(6, 'LEGACY', null);
$check(!str_contains(implode('', $deliveries()), 'bei DHL ansehen'), 'delivery overview clears recovered issues');
$check(!str_contains($read()[1], 'bei DHL ansehen'), 'recovery removes hint');
$issues->record(2, 'OLD', null);
$issues->record(5, 'DONE', null);
