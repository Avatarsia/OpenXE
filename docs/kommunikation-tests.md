# Kommunikation lokal testen

Alle Befehle laufen in Bash ab Projektwurzel. Nur eine isolierte, verwerfbare OpenXE-Instanz mit synthetischen Daten verwenden. Cronjobs, externen Mailversand und Live-Konten deaktivieren. Zugangsdaten ausschließlich in privaten Test-`.env`-Dateien außerhalb des Webroots halten. Kein Shell-Tracing, keine Ausgabe der Dateien und kein Commit.

## PHP-Einzeltests

PHP CLI mit Composer-Abhängigkeiten, `mbstring` und `pdo_sqlite` verwenden. Die Skripte laufen in getrennten Prozessen ohne OpenXE-Datenbank. Die SQLite-Checks verwenden Arbeitsspeicher.

```bash
set -e
for test in CallTest CallsCheck CrmCheck CustomersCheck MailTest MailReaderTest MailCheck MailLabelCheck
do
    php "tests/Kommunikation/$test.php"
done
```

`MailReaderTest.php` prüft mit Laminas im Arbeitsspeicher die UID-Seitengrenzen, die UTF-8-Suche, gebündelte Kopfzeilen und den begrenzten Textabruf. `MailCheck.php` prüft in SQLite auch die Rechte für lokale Markierungen. Bei unbekannten Adressen bleibt die erste Wahl nach erneutem Import und nach der Kundenzuordnung erhalten. Bekannte Kunden und ausgehende Mails mit „OpenXE-Offen“ müssen die lokale Markierung ablehnen.

## Isolierte Integration

1. OpenXE aus `origin/production` mit dem aktuellen Modulstand und `vendor/` im Apache-Webcontainer unter `/var/www/html` bereitstellen. PHP 8.5.13 mit MySQLi, OpenSSL und verfügbarem `proc_open` verwenden. CLI und Apache müssen dieselbe Testkonfiguration laden.
2. In MariaDB 11.8.6 eine leere `openxe_kz_test` anlegen und `database/struktur.sql` importieren. Die OpenXE-Struktur mit `(cd upgrade && php data/upgrade.php -db -do)` aktualisieren, damit auch die native Seriennummerntabelle verfügbar ist. Für den optionalen Reparaturfall vor dem ersten Test zusätzlich nur die ersten beiden `CREATE TABLE` aus `git show origin/production:classes/Modules/RepairIntegration/Migration/sql/001_create_tables.sql` einspielen. So kann das Fixture den Fall mit Seriennummer `A1-4826` anlegen.
3. **Vor der Installation** über die Testverbindung mit `SELECT DATABASE(), @@SESSION.sql_mode` den Namen `openxe_kz_test` und `STRICT_TRANS_TABLES` prüfen. Der Installer schreibt ohne Testdatenbank-Sperre. Die Integrationstests prüfen den Datenbanknamen. Die Browser-Fixtures erlauben als DB-Host nur `db`, `localhost`, `127.0.0.1` oder `::1`.
4. Auf dem Host `KZ_WEB` auf den Namen des isolierten Webcontainers setzen. Die folgenden Befehle im selben Terminal ausführen. Der zweite Installationslauf prüft die Wiederholbarkeit.

```bash
set -e
set +x
kz_php() {
    docker exec -w /var/www/html "${KZ_WEB:?}" php "$@"
}
kz_php tools/kommunikation/install.php
kz_php tools/kommunikation/install.php
kz_php tests/Kommunikation/Integration.php
kz_php tests/Kommunikation/ImapIntegration.php --protocol
kz_php tests/Kommunikation/ImapIntegration.php
```

`Integration.php` legt die Testdaten für Benutzer 710 (Schreibrechte) und 711 (Leserechte) an und erteilt die Mailfreigabe für Nora Test (720). Für `ImapIntegration.php` muss im Container `127.0.0.1:993` frei und bindbar sein. Der Stub erzeugt Zertifikat und Test-`.env` temporär. Mit `--protocol` läuft nur der Protokolltest ohne Datenbank.

Der vollständige Test prüft `check`, die rein lesende Etikettensuche mit `labels` und fünf `sync`-Läufe für Eingang und Gesendet. Die ersten drei Läufe prüfen, dass eine unbekannte Mail erst nach dem Setzen eines Serveretiketts mit Text abgerufen und nur einmal importiert wird. Die letzten beiden laufen mit `KZ_MAIL_MODE=openxe`. Dabei importiert der automatische Abruf nur freigegebene Kundenmails und lässt den Serveretikettenstatus in der Datenbank unverändert. Erwartete Importzahlen je Lauf sind 2, 2, 0, 2 und 0.

## HTTP und Browser

Auf dem Host Python 3 mit Playwright und Chromium bereitstellen (`python -m pip install playwright`, `python -m playwright install chromium`). Apache nur auf Loopback veröffentlichen. `http_checks.py` verwendet fest `http://127.0.0.1:19834/www/` und `https://127.0.0.1:19835/www/`. `KZ_CERT` auf den Hostpfad zur PEM-Test-CA setzen. Das HTTPS-Zertifikat braucht die IP `127.0.0.1` im Subject Alternative Name. Optional legt `KZ_SHOTS` ein privates Zielverzeichnis für Screenshots fest.

`prepare` erneuert Sitzungen und Gerät und stellt die offene Mail „Testfall Zuordnung“ und die überfällige Wiedervorlage „Testfall Telefon“ wieder her. Immer unter derselben Container-UID ausführen. Die generierte `/tmp/kztest/.env` (0600) enthält `KZ_TEST_SESSION`, `KZ_TEST_READER`, `KZ_DEVICE` und `KZ_SECRET`. Nur `call` ergänzt `KZ_TEST_CALL`. Die Datei nach jedem Aufbau frisch einlesen und keine eigenen Schlüssel ergänzen.

```bash
export KZ_TEST_URL=http://127.0.0.1:19834/www/
export KZ_CERT="${KZ_CERT:?}"
kz_run() (
    set -e
    umask 077
    private=$(mktemp -d)
    trap 'rm -f "$private/.env" && rmdir "$private"' EXIT
    unset KZ_TEST_CALL
    kz_php tests/Kommunikation/BrowserFixtures.php prepare
    if [[ $1 == browser || $1 == card ]]; then
        kz_php tests/Kommunikation/BrowserFixtures.php call
    fi
    docker cp "$KZ_WEB:/tmp/kztest/.env" "$private/.env"
    set -a
    . "$private/.env"
    set +a
    python "tests/Kommunikation/$1.py"
)
kz_run http_checks
kz_run browser
kz_run actions
kz_run card
```

Die Skripte nacheinander ausführen. `browser.py` überspringt die Anrufunterbrechung ohne Anruf-ID. `actions.py` prüft die automatische Kundenzuordnung, die nachträgliche Wahl eines Vorgangs, die Archivierung ohne Antwortaufgabe, die getrennte Antwortbestätigung und die Wiedervorlage. Für den Termin um 23:59 Uhr vor 23:58 Uhr (Europe/Berlin) starten. `card.py` braucht einen eigenen frischen Anruf für das globale Popup. Bei Wiederholung den jeweiligen `kz_run` erneut starten.

## Optionales Postfach in OpenXE (R03)

Erst nach beiden Läufen von `ImapIntegration.php` starten. Beide Testserver belegen denselben Loopback-Port. Im isolierten Webcontainer muss auch `www-data` an `127.0.0.1:993` binden dürfen. Nur im Test-VirtualHost mit mod_php und mod_env diese beiden Direktiven ergänzen und Apache nach erfolgreichem Konfigurationstest neu laden.

```apache
SetEnv KZ_MAIL_DIR /tmp/kz-postfach
php_admin_value openssl.cafile /tmp/kz-postfach/cert.pem
```

Im selben Host-Terminal mit `KZ_WEB`, `KZ_TEST_URL` und der Funktion `kz_run` von oben fortfahren. Der Server erzeugt sein eigenes IMAP-Zertifikat und die private `/tmp/kz-postfach/710/.env` mit `KZ_MAIL_MODE=openxe`. `kz_run postfach` startet `BrowserFixtures.php prepare` und danach `postfach.py` mit den frischen Sitzungen. Die IMAP-Zugangsdaten bleiben im Container.

```bash
kz_postfach() (
    set -e
    set +x
    web=(docker exec -u www-data -w /var/www/html "${KZ_WEB:?}")
    "${web[@]}" php tests/Kommunikation/PostfachServer.php &
    server=$!
    trap '"${web[@]}" touch /tmp/kz-postfach/stop && wait "$server"' EXIT
    for attempt in {1..30}
    do
        kill -0 "$server"
        if "${web[@]}" test -f /tmp/kz-postfach/ready; then
            kz_run postfach
            "${web[@]}" touch /tmp/kz-postfach/stop
            trap - EXIT
            wait "$server"
            exit 0
        fi
        sleep 1
    done
    exit 1
)
kz_postfach
```

HTTP prüft die Rechte von 710 und 711, CSRF, UID und Nachrichtenschlüssel. Nach Widerruf der Freigabe müssen Liste, Vorschau und Übernahme die Kundenmail sperren. Chromium prüft 30 Eingänge auf zwei Seiten, die Suche, einen HTML-Betreff als Text und die Kundenakte von Nora Test. „Jetzt übernehmen“ importiert die Kundenmail ohne Label genau einmal. Bei CC ist nur die Anzeige erlaubt. Für die unbekannten Eingänge 30 und 29 und den Ausgang 31 muss auch nach erneutem Speichern jeweils genau eine Zuordnungsaufgabe bestehen. Ein widersprüchliches Label wird abgelehnt. Die Ansicht wird am Desktop und bei 390 Pixel Breite geprüft.

Das Stoppsignal beendet den Server auch bei einem fehlgeschlagenen Browsertest. Nach spätestens 300 Sekunden endet er selbstständig. Er entfernt die Testkonfiguration, Schlüssel, Zertifikat und Signaldateien. Im Erfolgsfall meldet er null abgelehnte Befehle.

Zur Wiederholung `kz_postfach` erneut starten. `prepare` entfernt die gespeicherten Testmails mit den Message-IDs `<r03-1@example.org>` bis `<r03-31@example.org>` aus dem Testpostfach. Nach Abschluss die isolierte Instanz inklusive Apache-Testkonfiguration, Sitzungen, Testdateien und Datenbank verwerfen.
