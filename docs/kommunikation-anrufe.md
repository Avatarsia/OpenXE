# Eingehende Mobilfunkanrufe in OpenXE

## Gerätevertrag v1

Die bestehende Werkstatt-App sendet beim ersten Klingeln eines eingehenden
Mobilfunkanrufs nur für **lokal ausdrücklich freigegebene Geschäftsnummern**.
Private, unterdrückte, unklare und unbekannte Nummern bleiben auf dem Gerät.
Keine Anruflisten, Namen, Texte, Audio, Rohnummern oder Benutzer-IDs senden.

`POST <OpenXE-Webroot>/kommunikation_call/index.php` über HTTPS mit geprüfter
Zertifikatskette und geprüftem Host. Die Datei liegt unter
`www/kommunikation_call/index.php`. Keine Redirects, Query-Parameter oder Cookies.
`Content-Type: application/json`, maximal 512 Byte.

1. `device` und `secret` aus der Kopplung übernehmen. `K = hexDecode(secret)`
   sind 32 Bytes. Alle Hexwerte in Kleinbuchstaben, alle Texte UTF-8.
2. `event` sind 16 kryptografisch zufällige Bytes als 32 Hexzeichen je Anruf.
   `at` ist der Zeitpunkt des Klingelns in ganzen Unix-Sekunden. OpenXE
   akzeptiert höchstens 60 Sekunden alte und 15 Sekunden zukünftige Meldungen.
3. `number` ist die vollständige internationale E.164-Nummer mit Plus und
   8 bis 15 Ziffern, z. B. `+493023125000`. Keine Durchwahl raten.
   `caller = hex(HMAC-SHA256(K, "caller\n" + event + "\n" + number))`.
4. `body` ist kompaktes JSON ohne BOM, Leerraum oder abschließenden Zeilenumbruch.
   `\n` in den HMAC-Eingaben bezeichnet jeweils genau ein Byte `0a`.
   Den Body einmal kodieren und exakt diese Bytes signieren und senden.

```text
X-Call-Device: <device>
X-Call-Signature: <hex(HMAC-SHA256(K, "openxe-call-v1\n" + device + "\n" + body))>
```

`204` beendet die Zustellung auch für Duplikate oder fehlende Zuordnung.
`403` verwirft ungültige, abgelaufene oder widerrufene Meldungen.
Bei Transportfehler oder `503` nur innerhalb des Zeitfensters denselben
Request wiederholen. Keine neue Event-ID und keinen neuen Zeitstempel bilden.
Die Antwort enthält keine Kundeninformationen.

OpenXE vergleicht den Prüfwert mit `adresse.telefon` und `adresse.mobil`
aktiv freigegebener Kontakte. Für deutsche Adressen und leeres Land gilt
die deutsche Ortsvorwahl mit führender Null. Andere Länder benötigen
internationale Schreibweise mit `+` oder `00`. Im Zweifel die Nummer in
OpenXE international hinterlegen und die Freigabe erneut setzen.
Ein weiterer aktiver Kontakt mit derselben Nummer sperrt die Zuordnung,
auch in anderen Projekten und ohne eigene Freigabe.

### Öffentlicher Testvektor

Für den isolierten Test mit `+493023125000` und festgesetzter Uhr verwenden.
Der unten angegebene Schlüssel ist ausschließlich ein fiktiver Testwert.
`php tests/Kommunikation/CallTest.php` prüft dasselbe Beispiel.

```text
device = 0123456789abcdef0123456789abcdef
secret = 1e24e24d36b9cb154a0d1f80f4ba5d1ebcb894c202bf08b5246a06e3d8f83eef
body = {"event":"00112233445566778899aabbccddeeff","at":1800000000,"caller":"bdc19b8ec493b5333b21cedbe5e7b63773ae5a75b890461635b4c5d706acd9b9"}
X-Call-Signature = 569e796e19a3b2ed0f8e9668499958281387962540ba940acba88182773786e3
```

## Einrichtung

1. Tabellen über das Modul installieren. Dem aktiven OpenXE-Benutzer
   `kommunikation/list`, `kommunikation/phone` und die passenden Adress- und
   Projektrechte geben. In der Kundenakte die Telefonfreigabe erteilen.
2. Pro Installation 32 zufällige Bytes als 64 kleine Hexzeichen in der
   geschützten `.env` unter `OPENXE_CALL_KEY` hinterlegen und dem PHP-Webprozess
   sowie der CLI als Umgebungsvariable bereitstellen. Diesen Hauptschlüssel
   nie an das Gerät geben. Für das Modul gilt die Standarddatenbank.
3. Im OpenXE-Verzeichnis über eine geschützte Admin-Konsole koppeln.
   `42` ist eine fiktive `user.id`. Die einmalige JSON-Ausgabe mit `device`
   (32 Hexzeichen) und `secret` (64 Hexzeichen) geschützt übertragen und
   gerätegebunden speichern. Keine Kopplungsdaten in Logs oder Shell-History.

```sh
php tools/kommunikation/call.php provision 42
php tools/kommunikation/call.php revoke 00112233445566778899aabbccddeeff
php tools/kommunikation/call.php purge
```

`revoke` löscht die Bindung und die zugehörigen Anrufkarten. Bei Geräteverlust
sofort widerrufen. Nach Schlüsselwechsel alle Geräte neu koppeln.
`purge` jede Minute über den vorhandenen Scheduler ausführen. Die Karten
verfallen nach 15 Minuten, auch ohne Scheduler. Physisch löscht sie der
nächste Bereinigungslauf oder der nächste gültige Empfang.

Am Webserver den Pfad nur per HTTPS zulassen, eingehende Requests begrenzen
und Request-Body und Header von der Protokollierung ausschließen. Bei
TLS-Terminierung am Proxy muss der Webserver `HTTPS=on` ausschließlich für
den abgesicherten internen Weg setzen. Clientseitige Forwarding-Header
gelten nicht als HTTPS-Nachweis.

Die OpenXE-Standardregeln können direkte PHP-Aufrufe sperren. In diesem
Fall im HTTPS-VHost ausschließlich den exakten Pfad der Empfangsdatei für
POST zulassen. Die von OpenXE geprüften `.htaccess`-Dateien unverändert
lassen. Mit einem neu signierten Testanruf und aktuellem Zeitstempel prüfen,
dass der Server `204` zurückgibt und genau eine Karte beim zugeordneten
Benutzer erscheint. Nach dem Schließen darf ein Retry sie nicht neu öffnen.
