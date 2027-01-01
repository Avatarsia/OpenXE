<?php

declare(strict_types=1);

use Laminas\Mail\Protocol\Imap;
use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\MailImap;

// Nach Integration.php ausfuehren. --protocol prueft nur TLS und Laminas, ohne Datenbank.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
ini_set('zend.exception_ignore_args', '1');
$root = dirname(__DIR__, 2);

function expectImap(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("IMAP-Test fehlgeschlagen: $test");
    }
}

// Kleiner Client fuer den separaten Protokolltest. Das Ziel ist immer Loopback.
if (($argv[1] ?? '') === '--probe') {
    require $root . '/vendor/autoload.php';
    $env = parse_ini_file($argv[2], false, INI_SCANNER_RAW);
    $config = MailImap::configuration($env);
    $pass = (int)$argv[3];
    $client = new Imap('127.0.0.1', 993, 'ssl');
    expectImap((bool)$client->login($env['KZ_MAIL_LOGIN'], $env['KZ_MAIL_PASSWORD']), 'LOGIN');
    foreach (['INBOX' => 17, 'Sent Items' => 24] as $folder => $uid) {
        expectImap(!empty($client->examine($folder)['uidvalidity']), 'UIDVALIDITY');
        [$last, $expected] = match ($pass) {
            1 => [0, [$uid]],
            2 => [$uid, []],
            4 => [$uid, [$uid + 1]],
            5 => [$uid + 1, []],
        };
        $messages = iterator_to_array(MailImap::batch(
            $client, $last, $config['since'], serverLabels: $config['mode'] === 'server'
        ));
        expectImap(array_keys($messages) === $expected && array_filter(array_column($messages, 1)) === [],
            "UID und Etiketten in Lauf $pass");
    }
    $client->logout();
    exit;
}

function imapCertificate(string $dir): void
{
    $file = "$dir/openssl.cnf";
    file_put_contents($file, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\n");
    $options = ['config' => $file, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
    $key = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
    $cert = openssl_csr_sign($csr, null, $key, 1, $options + ['x509_extensions' => 'ext']);
    expectImap(openssl_pkey_export_to_file($key, "$dir/key.pem", null, $options)
        && openssl_x509_export_to_file($cert, "$dir/cert.pem"), 'Testzertifikat');
}

function imapExchange($socket, string $command, string $reply = ''): void
{
    $line = fgets($socket, 1024);
    expectImap(is_string($line) && preg_match('/^([A-Za-z0-9]+) (.+)\r\n$/D', $line, $match)
        && hash_equals($command, $match[2]), str_starts_with($command, 'LOGIN ') ? 'LOGIN' : $command);
    fwrite($socket, $reply . $match[1] . " OK done\r\n");
}

function serveImap($server, string $envFile, string $run, int $validity, int $pass, bool $protocol): void
{
    $socket = @stream_socket_accept($server, 10);
    expectImap((bool)$socket, 'TLS-Verbindung');
    try {
        stream_set_timeout($socket, 8);
        $env = parse_ini_file($envFile, false, INI_SCANNER_RAW);
        fwrite($socket, "* OK loopback IMAP4rev1\r\n");
        imapExchange($socket, sprintf('LOGIN "%s" "%s"', $env['KZ_MAIL_LOGIN'], $env['KZ_MAIL_PASSWORD']));
        foreach (['INBOX' => 17, 'Sent Items' => 24] as $folder => $known) {
            $in = $folder === 'INBOX';
            // Lauf 0 ist die separate Labeldiagnose. Auch Header-FETCH ist hier verboten.
            if ($pass === 0) {
                imapExchange($socket, "EXAMINE \"$folder\"", "* 3 EXISTS\r\n* OK [UIDVALIDITY $validity] stable\r\n");
                $search = 'UID SEARCH UNDELETED UNDRAFT SINCE 01-Dec-2026 KEYWORD';
                imapExchange($socket, "$search OpenXE", $in ? "* SEARCH 17 18\r\n" : "* SEARCH\r\n");
                imapExchange($socket, "$search OpenXE-Offen", $in ? "* SEARCH 19\r\n" : "* SEARCH 23 24 25\r\n");
                continue;
            }
            $messages = [$known => $in
                ? "Message-ID: <in-$run@example.org>\r\nFrom: nora@example.org\r\nTo: office@example.org\r\nSubject: AN-071"
                : "Message-ID: <out-$run@example.org>\r\nFrom: office@example.org\r\nTo: nora@example.org\r\n"
                    . "In-Reply-To: <in-$run@example.org>\r\nSubject: Antwort"];
            if (!$protocol) {
                foreach ($in ? [18, 19, 20, 21, 22] : [25] as $uid) {
                    $peer = "unknown-$uid@example.org";
                    $addresses = $in ? "From: $peer\r\nTo: office@example.org" : "From: office@example.org\r\nTo: $peer";
                    $messages[$uid] = "Message-ID: <unknown-$uid-$run@example.org>\r\n$addresses\r\nSubject: Anfrage"
                        . "\r\nKeywords: OpenXE\r\nX-Label: OpenXE-Offen";
                }
            }
            $labels = !$protocol && $in && $pass > 1 ? [18 => 'OpenXE', 19 => 'OpenXE-Offen'] : [];
            if ($in && !$protocol && $pass === 2) {
                $labels += [20 => 'OpenXE', 21 => 'OpenXE', 22 => 'OpenXE'];
            }
            // Ab Lauf 4 gilt openxe mit demselben Cursor. Auch markierte Unbekannte bleiben ohne Body.
            $previous = array_key_last($messages);
            if ($pass >= 4) {
                $messages[$previous + 1] = str_replace($run, "openxe-$run", $messages[$known]);
                $labels = [$previous + 1 => 'OpenXE-Offen'];
                if (!$protocol) {
                    $messages[$previous + 2] = str_replace($run, "draft-$run", $messages[$known]);
                    $messages[$previous + 3] = str_replace($run, "deleted-$run", $messages[$known]);
                    $messages[$previous + 4] = str_replace($run, "openxe-$run", $messages[$previous]);
                    $labels[$previous + 4] = $in ? 'OpenXE' : 'OpenXE-Offen';
                }
            }
            $last = array_key_last($messages);
            $start = match ($pass) {
                1 => 1,
                4 => $previous + 1,
                default => $last + 1,
            };
            $search = 'UID SEARCH UNDELETED UNDRAFT SINCE 01-Dec-2026 UID';
            imapExchange($socket, "EXAMINE \"$folder\"",
                '* ' . count($messages) . " EXISTS\r\n* OK [UIDVALIDITY $validity] stable\r\n");
            // Ein umgekehrter UID-Bereich liefert auch beim Folgelauf die hoechste UID.
            $new = array_filter(array_keys($messages), fn($uid) => $uid >= $start);
            $hits = $new ? implode(' ', $new) : $last;
            imapExchange($socket, "$search $start:*", "* SEARCH $hits\r\n");
            if ($pass === 2 || $pass === 3) {
                imapExchange($socket, "$search 1:$last OR KEYWORD OpenXE KEYWORD OpenXE-Offen",
                    '* SEARCH' . ($labels ? ' ' . implode(' ', array_keys($labels)) : '') . "\r\n");
            }
            // Im dritten Lauf bleiben nur die bereits verarbeiteten Labels, kein FETCH mehr erlaubt.
            $fetch = $pass === 2 ? array_keys($labels) : $new;
            foreach ($fetch as $uid) {
                $seq = $uid - $known + 1;
                $flags = '\\Seen' . (isset($labels[$uid]) ? ' ' . $labels[$uid] : '');
                $header = $messages[$uid] . "\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
                imapExchange($socket, "UID FETCH $uid (UID FLAGS BODY.PEEK[HEADER]<0.65536>)",
                    "* $seq FETCH (UID $uid FLAGS ($flags) BODY[HEADER]<0> {" . strlen($header) . "}\r\n$header)\r\n");
                if ($protocol || ($pass === 1 && $uid !== $known) || ($pass === 4 && $uid === $previous + 4)) {
                    continue;
                }
                $raw = $header . "Test $folder\r\n";
                $time = $in ? '09:00:00' : '09:15:00';
                // Zwischen Header und Body wird die Mail zum Entwurf, geloescht oder das Label entfernt.
                $flags = match ($uid) {
                    20, $previous + 2 => "$flags \\Draft",
                    21, $previous + 3 => "$flags \\Deleted",
                    22 => '\\Seen',
                    default => $flags,
                };
                imapExchange($socket, "UID FETCH $uid (UID FLAGS INTERNALDATE BODY.PEEK[]<0.65536>)",
                    "* $seq FETCH (UID $uid FLAGS ($flags) INTERNALDATE \"29-Dec-2026 $time +0000\" BODY[]<0> {"
                    . strlen($raw) . "}\r\n$raw)\r\n");
            }
        }
        imapExchange($socket, 'LOGOUT', "* BYE done\r\n");
    } finally {
        fclose($socket);
    }
}

function runImap(array $command, ?callable $serve = null): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expectImap(is_resource($process), 'PHP CLI');
    try {
        if ($serve) {
            $serve();
        }
        $output = trim(stream_get_contents($pipes[1]));
        $error = trim(stream_get_contents($pipes[2]));
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
    }
    expectImap($status === 0 && $error === '', "CLI Exit $status");

    return $output;
}

$protocol = ($argv[1] ?? '') === '--protocol';
expectImap($argc === 1 || ($argc === 2 && $protocol), 'Aufruf');
if (!$protocol) {
    $registry = require $root . '/classes/bootstrap.php';
    $db = $registry->get('Database');
    expectImap($db->fetchValue('SELECT DATABASE()') === 'openxe_kz_test', 'Nur openxe_kz_test erlaubt');
    expectImap((new Access($db, null))->allowed('mail', 720), 'Mailfreigabe 720 nach Integration.php');
}

$run = bin2hex(random_bytes(12));
$validity = random_int(1, 2147483647);
$dir = sys_get_temp_dir() . "/kz-imap-$run";
expectImap(mkdir($dir, 0700), 'Temporaeres Verzeichnis');
$envFile = "$dir/.env";
try {
    imapCertificate($dir);
    $settings = "KZ_MAIL_HOST=127.0.0.1\nKZ_MAIL_OWNER=710\nKZ_MAIL_MAILBOX=office@example.org\n"
        . "KZ_MAIL_INBOX=INBOX\nKZ_MAIL_SENT=\"Sent Items\"\nKZ_MAIL_SINCE=2026-12-01\n"
        . "KZ_MAIL_LOGIN=office@example.org\nKZ_MAIL_PASSWORD=" . bin2hex(random_bytes(24)) . "\n";
    expectImap(file_put_contents($envFile, $settings) === strlen($settings) && chmod($envFile, 0600), '.env');
    $cli = [PHP_BINARY, '-d', "openssl.cafile=\"$dir/cert.pem\""];
    $mail = "$root/tools/kommunikation/mail.php";
    if (!$protocol) {
        $check = runImap([...$cli, $mail, 'check', $envFile]);
        expectImap(str_contains($check, 'Kein IMAP-Zugriff'), 'check');
    }
    $context = stream_context_create(['ssl' => [
        'local_cert' => "$dir/cert.pem", 'local_pk' => "$dir/key.pem", 'verify_peer' => false,
    ]]);
    $server = stream_socket_server('tls://127.0.0.1:993', $errno, $errstr,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    expectImap((bool)$server, 'Loopback-Port 993');
    if (!$protocol) {
        $mailState = static fn() => [
            $db->fetchAll('SELECT * FROM kommunikation_mail ORDER BY id'),
            $db->fetchAll('SELECT * FROM kommunikation_mail_cursor ORDER BY folder_hash'),
            $db->fetchAll('SELECT * FROM kommunikation_mail_label ORDER BY folder_hash, message_uid'),
        ];
        $before = $mailState();
        $result = runImap([...$cli, $mail, 'labels', $envFile],
            fn() => serveImap($server, $envFile, $run, $validity, 0, false));
        expectImap(json_decode($result, true, 8, JSON_THROW_ON_ERROR)
            === ['in' => ['archive' => 2, 'open' => 1], 'out' => ['archive' => 0, 'open' => 3]],
            'labels liefert nur Trefferzahlen je Ordner und Keyword');
        expectImap($mailState() === $before, 'labels laesst Mails, Cursor und Labelstatus unveraendert');
    }
    foreach ($protocol ? [1, 2, 4, 5] : [1, 2, 3, 4, 5] as $pass) {
        if ($pass === 4) {
            $settings .= "KZ_MAIL_MODE=openxe\n";
            expectImap(file_put_contents($envFile, $settings) === strlen($settings), 'Wechsel zu openxe');
            if (!$protocol) {
                $before = $mailState();
            }
        }
        $args = $protocol ? [__FILE__, '--probe', $envFile, (string)$pass] : [$mail, 'sync', $envFile];
        $result = runImap([...$cli, ...$args], fn() => serveImap($server, $envFile, $run, $validity, $pass, $protocol));
        if (!$protocol) {
            expectImap(json_decode($result, true, 8, JSON_THROW_ON_ERROR) === [
                'imported' => in_array($pass, [1, 2, 4], true) ? 2 : 0,
                'duplicates' => 0,
                'skipped' => match ($pass) { 1 => 6, 4 => 2, default => 0 },
            ], "sync Lauf $pass");
            if ($pass >= 4) {
                $after = $mailState();
                expectImap($after[2] === $before[2], "Keine Aenderung am Labelstatus in Lauf $pass");
                $added = array_slice($after[0], count($before[0]));
                $ids = ["<in-openxe-$run@example.org>", "<out-openxe-$run@example.org>"];
                expectImap(array_column($added, 'message_id') === $ids
                    && array_column($added, 'link_source') === ['document', 'thread'],
                    "Nur freigegebene Kunden in Lauf $pass");
            }
            $marked = $db->fetchCol(
                'SELECT message_uid FROM kommunikation_mail_label WHERE folder_hash = :key ORDER BY message_uid',
                ['key' => hash('sha256', implode("\0", [
                    710, '127.0.0.1', 'office@example.org', '01-Dec-2026', 'in', 'INBOX', $validity,
                ]))]
            );
            expectImap(array_map('intval', $marked) === ($pass === 1 ? [] : [18, 19]),
                "Nur erfolgreich markierte UIDs vermerken in Lauf $pass");
            $unknown = $db->fetchAll(
                'SELECT peer, direction, address_id, link_source, archive_only, snippet FROM kommunikation_mail
                 WHERE message_id IN (:ids) ORDER BY peer',
                ['ids' => [
                    "<unknown-18-$run@example.org>", "<unknown-19-$run@example.org>", "<unknown-25-$run@example.org>",
                    "<unknown-20-$run@example.org>", "<unknown-21-$run@example.org>", "<unknown-22-$run@example.org>",
                ]]
            );
            $expected = $pass === 1 ? [] : ['unknown-18@example.org', 'unknown-19@example.org'];
            expectImap(array_column($unknown, 'peer') === $expected, "Unbekannte nur mit IMAP-Label in Lauf $pass");
            foreach ($unknown as $row) {
                expectImap($row['direction'] === 'in' && (int)$row['address_id'] === 0 && $row['link_source'] === 'review'
                    && (int)$row['archive_only'] === (int)($row['peer'] === 'unknown-18@example.org')
                    && $row['snippet'] === 'Test INBOX', "Zuordnung und Label in Lauf $pass");
            }
        }
    }
    if (!$protocol) {
        $rows = $db->fetchAll(
            "SELECT direction, occurred_at, answered_at, answer_source, link_source, snippet
             FROM kommunikation_mail WHERE user_id = 710 AND mailbox = 'office@example.org'
                AND peer = 'nora@example.org' AND address_id = 720 AND job = :job
                AND message_id IN (:incoming, :outgoing) ORDER BY occurred_at",
            ['incoming' => "<in-$run@example.org>", 'outgoing' => "<out-$run@example.org>", 'job' => 'angebot:730']
        );
        expectImap(array_column($rows, 'direction') === ['in', 'out']
            && array_column($rows, 'link_source') === ['document', 'thread']
            && array_column($rows, 'snippet') === ['Test INBOX', 'Test Sent Items'], 'Zuordnung');
        expectImap($rows[0]['occurred_at'] === '2026-12-29 10:00:00' && $rows[0]['answer_source'] === 'sent'
            && $rows[0]['answered_at'] === '2026-12-29 10:15:00', 'Zeitzone und Antwort');
    }
} finally {
    if (isset($server) && is_resource($server)) {
        fclose($server);
    }
    foreach (['.env', 'key.pem', 'cert.pem', 'openssl.cnf'] as $name) {
        if (is_file("$dir/$name")) {
            unlink("$dir/$name");
        }
    }
    rmdir($dir);
}
echo $protocol ? "IMAP: TLS-Protokoll bestanden.\n" : "IMAP: check, labels, sync, Cursor und Antwort bestanden.\n";
