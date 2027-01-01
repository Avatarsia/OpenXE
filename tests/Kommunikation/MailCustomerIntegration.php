<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Desk;
use Xentral\Modules\Kommunikation\MailImport;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

ini_set('zend.exception_ignore_args', '1');
require __DIR__ . '/Fixtures.php';
$registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
$db = $registry->get('Database');
if ($db->fetchValue('SELECT DATABASE()') !== 'openxe_kz_test') {
    throw new RuntimeException('Kundenanlage nur in openxe_kz_test erlaubt.');
}
$db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
seedKommunikation($db);
$db->perform('UPDATE user SET projekt_bevorzugen = 1, projekt = 701 WHERE id = 710');
foreach (['create', 'rollen'] as $action) {
    $db->perform(
        "INSERT INTO userrights (user, module, action, permission)
         SELECT 710, 'adresse', :action, 1 WHERE NOT EXISTS
         (SELECT 1 FROM userrights WHERE user = 710 AND module = 'adresse' AND action = :action AND permission = 1)",
        compact('action')
    );
}

$checks = 0;
$check = static function (bool $ok, string $test) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException("Fehlgeschlagen: $test");
    }
    ++$checks;
};
$reject = static function (callable $action, string $test) use ($check): void {
    try {
        $action();
    } catch (DomainException $e) {
        $check(true, $test);
        return;
    }
    throw new RuntimeException("Keine Ablehnung: $test");
};
$dispatch = static function (array $input, string $deny = '', int $user = 710, bool $fail = false) use ($db) {
    $stub = new class($user, $deny, $fail) {
        public function __construct(private int $user, private string $deny, private bool $fail) {}
        public function GetID(): int { return $this->user; }
        public function GetType(): string { return 'benutzer'; }
        public function GetFirma(): int { return 1; }
        public function Firmendaten(string $field): bool { return false; }
        public function RechteVorhanden(string $module, string $action): bool
        {
            return "$module/$action" !== $this->deny;
        }
        public function StandardZahlungsweise($project): string { return 'rechnung'; }
        public function StandardZahlungsweiseLieferant($project): string { return 'rechnung'; }
        public function StandardVersandart($project): string { return 'abholung'; }
        public function ObjektProtokoll(...$args): void {}
        public function RunHook(...$args): void {}
        public function GetNextKundennummer($project, $row): string
        {
            if ((int)$project !== 701 || !str_ends_with($row['email'], '@example.org')) {
                throw new RuntimeException('Falscher Nummernkreis oder fehlende Kontaktdaten.');
            }
            return $this->fail ? '' : 'KZ-' . substr(hash('sha256', $row['email']), 0, 12);
        }
    };
    $app = (object)['User' => $stub, 'erp' => $stub];
    return (new Desk($db, new Access($db, $app), $app))->dispatch($input);
};
$tasks = static fn() => array_column($dispatch(['op' => 'day'])['tasks'], null, 'id');
$token = bin2hex(random_bytes(8));
$insertContact = static function (string $peer, int $project = 701) use ($db): int {
    $mode = $db->fetchValue('SELECT @@SESSION.sql_mode');
    try {
        $db->exec("SET SESSION sql_mode = ''");
        $db->perform(
            "INSERT INTO adresse (name, email, firma, projekt, geloescht, kundennummer, mitarbeiternummer, lieferantennummer)
             VALUES ('Test Bestand', :peer, 1, :project, 0, '', '', '')",
            compact('peer', 'project')
        );
        return $db->lastInsertId();
    } finally {
        $db->perform('SET SESSION sql_mode = :mode', compact('mode'));
    }
};
$proposal = static function (
    string $peer, string $label, int $existing = 0, string $body = '', string $direction = 'in'
) use ($db, $tasks, $check): array {
    $mailbox = 'desk@example.org';
    $contact = "Test Vorschlag <$peer>";
    [$from, $to] = $direction === 'in' ? [$contact, $mailbox] : [$mailbox, $contact];
    $raw = "Message-ID: <$peer>\r\nFrom: $from\r\nTo: $to\r\nSubject: Test\r\n\r\nTest$body";
    $at = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d H:i:s');
    $check(MailImport::store($db, 710, $mailbox, $direction, $raw, $at, $label), "Import $label");
    $id = (int)$db->fetchValue('SELECT id FROM kommunikation_mail WHERE user_id = 710 AND peer = :peer', compact('peer'));
    $task = $tasks()["mail:$id"] ?? [];
    $candidate = $task['candidate'] ?? [];
    $check(($task['address'] ?? null) === 0 && $task['archive'] === ($label === 'archive')
        && ($candidate['existing'] ?? null) === $existing && $candidate['peer'] === $peer
        && $candidate['project'] === 701 && is_string($candidate['version']) && $candidate['version'] !== ''
        && ($existing || $candidate['name'] === 'Test Vorschlag'), "Vorschlag $label");
    return [
        'op' => 'mailCustomer', 'id' => $id, 'name' => $candidate['name'],
        'version' => $candidate['version'], 'enableMail' => true,
        'signature' => $candidate['signature'] ?? [], 'manual' => [],
    ];
};
$count = static fn(string $peer): int => (int)$db->fetchValue(
    'SELECT COUNT(*) FROM adresse WHERE email = :peer', compact('peer')
);
$linked = static fn(int $id): int => (int)$db->fetchValue(
    'SELECT address_id FROM kommunikation_mail WHERE id = :id AND user_id = 710', compact('id')
);

$storedSignature = static fn(int $id) => $db->fetchValue(
    'SELECT signature_fields FROM kommunikation_mail WHERE id = :id', compact('id')
);
$details = static fn(int $id) => $db->fetchRow(
    'SELECT strasse, plz, ort, land, telefon, mobil FROM adresse WHERE id = :id', compact('id')
);
$editable = static fn(array $input) => $tasks()['mail:' . $input['id']]['candidate']['editable'] ?? null;
$body = "\r\n-- \r\nNora Beispiel\r\nMusterweg 17\r\n01234 Musterstadt\r\nDeutschland"
    . "\r\nTelefon: +49 30 12345678\r\nMobil: 0151 23456789";
$signature = [
    'strasse' => 'Musterweg 17', 'plz' => '01234', 'ort' => 'Musterstadt', 'land' => 'DE',
    'telefon' => '+49 30 12345678', 'mobil' => '0151 23456789',
];
$peer = "new-$token@example.org";
$new = $proposal($peer, 'open', 0, $body);
$check($editable($new) === array_keys($signature), 'Auch erkannte Felder sind bearbeitbar');
$check(($new['signature'] ?? []) == $signature && json_decode($storedSignature($new['id']), true) == $signature
    && !$count($peer), 'Signatur nur als Vorschlag gespeichert');
$reject(fn() => $dispatch(array_diff_key($new, ['manual' => true])), 'Alter Tab ohne Auswahl');
$reject(fn() => $dispatch(array_diff_key($new, ['signature' => true])), 'Unvollstaendige Auswahl');
$check(!$count($peer) && !$linked($new['id']), 'Keine Uebernahme aus einem alten Tab');
foreach (['fax' => '03012345678', 'strasse' => '<b>Weg 1</b>', 'telefon' => 'keine Nummer'] as $field => $value) {
    $reject(fn() => $dispatch(['signature' => [$field => $value]] + $new), "Ungueltige Signatur $field");
}
$new['signature']['strasse'] = 'Musterweg 18';
$new['signature']['mobil'] = '';
unset($new['signature']['telefon']);
$new['name'] = "Test O'Neil";
foreach (['kommunikation/mail', 'kommunikation/consent', 'adresse/list', 'adresse/brief', 'adresse/create',
          'adresse/rollen'] as $right) {
    $reject(fn() => $dispatch($new, $right), "Fehlendes Recht $right");
}
$reject(fn() => $dispatch($new, '', 711), 'Fremde Mail');
$reject(fn() => $dispatch(['project' => 702] + $new), 'Fremdes Zielprojekt');
$reject(fn() => $dispatch(['version' => 'ungueltig'] + $new), 'Falsche Version');
$reject(fn() => $dispatch(['enableMail' => false] + $new), 'Keine ausdrueckliche Freigabe');
foreach ([' ', "Name\nZeile", str_repeat('x', 500)] as $invalid) {
    $reject(fn() => $dispatch(['name' => $invalid] + $new), 'Ungueltiger Name');
}
$reject(fn() => $dispatch($new, '', 710, true), 'Keine Kundennummer erhalten');
$check(!$count($peer) && !$linked($new['id']), 'Keine Teilanlage bei Fehler');
$result = $dispatch(['project' => 701] + $new);
$id = $result['address'];
$check(is_int($id) && $id > 0 && $count($peer) === 1 && $linked($new['id']) === $id, 'Einmalig angelegt und verknuepft');
$row = $db->fetchRow('SELECT name, kundennummer, projekt, email FROM adresse WHERE id = :id', compact('id'));
$check($row['name'] === $new['name'] && $row['email'] === $peer && (int)$row['projekt'] === 701
    && $row['kundennummer'] === $result['number'] && $result['number'] !== '', 'Stammdaten und Nummer');
$row = $details($id);
$check($row['strasse'] === 'Musterweg 18' && $row['plz'] === '01234' && $row['ort'] === 'Musterstadt'
    && $row['land'] === 'DE' && (string)$row['telefon'] === '' && (string)$row['mobil'] === ''
    && $storedSignature($new['id']) === null, 'Nur bestaetigte Signaturfelder, Vorschlag entfernt');
$check((int)$db->fetchValue(
    "SELECT COUNT(*) FROM objekt_protokoll WHERE objekt = 'adresse' AND objektid = :id
     AND action_long = 'adresse_next_kundennummer'", compact('id')
) === 1, 'Kundenanlage protokolliert');
$check((int)$db->fetchValue(
    "SELECT COUNT(*) FROM adresse_rolle WHERE adresse = :id AND subjekt = 'Kunde' AND praedikat = 'von'
     AND objekt = 'Projekt' AND parameter = '701' AND projekt = 701", compact('id')
) === 1, 'Kundenrolle im Zielprojekt');
$check($db->fetchCol(
    'SELECT channel FROM kommunikation_consent WHERE address_id = :id AND enabled = 1 AND contact_hash = :hash',
    ['id' => $id, 'hash' => hash('sha256', $peer)]
) === ['mail'] && !$db->fetchValue(
    "SELECT 1 FROM kommunikation_consent WHERE address_id = :id AND enabled = 1 AND channel <> 'mail'", compact('id')
), 'Nur Mail freigegeben');
$check(($tasks()['mail:' . $new['id']]['type'] ?? '') === 'reply', 'OpenXE-Offen bleibt offen');
$reject(fn() => $dispatch($new), 'Wiederholung');

$peer = "manual-$token@example.org";
$manual = $proposal($peer, 'open');
$check($manual['signature'] === [] && $editable($manual) === array_keys($signature),
    'Ohne Signatur alle Felder manuell ergaenzbar');
foreach ([
    'Format' => 'telefon', 'Fremdfeld' => ['fax' => '03012345678'], 'Typ' => ['plz' => 12345],
    'HTML' => ['strasse' => '<b>Weg 1</b>'], 'Telefon' => ['telefon' => 'keine Nummer'],
    'Land' => ['land' => 'ZZ'], 'Land und PLZ' => ['land' => 'DE', 'plz' => '1234'],
] as $case => $invalid) {
    $reject(fn() => $dispatch(['manual' => $invalid] + $manual), "Ungueltige manuelle Eingabe: $case");
}
$check(!$count($peer) && !$linked($manual['id']), 'Keine Teilanlage bei ungueltigen manuellen Feldern');
$manual['manual'] = $signature;
$result = $dispatch($manual);
$check($details($result['address']) === $signature && $linked($manual['id']) === $result['address'],
    'Manuelle Anschrift und Rufnummern ohne Signatur gespeichert');

$peer = "mixed-$token@example.org";
$mixed = $proposal($peer, 'open', 0, "\r\n--\r\nTestweg 4\r\n1234 Testort");
$check(($mixed['signature']['plz'] ?? '') === '1234' && isset($mixed['signature']['strasse'])
    && !isset($mixed['signature']['land']), 'Anschrift ohne Land vorgeschlagen');
unset($mixed['signature']['strasse']);
foreach (['strasse' => 'Testweg 5', 'plz' => '2345', 'land' => 'DE'] as $field => $value) {
    $reject(fn() => $dispatch(['manual' => [$field => $value]] + $mixed), "Signatur nicht umgehen: $field");
}
$check(!$count($peer) && !$linked($mixed['id']), 'Gemischte Fehler ohne Teilanlage');
$mixed['manual'] = ['land' => 'AT', 'telefon' => $signature['telefon']];
$result = $dispatch($mixed);
$row = $details($result['address']);
$check((string)$row['strasse'] === '' && $row['plz'] === '1234' && $row['ort'] === 'Testort'
    && $row['land'] === 'AT' && $row['telefon'] === $signature['telefon'] && (string)$row['mobil'] === '',
    'Nur ausgewaehlte Vorschlaege und manuelle Ergaenzungen gespeichert');

$peer = "existing-$token@example.org";
$existing = $insertContact($peer);
$db->perform("UPDATE adresse SET ort = 'Anderswo', mobil = '01510000000' WHERE id = :existing", compact('existing'));
$before = $details($existing);
$archive = $proposal($peer, 'archive', $existing, $body);
$check($editable($archive) === ['strasse', 'plz', 'land', 'telefon'], 'Nur leere Bestandsfelder bearbeitbar');
foreach (['ort', 'mobil'] as $field) {
    $reject(fn() => $dispatch(['manual' => [$field => $signature[$field]]] + $archive),
        "Manuell kein Ueberschreiben von $field");
}
$check(($archive['signature'] ?? []) === ['telefon' => $signature['telefon']],
    'Widerspruechliche Anschrift und belegte Mobilnummer ausgeschlossen');
$reject(fn() => $dispatch(['signature' => $signature] + $archive), 'Nicht angebotene Felder im Bestand');
$reject(fn() => $dispatch($archive, 'adresse/edit'), 'Bearbeitungsrecht fuer Bestand');
$reject(fn() => $dispatch($archive, '', 710, true), 'Fehlende Kundennummer im Bestand');
$check($details($existing) === $before && !$linked($archive['id']) && $storedSignature($archive['id']) !== null,
    'Rollback erhaelt Bestand und Vorschlag');
$archive['signature']['telefon'] = '+493012345679';
$result = $dispatch($archive);
$check($details($existing) === array_replace($before, $archive['signature']) && $storedSignature($archive['id']) === null,
    'Nur korrigierte Telefonnummer im Bestand ergaenzt');
$check($result['address'] === $existing && $result['number'] !== '' && $count($peer) === 1
    && $linked($archive['id']) === $existing, 'Bestandsadresse uebernommen');
$check(!isset($tasks()['mail:' . $archive['id']]), 'OpenXE bleibt archiviert');

$out = $proposal("out-$token@example.org", 'archive', 0, $body, 'out');
$check($out['signature'] === [] && $storedSignature($out['id']) === null, 'Keine eigene Signatur im Ausgang');
$reject(fn() => $dispatch(['signature' => $signature] + $out), 'Keine Signatur nachreichen');
$check($editable($out) === array_keys($signature), 'Manuelle Eingabe im Ausgang moeglich');
$result = $dispatch(['manual' => ['mobil' => $signature['mobil']]] + $out);
$check($details($result['address'])['mobil'] === $signature['mobil'], 'Manuelle Mobilnummer im Ausgang');

$peer = "changed-$token@example.org";
$id = $insertContact($peer);
$changed = $proposal($peer, 'open', $id, $body);
$changed['signature'] = [];
$db->perform("UPDATE adresse SET telefon = '0300000000' WHERE id = :id", compact('id'));
$reject(fn() => $dispatch($changed), 'Kontaktdaten seit Vorschlag geaendert');
$check(!$linked($changed['id']) && $details($id)['telefon'] === '0300000000', 'Neue Telefonnummer geschuetzt');
$changed['version'] = $tasks()['mail:' . $changed['id']]['candidate']['version'];
$before = $details($id);
$dispatch($changed);
$check($details($id) === $before && $storedSignature($changed['id']) === null,
    'Ohne bestaetigte Signatur bleiben Kontaktdaten unveraendert');

foreach (['phone', 'wa'] as $channel) {
    $peer = "$channel-$token@example.org";
    $id = $insertContact($peer);
    $db->perform("UPDATE adresse SET mobil = '+491510000000' WHERE id = :id", compact('id'));
    $hash = hash('sha256', "\n\n+491510000000");
    $db->perform(
        'INSERT INTO kommunikation_consent (address_id, channel, contact_hash, enabled, changed_by, changed_at)
         VALUES (:id, :channel, :hash, 1, 710, NOW())', compact('id', 'channel', 'hash')
    );
    $protected = $proposal($peer, 'open', $id, $body);
    $check($editable($protected) === ['strasse', 'plz', 'ort'], "Nur Anschrift ohne Land bei $channel");
    foreach (['land', 'telefon', 'mobil'] as $field) {
        $reject(fn() => $dispatch(['manual' => [$field => $signature[$field]]] + $protected),
            "Manueller Zugriff auf $field bei $channel gesperrt");
    }
    $check(!array_intersect_key($protected['signature'] ?? [], array_flip(['land', 'telefon', 'mobil'])),
        "Kontaktfelder bei $channel ausgeschlossen");
    $dispatch($protected);
    $row = $details($id);
    $check($row['land'] === '' && (string)$row['telefon'] === '' && $row['mobil'] === '+491510000000'
        && $db->fetchValue('SELECT enabled FROM kommunikation_consent WHERE address_id = :id AND channel = :channel
            AND contact_hash = :hash', compact('id', 'channel', 'hash')), "Freigabe $channel unveraendert");
}

$peer = "conflict-$token@example.org";
$id = $insertContact($peer);
$db->perform("UPDATE adresse SET land = 'DE' WHERE id = :id", compact('id'));
$conflict = $proposal($peer, 'open', $id, "\r\n--\r\nTestweg 4\r\n1234 Testort");
$check((json_decode($storedSignature($conflict['id']), true)['plz'] ?? '') === '1234'
    && $conflict['signature'] === [], 'Vierstellige PLZ bei bestehendem DE sperrt den Adressblock');
$check($editable($conflict) === ['strasse', 'plz', 'ort', 'telefon', 'mobil'],
    'Leere Felder trotz widerspruechlicher Signatur bearbeitbar');
$reject(fn() => $dispatch(['manual' => ['plz' => '1234']] + $conflict), 'Manuelle PLZ widerspricht Bestand');
$dispatch(['manual' => ['plz' => '01234', 'ort' => 'Musterstadt']] + $conflict);
$row = $details($id);
$check($row['land'] === 'DE' && $row['plz'] === '01234' && $row['ort'] === 'Musterstadt'
    && (string)$row['strasse'] === '', 'Bestand ohne widerspruechliche Signatur ergaenzt');

foreach (['plz' => '1234', 'land' => 'AT'] as $field => $invalid) {
    $peer = "correct-$field-$token@example.org";
    $id = $insertContact($peer);
    $db->perform('UPDATE adresse SET land = :land, plz = :plz WHERE id = :id', [
        'id' => $id, 'land' => $field === 'plz' ? 'DE' : '', 'plz' => $field === 'land' ? '01234' : '',
    ]);
    $correction = $proposal($peer, 'open', $id, $body);
    $check(($correction['signature'][$field] ?? '') === $signature[$field], "Passender Vorschlag fuer $field");
    $correction['signature'][$field] = $invalid;
    $reject(fn() => $dispatch($correction), "Korrektur von $field widerspricht dem Bestand");
}

$peer = "stale-$token@example.org";
$stale = $proposal($peer, 'open');
$insertContact($peer);
$reject(fn() => $dispatch($stale), 'Zwischenzeitlich angelegte Adresse');
$insertContact($peer, 702);
$reject(fn() => $dispatch($stale), 'Projektuebergreifende Dublette');
$check($count($peer) === 2 && !$linked($stale['id']), 'Keine weitere Dublette');

$peer = "blocked-$token@example.org";
$id = $insertContact($peer);
$blocked = $proposal($peer, 'open', $id);
$db->perform(
    "INSERT INTO kommunikation_consent (address_id, channel, contact_hash, enabled, changed_by, changed_at)
     VALUES (:id, 'mail', :hash, 0, 710, NOW())",
    ['id' => $id, 'hash' => hash('sha256', $peer)]
);
$reject(fn() => $dispatch($blocked), 'Opt-out nach Vorschlag');
$check(!$linked($blocked['id']) && !$db->fetchValue(
    "SELECT 1 FROM kommunikation_consent WHERE address_id = :id AND channel = 'mail' AND enabled = 1", compact('id')
), 'Opt-out beibehalten');

$peer = "role-$token@example.org";
$id = $insertContact($peer);
$role = $proposal($peer, 'open', $id);
$db->perform("INSERT INTO adresse_rolle (adresse, projekt, subjekt, praedikat, objekt, parameter, von, bis)
    VALUES (:id, 701, 'Mitglied', 'von', 'Projekt', '701', CURDATE(), '0000-00-00')", compact('id'));
$reject(fn() => $dispatch($role), 'Andere bestehende Rolle');
$check(!isset($tasks()['mail:' . $role['id']]), 'Keine Vorschau nach Rollenwechsel');
$check(str_contains($db->fetchValue('SELECT @@SESSION.sql_mode'), 'STRICT_TRANS_TABLES'), 'STRICT unveraendert');

echo "$checks Checks bestanden.\n";
