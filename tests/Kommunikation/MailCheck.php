<?php

declare(strict_types=1);

use Xentral\Components\Database\Parser\MysqliArrayValueParser;
use Xentral\Components\Database\Parser\MysqliNamedParameterParser;
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Mail;
use Xentral\Modules\Kommunikation\Mailbox;
use Xentral\Modules\Kommunikation\MailImap;
use Xentral\Modules\Kommunikation\MailImport;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

// SQLite in memory. Keep OpenXE parameter expansion and Access/Customers checks.
final class MailDatabase extends PDO
{
    public function perform(string $sql, array $params = []): PDOStatement
    {
        $sql = str_replace(['BINARY ', 'ON DUPLICATE KEY UPDATE id = id'], ['', 'ON CONFLICT DO NOTHING'], $sql);
        $sql = preg_replace_callback(
            '/^UPDATE (\w+) (\w) JOIN (\w+) (\w)\s+ON (.*?)\s+SET (.*?)\s+WHERE (.*)$/s',
            static function (array $m): string {
                [, $table, $alias, $other, $second, $join, $set, $where] = $m;
                if (str_contains($join, 'LEFT JOIN kommunikation_mail c ON ')) {
                    [$join, $child] = explode('LEFT JOIN kommunikation_mail c ON ', $join);
                    $where = str_replace('c.id IS NULL', "NOT EXISTS (SELECT 1 FROM kommunikation_mail c WHERE $child)", $where);
                }
                if (str_starts_with($set, "$second.")) {
                    [$table, $alias, $other, $second] = [$other, $second, $table, $alias];
                }
                $set = str_replace("$alias.", '', $set);
                return "UPDATE $table AS $alias SET $set FROM $other AS $second WHERE $join AND $where";
            },
            $sql
        );
        $query = (new MysqliArrayValueParser())->rebuild($sql, $params);
        $query = (new MysqliNamedParameterParser())->rebuild($query['statement'], $query['values']);
        $statement = $this->prepare($query['statement']);
        $statement->execute($query['values']);
        return $statement;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->perform($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchRow(string $sql, array $params = []): array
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

    public function fetchAffected(string $sql, array $params): int
    {
        return $this->perform($sql, $params)->rowCount();
    }
}

class_alias(MailDatabase::class, Xentral\Components\Database\Database::class);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$db = new MailDatabase('sqlite::memory:');
$db->exec(<<<'SQL'
    CREATE TABLE user(id INTEGER, adresse INTEGER, activ INTEGER, type);
    INSERT INTO user VALUES (7,10,1,'user'), (8,11,1,'user');
    CREATE TABLE userrights(user INTEGER, module, action, permission INTEGER);
    CREATE TABLE module_status(module, active INTEGER);
    CREATE TABLE module_action(module, action);
    CREATE TABLE firmendaten_werte(name, wert);
    INSERT INTO userrights VALUES (7,'kommunikation','list',1), (7,'kommunikation','mail',1),
        (7,'adresse','list',1), (7,'adresse','brief',1);
    CREATE TABLE emailbackup(email, smtp_frommail, benutzername, geloescht INTEGER, ticket INTEGER, adresse INTEGER);
    CREATE TABLE projekt(id INTEGER, oeffentlich INTEGER);
    INSERT INTO projekt VALUES (1,1),(2,0);
    CREATE TABLE adresse_rolle(parameter, adresse, objekt, von, bis, subjekt);
    CREATE TABLE adresse(id INTEGER, name, email, geloescht INTEGER, projekt INTEGER, mobil, telefon, land);
    INSERT INTO adresse VALUES (3,'Nora','nora@example.org',0,1,'','','DE'),(4,'Ivo','ivo@example.org',0,1,'','','DE');
    ALTER TABLE adresse ADD COLUMN kundennummer TEXT DEFAULT 'K123';
    ALTER TABLE adresse ADD COLUMN mitarbeiternummer TEXT DEFAULT '';
    ALTER TABLE adresse ADD COLUMN lieferantennummer TEXT DEFAULT '';
    CREATE TABLE kommunikation_consent(address_id INTEGER,channel,enabled INTEGER,contact_hash);
    CREATE TABLE kommunikation_mail(id INTEGER PRIMARY KEY, user_id INTEGER, mailbox, message_id, reply_to,
        peer, direction, occurred_at, subject, snippet, address_id INTEGER, job, link_source, answered_at,
        answer_source, urgent INTEGER NOT NULL DEFAULT 0, archive_only INTEGER NOT NULL DEFAULT 0,
        local_label VARCHAR(7) NOT NULL DEFAULT '', candidate_id INTEGER, peer_name TEXT DEFAULT '', signature_fields TEXT,
        UNIQUE(user_id, mailbox, message_id));
    SQL);
$db->sqliteCreateFunction('CURDATE', static fn() => '2026-12-30');
foreach (['angebot', 'auftrag', 'lieferschein', 'rechnung', 'gutschrift'] as $table) {
    $db->exec("CREATE TABLE $table(id INTEGER, belegnr, adresse INTEGER, projekt INTEGER)");
}
$db->exec("INSERT INTO angebot VALUES (8,'AN-071',3,1), (9,'AN-072',3,2), (10,'AN-073',4,1)");
foreach ([3 => 'nora', 4 => 'ivo'] as $id => $name) {
    $db->perform("INSERT INTO kommunikation_consent VALUES (:id,'mail',1,:hash)", [
        'id' => $id, 'hash' => hash('sha256', "$name@example.org"),
    ]);
}
$app = new class {
    public int $id = 7;
    public string $denied = '';
    public function GetID(): int { return $this->id; }
    public function GetType(): string { return 'user'; }
    public function Firmendaten(): bool { return false; }
    public function RechteVorhanden(string $module, string $action): bool { return "$module/$action" !== $this->denied; }
};
$service = static fn() => new Mail($db, new Access($db, (object)['User' => $app, 'erp' => $app]));
$import = static function (
    string $id, string $subject, string $parent = '', bool $sent = false, bool $urgent = false,
    string $peer = 'nora@example.org', string $label = '', bool $local = false
) use ($db): bool {
    $headers = $sent ? "From: office@example.org\r\nTo: $peer" : "From: $peer\r\nTo: office@example.org";
    $reply = $parent === '' ? '' : "In-Reply-To: <$parent@example.org>\r\n";
    $priority = $urgent ? "Importance: high\r\n" : '';
    $raw = "$headers\r\nMessage-ID: <$id@example.org>\r\n" . $reply . $priority . "Subject: $subject\r\n\r\nVorschau $id";
    return MailImport::store($db, 7, 'office@example.org', $sent ? 'out' : 'in', $raw, '2026-12-30 11:00:00', $label, $local);
};
$count = 0;
$check = static function (bool $ok, string $why) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($why);
    }
    ++$count;
};
$deny = static function (callable $call) use (&$count): void {
    try {
        $call();
        throw new RuntimeException('Aktion unberechtigt erfolgreich.');
    } catch (DomainException) {
        ++$count;
    }
};

$config = ['owner' => 7, 'login' => 'office', 'mailbox' => 'office@example.org'];
MailImap::authorize($db, $config);
$db->exec("INSERT INTO module_status VALUES ('kommunikation', 0)");
$deny(fn() => MailImap::authorize($db, $config));
$db->exec("UPDATE module_status SET active = 1");
$deny(fn() => MailImap::authorize($db, ['owner' => 8] + $config));
$db->exec("INSERT INTO emailbackup VALUES ('office@example.org','','',0,1,10)");
$deny(fn() => MailImap::authorize($db, $config));
$db->exec("UPDATE emailbackup SET ticket = 0, adresse = 11");
$deny(fn() => MailImap::authorize($db, $config));
$db->exec("UPDATE emailbackup SET adresse = 10");
MailImap::authorize($db, $config);
$mail = $service();
$check($import('a', 'Abholung AN-073', urgent: true) && !$import('a', 'Geaendert'), 'Duplikat');
$check($mail->tasks()[0]['urgent'] === true, 'Dringende Zuordnung bleibt trotz Duplikat erhalten');
$input = ['id' => 1, 'address' => 3, 'job' => 'angebot:8'];
$check($mail->tasks()[0]['type'] === 'assign' && !$mail->history(3), 'Zuordnung offen');
$deny(fn() => $mail->answer($input));
$deny(fn() => $mail->assign(['job' => 'angebot:9'] + $input));
$deny(fn() => $mail->assign(['job' => 'angebot:10'] + $input));
$deny(fn() => $mail->assign(['address' => 4, 'job' => ''] + $input));
$app->id = 8;
$check(!$service()->tasks(), 'Fremde Inbox');
$deny(fn() => $service()->assign($input));
$app->id = 7;
$mail->assign($input);
$deny(fn() => $mail->assign($input));
$check($mail->tasks()[0]['type'] === 'reply' && count($mail->history(3)) === 1, 'Zuordnung ohne Antwort');
$check($mail->tasks()[0]['urgent'] === true, 'Dringlichkeit bleibt nach Zuordnung erhalten');
foreach (['kommunikation/list', 'kommunikation/mail', 'adresse/brief', 'angebot/edit'] as $denied) {
    $app->denied = $denied;
    $check(!$service()->tasks() && !$service()->history(3), 'Verbotener Verlauf');
    $deny(fn() => $service()->answer($input));
}
$app->denied = '';
$app->id = 8;
$check(!$service()->tasks() && !$service()->history(3), 'Fremder Verlauf');
$deny(fn() => $service()->answer($input));
$app->id = 7;
$db->exec('UPDATE kommunikation_consent SET enabled = 0');
$check(!$mail->tasks() && !$mail->history(3), 'Widerruf');
$deny(fn() => $mail->answer($input));
$db->exec('UPDATE kommunikation_consent SET enabled = 1');
$mail->answer($input);
$deny(fn() => $mail->answer($input));
$check(!$mail->tasks(), 'Manuell abgeschlossen');
$import('b', 'Frage zu AN-071', urgent: true);
$check($mail->tasks()[0]['urgent'] === true, 'Dringende offene Antwort');
$check($mail->tasks()[0]['job'] === 'angebot:8', 'Belegzuordnung');
$import('c', 'Re: AN-071', '', true);
$check(count($mail->tasks()) === 1, 'Betreff allein schliesst nicht');
$import('d', 'Antwort', 'b', true);
$check(!$mail->tasks() && count($mail->history(3)) === 4, 'Sent mit In-Reply-To');
$import('e', 'Nachfrage', 'd');
$check($mail->tasks()[0]['urgent'] === false, 'Keine Vererbung im Thread');
$check($mail->tasks()[0]['job'] === 'angebot:8', 'Folgenachricht');
$import('secret', 'Frage zu AN-072', urgent: true);
$check(count($mail->tasks()) === 1 && count($mail->history(3)) === 5, 'Fremdes Belegprojekt');
$import('f', 'AN-071 und AN-072');
$check($mail->tasks()[0]['type'] === 'assign', 'Zwei Belegnummern');
$import('g', 'Antwort zuerst', 'h', true, true);
$check($mail->tasks()[0]['urgent'] === false, 'Ausgang ohne dringende Aufgabe');
$import('h', 'Ohne Beleg');
$check(count($mail->tasks()) === 2 && count($mail->history(3)) === 7, 'Antwort vor Kundenmail');
$db->beginTransaction();
$db->exec("UPDATE adresse SET email = 'nora@example.org' WHERE id = 4");
$deny(fn() => $import('i', 'AN-071'));
$db->perform('UPDATE kommunikation_consent SET contact_hash = :hash WHERE address_id = 4', [
    'hash' => hash('sha256', 'nora@example.org'),
]);
$deny(fn() => $import('i', 'AN-071', label: 'open'));
$check($mail->tasks()[0]['address'] === 0, 'Kein Kundenvorschlag bei mehrdeutigem Kontakt');
$db->exec('UPDATE adresse SET projekt = 2 WHERE id = 4');
$deny(fn() => $import('i', 'AN-071', label: 'archive'));
$check(count($mail->tasks()) === 1, 'Keine fremde Projektadresse bei Duplikaten');
$db->exec("UPDATE adresse SET email = 'neu@example.org' WHERE id = 3");
$check(!$mail->history(3), 'Geaenderte Mailadresse');
$db->rollBack();

$db->exec("INSERT INTO angebot VALUES (11,'AN-074',3,1)");
$message = static fn(string $id) => $db->fetchRow(
    "SELECT * FROM kommunikation_mail WHERE user_id = 7 AND mailbox = 'office@example.org' AND message_id = :id",
    ['id' => "<$id@example.org>"]
);
$mailbox = new Mailbox($db, new Access($db, (object)['User' => $app, 'erp' => $app]));
$rows = new ReflectionMethod(Mailbox::class, 'rows');
$inbox = static fn(string $raw) => $rows->invoke($mailbox, 'office@example.org', 'in', 'scope', [
    ['uid' => 42, 'at' => '2026-12-30 11:00:00', 'raw' => $raw],
]);
$header = static function (string $id, string $subject, string $parent = '', string $peer = 'nora@example.org'): string {
    $reply = $parent === '' ? '' : "In-Reply-To: <$parent@example.org>\r\n";
    return "From: $peer\r\nTo: office@example.org\r\nMessage-ID: <$id@example.org>\r\n"
        . $reply . "Subject: $subject\r\n\r\n";
};
$check($message('secret')['job'] === 'angebot:9' && $message('b')['job'] === 'angebot:8',
    'Elternmails mit gesperrtem und sichtbarem Beleg vorbereitet');
$visible = $header('new-visible', 'Frage zu AN-071');
$check(($inbox($visible)[0]['status'] ?? '') === 'customer', 'Neue Mail zu AN-071 sichtbar');
$check(!$inbox($header('new-hidden', 'Frage zu AN-072')), 'Neue Mail zu AN-072 verborgen');
$check(!$inbox($header('new-reply-hidden', 'Nachfrage', 'secret')), 'Antwort auf gesperrten Beleg verborgen');
$check(($inbox($header('new-reply-visible', 'Nachfrage', 'b'))[0]['address'] ?? 0) === 3,
    'Antwort auf sichtbaren Beleg verfuegbar');

$db->beginTransaction();
$check($import('hidden-candidate', 'AN-072', peer: 'new@example.org', label: 'open'), 'Markierte Direktmail');
$check(!in_array('mail:' . $message('hidden-candidate')['id'], array_column($mail->tasks(), 'id'), true),
    'Gesperrter Beleg im Betreff verbirgt auch markierte Aufgaben');
$check($import('former', 'Test', peer: 'former@example.org', label: 'open'), 'Markierte Bestandsmail');
$db->exec("UPDATE kommunikation_mail SET candidate_id = 3 WHERE message_id = '<former@example.org>'");
$check(!$inbox($header('former', 'Test', peer: 'former@example.org')), 'Bei geaenderter Bestandsadresse keine Vorschau');
$db->rollBack();

$db->beginTransaction();
$take = static fn(int $address) => MailImport::store(
    $db, 7, 'office@example.org', 'in', $visible . 'Test', '2026-12-30 11:00:00', expectedAddress: $address
);
$deny(fn() => $take(4));
$check(!$message('new-visible'), 'Kein Import bei abweichender erwarteter Kundenadresse');
$check($take(3) && $message('new-visible')['address_id'] === 3, 'Import mit passender Kundenadresse');
$db->rollBack();

foreach (['parent', 'reply'] as $first) {
    $parent = "out-$first";
    $reply = "in-$first";
    if ($first === 'parent') {
        $import($parent, 'AN-071', sent: true);
    }
    $import($reply, 'AN-074', $parent);
    $import("sent-$first", 'AN-074', $reply, true);
    if ($first === 'reply') {
        $pending = $message($reply);
        $check(!$pending['address_id'] && !$pending['job'] && !$pending['answered_at'], 'Kein Bezug ohne Elternmail');
        $import($parent, 'AN-071', sent: true);
    }
    $child = $message($reply);
    $check($child['link_source'] === 'review' && !$child['address_id'] && !$child['job'],
        "Widerspruch manuell klaeren ($first zuerst)");
    $check(!$child['answered_at'] && !$message("sent-$first")['address_id'], 'Kein Abschluss trotz Folgeantwort');
    $check($message($parent)['job'] === 'angebot:8', 'Urspruenglicher Bezug erhalten');
    $mail->assign(['id' => (int)$child['id'], 'address' => 3, 'job' => 'angebot:11']);
    $check($message($reply)['answer_source'] === 'sent', 'Passende Antwort nach manueller Wahl');
    $import("direct-$first", 'AN-071');
    $import("mismatch-$first", 'AN-074', "direct-$first", true);
    $check(!$message("direct-$first")['answered_at'], 'Widerspruechlicher Ausgang schliesst nicht');
}
$import('early', 'AN-071', 'late');
$import('late', 'AN-071', sent: true);
$check($message('early')['job'] === 'angebot:8', 'Passender spaeter Elternbezug');
$import('chosen', 'AN-074', 'delayed');
$mail->assign(['id' => (int)$message('chosen')['id'], 'address' => 3, 'job' => 'angebot:11']);
$import('delayed', 'AN-071', sent: true);
$check($message('chosen')['link_source'] === 'manual' && $message('chosen')['job'] === 'angebot:11',
    'Spaeterer Import respektiert manuelle Zuordnung');
$db->exec("INSERT INTO userrights SELECT 8, module, action, permission FROM userrights WHERE user = 7");
foreach ([
    'user' => [8, 'office@example.org', 'nora@example.org', 'AN-071'],
    'mailbox' => [7, 'other@example.org', 'nora@example.org', 'AN-071'],
    'peer' => [7, 'office@example.org', 'ivo@example.org', 'AN-073'],
] as $case => [$user, $box, $peer, $subject]) {
    $import("reply-$case", 'AN-071', "root-$case");
    $raw = "From: $box\r\nTo: $peer\r\nMessage-ID: <root-$case@example.org>\r\nSubject: $subject\r\n\r\nTest";
    MailImport::store($db, $user, $box, 'out', $raw, '2026-12-30 11:00:00');
    $child = $message("reply-$case");
    $check(!$child['address_id'] && $child['link_source'] === 'pending', "Fremder Elternbezug ($case)");
}
$db->exec('DELETE FROM kommunikation_mail');
MailImport::requireEligible($db, 7, 'NORA@example.org', '');
foreach ([
    "UPDATE adresse SET kundennummer = '  ' WHERE id = 3",
    'UPDATE adresse SET projekt = 2 WHERE id = 3',
    'UPDATE kommunikation_consent SET enabled = 0',
    "UPDATE kommunikation_consent SET contact_hash = 'veraltet'",
    'DELETE FROM kommunikation_consent',
    'UPDATE user SET activ = 0',
    "UPDATE userrights SET permission = 0 WHERE action = 'mail'",
    "UPDATE userrights SET permission = 0 WHERE action = 'brief'",
    "INSERT INTO module_action VALUES ('kommunikation', 'list')",
    "INSERT INTO module_status VALUES ('adresse', 0)",
] as $change) {
    $db->beginTransaction();
    $db->exec($change);
    $deny(fn() => MailImport::requireEligible($db, 7, 'nora@example.org', 'open'));
    $deny(fn() => $import('blocked', 'Unzulaessig'));
    $deny(fn() => $import('blocked', 'Unzulaessig', sent: true, label: 'archive'));
    $check(!$message('blocked'), 'Kein Import bei ' . $change);
    $db->rollBack();
}
$deny(fn() => $import('invalid', 'Label', label: 'other'));
$check($import('incoming', 'Abholung') && $import('outgoing', 'Versand', sent: true), 'Kundenmail ohne Label');
$check(count($mail->tasks()) === 1 && count($mail->history(3)) === 2, 'Nur Eingang braucht Antwort');
$check($message('incoming')['link_source'] === 'contact' && $message('outgoing')['link_source'] === 'contact',
    'Kundenzuordnung ohne Beleg');
$check($mail->tasks()[0]['canLink'] && !$mail->tasks()[0]['job'], 'Beleg ergaenzbar');
$link = ['address' => 3, 'id' => (int)$message('incoming')['id'], 'job' => 'angebot:8'];
$deny(fn() => $mail->assign(['job' => ''] + $link));
$deny(fn() => $mail->assign(['job' => 'angebot:9'] + $link));
$deny(fn() => $mail->assign(['address' => 4, 'job' => 'angebot:10'] + $link));
$deny(fn() => $mail->assign(['id' => (int)$message('outgoing')['id']] + $link));
$mail->assign($link);
$check(!$mail->tasks()[0]['canLink'] && $mail->tasks()[0]['job'] === 'angebot:8', 'Beleg ergaenzt');
$deny(fn() => $mail->assign(['job' => 'angebot:11'] + $link));
$import('reply-linked', 'Antwort', 'incoming', true);
$check(!$mail->tasks() && $message('reply-linked')['job'] === 'angebot:8', 'Ergaenzter Beleg im Thread');
$import('known', 'Frage', label: 'archive');
$check($mail->tasks()[0]['canLink'] && !$message('known')['archive_only'], 'Bekannter Kunde ignoriert Archivlabel');
$import('more', 'Nachfrage', 'known');
$check(array_column($mail->tasks(), 'canLink') === [false, false], 'Keine Aenderung im laufenden Thread');
$deny(fn() => $mail->assign(['id' => (int)$message('known')['id']] + $link));
$import('done', 'Bereits erledigt');
$done = ['id' => (int)$message('done')['id'], 'address' => 3];
$mail->answer($done);
$deny(fn() => $mail->assign($done + $link));

$db->exec('DELETE FROM kommunikation_mail');
$unknown = 'neu@example.org';
$deny(fn() => MailImport::requireEligible($db, 7, $unknown, ''));
$deny(fn() => $import('no-label', 'AN-071', peer: $unknown));
$deny(fn() => $import('no-label', 'AN-071', sent: true, peer: $unknown));
$db->exec("UPDATE userrights SET permission = 0 WHERE action = 'mail'");
$deny(fn() => $import('blocked', 'Unzulaessig', peer: $unknown, label: 'archive'));
$deny(fn() => $import('blocked', 'Unzulaessig', peer: $unknown, label: 'open', local: true));
$db->exec('UPDATE userrights SET permission = 1');
$deny(fn() => $import('blocked', 'Kunde', label: 'archive', local: true));
$deny(fn() => $import('blocked', 'Ohne Label', peer: $unknown, local: true));
$deny(fn() => $import('blocked', 'Falsches Label', peer: $unknown, label: 'other', local: true));
$deny(fn() => $import('blocked', 'Ausgang', sent: true, peer: $unknown, label: 'open', local: true));
$check(!$message('blocked'), 'Kein Eintrag bei abgelehnter lokaler Markierung');
$db->beginTransaction();
$footer = "Hallo\r\n-- \r\nMusterweg 17\r\n01234 Musterstadt\r\nTel.: +49 30 23125 001";
foreach (['known' => 'nora@example.org', 'proposed' => $unknown] as $id => $peer) {
    $raw = $header($id, 'Signatur', peer: $peer);
    $store = static fn(string $text) => MailImport::store(
        $db, 7, 'office@example.org', 'in', $raw . $text, '2026-12-30 11:00:00', 'archive'
    );
    $check($store($footer) && !$store('Geaendert'), 'Signatur bleibt bei erneutem Abruf unveraendert');
}
$check($message('known')['signature_fields'] === null, 'Kein Signaturvorschlag fuer freigegebene Kunden');
$check(json_decode($message('proposed')['signature_fields'], true)['plz'] === '01234', 'Serverlabel mit Signatur');
$db->rollBack();
MailImport::requireEligible($db, 7, $unknown, 'archive');
$check($import('archived', 'AN-071', peer: $unknown, label: 'archive')
    && !$import('archived', 'AN-071', peer: $unknown, label: 'open'), 'Archivlabel bei Duplikat erhalten');
$check($import('open', 'Anfrage', peer: $unknown, label: 'open'), 'Markierte Anfrage');
$check($import('sent', 'Ausgang', sent: true, peer: $unknown, label: 'open'), 'Markierter Ausgang');
$check(!$import('archived', 'Anfrage', peer: $unknown, label: 'open', local: true)
    && !$db->fetchValue("SELECT COUNT(*) FROM kommunikation_mail WHERE local_label <> ''"),
    'Serverlabels bleiben bei Wiederholung ohne lokale Markierung');
$check(array_column($mail->tasks(), 'archive') === [false, false, true]
    && array_column($mail->tasks(), 'address') === [0, 0, 0] && !$mail->history(3), 'Nur Zuordnen trotz Beleg');
$archive = ['id' => (int)$message('archived')['id'], 'address' => 3];
$check($import('local', 'Anfrage', peer: $unknown, label: 'open', local: true)
    && !$import('local', 'Anfrage', peer: $unknown, label: 'open', local: true)
    && !$import('local', 'Anfrage', peer: $unknown, label: 'archive', local: true)
    && $message('local')['local_label'] === 'open' && !$message('local')['archive_only'],
    'Erste lokale Markierung bleibt bei Wiederholung erhalten');
$check($import('local-sent', 'Ausgang', sent: true, peer: $unknown, label: 'archive', local: true)
    && !$import('local-sent', 'Ausgang', sent: true, peer: $unknown, label: 'open')
    && $message('local-sent')['local_label'] === 'archive' && $message('local-sent')['archive_only'],
    'Lokales Archivlabel bleibt bei IMAP-Import erhalten');
$deny(fn() => $mail->assign($archive));
$db->exec("UPDATE adresse SET email = 'neu@example.org' WHERE id = 3");
$deny(fn() => $mail->assign($archive));
$db->perform('UPDATE kommunikation_consent SET contact_hash = :hash WHERE address_id = 3', [
    'hash' => hash('sha256', $unknown),
]);
$localHeader = $header('local', 'Anfrage', peer: $unknown);
$localInput = ['id' => (int)$message('local')['id'], 'address' => 3];
$localTask = 'mail:' . $localInput['id'];
$db->exec("UPDATE adresse SET kundennummer = '  ' WHERE id = 3");
$check(!$inbox($localHeader), 'Lokale Mail trotz Freigabe ohne Kundennummer verborgen');
$check(!in_array($localTask, array_column($mail->tasks(), 'id'), true), 'Keine Zuordnung ohne Kundennummer');
$deny(fn() => $mail->assign($localInput));
$check(!$message('local')['address_id'], 'Abgelehnte Zuordnung aendert die Mail nicht');
$db->exec("UPDATE adresse SET kundennummer = 'K123' WHERE id = 3");
$check(($inbox($localHeader)[0]['task'] ?? '') === $localTask
    && in_array($localTask, array_column($mail->tasks(), 'id'), true), 'Zuordnung mit Kundennummer wieder sichtbar');
$db->exec("UPDATE kommunikation_mail SET signature_fields = '{}' WHERE message_id = '<archived@example.org>'");
$mail->assign($archive);
$check($message('archived')['signature_fields'] === null, 'Vorschlag nach manueller Zuordnung entfernt');
$deny(fn() => $mail->answer($archive));
$check(!$message('archived')['answered_at'] && $mail->history(3)[0]['title'] === 'E-Mail · Archiviert',
    'Archiv ohne kuenstliche Antwort');
foreach (['open', 'sent', 'local', 'local-sent'] as $id) {
    $mail->assign(['id' => (int)$message($id)['id'], 'address' => 3]);
}
$check($message('local')['address_id'] === 3, 'Manuelle Zuordnung nach Wiederherstellung der Kundennummer');
$check($message('local')['local_label'] === 'open' && $message('local-sent')['local_label'] === 'archive'
    && count($mail->tasks()) === 2, 'Lokale Markierungen bleiben nach Zuordnung erhalten');
$mail->answer(['id' => (int)$message('local')['id'], 'address' => 3]);
$check(count($mail->tasks()) === 1 && $mail->tasks()[0]['type'] === 'reply'
    && $mail->tasks()[0]['id'] === 'mail:' . $message('open')['id'] && count($mail->history(3)) === 5,
    'Nur markierter offener Eingang erzeugt Antwortaufgabe');
echo "Mail-DB: $count Tests bestanden.\n";
