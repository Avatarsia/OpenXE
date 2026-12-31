<?php

declare(strict_types=1);

use Xentral\Components\Database\Database;
use Xentral\Core\LegacyConfig\ConfigLoader;
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\Calls;
use Xentral\Modules\Kommunikation\Crm;
use Xentral\Modules\Kommunikation\MailImport;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
if ($argc !== 2 || !in_array($argv[1], ['prepare', 'call'], true)) {
    fwrite(STDERR, "Aufruf: php tests/Kommunikation/BrowserFixtures.php prepare|call\n");
    exit(2);
}

const KZ_DIR = '/tmp/kztest';
const KZ_ENV = KZ_DIR . '/.env';

function readBrowserEnv(bool $prepare): array
{
    if ($prepare && !file_exists(KZ_DIR)) {
        mkdir(KZ_DIR, 0700);
    }
    if (!is_dir(KZ_DIR) || is_link(KZ_DIR) || !is_writable(KZ_DIR) || (fileperms(KZ_DIR) & 0022)
        || (function_exists('posix_geteuid') && fileowner(KZ_DIR) !== posix_geteuid())) {
        throw new RuntimeException('Unsicheres Testverzeichnis.');
    }
    if ($prepare && !file_exists(KZ_ENV) && !is_link(KZ_ENV)) {
        return [];
    }
    if (!is_file(KZ_ENV) || is_link(KZ_ENV) || (fileperms(KZ_ENV) & 0777) !== 0600) {
        throw new RuntimeException('Testkonfiguration fehlt oder ist ungeschuetzt.');
    }
    $env = @parse_ini_file(KZ_ENV, false, INI_SCANNER_RAW);
    foreach (['KZ_TEST_SESSION' => 32, 'KZ_TEST_READER' => 32, 'KZ_DEVICE' => 32, 'KZ_SECRET' => 64] as $key => $length) {
        if (!preg_match('/^[0-9a-f]{' . $length . '}$/D', $env[$key] ?? '')) {
            throw new RuntimeException('Ungueltige Testkonfiguration.');
        }
    }
    unset($env['KZ_TEST_CALL']);
    if (count($env) !== 4) {
        throw new RuntimeException('Fremde Testkonfiguration.');
    }
    return $env;
}

function writeBrowserEnv(array $env): void
{
    $content = '';
    foreach ($env as $key => $value) {
        $content .= "$key=$value\n";
    }
    $tmp = tempnam(KZ_DIR, '.env-');
    if ($tmp === false) {
        throw new RuntimeException('Temporaere Datei fehlt.');
    }
    try {
        if (dirname($tmp) !== KZ_DIR || !chmod($tmp, 0600)
            || file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, KZ_ENV)) {
            throw new RuntimeException('Testkonfiguration nicht gespeichert.');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
}

function prepareBrowser(Database $db, Calls $calls, array $previous): array
{
    seedKommunikation($db);
    $stub = new class {
        public function GetID(): int { return 710; }
        public function GetType(): string { return 'benutzer'; }
        public function Firmendaten(string $field): bool { return false; }
        public function RechteVorhanden(string $module, string $action): bool { return true; }
    };
    $access = new Access($db, (object)['User' => $stub, 'erp' => $stub]);
    $access->consent(720, [
        'version' => $access->permissions(720)['version'], 'phone' => true, 'mail' => true, 'wa' => true,
    ]);

    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $draft = bin2hex('kz-browser-phone');
    $message = '<kz-browser-zuordnung@example.org>';
    $archive = '<kz-browser-archiv@example.org>';
    $db->beginTransaction();
    try {
        // Only replace rows identifiable by our draft, Message-ID or previous credentials.
        $db->perform(
            'DELETE c, d, w, p FROM kommunikation_crm c
             LEFT JOIN dokumente d ON d.id = c.note_id AND d.adresse_to = 720 AND d.adresse_from = 710
             LEFT JOIN wiedervorlage w ON w.id = c.due_id AND w.adresse = 720 AND w.bearbeiter = 710
             LEFT JOIN wiedervorlage_protokoll p ON p.wiedervorlageid = w.id
             WHERE c.user_id = 710 AND c.address_id = 720 AND c.draft = :draft',
            ['draft' => $draft]
        );
        $db->perform(
            "DELETE FROM kommunikation_mail WHERE user_id = 710 AND mailbox = 'office@example.org'
             AND message_id IN (:messages) AND peer = 'nora@example.org' AND direction = 'in'",
            ['messages' => [$message, $archive]]
        );
        $db->perform(
            "DELETE FROM kommunikation_mail WHERE user_id = 710 AND mailbox = 'office@example.org'
             AND message_id IN (:messages)",
            ['messages' => array_map(static fn(int $id) => "<r03-$id@example.org>", range(1, 31))]
        );
        $raw = "Message-ID: $message\r\nFrom: Nora Test <nora@example.org>\r\nTo: office@example.org\r\n"
            . "Subject: Testfall Zuordnung\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nWann kann ich abholen?";
        if (!MailImport::store($db, 710, 'office@example.org', 'in', $raw, $now->format('Y-m-d H:i:s'))) {
            throw new RuntimeException('Testmail fehlt.');
        }
        // Simulate an unknown sender whose address is added after the tagged import.
        $db->exec("UPDATE adresse SET email = '' WHERE id = 720 AND email = 'nora@example.org'");
        $raw = "Message-ID: $archive\r\nFrom: nora@example.org\r\nTo: office@example.org\r\n"
            . "Subject: Testfall Archivetikett\r\n\r\nNur zur Ablage";
        MailImport::store($db, 710, 'office@example.org', 'in', $raw, $now->format('Y-m-d H:i:s'), 'archive');
        $db->exec("UPDATE adresse SET email = 'nora@example.org' WHERE id = 720");

        // CRM requires a future appointment. Backdate only this new reminder and its note.
        $future = $now->modify('+1 day')->setTime(12, 0);
        $saved = (new Crm($db, $access))->save([
            'address' => 720, 'job' => '', 'channel' => 'phone', 'call' => 0, 'key' => $draft,
            'text' => 'Testfall Telefon', 'owner' => 710, 'due' => $future->format('Y-m-d H:i'),
        ]);
        $db->perform(
            'UPDATE wiedervorlage w JOIN kommunikation_crm c ON c.note_id = :note AND c.due_id = w.id
             SET w.datum_erinnerung = DATE(:at), w.zeit_erinnerung = TIME(:at), w.erinnerung = :at,
               c.protected_title = REPLACE(c.protected_title, :future, :today)
             WHERE w.id = :due AND w.adresse = 720 AND w.bearbeiter = 710',
            $saved + ['at' => $now->format('Y-m-d 00:00:00'), 'future' => $future->format('d.m.Y H:i'),
                'today' => $now->format('d.m.Y 00:00')]
        );

        if ($previous) {
            $db->perform(
                'DELETE FROM kommunikation_call_device WHERE device = :device AND user_id = 710 AND employee_id = 710',
                ['device' => $previous['KZ_DEVICE']]
            );
        }
        $device = $calls->provision(710);
        $env = [];
        foreach ([710 => 'KZ_TEST_SESSION', 711 => 'KZ_TEST_READER'] as $user => $key) {
            if ($previous) {
                $db->perform('DELETE FROM useronline WHERE user_id = :user AND sessionid = :session',
                    ['user' => $user, 'session' => $previous[$key]]);
            }
            $env[$key] = bin2hex(random_bytes(16));
            $db->perform(
                "INSERT INTO useronline (user_id, sessionid, ip, login, time)
                 VALUES (:user, :session, '127.0.0.1', 1, NOW())",
                ['user' => $user, 'session' => $env[$key]]
            );
        }
        $db->commit();
        return $env + ['KZ_DEVICE' => $device['device'], 'KZ_SECRET' => $device['secret']];
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function browserCall(Database $db, Calls $calls, array $env): int
{
    $device = $env['KZ_DEVICE'];
    if (!$db->fetchValue(
        "SELECT 1 FROM kommunikation_call_device WHERE device = :device AND user_id = 710 AND employee_id = 710
         AND EXISTS (SELECT 1 FROM adresse WHERE id = 720 AND name = 'Nora Test' AND mobil = '+493023125000'
                     AND geloescht = 0)",
        compact('device')
    )) {
        throw new RuntimeException('Testgeraet fehlt.');
    }
    $event = bin2hex(random_bytes(16));
    $key = hex2bin($env['KZ_SECRET']);
    $caller = hash_hmac('sha256', "caller\n$event\n+493023125000", $key);
    $body = json_encode(['event' => $event, 'caller' => $caller, 'at' => time()], JSON_THROW_ON_ERROR);
    $calls->receive($device, hash_hmac('sha256', "openxe-call-v1\n$device\n$body", $key), $body);
    $id = (int)$db->fetchValue(
        'SELECT id FROM kommunikation_call WHERE device = :device AND event_id = :event AND address_id = 720',
        compact('device', 'event')
    );
    if ($id < 1) {
        throw new RuntimeException('Testanruf fehlt.');
    }
    return $id;
}

ini_set('zend.exception_ignore_args', '1');
try {
    require __DIR__ . '/Fixtures.php';
    $registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
    $config = ConfigLoader::load();
    if ($config->WFdbname !== 'openxe_kz_test'
        || !in_array($config->WFdbhost, ['db', 'localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('Nur lokale Testkonfiguration erlaubt.');
    }
    $db = $registry->get('Database');
    if ($db->fetchValue('SELECT DATABASE()') !== 'openxe_kz_test') {
        throw new RuntimeException('Nur mit openxe_kz_test erlaubt.');
    }
    umask(0077);
    $prepare = $argv[1] === 'prepare';
    $env = readBrowserEnv($prepare);
    $calls = new Calls($db, new Access($db, null));
    if ($prepare) {
        $env = prepareBrowser($db, $calls, $env);
    } else {
        $env['KZ_TEST_CALL'] = browserCall($db, $calls, $env);
    }
    writeBrowserEnv($env);
    echo "Browser-Fixtures OK\n";
} catch (Throwable $e) {
    // Database exceptions may include bound values. Never print messages or traces.
    fwrite(STDERR, 'Browser-Fixtures fehlgeschlagen: ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
