<?php

declare(strict_types=1);

use Laminas\Mail\Protocol\Imap;
use Xentral\Modules\Kommunikation\MailReader;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$count = 0;
function checkReader(bool $ok, string $test): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
}

function readerRejects(callable $run): void
{
    try {
        $run();
    } catch (DomainException | RuntimeException $e) {
        checkReader(!str_contains($e->getMessage(), 'secret') && !$e->getPrevious(), 'Fehler ohne Serverdaten');
        return;
    }
    throw new RuntimeException('Ungueltige Anfrage oder Antwort akzeptiert.');
}

// Keep both Laminas wire encoding and response parsing, replace only the transport.
$imap = new class extends Imap {
    public array $lines = [];

    public function __construct()
    {
        $this->socket = fopen('php://memory', 'w+');
    }

    public function commands(): string
    {
        return stream_get_contents($this->socket, -1, 0);
    }

    protected function nextLine()
    {
        return array_shift($this->lines) ?? throw new LogicException('secret: missing fixture');
    }

    public function logout()
    {
        fclose($this->socket);
    }
};
$config = ['inbox' => 'INBOX', 'sent' => 'Sent Items', 'since' => '02-Jan-2026'];
$examine = "* OK [UIDVALIDITY 72] UIDs valid\r\n";
$imap->lines = [$examine, "TAG1 OK [READ-ONLY] completed\r\n"];
$reader = new MailReader($imap, $config, 'in');
checkReader($reader->validity() === 72, 'UIDVALIDITY');
foreach (["secret\r\nDELETE", "secret\0", "\xff", str_repeat('x', 121)] as $query) {
    readerRejects(fn() => $reader->page(0, $query));
}
readerRejects(fn() => $reader->page(-1, ''));
readerRejects(fn() => $reader->fetch(0, true));
readerRejects(fn() => new MailReader($imap, $config, 'other'));
checkReader($reader->page(1, '') === ['rows' => [], 'next' => 0], 'Keine UID vor 1');
checkReader($imap->commands() === "TAG1 EXAMINE \"INBOX\"\r\n", 'Nur EXAMINE vor gueltiger Suche');

$reply = static function (int $uid, string $flags = '', string $section = 'HEADER', string $raw = 'header'): array {
    return [
        "* $uid FETCH (UID $uid FLAGS ($flags) INTERNALDATE \" 2-Jul-2026 23:10:00 +0000\" BODY[$section]<0> {"
            . strlen($raw) . "}\r\n",
        $raw . ")\r\n",
    ];
};
$imap->lines = ["* SEARCH 30 " . implode(' ', range(1, 30)) . "\r\n", "TAG2 OK done\r\n"];
$flags = [28 => '\\dRaFt', 24 => '\\DELETED'];
foreach (range(6, 29) as $uid) {
    array_push($imap->lines, ...$reply($uid, $flags[$uid] ?? '\\Seen'));
}
$imap->lines = [...$imap->lines, "TAG3 OK done\r\n", ...$reply(4), ...$reply(3), ...$reply(5), "TAG4 OK done\r\n"];
$page = $reader->page(0, 'a"b\c');
checkReader(array_column($page['rows'], 'uid') === array_values(array_diff(range(29, 3), [28, 24]))
    && $page['next'] === 3, 'Sortierung, Deduplizierung, Flags und verschwundene UID');
checkReader($page['rows'][0] === ['uid' => 29, 'at' => '2026-07-03 01:10:00', 'raw' => 'header'], 'Berlin');
$items = '(UID FLAGS INTERNALDATE BODY.PEEK[HEADER]<0.65536>)';
checkReader(str_ends_with($imap->commands(),
    'TAG2 UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 OR FROM "a\"b\\\\c" SUBJECT "a\"b\\\\c"' . "\r\n"
    . 'TAG3 UID FETCH ' . implode(',', range(30, 6)) . " $items\r\nTAG4 UID FETCH 5,4,3 $items\r\n"
), 'Nur gebuendelte Kopfzeilen und maskierte Suche');

$imap->lines = ["* SEARCH 1 3 2\r\n", "TAG5 OK done\r\n", ...$reply(2), "TAG6 OK done\r\n"];
$page = $reader->page(3, '');
checkReader(array_column($page['rows'], 'uid') === [2] && $page['next'] === 0, 'Letzte Seite');
checkReader(str_ends_with($imap->commands(), "SINCE 02-Jan-2026 UID 1:2\r\nTAG6 UID FETCH 2,1 $items\r\n"),
    'Exklusive UID-Grenze');
$imap->lines = [$examine, "TAG7 OK done\r\n", "+ go\r\n", "+ go\r\n", "* SEARCH\r\n", "TAG8 OK done\r\n"];
$sent = new MailReader($imap, $config, 'out');
$term = "Gr\u{fc}n";
checkReader($sent->page(0, $term) === ['rows' => [], 'next' => 0], 'Leere Suche');
checkReader(str_ends_with($imap->commands(), "TAG7 EXAMINE \"Sent Items\"\r\n"
    . "TAG8 UID SEARCH CHARSET UTF-8 UNDELETED UNDRAFT SINCE 02-Jan-2026 OR TO {5}\r\n$term SUBJECT {5}\r\n$term\r\n"),
    'UTF-8-Literale in Bytes und Empfaengersuche');
$imap->lines = [
    ...$reply(1), "TAG9 OK done\r\n", ...$reply(1, '', '', str_repeat('a', 65537)), "TAG10 OK done\r\n",
    ...$reply(1, '\\Draft'), "TAG11 OK done\r\n", ...$reply(1, '\\Deleted', ''), "TAG12 OK done\r\n",
    ...$reply(1), "TAG13 NO secret\r\n", "TAG14 OK done\r\n", "TAG15 BAD secret\r\n", "TAG16 OK done\r\n",
];
checkReader($sent->fetch(1, false)['raw'] === 'header', 'Einzelkopf');
checkReader(strlen($sent->fetch(1, true)['raw']) === 65536 && str_ends_with($imap->commands(),
    "TAG9 UID FETCH 1 $items\r\nTAG10 UID FETCH 1 (UID FLAGS INTERNALDATE BODY.PEEK[]<0.65536>)\r\n"),
    'Nur expliziter und begrenzter Textabruf');
readerRejects(fn() => $sent->fetch(1, false));
readerRejects(fn() => $sent->fetch(1, true));
readerRejects(fn() => $sent->fetch(1, false));
readerRejects(fn() => $sent->fetch(1, false));
readerRejects(fn() => $sent->page(0, ''));
readerRejects(fn() => new MailReader($imap, $config, 'in'));
$tagNumber = 16;
foreach (['FLAGS () ' => '', '2-Jul' => '32-Jul', 'UID 1' => 'UID 1x', '2-Jul-2026' => '1-Jan-2026'] as $from => $to) {
    $imap->lines = [...str_replace($from, $to, $reply(1)), 'TAG' . ++$tagNumber . " OK done\r\n"];
    readerRejects(fn() => $sent->fetch(1, false));
    checkReader(!$imap->lines, 'Fehlerhafte Einzelantwort gelesen');
}
checkReader(!$imap->lines, 'Alle Antworten verarbeitet');
echo "MailReader: $count OK\n";
