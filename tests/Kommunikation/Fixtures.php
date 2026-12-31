<?php

declare(strict_types=1);

use Xentral\Components\Database\Database;

function seedKommunikation(Database $db): void
{
    if ($db->fetchValue('SELECT DATABASE()') !== 'openxe_kz_test') {
        throw new RuntimeException('Kommunikations-Fixtures nur in openxe_kz_test erlaubt.');
    }

    // Tabellen- und Spaltennamen stammen ausschliesslich aus den Fixtures unten.
    $put = static function (string $table, array $row) use ($db): void {
        $set = [];
        foreach (array_keys($row) as $column) {
            $set[] = "`$column` = :$column";
        }
        $assignments = implode(', ', $set);
        $db->perform("INSERT INTO `$table` SET $assignments ON DUPLICATE KEY UPDATE $assignments", $row);
    };

    // Core-Tabellen enthalten Pflichtfelder ohne Default und Rollen ohne Ablauf mit Nulldatum.
    $mode = $db->fetchValue('SELECT @@SESSION.sql_mode');
    try {
        $db->perform("SET SESSION sql_mode = ''");
        foreach ([701, 702] as $project) {
            $put('projekt', [
                'id' => $project, 'name' => "Testprojekt $project", 'abkuerzung' => "KZ$project",
                'aktiv' => '1', 'firma' => 1, 'geloescht' => 0, 'oeffentlich' => 0,
            ]);
        }
        foreach ([
            [710, 'Mitarbeiter Eins', 701, '', ''],
            [711, 'Mitarbeiter Zwei', 701, '', ''],
            [720, 'Nora Test', 701, '+493023125000', 'nora@example.org'],
            [721, 'Ivo Test', 701, '+493023125001', 'ivo@example.org'],
            [722, 'Geheim', 702, '', ''],
        ] as [$id, $name, $project, $mobile, $email]) {
            $employee = $id === 710 || $id === 711;
            $put('adresse', [
                'id' => $id, 'name' => $name, 'projekt' => $project, 'firma' => 1, 'geloescht' => 0,
                'mitarbeiternummer' => $employee ? "M-$id" : '', 'kundennummer' => $employee ? '' : "K-$id",
                'mobil' => $mobile, 'telefon' => '', 'email' => $email,
            ]);
            $put('adresse_rolle', [
                'id' => $id, 'adresse' => $id, 'projekt' => $project, 'subjekt' => $employee ? 'Mitarbeiter' : 'Kunde',
                'praedikat' => 'von', 'objekt' => 'Projekt', 'parameter' => (string)$project,
                'von' => '2025-01-01', 'bis' => '0000-00-00',
            ]);
        }

        foreach ([710, 711] as $id) {
            $put('user', [
                'id' => $id, 'adresse' => $id, 'firma' => 1, 'projekt' => 701, 'activ' => 1, 'type' => 'user',
                'username' => null, 'password' => null, 'passwordhash' => null,
            ]);
            $rights = ['kommunikation' => ['list'], 'adresse' => ['list', 'brief']];
            if ($id === 710) {
                $rights['kommunikation'] = ['list', 'phone', 'mail', 'write', 'consent', 'remind'];
                $rights['adresse'][] = 'edit';
                foreach (['angebot', 'auftrag', 'rechnung', 'lieferschein', 'gutschrift', 'ticket', 'repairintegration'] as $module) {
                    $rights[$module] = ['list', 'edit'];
                }
                $rights['seriennummern'] = ['list'];
            }
            $rightId = $id * 100;
            foreach ($rights as $module => $actions) {
                foreach ($actions as $action) {
                    $put('userrights', [
                        'id' => ++$rightId, 'user' => $id, 'module' => $module, 'action' => $action, 'permission' => 1,
                    ]);
                }
            }
        }

        foreach ([
            ['angebot', 730, 'AN-071', 720, 701],
            ['angebot', 731, 'AN-072', 721, 701],
            ['angebot', 732, 'AN-073', 720, 702],
            ['auftrag', 733, 'AU-098', 720, 701],
        ] as [$table, $id, $number, $customer, $project]) {
            $put($table, [
                'id' => $id, 'belegnr' => $number, 'adresse' => $customer, 'projekt' => $project,
                'firma' => 1, 'datum' => '2026-12-28', 'status' => 'freigegeben',
            ]);
        }
        if ($db->fetchValue("SELECT 1 FROM information_schema.tables
                              WHERE table_schema = DATABASE() AND table_name = 'seriennummern_beleg_position'")) {
            $put('lieferschein', [
                'id' => 750, 'belegnr' => 'LS-750', 'adresse' => 720, 'projekt' => 701,
                'firma' => 1, 'datum' => '2026-12-27', 'status' => 'versendet',
            ]);
            $put('lieferschein_position', [
                'id' => 751, 'lieferschein' => 750, 'artikel' => 752, 'bezeichnung' => 'Modell KZ',
                'projekt' => 701, 'seriennummer' => '',
            ]);
            $put('seriennummern', ['id' => 753, 'artikel' => 752, 'seriennummer' => 'NATIVE-753']);
            $put('seriennummern_beleg_position', [
                'id' => 754, 'seriennummer' => 753, 'beleg_typ' => 'lieferschein', 'beleg_position' => 751,
            ]);
        }
        $put('ticket', [
            'id' => 740, 'schluessel' => 'R-218', 'adresse' => 720, 'projekt' => 701, 'firma' => 1,
            'zeit' => '2026-12-28 11:05:00', 'status' => 'offen', 'betreff' => 'Reparatur',
            'privat' => 0, 'dsgvo' => 0,
        ]);
        if ($db->fetchValue("SELECT 1 FROM information_schema.tables
                              WHERE table_schema = DATABASE() AND table_name = 'ticket_repair_details'")) {
            $put('ticket_repair_details', [
                'ticket_id' => 740, 'ticket_schluessel' => 'R-218', 'wp_request_number' => 'R-218',
                'service_type' => 'reparatur', 'manufacturer' => 'Bambu', 'model' => 'A1', 'serial_number' => 'A1-4826',
            ]);
        }
    } finally {
        $db->perform('SET SESSION sql_mode = :mode', ['mode' => $mode]);
    }
}
