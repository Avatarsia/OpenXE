<?php

use Xentral\Modules\Welcome\Service\WorkplaceDocuments;
use Xentral\Modules\Welcome\Service\WorkplaceSchedule;
use Xentral\Modules\Welcome\WorkplaceView;

require_once __DIR__ . '/../../vendor/autoload.php';

// Standalone, offline regression checks for the start page. No ERP configuration required.
final class WorkplaceFixture
{
    public array $modules = [];
    public array $values = [];
    public PDO $db;

    public function GetID(): int
    {
        return 7;
    }

    public function RechteVorhanden($module, $action): bool
    {
        return $action === 'list' && in_array($module, $this->modules, true);
    }

    public function ProjektRechte($field = 'p.id', $cache = true, $sales = ''): string
    {
        return " AND ($field = 1" . ($sales ? " OR $sales = 5" : '') . ')';
    }

    public function Firmendaten($key): bool
    {
        return false;
    }

    public function SelectArr($sql): array
    {
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function Set($key, $value): void
    {
        $this->values[$key] = $value;
    }
}

$checks = 0;
function checkWorkplace(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

$fixture = new WorkplaceFixture();
$app = (object)['DB' => $fixture, 'erp' => $fixture, 'User' => $fixture, 'Tpl' => $fixture];
$documents = new WorkplaceDocuments($app);
$schedule = new WorkplaceSchedule($app);
$view = new WorkplaceView($app);
checkWorkplace($documents->documents() === [] && $documents->overdue() === null, 'No invoice access');
checkWorkplace($schedule->repairs() === null && $schedule->appointments() === null, 'No ticket/calendar access');
$view->prepare([
    ['name' => 'Unsafe', 'link' => 'javascript:alert(1)'],
    ['name' => '<a> [MESSAGE]', 'link' => 'index.php?module=welcome&action=settings'],
]);
checkWorkplace(!str_contains($fixture->values['WP_FAVORITES'], 'javascript:'), 'Reject script links');
checkWorkplace(str_contains($fixture->values['WP_FAVORITES'], '&lt;a&gt; &#91;MESSAGE&#93;'), 'Escape template data');
checkWorkplace($fixture->values['WP_WIDGETS'] === '', 'No restricted widgets');

$db = $fixture->db = new PDO('sqlite::memory:');
$db->sqliteCreateFunction('DATEDIFF', static function ($from, $to) {
    return (new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->format('%r%a');
}, 2);
$db->exec('CREATE TABLE projekt(id INTEGER PRIMARY KEY); INSERT INTO projekt VALUES(1),(2)');
$fixture->modules = ['rechnung', 'auftrag', 'angebot'];
foreach ($fixture->modules as $module) {
    $fields = $module === 'rechnung'
        ? "soll DECIMAL DEFAULT 60.75, ist DECIMAL DEFAULT 30.25, zahlungsstatus TEXT DEFAULT 'offen',
           teilstorno INTEGER DEFAULT 0, mahnwesen_gesperrt INTEGER DEFAULT 0, zahlungszieltage INTEGER DEFAULT 10"
        : "gesamtsumme TEXT DEFAULT '53.70'";
    $db->exec("CREATE TABLE $module (
        id INTEGER PRIMARY KEY, belegnr TEXT DEFAULT '0012', name TEXT DEFAULT 'A & B',
        datum DATE DEFAULT CURRENT_DATE, status TEXT DEFAULT 'versendet', waehrung TEXT DEFAULT 'EUR',
        projekt INTEGER DEFAULT 1, vertriebid INTEGER DEFAULT 0, $fields
    )");
    $db->exec("INSERT INTO $module (id,projekt,vertriebid,status) VALUES
        (1,1,0,'versendet'), (2,2,0,'versendet'), (3,2,5,'versendet'), (4,1,0,'angelegt')");
}
$rows = $documents->documents();
checkWorkplace(array_column($rows['rechnung'], 'id') === [3, 1], 'Invoice project and salesperson');
checkWorkplace(array_column($rows['auftrag'], 'id') === [3, 1], 'Order project and salesperson');
checkWorkplace(array_column($rows['angebot'], 'id') === [1], 'Offer project');
checkWorkplace($rows['angebot'][0]['amount'] === '53.70' && $rows['angebot'][0]['number'] === '0012', 'Decimal and number');
$db->exec("UPDATE rechnung SET datum = date('now','-12 days');
    INSERT INTO rechnung(datum) VALUES(date('now','-10 days')), (date('now','-9 days'))");
foreach (["status='storniert'", "zahlungsstatus='bezahlt'", 'mahnwesen_gesperrt=1', 'ist=soll', "belegnr=''"] as $change) {
    $db->exec("INSERT INTO rechnung(datum) VALUES(date('now','-20 days'));
        UPDATE rechnung SET $change WHERE id = last_insert_rowid()");
}
$late = $documents->overdue();
checkWorkplace(array_column($late, 'id') === [3, 1], 'Only overdue, unblocked and unpaid invoices');
checkWorkplace($late[0]['days'] === 2 && $late[0]['amount'] === '30.5', 'Days and partial payment');
$fixture->modules = ['auftrag'];
$view->prepare([]);
$widgets = $fixture->values['WP_WIDGETS'];
checkWorkplace(!str_contains($widgets, 'wp-dues') && !str_contains($widgets, 'rechnung'), 'No invoice information');
checkWorkplace(!str_contains($widgets, 'action=edit') && str_contains($widgets, 'A &amp; B'), 'Read-only access');
echo "$checks workplace checks passed\n";
