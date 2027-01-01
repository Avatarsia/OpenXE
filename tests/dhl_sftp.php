<?php

// Offline: php tests/dhl_sftp.php
declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use RuntimeException;

require __DIR__ . '/../classes/Modules/DhlBilling/SftpInbox.php';

function getenv(string $name)
{
    return $GLOBALS['env'][$name] ?? false;
}

function curl_version(): array
{
    return ['protocols' => $GLOBALS['protocols']];
}

function curl_setopt_array($curl, array $options): bool
{
    if ($GLOBALS['optionError']) {
        throw new \ValueError($GLOBALS['secret']);
    }
    if (isset($options[CURLOPT_USERNAME])) {
        $GLOBALS['options'] = [];
    }
    $GLOBALS['options'] = $options + $GLOBALS['options'];

    // Validate the actual PHP options when the local cURL build supports SFTP.
    return !in_array('sftp', \curl_version()['protocols'], true) || \curl_setopt_array($curl, $options);
}

function curl_exec($curl): bool
{
    global $options, $calls, $listing, $data, $race, $abort;
    if ($GLOBALS['execError']) {
        throw new RuntimeException($GLOBALS['secret']);
    }
    $url = $options[CURLOPT_URL];
    $calls[] = $url;
    if (str_ends_with($url, '/empty.pdf')) {
        return true;
    }
    $list = $options[CURLOPT_DIRLISTONLY];
    $write = $options[CURLOPT_WRITEFUNCTION];
    foreach ($list ? [$listing] : $data as $chunk) {
        if ($write($curl, $chunk) !== strlen($chunk)) {
            return false;
        }
    }
    if (!$list && $race) {
        file_put_contents($race, 'concurrent');
    }

    return $list || !$abort;
}

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException('Fehlgeschlagen: ' . $test);
    }
    ++$GLOBALS['checks'];
}

function reject(string $test, ?string $target = null): void
{
    global $inbox, $dir, $secret;
    try {
        $inbox->pull($target ?? $dir);
    } catch (RuntimeException $error) {
        check(!str_contains((string)$error, $secret) && !glob($dir . '/.dhl-*'), $test);
        return;
    }
    throw new RuntimeException('Fehlende Ablehnung: ' . $test);
}

$inbox = new SftpInbox();
$dir = __DIR__ . '/.sftp-' . bin2hex(random_bytes(8));
$secret = bin2hex(random_bytes(16));
$checks = 0;
foreach (['cronjobs/command.php', 'www/pages/systemlog.php'] as $entry) {
    $diagnostic = file_get_contents(dirname(__DIR__) . '/' . $entry);
    check(str_contains($diagnostic, 'phpinfo(INFO_ALL & ~INFO_ENVIRONMENT & ~INFO_VARIABLES);')
        && !str_contains($diagnostic, 'phpinfo();'), 'Keine Umgebungsdaten in ' . $entry);
}
$base = 'sftp://example.invalid:2222/rechnungen';
$protocols = ['sftp'];
$calls = $env = [];
$listing = '';
$data = ["%PDF-1.7\n", "\x00\xFF"];
$race = $abort = false;
$optionError = $execError = false;
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Testordner fehlt.');
}
try {
    check($inbox->pull($dir . '/missing') === 0 && !$calls, 'Ohne URL deaktiviert');
    $config = [
        'DHL_BILLING_SFTP_URL' => $base,
        'DHL_BILLING_SFTP_USERNAME' => 'offline',
        'DHL_BILLING_SFTP_PASSWORD' => $secret,
        'DHL_BILLING_SFTP_KNOWN_HOSTS' => __FILE__,
    ];
    check(SftpInbox::isValidUrl($base), 'Gueltige SFTP-URL');
    foreach (['https://example.invalid/', 'sftp://' . $secret . '@example.invalid/', $base . '/../',
        $base . '/%2e%2e', $base . '?q=' . $secret, $base . '#x', 'sftp://example.invalid:65536/',
        $base . "\n", $base . '\\x'] as $url) {
        $env = ['DHL_BILLING_SFTP_URL' => $url] + $config;
        check(!SftpInbox::isValidUrl($url), 'Ungueltige SFTP-URL');
        reject('URL');
    }
    foreach (['USERNAME', 'PASSWORD', 'KNOWN_HOSTS'] as $name) {
        $env = ['DHL_BILLING_SFTP_' . $name => ''] + $config;
        reject('Fehlende Einstellung ' . $name);
    }
    $env = ['DHL_BILLING_SFTP_KNOWN_HOSTS' => $dir . '/' . $secret] + $config;
    reject('Fehlende known_hosts-Datei');
    $env = $config;
    $optionError = true;
    reject('cURL-Optionsfehler ohne vertrauliche Daten');
    $optionError = false;
    $execError = true;
    reject('cURL-Ausnahme ohne vertrauliche Daten');
    $execError = false;
    reject('Kein implizites Arbeitsverzeichnis', '');
    reject('Kein fehlender Eingangsordner', $dir . '/missing');
    $protocols = ['https'];
    reject('Fehlender SFTP-Support');
    $protocols = ['sftp'];
    $env['DHL_BILLING_SFTP_HOSTKEY_SHA256'] = 'SHA256:' . rtrim(base64_encode(random_bytes(32)), '=');
    reject('Mehrdeutige Hostpruefung');
    unset($env['DHL_BILLING_SFTP_KNOWN_HOSTS']);
    $valid = $env;
    $env['DHL_BILLING_SFTP_HOSTKEY_SHA256'] = 'SHA256:' . $secret;
    reject('Falscher Hostkey');
    check(!$calls, 'Keine Transfers bei Konfigurationsfehlern');
    $env = $config;
    check((new SftpInbox([]))->pull($dir) === 0 && !$calls, 'Lokaler Modus ignoriert SFTP-Umgebung');
    $settings = [
        'URL' => $base . '/import',
        'USERNAME' => 'configured',
        'PASSWORD' => bin2hex(random_bytes(16)),
        'KNOWN_HOSTS' => __FILE__,
    ];
    foreach (['USERNAME', 'PASSWORD', 'KNOWN_HOSTS'] as $name) {
        $inbox = new SftpInbox(array_diff_key($settings, [$name => true]));
        reject('Kein Fallback auf ' . $name);
    }
    $env['DHL_BILLING_SFTP_PRIVATE_KEY'] = __FILE__;
    $inbox = new SftpInbox($settings);
    check($inbox->pull($dir) === 0 && $calls === [$settings['URL'] . '/']
        && $options[CURLOPT_USERNAME] === $settings['USERNAME']
        && $options[CURLOPT_PASSWORD] === $settings['PASSWORD']
        && $options[CURLOPT_SSH_KNOWNHOSTS] === __FILE__, 'Ausschliesslich gespeicherte Einstellungen');
    $inbox = new SftpInbox(null);
    if (defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
        $env = $valid;
        unset($env['DHL_BILLING_SFTP_PASSWORD']);
        $env['DHL_BILLING_SFTP_PRIVATE_KEY'] = __FILE__;
        $env['DHL_BILLING_SFTP_PASSPHRASE'] = $secret;
        check($inbox->pull($dir) === 0 && $options[CURLOPT_SSH_AUTH_TYPES] === CURLSSH_AUTH_PUBLICKEY
            && $options[CURLOPT_SSH_PRIVATE_KEYFILE] === __FILE__ && $options[CURLOPT_KEYPASSWD] === $secret
            && $options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256] === substr($env['DHL_BILLING_SFTP_HOSTKEY_SHA256'], 7) . '=',
            'Private Key und OpenSSH-Fingerprint');
    }

    $env = $config;
    $calls = [];
    file_put_contents($dir . '/alt.pdf', 'original');
    $listing = "alt.pdf\nDHL 01.PDF\r\nBIACSV123_4.txt\npaket.xlsx\nsumme.csv\nsumme.csv\n"
        . "../a.pdf\nb\\c.pdf\n/var/a.pdf\n.x.pdf\n%2e.txt\nd..pdf\nna:me.txt\nNUL.txt\nx.zip\nx.pdf?y.txt\n";
    check($inbox->pull($dir) === 4 && $calls === [$base . '/', $base . '/DHL%2001.PDF',
        $base . '/BIACSV123_4.txt', $base . '/paket.xlsx', $base . '/summe.csv'], 'Nur sichere neue Dateinamen');
    check(file_get_contents($dir . '/DHL 01.PDF') === implode('', $data)
        && file_get_contents($dir . '/alt.pdf') === 'original', 'Binaerdaten und vorhandene Originale');
    check($options[CURLOPT_SSH_KNOWNHOSTS] === __FILE__ && $options[CURLOPT_SSH_AUTH_TYPES] === CURLSSH_AUTH_PASSWORD
        && $options[CURLOPT_PASSWORD] === $secret && $options[CURLOPT_PROXY] === '' && !$options[CURLOPT_FOLLOWLOCATION]
        && $options[CURLOPT_CONNECTTIMEOUT] === 5 && $options[CURLOPT_TIMEOUT] === 20
        && (defined('CURLOPT_PROTOCOLS_STR') ? $options[CURLOPT_PROTOCOLS_STR] === 'sftp'
            : $options[CURLOPT_PROTOCOLS] === CURLPROTO_SFTP), 'Hostpruefung und Transportgrenzen');
    $calls = [];
    check($inbox->pull($dir) === 0 && $calls === [$base . '/'], 'Folgelauf liest nur das Verzeichnis');
    $listing = "race.pdf\n";
    $race = $dir . '/race.pdf';
    check($inbox->pull($dir) === 0 && file_get_contents($race) === 'concurrent', 'Keine konkurrierende Datei ersetzen');
    $race = false;
    $listing = "neu.txt\n";
    $abort = true;
    reject('Abbruch nach Teiltransfer');
    $abort = false;
    $data = [];
    reject('Leere Datei');
    $data = array_fill(0, 10, str_repeat('a', 1024 * 1024));
    $data[] = 'x';
    reject('Groessenlimit auch ohne Content-Length');
    check(!file_exists($dir . '/neu.txt'), 'Keine Teildatei sichtbar');
    array_pop($data);
    check($inbox->pull($dir) === 1 && filesize($dir . '/neu.txt') === 10 * 1024 * 1024, 'Exakt 10 MiB');
    $listing = str_repeat('x', 1024 * 1024 + 1);
    reject('Verzeichnislimit');
    $data = ['test'];
    $listing = "empty.pdf\nweitere.csv\n";
    reject('Fehler wird auch bei teilweise erfolgreichem Abruf gemeldet');
    check(!file_exists($dir . '/empty.pdf') && file_get_contents($dir . '/weitere.csv') === 'test',
        'Defekte Datei blockiert nachfolgende Downloads nicht');
    $listing = implode(".csv\n", range(1, 12)) . ".csv\n";
    $calls = [];
    check($inbox->pull($dir) === 10 && count($calls) === 11 && $inbox->pull($dir) === 2, 'Begrenzte Folgeabrufe');
    check(!glob($dir . '/.dhl-*'), 'Keine Zwischendateien');
} finally {
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        unlink($dir . '/' . $name);
    }
    rmdir($dir);
}
echo "$checks PASS, 0 FAIL\n";
