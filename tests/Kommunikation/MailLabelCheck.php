<?php

declare(strict_types=1);

use Laminas\Mail\Protocol\Imap;
use Xentral\Modules\Kommunikation\MailImap;
use Xentral\Modules\Kommunikation\MailLabelCheck;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$config = MailImap::configuration([
    'KZ_MAIL_HOST' => 'imap.example.org', 'KZ_MAIL_LOGIN' => 'office@example.org',
    'KZ_MAIL_PASSWORD' => bin2hex(random_bytes(12)), 'KZ_MAIL_MAILBOX' => 'office@example.org',
    'KZ_MAIL_INBOX' => 'INBOX', 'KZ_MAIL_SENT' => 'Sent Items', 'KZ_MAIL_OWNER' => '7',
    'KZ_MAIL_SINCE' => '2026-01-02', 'KZ_MAIL_LABEL' => 'Archiv', 'KZ_MAIL_LABEL_OPEN' => 'Offen',
]);
$imap = new class extends Imap {
    public array $commands = [];
    public array $lines = [
        "TAG1 OK login\r\n", "TAG2 OK [READ-ONLY] done\r\n",
        "* SEARCH 42 57\r\n", "TAG3 OK done\r\n", "* SEARCH 57\r\n", "TAG4 OK done\r\n",
        "TAG5 OK [READ-ONLY] done\r\n",
        "* SEARCH\r\n", "TAG6 OK done\r\n", "* SEARCH 73\r\n", "TAG7 OK done\r\n",
    ];

    public function sendRequest($command, $tokens = [], &$tag = null)
    {
        $tag = 'TAG' . ++$this->tagCount;
        $this->commands[] = $command === 'LOGIN' ? $command : $command . ' ' . implode(' ', $tokens);
    }

    protected function nextLine()
    {
        return array_shift($this->lines) ?? throw new RuntimeException('IMAP-Fixture zu kurz.');
    }

    public function logout()
    {
        $this->commands[] = 'LOGOUT';
        return true;
    }
};
$counts = MailLabelCheck::run($imap, $config);
if ($counts !== ['in' => ['archive' => 2, 'open' => 1], 'out' => ['archive' => 0, 'open' => 1]]) {
    throw new RuntimeException('Nur separate Trefferzahlen je Ordner und Keyword erwartet.');
}
$prefix = 'UID SEARCH UNDELETED UNDRAFT SINCE 02-Jan-2026 KEYWORD ';
if ($imap->commands !== [
    'LOGIN', 'EXAMINE "INBOX"', $prefix . 'Archiv', $prefix . 'Offen',
    'EXAMINE "Sent Items"', $prefix . 'Archiv', $prefix . 'Offen', 'LOGOUT',
]) {
    throw new RuntimeException('Unerwartete IMAP-Befehle beim Labeltest.');
}
$imap->lines = ["TAG8 OK login\r\n", "TAG9 NO inaccessible\r\n"];
try {
    MailLabelCheck::run($imap, $config);
    throw new RuntimeException('Nicht lesbarer Ordner akzeptiert.');
} catch (DomainException) {
    if (end($imap->commands) !== 'LOGOUT') {
        throw new RuntimeException('Keine Abmeldung nach IMAP-Fehler.');
    }
}
echo "Mail-Labels: 3 Tests bestanden.\n";
