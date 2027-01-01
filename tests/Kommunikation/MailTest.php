<?php

declare(strict_types=1);

use Laminas\Mail\Protocol\Imap;
use Xentral\Modules\Kommunikation\MailImap;
use Xentral\Modules\Kommunikation\MailMessage;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$count = 0;
function checkMail(bool $ok, string $test): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
}

$raw = "Message-ID: <A1@example.org>\r\nFrom: Nora <Nora@example.org>\r\nTo: office@example.org\r\n"
    . "Subject: =?UTF-8?Q?R=C3=BCckfrage_AN-071?=\r\nContent-Type: text/plain; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: quoted-printable\r\n\r\nWann w=C3=A4re Abholung?\r\n> Alt";
$parse = static fn(string $input, string $dir = 'in') => MailMessage::parse('office@example.org', $dir, $input);
$message = $parse($raw);
checkMail($message['peer'] === 'nora@example.org', 'Normalisierte Gegenstelle');
checkMail($message['message_id'] === '<A1@example.org>' && $message['reply_to'] === '', 'Message-ID');
checkMail($message['subject'] === "R\u{fc}ckfrage AN-071", 'MIME-Betreff');
checkMail($message['snippet'] === "Wann w\u{e4}re Abholung?", 'Text ohne Zitat');
$sent = "Message-ID: <S@example.org>\r\nFrom: office@example.org\r\nTo: Nora <nora@example.org>\r\n"
    . "In-Reply-To: <A1@example.org>\r\nSubject: Re: AN-071\r\n\r\nGerne.";
$reply = $parse($sent, 'out');
checkMail($message['peer_name'] === 'Nora' && $reply['peer_name'] === 'Nora', 'Name der Gegenstelle');
$named = static fn(string $name): string => str_replace('From: Nora', 'From: ' . $name, $raw);
checkMail($parse($named('=?UTF-8?Q?Zo=C3=AB_Muster?='))['peer_name'] === "Zo\u{eb} Muster", 'MIME-Name');
checkMail($parse(str_replace('Nora <Nora@example.org>', 'nora@example.org', $raw))['peer_name'] === '',
    'Ohne Anzeigename keine Ableitung aus der Adresse');
checkMail($parse(str_replace('office@example.org', 'Intern <office@example.org>', $sent), 'out')['peer_name'] === 'Nora',
    'Eigener Name bleibt unberuecksichtigt');
checkMail($parse($named('=?UTF-8?B?' . base64_encode("Nora\u{202e}  Test") . '?='))['peer_name'] === 'Nora Test',
    'Keine Richtungssteuerzeichen im Namen');
checkMail($parse($named(str_repeat('A', 105)))['peer_name'] === str_repeat('A', 100), 'Name begrenzt');
foreach (['Importance: HIGH', 'Priority: Urgent', 'X-Priority: 1', 'x-priority: 2 (High)',
    "Importance: normal\r\nPriority: urgent"] as $header) {
    checkMail($parse($header . "\r\n" . $raw)['urgent'] === true, "Dringend: $header");
    checkMail($parse($header . "\r\n" . $sent, 'out')['urgent'] === false, 'Gesendet bleibt normal');
}
foreach (['Importance: low', 'Priority: non-urgent', 'Priority: urgent-ish', 'X-Priority: 10',
    'X-Priority: 3 (Normal)', 'X-Priority: 2bad', 'X-Importance: high'] as $header) {
    checkMail($parse($header . "\r\n" . $raw)['urgent'] === false, "Keine Prioritaet: $header");
}
checkMail($parse(str_replace('Subject: ', 'Subject: Dringend ', $raw) . "\r\nImportance: high")['urgent'] === false,
    'Betreff und Text bestimmen keine Prioritaet');
checkMail($reply['peer'] === $message['peer'] && $reply['reply_to'] === $message['message_id'], 'Direkte Antwort');
checkMail($parse(str_replace('<A1@example.org>', '<a@b.org> <c@d.org>', $sent), 'out')['reply_to'] === '', 'Mehrere Eltern');
checkMail($parse(str_replace('In-Reply-To:', 'References:', $sent), 'out')['reply_to'] === '', 'Kein Abschluss durch References');
$mime = "Content-Type: multipart/mixed; boundary=xyz\r\n\r\n--xyz\r\nContent-Type: text/plain\r\n"
    . "Content-Disposition: attachment; filename=hidden.txt\r\n\r\nAnhang\r\n--xyz\r\n"
    . "Content-Type: text/plain\r\nContent-Transfer-Encoding: base64\r\n\r\nSGFsbG8=\r\n--xyz--\r\n";
checkMail($parse(strstr($raw, 'Content-Type:', true) . $mime)['snippet'] === 'Hallo', 'Keine Anhaenge');
$large = str_replace('Anhang', str_repeat('x', MailMessage::MAX_BYTES), $mime);
$largeIn = substr(strstr($raw, 'Content-Type:', true) . $large, 0, MailMessage::MAX_BYTES);
$largeOut = str_replace("\r\n\r\nGerne.", "\r\n" . $large, $sent);
checkMail($parse($largeIn) === array_replace($message, ['snippet' => '']), 'Grosser Anhang, Kopfzeilen erhalten');
checkMail($parse($largeOut, 'out') === array_replace($reply, ['snippet' => '']), 'Grosse Antwort, Bezug erhalten');
$html = "Content-Type: text/html\r\n\r\n<p>Ja &amp; nein</p><script>hidden</script><img src=x>";
checkMail($parse(strstr($raw, 'Content-Type:', true) . $html)['snippet'] === 'Ja & nein', 'Nur Text');
checkMail(mb_strlen($parse($sent . str_repeat('x', 800), 'out')['snippet']) === 500, 'Begrenzte Vorschau');

$signed = static fn(string $body, string $mime = 'text/plain') => MailMessage::parse(
    'office@example.org', 'in', strstr($raw, 'Content-Type:', true) . "Content-Type: $mime\r\n\r\n$body",
    withSignature: true
);
$footer = "-- \r\nNora Beispiel\r\nMusterweg 17\r\n01234 Musterstadt\r\nTel.: +49 (0)30 12345678";
$contact = ['strasse' => 'Musterweg 17', 'plz' => '01234', 'ort' => 'Musterstadt',
    'land' => 'DE', 'telefon' => '+49 (0)30 12345678'];
$signedText = "Frage\r\n$footer";
$signedHtml = "<div>Frage</div><div>-- <br>Nora Beispiel</div><table><tr><td>Musterweg&nbsp;17</td>"
    . "<td>01234 Musterstadt</td></tr></table><p>Tel.: <a>+49 (0)30 12345678</a></p>";
checkMail($signed($signedText)['signature'] == $contact && $signed($signedText)['snippet'] === 'Frage',
    'Getrennte Vorschau trotz CRLF');
checkMail($signed(str_repeat('x', 900) . $signedText)['signature'] == $contact, 'Nach dem Vorschauende');
checkMail($signed(quoted_printable_encode($signedText),
    "text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable")['signature'] == $contact,
    'Signatur in Quoted Printable');
checkMail($signed(base64_encode($signedHtml),
    "text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64")['signature'] == $contact,
    'HTML-Tabelle und Base64');
checkMail($signed('<p>MfG</p><table><tr><td>Tel:</td><td>0301234567</td></tr></table>', 'text/html')
    ['signature'] === ['telefon' => '0301234567'], 'Telefon in zwei HTML-Zellen');
checkMail($signed($signedHtml . '<blockquote>' . $signedHtml . 'office@example.org</blockquote>', 'text/html')
    ['signature'] == $contact, 'Eigene Antwort aus HTML-Zitat ignoriert');
foreach (['<blockquote>', '<div class="gmail_quote">', '<div id="divRplyFwdMsg">', '<div style="display:none">'] as $tag) {
    checkMail(!$signed("Danke$tag$signedHtml", 'text/html')['signature'], 'Kein fremder oder unsichtbarer HTML-Inhalt');
}
checkMail(!$signed($signedText, "text/plain\r\nContent-Disposition: attachment")['signature'], 'Keine Anhangssignatur');
checkMail(!$signed($signedText . "\r\n" . str_repeat('x', MailMessage::MAX_BYTES))['signature'],
    'Keine Vorschlaege aus abgeschnittenen Mails');
checkMail(!MailMessage::parse('office@example.org', 'out', $sent . "\r\n$footer", withSignature: true)['signature'],
    'Keine Signatur aus Gesendet');
checkMail(!MailMessage::parse('office@example.org', 'in', $raw . "\r\n$footer", true, true)['signature'],
    'Keine Signatur aus Kopfzeilen');

foreach ([
    [$raw, 'out'], [$sent, 'in'], [$raw, 'other'], [str_replace('office@', 'private@', $raw), 'in'],
    ["From: other@example.org\r\n" . $raw, 'in'], [str_replace('Message-ID:', 'X-ID:', $raw), 'in'],
    [str_replace('To: Nora', 'To: first@example.org, Nora', $sent), 'out'],
    ["Cc: other@example.org\r\n" . $sent, 'out'],
    ["Cc: other@example.org\r\n" . $largeIn, 'in'],
    [str_replace('Message-ID:', 'X-ID:', $largeIn), 'in'],
    [substr($largeIn, 0, MailMessage::MAX_BYTES - 1), 'in'],
    [strstr($raw, 'Subject:', true) . 'Subject: ' . str_repeat('x', 65536) . "\r\nCc: other@example.org\r\n\r\n", 'in'],
] as [$input, $dir]) {
    try {
        $parse($input, $dir);
        throw new RuntimeException('Falsche, mehrdeutige oder unvollstaendige Mail akzeptiert.');
    } catch (DomainException) {
        ++$count;
    }
}
$env = [
    'KZ_MAIL_HOST' => 'imap.example.org', 'KZ_MAIL_LOGIN' => 'office@example.org',
    'KZ_MAIL_PASSWORD' => bin2hex(random_bytes(12)), 'KZ_MAIL_MAILBOX' => 'Office@example.org',
    'KZ_MAIL_INBOX' => 'INBOX', 'KZ_MAIL_SENT' => 'Sent Items', 'KZ_MAIL_OWNER' => '7',
    'KZ_MAIL_SINCE' => '2026-01-02',
];
$config = MailImap::configuration($env);
checkMail($config['owner'] === 7 && $config['since'] === '02-Jan-2026', 'Importgrenze und Besitzer');
checkMail($config['label'] === 'OpenXE' && $config['label_open'] === 'OpenXE-Offen', 'Standardetiketten');
checkMail($config['mode'] === 'server' && MailImap::configuration(['KZ_MAIL_MODE' => 'server'] + $env) === $config,
    'Serveretiketten bleiben Standard');
checkMail(MailImap::configuration(['KZ_MAIL_MODE' => 'openxe'] + $env) === array_replace($config, ['mode' => 'openxe']),
    'OpenXE-Modus mit unveraenderter Labeldiagnose');
foreach (['', 'OpenXE', 'server ', "openxe\n", 'local', null, false, ['server']] as $mode) {
    try {
        MailImap::configuration(['KZ_MAIL_MODE' => $mode] + $env);
        throw new RuntimeException('Ungueltiger Mailmodus akzeptiert.');
    } catch (DomainException) {
        ++$count;
    }
}
foreach (['', 'a b', 'x*', "A\nB", '\\Seen', 'OPENXE-offen', str_repeat('a', 65), ['abc']] as $keyword) {
    try {
        MailImap::configuration(['KZ_MAIL_LABEL' => $keyword] + $env);
        throw new RuntimeException('Ungueltige oder gleiche Keywords akzeptiert.');
    } catch (DomainException) {
        ++$count;
    }
}
foreach (['SENT' => 'inbox', 'LOGIN' => "a\r\nb", 'OWNER' => '-1', 'SINCE' => '2026-02-31',
          'HOST' => 'ssl://insecure:143', 'PASSWORD' => '', 'MAILBOX' => 'x'] as $name => $value) {
    try {
        MailImap::configuration(['KZ_MAIL_' . $name => $value] + $env);
        throw new RuntimeException("Ungueltige Einstellung $name akzeptiert.");
    } catch (DomainException) {
        ++$count;
    }
}

// Exercise the real Laminas IMAP response parser, without opening a socket.
$imap = new class extends Imap {
    public array $commands = [];
    public array $lines = [];

    public function sendRequest($command, $tokens = [], &$tag = null)
    {
        $tag = 'TAG' . ++$this->tagCount;
        $this->commands[] = $command . ' ' . implode(' ', $tokens);
    }

    protected function nextLine()
    {
        return array_shift($this->lines) ?? throw new RuntimeException('IMAP-Fixture zu kurz.');
    }
};
$header = strstr($raw, "\r\n\r\n", true) . "\r\n\r\n";
$fetch = static fn(int $uid, string $flags) => "* 2 FETCH (UID $uid FLAGS ($flags) BODY[HEADER]<0> {"
    . strlen($header) . "}\r\n";
$imap->lines = [
    "* 2 EXISTS\r\n", "* OK [UIDVALIDITY 72] UIDs valid\r\n", "TAG1 OK [READ-ONLY] completed\r\n",
    "* SEARCH 42 39 42\r\n", "TAG2 OK done\r\n",
    "* SEARCH 6 18 42 6\r\n", "TAG3 OK done\r\n",
    $fetch(42, ''), $header . ")\r\n", "TAG4 OK done\r\n",
    $fetch(6, '\\Seen OPENXE openxe-offen'), $header . ")\r\n", "TAG5 OK done\r\n",
    "* SEARCH 42\r\n", "TAG6 OK done\r\n", "* SEARCH 6 18\r\n", "TAG7 OK done\r\n",
];
checkMail($imap->examine('Sent Items')['uidvalidity'] === 72, 'UIDVALIDITY');
$batch = iterator_to_array(MailImap::batch($imap, 39, $config['since'], seen: ['18']));
checkMail($batch === [42 => [$header, ''], 6 => [$header, 'open']], 'Neue UID und spaetes Doppel-Label');
checkMail(iterator_to_array(MailImap::batch($imap, 42, $config['since'], seen: [6, 18])) === [],
    'Umgekehrte UID-Range und bereits erledigte Labels');
checkMail($imap->commands === [
    'EXAMINE "Sent Items"',
    'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 40:*',
    'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 1:39 OR KEYWORD OpenXE KEYWORD OpenXE-Offen',
    'UID FETCH 42 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
    'UID FETCH 6 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
    'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 43:*',
    'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 1:42 OR KEYWORD OpenXE KEYWORD OpenXE-Offen',
], 'Ausschliesslich lesende IMAP-Anfragen');
$imap->lines = [
    "* SEARCH 1 2 3\r\n", "TAG8 OK done\r\n",
    $fetch(1, 'OpenXE'), $header . ")\r\n", "TAG9 OK done\r\n",
    $fetch(2, 'Nr.9'), $header . ")\r\n", "TAG10 OK done\r\n",
    $fetch(3, 'Nr.90'), $header . ")\r\n", "TAG11 OK done\r\n",
];
$batch = iterator_to_array(MailImap::batch($imap, 0, $config['since'], 'NR.9', 'Pending'));
checkMail(array_column($batch, 1) === ['', 'archive', ''], 'Eigenes Keyword, nur exakter Treffer');
$imap->lines = [
    "* SEARCH 1 2 3\r\n", "TAG12 OK done\r\n",
    $fetch(1, '\\dRaFt OpenXE'), $header . ")\r\n", "TAG13 OK done\r\n",
    $fetch(2, 'OpenXE-Offen \\Deleted'), $header . ")\r\n", "TAG14 OK done\r\n",
    $fetch(3, '\\Seen'), $header . ")\r\n", "TAG15 OK done\r\n",
];
checkMail(iterator_to_array(MailImap::batch($imap, 0, $config['since'])) === [3 => [$header, '']],
    'Nach SEARCH geloeschte Mails und Entwuerfe vor dem Body-Abruf ausschliessen');
$imap->lines = [
    "* SEARCH 42 43 44 45 46\r\n", "TAG16 OK done\r\n",
    $fetch(43, 'OpenXE'), $header . ")\r\n", "TAG17 OK done\r\n",
    $fetch(44, 'OpenXE-Offen'), $header . ")\r\n", "TAG18 OK done\r\n",
    $fetch(45, 'OpenXE \\Draft'), $header . ")\r\n", "TAG19 OK done\r\n",
    $fetch(46, '\\Deleted OpenXE-Offen'), $header . ")\r\n", "TAG20 OK done\r\n",
    "* SEARCH 46\r\n", "TAG21 OK done\r\n",
];
$imap->commands = [];
$batch = iterator_to_array(MailImap::batch($imap, 42, $config['since'], serverLabels: false));
checkMail($batch === [43 => [$header, ''], 44 => [$header, '']], 'OpenXE ignoriert nur Etiketten, keine Systemflags');
checkMail(iterator_to_array(MailImap::batch($imap, 46, $config['since'], serverLabels: false)) === []
    && $imap->commands === [
        'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 43:*',
        'UID FETCH 43 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
        'UID FETCH 44 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
        'UID FETCH 45 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
        'UID FETCH 46 (UID FLAGS BODY.PEEK[HEADER]<0.65536>)',
        'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 UID 47:*',
    ], 'OpenXE sucht auch beim Folgelauf nur neue UIDs');
checkMail(MailMessage::parse('office@example.org', 'in',
    str_replace('text/plain', 'multipart/mixed', $header), true)['peer'] === 'nora@example.org',
    'Vorauswahl auch ohne MIME-Body');
echo "Mail: $count Tests bestanden.\n";
