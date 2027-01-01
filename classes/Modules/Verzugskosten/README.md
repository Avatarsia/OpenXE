# Verzugskosten

Isoliertes Modul fuer Mahnungen. Es veraendert weder Rechnungen noch OP-Salden.
Services werden ueber Bootstrap automatisch registriert. Neue Service-Maps nach
Installation durch Leeren von `userdata/tmp/<db>/` regenerieren.

Calculator: aktueller offener Betrag, inklusive Tageszaehlung, 365 Tage/Jahr,
Summe ungerundeter Perioden kaufmaennisch auf Cent gerundet. B2B: 9 Punkte und
40 EUR, B2C: 5 Punkte ohne Pauschale. Kostenfreie Stufen und Fremdwaehrungen
erzeugen keinen Kostenblock. Zeitraeume vor Verzug liefern keine Kosten.

Der Ergebnisdatensatz ist unveraenderlich und mit `toArray()` an das PDF
uebergebbar. `perioden[].betrag` bleibt fuer den Nachweis ungerundet.

Basiszinssaetze: `BasiszinssatzService` nutzt den Bundesbank-Nachfolger von
BBK01.SU0115: BBIN1.M.DE.BBK.BBKBAS2.EUR.ME. Das am 04.12.2026 per curl
verifizierte BBK-CSV ist UTF-8 mit BOM, Komma als Trenner, Dezimalpunkt,
Metadaten und monatlichen Beobachtungen `YYYY-MM,Wert,Flags`. Nur Januar und
Juli werden als Geltungsbeginn uebernommen, auch bei unveraendertem Satz.
Die unveraenderte Antwort liegt in `tests/fixtures/bundesbank_basiszins.csv`.
Der alte BBK01-Endpunkt liefert HTTP 404. Historische Saetze werden nur
eingefuegt, niemals ueberschrieben. Fehlende Halbjahre blockieren die Berechnung.

Migration wird beim ersten DB-Service-Zugriff ausgefuehrt und ist idempotent.
Log und Rechnungsprotokoll werden atomar geschrieben, auch fuer kostenfreie
Stufen. Der Aufrufer darf `schreiben()` erst nach erfolgreichem Versand und
genau einmal pro Mahnung aufrufen. Der Log-Service startet eine eigene
Transaktion und muss ausserhalb einer laufenden Transaktion verwendet werden.

Tests (eigenstaendige PHP-Skripte):
`php tests/verzugskosten_calculator_test.php`,
`php tests/verzugskosten_basiszins_test.php`, `php tests/verzugskosten_log_test.php`.
