<?php

declare(strict_types=1);

// Als www-data im Testcontainer starten. Web-PHP vertraut nur fuer den Test cert.pem.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
ini_set('zend.exception_ignore_args', '1');
$registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
if ($registry->get('Database')->fetchValue('SELECT DATABASE()') !== 'openxe_kz_test') {
    throw new RuntimeException('Nur openxe_kz_test erlaubt.');
}

const POSTFACH = '/tmp/kz-postfach';

function cleanPostfach(): void
{
    foreach (['ready', 'stop', '710/.env', 'key.pem', 'cert.pem', 'openssl.cnf'] as $name) {
        $file = POSTFACH . "/$name";
        if ((is_link($file) || file_exists($file)) && !unlink($file)) {
            throw new RuntimeException('Testdateien nicht entfernbar.');
        }
    }
}

function preparePostfach(string $dir): string
{
    $file = "$dir/openssl.cnf";
    file_put_contents($file, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\n");
    $options = ['config' => $file, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
    $key = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
    $cert = openssl_csr_sign($csr, null, $key, 1, $options + ['x509_extensions' => 'ext']);
    $password = bin2hex(random_bytes(24));
    $settings = "KZ_MAIL_HOST=127.0.0.1\nKZ_MAIL_OWNER=710\nKZ_MAIL_MODE=openxe\nKZ_MAIL_MAILBOX=office@example.org\n"
        . "KZ_MAIL_INBOX=INBOX\nKZ_MAIL_SENT=\"Sent Items\"\nKZ_MAIL_SINCE=2026-12-01\n"
        . "KZ_MAIL_LOGIN=office@example.org\nKZ_MAIL_PASSWORD=$password\n";
    if (!openssl_pkey_export_to_file($key, "$dir/key.pem", null, $options)
        || !openssl_x509_export_to_file($cert, "$dir/cert.pem")
        || file_put_contents("$dir/710/.env", $settings) !== strlen($settings)) {
        throw new RuntimeException('Testkonfiguration fehlgeschlagen.');
    }

    return $password;
}

function postfachMessages(bool $sent): array
{
    $messages = [];
    foreach ($sent ? [31] : range(1, 30) as $uid) {
        $peer = $uid === 28 ? 'nora@example.org' : "interessent$uid@example.org";
        $addresses = $sent ? "From: office@example.org\r\nTo: $peer" : "From: $peer\r\nTo: office@example.org";
        $cc = $uid === 27 ? "Cc: kopie@example.org\r\n" : '';
        $subject = "Anfrage $uid" . ($uid === 26 ? ' <img src=x onerror=alert(1)>' : '');
        $date = sprintf('29-Dec-2026 10:%02d:00 +0000', $uid);
        $header = "Message-ID: <r03-$uid@example.org>\r\n$addresses\r\n$cc"
            . "Subject: $subject\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
        $messages[$uid] = compact('peer', 'subject', 'date', 'header');
    }

    return $messages;
}

function postfachSession($socket, string $password, int $until): int
{
    $login = false;
    $messages = [];
    stream_set_timeout($socket, 2);
    fwrite($socket, "* OK loopback IMAP4rev1\r\n");
    while (time() < $until && !file_exists(POSTFACH . '/stop') && ($line = fgets($socket, 4096)) !== false) {
        if (!preg_match('/^([a-zA-Z0-9]+) (.+)\r\n$/D', $line, $match)) {
            return 1;
        }
        [, $tag, $command] = $match;
        $reply = '';
        $status = 'OK done';
        if ($command === 'LOGOUT') {
            fwrite($socket, "* BYE done\r\n$tag OK done\r\n");
            return 0;
        }
        if (!$login && hash_equals("LOGIN \"office@example.org\" \"$password\"", $command)) {
            $login = true;
        } elseif ($login && preg_match('/^EXAMINE "(INBOX|Sent Items)"$/D', $command, $folder)) {
            $sent = $folder[1] === 'Sent Items';
            $messages = postfachMessages($sent);
            $reply = '* ' . count($messages) . " EXISTS\r\n* OK [UIDVALIDITY 72] stable\r\n";
            $status = 'OK [READ-ONLY] completed';
        } elseif ($messages && str_starts_with($command, 'UID SEARCH ')) {
            // Laminas sendet nicht-ASCII-Suchbegriffe als zwei synchronisierende Literale.
            for ($i = 0; $i < 2 && preg_match('/\{(\d{1,3})\}$/D', $command, $literal); ++$i) {
                fwrite($socket, "+ continue\r\n");
                $value = stream_get_contents($socket, (int)$literal[1]);
                $tail = fgets($socket, 4096);
                if ($tail === false || strlen($value) !== (int)$literal[1]) {
                    return 1;
                }
                $command = substr($command, 0, -strlen($literal[0])) . '"' . addslashes($value) . '"' . rtrim($tail);
            }
            $field = $sent ? 'TO' : 'FROM';
            $pattern = '/^UID SEARCH (?:CHARSET UTF-8 )?UNDELETED UNDRAFT SINCE 01-Dec-2026'
                . '(?: UID (\d+):(\d+|\*))?(?: OR ' . $field . ' "(.*)" SUBJECT "\3")?$/D';
            if (!preg_match($pattern, $command, $search)) {
                fwrite($socket, "$tag BAD search\r\n");
                return 1;
            }
            $first = empty($search[1]) ? 1 : (int)$search[1];
            $last = is_numeric($search[2] ?? '') ? (int)$search[2] : array_key_last($messages);
            $query = stripslashes($search[3] ?? '');
            $reply = '* SEARCH';
            foreach ($messages as $uid => $mail) {
                if ($uid >= min($first, $last) && $uid <= max($first, $last)
                    && (stripos($mail['subject'], $query) !== false || stripos($mail['peer'], $query) !== false)) {
                    $reply .= " $uid";
                }
            }
            $reply .= "\r\n";
        } elseif ($messages && preg_match(
            '/^UID FETCH (\d+(?:,\d+)*) \(UID FLAGS (INTERNALDATE )?BODY\.PEEK\[(HEADER)?\]<0\.65536>\)$/D',
            $command, $fetch
        )) {
            foreach (array_intersect_key($messages, array_flip(explode(',', $fetch[1]))) as $uid => $mail) {
                $seq = $sent ? 1 : $uid;
                $section = $fetch[3] ?? '';
                $raw = $mail['header'] . ($section === '' ? "Nachricht $uid\r\n" : '');
                if ($section === '' && in_array($uid, [22, 29, 31], true)) {
                    $raw .= "-- \r\nNora Beispiel\r\nMusterweg 17\r\n01234 Musterstadt\r\n"
                        . "Tel.: +49 30 23125 001\r\nMobil: 0152 28817386\r\n";
                }
                $date = empty($fetch[2]) ? '' : ' INTERNALDATE "' . $mail['date'] . '"';
                $reply .= "* $seq FETCH (UID $uid FLAGS ()$date BODY[$section]<0> {" . strlen($raw) . "}\r\n$raw)\r\n";
            }
        } else {
            fwrite($socket, "$tag BAD unsupported\r\n");
            return 1;
        }
        fwrite($socket, $reply . "$tag $status\r\n");
    }

    return 0;
}

umask(0077);
foreach ([POSTFACH, POSTFACH . '/710'] as $dir) {
    if ((!is_dir($dir) && !mkdir($dir, 0700)) || is_link($dir) || !is_writable($dir)
        || (fileperms($dir) & 0077) || (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) {
        throw new RuntimeException('Unsicheres Testverzeichnis.');
    }
}
$context = stream_context_create(['ssl' => [
    'local_cert' => POSTFACH . '/cert.pem', 'local_pk' => POSTFACH . '/key.pem', 'verify_peer' => false,
]]);
// Erst binden, damit ein zweiter Start keine laufende Sitzung zuruecksetzt.
$server = stream_socket_server('tls://127.0.0.1:993', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (!$server) {
    throw new RuntimeException('Loopback-Port 993 nicht verfuegbar.');
}
$connections = $errors = 0;
try {
    cleanPostfach();
    $password = preparePostfach(POSTFACH);
    $until = time() + 300;
    if (!touch(POSTFACH . '/ready')) {
        throw new RuntimeException('Startsignal fehlgeschlagen.');
    }
    echo "Postfach bereit.\n";
    while (time() < $until && !file_exists(POSTFACH . '/stop')) {
        $socket = @stream_socket_accept($server, 1);
        if ($socket) {
            ++$connections;
            $errors += postfachSession($socket, $password, $until);
            fclose($socket);
        }
    }
} finally {
    cleanPostfach();
    fclose($server);
}
echo "Verbindungen: $connections, abgelehnte Befehle: $errors\n";
exit((int)($errors > 0));
