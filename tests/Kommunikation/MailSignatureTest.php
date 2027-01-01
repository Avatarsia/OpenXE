<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\MailSignature;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$count = 0;
$check = static function (string $name, string $text, array $expected, string $peer = 'nora@example.org') use (&$count): void {
    $actual = MailSignature::extract($text, $peer, 'office@example.org');
    ksort($expected);
    ksort($actual);
    if ($actual !== $expected) {
        throw new RuntimeException($name . ' ' . var_export($actual, true));
    }
    ++$count;
};

$street = "Musterstra\u{df}e 7a";
$address = ['strasse' => $street, 'plz' => '01234', 'ort' => 'Bad Musterstadt', 'land' => 'DE'];
$tel = ['telefon' => '+49 (0) 30 123456-78'];
$mobile = ['mobil' => '0170 / 1234567'];
$phone = 'Tel.: +49 (0) 30 123456-78';
$start = "Vielen Dank.\r\nMit freundlichen Gr\u{fc}\u{df}en,\r\nNora Beispiel\r\n";
$block = "$street\n01234 Bad Musterstadt\n$phone";
$check('Gruss', $start . "$block\nHandy: 0170 / 1234567\nFax: 030 1234567", $address + $tel + $mobile);
$check('Trenner', "-- \n$street, D-01234 Bad Musterstadt\nDeutschland", $address);
$check('Kontaktblock', "Anbei das Angebot.\n\nNora Beispiel\n$block", $address + $tel);
$check('Kurzer Kontaktblock', "Anbei.\n\n$block\n\n", $address + $tel);
$check('Fliesstext nach Gruss', "MfG\nBitte an $street\n01234 Bad Musterstadt", []);
$check('Fremde Signatur mit Trenner', $start . "fremd@example.org\n--\n$block", []);
$check('Mailadresse', "Nora <NORA@example.org>\n$phone", $tel);
$check('Inline', "--\n$phone | Mobil: 0170 / 1234567 | Fax: 030 1234567", $tel + $mobile);
$check('Doppelt', "MfG\n$phone\n$phone", $tel);
$check('AT', "--\nTestgasse 2\nA-1234 Testort", ['strasse' => 'Testgasse 2', 'plz' => '1234', 'ort' => 'Testort', 'land' => 'AT']);
$four = ['strasse' => 'Testweg 4', 'plz' => '1234', 'ort' => 'Testort'];
$check('CH', "--\nTestweg 4\n1234 Testort\nSchweiz", $four + ['land' => 'CH']);
$check('Land unklar', "--\nTestweg 4\n1234 Testort", $four);
$check('Land widerspruechlich', "--\nTestweg 4\nCH-1234 Testort\nAustria", []);
$check('Adresse unvollstaendig', "--\n$street\n$phone", $tel);
$check('Zwei Adressen', "--\n$block\nTestweg 4\n1234 Testort", $tel);
$check('Zwei Nummern', "--\n$block\nTelefon: 030 7654321", $address);
$check('Fliesstext', "Bitte an $street\n01234 Bad Musterstadt\nRuf mich an unter $phone", []);
$check('Ohne Signatur', "Anbei.\n$phone", []);
$check('Lieferung', "Lieferadresse:\n$block", []);
$delivery = "Lieferadresse:\n\nMusterweg 7\n12345 Musterstadt\nTel: 0301234567";
$check('Lieferung mit Absatz', $delivery, []);
$check('Rechnungsanschrift mit Absatz', "Rechnungsanschrift:\n\n$block", []);
$check('Gruss nach Lieferadresse', "$delivery\n\nMfG\n$block", $address + $tel);
$check('Getrennte Zellen', "MfG\nTel:\n\n0301234567", ['telefon' => '0301234567']);
$check('Mobil getrennt', "--\nMobil\n0170 / 1234567\nFax:\n0301234567", $mobile);
$check('Fremdes Label dazwischen', "MfG\nTel:\nAuftrag:\n0301234567", []);
$check('Getrennt ohne Gruss', "nora@example.org\nTel:\n0301234567", []);
$check('Fremde Signatur', "--\n$block\nFremd <fremd@example.org>", []);
$check('Unsere Signatur', "--\n$block\noffice@example.org", []);
$check('Eigene Nachricht', "--\n$block", [], 'OFFICE@example.org');
$check('Andere Zahlen', "--\nFax: 030 1234567\nIBAN: DE001234567890\nAuftrag: 01701234567\n1234567890", []);
$check('Keine Rufnummer', "--\nTel: 123\nMobil: 01701234567890123456789", []);
foreach (['> Zitat', 'Am Montag schrieb Nora:', 'On Monday Nora wrote:', 'Von: Nora', 'From: Nora',
    '-----Urspruengliche Nachricht-----', '---------- Forwarded message ---------', 'Anfang der weitergeleiteten Nachricht:'] as $marker) {
    $check($marker, "Danke\n$marker\n--\n$block", []);
}
$check('Vor Zitat', "--\n$phone\n> Alt\n--\n$block\noffice@example.org", $tel);
echo "MailSignature: $count Tests bestanden.\n";
