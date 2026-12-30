# DHL-Rechnungen in OpenXE

Die Integration verwendet die Module DHL REST und Lexware Office aus OpenXE 1.14.beta. Sie arbeitet mit vorhandenen Dateien. Es gibt keine Anmeldung am DHL-Portal und keinen Abruf über die Zugangsdaten für Versandlabels.

## Erster Durchlauf

1. Im DHL-Geschäftskundenportal das Rechnungs-PDF herunterladen. Für den Paketabgleich auch die Positionsdatei herunterladen. Für den Betragsvergleich die Excel-Datei mit Nettobeträgen wählen.
2. Als Admin in OpenXE unter **Lexware Office → DHL-Rechnungen** importieren. Der direkte Aufruf lautet `index.php?module=lexwareoffice&action=dhl`. Die Rechnungsnummer nur ergänzen, wenn sie nicht aus den Dateien hervorgeht. Ein PDF und eine Positionsdatei lassen sich gemeinsam oder nacheinander importieren.
3. **Nur Auffälligkeiten** zeigt unter anderem unbekannte Sendungen, stornierte Pakete, abweichende Gewichte, identische Positionen und Sendungsnummern auf mehreren Rechnungen. Über die Links lassen sich Sendung, Paket, Lieferschein und Auftrag prüfen. Ein erneuter Seitenaufruf gleicht die gespeicherten Positionen mit den aktuellen OpenXE-Daten ab.
4. Über **PDF an Lexware Office senden** das Original mit dem bereits hinterlegten API-Key in den Belegeingang übertragen. Der Key braucht Schreibzugriff für den [Lexware-Dateiupload](https://developers.lexware.io/docs/#files-endpoint). Nach der Texterkennung erscheint der Beleg unter „Zu prüfen“. Freigabe und Buchung bleiben in Lexware Office. Positionsdateien werden nicht mitgesendet.

Bei einem abgelehnten Upload ist ein manueller neuer Versuch möglich. Bei einer unklaren Antwort oder unterbrochenen Übertragung bleibt der Versand gesperrt. Dann den Belegeingang in Lexware prüfen. Die Sperre verhindert eine zweite Übertragung durch OpenXE. Bereits unabhängig in Lexware hochgeladene Rechnungen erkennt OpenXE nicht.

## Dateien und Abgleich

- PDF bis 5 MiB. Bei einer geeigneten ZUGFeRD-Rechnung liest OpenXE Rechnungsnummer, Aussteller und EUR-Nettosumme aus dem eingebetteten XML. Unterstützt wird ein direkt längenkodierter, unkomprimierter oder Flate-komprimierter Anhang. Bei einem normalen PDF ist die Nummer aus der Positionsdatei oder eine manuelle Angabe nötig. Verschlüsselte oder mehrdeutige PDFs werden abgewiesen.
- [ESN 216](https://www.dhl.de/de/geschaeftskunden/paket/information/geschaeftskunden/abrechnung/einzelsendungsnachweis-esn.html) als TXT mit Kopf und Fuß liefert Paketdaten ohne Positionspreise. Für gleiche Rechnungsnummern nur **eine** Positionsdatei wählen. Ein anderer Inhalt ersetzt keine bereits gespeicherte Datei.
- [Excel-Export](https://www.dhl.de/dam/images/Paket/GK/downloads/dhl-paket-gkp-e-rechnung-032022.pdf) als XLSX mit einem Tabellenblatt ohne Formeln oder als CSV mit Semikolon bzw. Komma. Benötigt werden Sendungsnummer, Bezeichnung oder Produkt und Nettobetrag in EUR. Optional sind Rechnungsnummer, Service und Abrechnungsgewicht bzw. Gewicht in kg. Kennungen als Text exportieren, damit führende Nullen und lange Paketnummern erhalten bleiben. Maximal 10 MiB und 20.000 Positionen, bei XLSX maximal 32 MiB entpackt.
- Pro Sendungsnummer werden Positionen einschließlich Zuschlägen und Gutschriften summiert. Ein Hinweis auf Mehrfachabrechnung ist ein Prüfanlass. Nachberechnungen können berechtigt sein. Ein Sollpreisvergleich mit individuellen Vertragstarifen ist nicht enthalten.
- Die Gewichte stammen aus der Paketerfassung. Bereits fehlende historische Gewichte bleiben offen. Bei neuen Labels verwendet OpenXE das Paketgewicht aus dem Versandformular.
- Unter **Lieferungen** verweist der Hinweis auf die zuletzt gemeldete auffällige Sendung. In **Versandpakete** und im Paketdetail steht der jeweilige Einzelhinweis. Die nächste erfolgreiche DHL-Statusabfrage entfernt ihn. Technische Abfragefehler werden gesondert angezeigt. Die bisherigen Zeitfenster und Abfragelimits bleiben erhalten.

## Optionaler Prozessstarter

Nach dem regulären OpenXE-Datenbankupgrade ist **DHL Abrechnungsimport** (`dhl_billing`, alle 15 Minuten) deaktiviert angelegt. Den CLI-Scheduler nur bei Bedarf aktivieren. Einstellungen in der geschützten `.env` halten und als Umgebungsvariablen an den Scheduler-Prozess durchreichen. In Docker zusätzlich den Ordner im Scheduler-Container einbinden.

| Variable | Wirkung |
| --- | --- |
| `DHL_BILLING_INBOX` | Absoluter geschützter Ordner außerhalb des Projekt- und Webverzeichnisses, z. B. `/var/lib/openxe/dhl-inbox`. Leer deaktiviert den Job. |
| `DHL_BILLING_AUTO_SEND` | Nur `1` sendet beim Erstimport eines PDFs automatisch. Voraussetzung sind eine aus dem PDF gelesene eindeutige Rechnungsnummer und der XML-Aussteller „DHL Paket GmbH“ oder „Deutsche Post AG“. Die Angabe im XML ist kein Herkunftsnachweis. Ausschließlich vertrauenswürdige Dateien zulassen. |

Dateien vollständig und atomar ablegen. Der Job berücksichtigt reguläre Dateien ab 30 Sekunden Alter. Als Nummer kann der Dateiname aus 6 bis 32 Ziffern mit optionalem Präfix `RE-` oder `DHL-` dienen. Widersprüche zwischen Dateiname und Inhalt führen zum Abbruch. Ein PDF ohne geeignete XML-Daten bleibt beim manuellen Versand. Die Automatik wartet nicht auf eine Positionsdatei und bucht nichts. Bereits importierte PDFs werden beim späteren Aktivieren nicht nachgesendet.

### SFTP bei vorhandenem Zugang

Ohne `DHL_BILLING_SFTP_URL` gibt es keine SFTP-Verbindung. Für einen freigeschalteten Zugang zusätzlich die folgenden Variablen mit dem Präfix `DHL_BILLING_SFTP_` setzen.

| Suffix | Wert |
| --- | --- |
| `URL` | `sftp://host[:port]/verzeichnis/` |
| `USERNAME` | Benutzername |
| `PASSWORD` oder `PRIVATE_KEY` | Passwort oder lokaler Schlüsselpfad, ggf. mit `PASSPHRASE` |
| `KNOWN_HOSTS` oder `HOSTKEY_SHA256` | Lokale known_hosts-Datei oder bestätigter OpenSSH-Fingerprint im Format `SHA256:…` bei passender cURL-Unterstützung |

Der Abruf benötigt cURL mit SFTP und einen beschreibbaren Ordner mit Hardlink-Unterstützung. Maximal zehn neue Dateien pro Lauf, höchstens 10 MiB pro Datei. Vorhandene Namen werden übersprungen. Bei SFTP-Fehlern verarbeitet der Job vorhandene lokale Dateien weiter. Der Job löscht weder lokale noch entfernte Dateien. Speicherplatz und Aufbewahrung separat verwalten.

## Betrieb und Tests

Die Datenbank benötigt beim ersten Einsatz CREATE-Rechte. Die Tabellen `dhl_billing_invoice` und `dhl_billing_line` enthalten Original-PDF, Datei-Hashes, normalisierte Positionen und Übergabestatus. `dhl_tracking_issue` speichert den letzten aktiven Hinweis je Paket mit Hash der Sendungsnummer. Diese Daten bei Backups und Zugriffsschutz berücksichtigen. PHP benötigt unter anderem mysqli, mbstring, DOM, XMLReader, ZIP und zlib. Für den gemeinsamen Upload die PHP-Grenzen für Einzeldateien und POST-Größe beachten.

Die eigenständigen PHP-Tests unter `tests/dhl_*.php` einzeln per CLI ausführen. `dhl_invoice_fixture.php` und `dhl_test_database.php` sind Hilfsdateien. Der Matcher-Test benötigt pdo_sqlite. Für `dhl_billing_integration.php` und `dhl_tracking_sql.php` nur eine leere lokale Testdatenbank verwenden. `DHL_TEST_PORT` ist der Port auf 127.0.0.1, `DHL_TEST_ENV` der Pfad zur Test-`.env` mit `MARIADB_DATABASE=dhl_billing_test`, `MARIADB_USER=dhl_test` und `MARIADB_PASSWORD`. Lexware und SFTP werden in den Tests simuliert.
