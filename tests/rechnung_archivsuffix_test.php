<?php
// Standalone: php tests/rechnung_archivsuffix_test.php
declare(strict_types=1);

if (!class_exists('Briefpapier')) { class Briefpapier { } }
if (!class_exists('SuperFPDF')) { class SuperFPDF { } }
require_once __DIR__ . '/../www/lib/dokumente/class.rechnung.php';

$faelle = [
    'Mahnung 3 zu Rechnung VZ-400004' => 'Mahnung',
    'Mahnung 1' => 'Mahnung',
    'Zahlungserinnerung zu Rechnung 401414' => 'Zahlungserinnerung',
    'zahlungserinnerung' => 'Zahlungserinnerung',
    'Rechnungskopie' => 'INFO',
    'Kopie' => 'INFO',
];
$fehler = 0;
foreach ($faelle as $titel => $erwartet) {
    $ist = RechnungPDF::archivSuffix($titel);
    $ok = $ist === $erwartet;
    $fehler += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . " '$titel' => '$ist'\n";
}
echo $fehler === 0 ? "OK " . count($faelle) . "\n" : "FEHLER $fehler\n";
exit($fehler === 0 ? 0 : 1);
