# Geschäftspostfach in Kommunikation (R03)

Für den eigenen Mailserver ohne synchronisierte Etiketten eignet sich
`KZ_MAIL_MODE=openxe`. Unter **Kommunikation → Postfach** kannst du Nachrichten
sichten und Mails unbekannter Kontakte direkt in OpenXE markieren. Mit
`KZ_MAIL_MODE=server` setzt du die Etiketten in eM Client. Das ist der
Standard bei fehlender Einstellung und lässt die Postfachseite ausgeschaltet.

In beiden Varianten übernimmt der regelmäßige Abgleich neue direkte Mails
eindeutig erkannter, freigegebener Kunden automatisch. Nur unbekannte
E-Mail-Adressen brauchen ein Etikett. Einen zusätzlichen Mailclient brauchst
du nicht. Zum Schreiben und Senden verwendest du weiter eM Client.

OpenXE ruft ein ausdrücklich freigegebenes Geschäftspostfach über IMAP
mit TLS und Zertifikatsprüfung auf Port 993 ab. Postfachseite und
CLI-Import gehören zum Modul. Beide lesen mit
`EXAMINE`, `UID SEARCH` und `BODY.PEEK`. Sie markieren keine Mail als gelesen,
setzen keine Flags, verschieben oder löschen keine Nachrichten, erzeugen
keine Tickets und verschicken keine Mails.

## Einrichtung

1. Modul installieren oder beim Wechsel von R01 oder R02 vor dem ersten
   Aufruf die Installation erneut ausführen. Sie ergänzt unter anderem
   `local_label` in `kommunikation_mail`. Bisherige Mails bleiben erhalten.
   Der aktive Besitzer braucht `kommunikation/list`,
   `kommunikation/mail`, `adresse/list`, `adresse/brief` und die passenden
   Projekt- und Belegrechte. Für jeden Kontakt in der Kundenakte die
   E-Mail-Freigabe erteilen. Sie gilt für die aktuelle Hauptadresse.
2. Nur ein reines Geschäftskonto verwenden. Der Besitzer kann auch Mails
   unbekannter Absender sehen. Aliase, Weiterleitungen und gemeinsame Ordner
   vorab gegen die Ticketzustellung prüfen. Der Import sperrt aktive Ticketkonten anhand von
   `emailbackup` mit Adresse, Absender oder Login sowie abweichende Besitzer.
   Bei parallelen Konten muss die Zustellung organisatorisch getrennt sein.
3. Die Datei `/etc/openxe/postfach/710/.env` außerhalb von Repository und
   Webroot anlegen. `710` steht für die OpenXE-`user.id` des Besitzers und
   muss mit `KZ_MAIL_OWNER` übereinstimmen. Für die Postfachseite ist pro
   Benutzer ein Konto möglich. `KZ_MAIL_SENT` ist der IMAP-Ordner, in dem
   eM Client seine Kopien ablegt. Ordnernamen in Server-Schreibweise verwenden.
   Das Passwort oder App-Passwort nur in der geschützten Datei eintragen. Das Konto muss
   IMAP LOGIN über TLS erlauben. OAuth-only-Konten werden nicht unterstützt.

```dotenv
KZ_MAIL_MODE=openxe
KZ_MAIL_HOST=imap.example.org
KZ_MAIL_LOGIN=office@example.org
KZ_MAIL_PASSWORD=
KZ_MAIL_MAILBOX=office@example.org
KZ_MAIL_OWNER=710
KZ_MAIL_INBOX=INBOX
KZ_MAIL_SENT="Sent Items"
KZ_MAIL_SINCE=2026-12-30
```

### Dateischutz und Webzugriff

Unter Linux kann die Datei `root` gehören. Der Abgleich und bei `openxe`
auch der Webprozess brauchen Leserechte. Dafür eine geschlossene Gruppe
verwenden, Verzeichnisse auf `0750` und die Datei auf `0640` setzen.
Bei nur einem ausführenden Benutzer als Dateieigentümer genügt `0600`.
Keine Symlinks für Benutzerordner oder Datei verwenden. Bei getrennten
Containern die Datei für beide Prozesse schreibgeschützt einbinden.

Nur für die Postfachseite im Apache-VirtualHost den Basisordner setzen
und nach dem Neuladen prüfen, dass PHP die Variable über `getenv` erhält.

```apache
SetEnv KZ_MAIL_DIR /etc/openxe/postfach
```

OpenXE ergänzt die angemeldete Benutzer-ID und `.env` selbst. Im Modus
`server` reicht der Lesezugriff für den CLI-Prozess. Die CLI erhält in
beiden Varianten direkt den Dateipfad. Im OpenXE-Verzeichnis mit PHP CLI,
OpenSSL, mbstring und installiertem `vendor` zuerst die lokale Konfiguration,
Benutzerbindung und Rechte ohne IMAP-Verbindung prüfen.

```sh
php tools/kommunikation/mail.php check /etc/openxe/postfach/710/.env
```

## Variante OpenXE mit Postfachseite

1. Unter **Kommunikation → Postfach** „Eingang“ oder „Gesendet“ öffnen.
   Die Seite liest ab `KZ_MAIL_SINCE` einschließlich des Starttags bis zu
   25 Kopfzeilen je Seite, neueste UID zuerst. Die Uhrzeit gilt für Berlin.
   „Suchen“ durchsucht Betreff und je nach Ordner Absender oder Empfänger
   auf dem Server. Der Suchbegriff darf bis zu 120 Zeichen enthalten.
2. Die gewünschte Mail auswählen. Erst jetzt lädt OpenXE für die Vorschau
   bis zu 64 KiB und zeigt höchstens 500 Zeichen Klartext. Das Öffnen
   allein speichert keinen Maildatensatz. „Kunde erkannt“ zeigt eine
   passende Kundenadresse an. Neue Mails importiert der Abgleich automatisch.
   Mit „Jetzt übernehmen“ kannst du eine einzelne Kundenmail auch sofort
   ohne Etikett importieren.
3. Bei „Unbekannt“ kannst du die Mail schon vor dem Anlegen der Adresse
   markieren. „OpenXE“ legt die Mail nach der Zuordnung ohne Antwortaufgabe
   ab. „OpenXE-Offen“ hält die Antwort offen und ist nur im Eingang
   verfügbar. Die Wahl speichert die Mail sofort in OpenXE und lässt
   sich auf der Postfachseite nicht nachträglich ändern. Sie erscheint
   weder auf dem Mailserver noch in eM Client.
4. Die E-Mail-Adresse als Hauptadresse des passenden Kontakts pflegen
   und freigeben. Über „Zur Zuordnung“ oder „Zuordnen“ in der Arbeitsliste
   die Kundenakte und bei Bedarf den Vorgang wählen. Die Markierung
   selbst legt keinen Kunden an.

Die Liste enthält nur die beiden eingerichteten Ordner. Entwürfe und zum
Löschen markierte Mails fehlen. Unlesbare Kopfzeilen, mehrdeutige Kontakte
und fehlende Kundennummern, Freigaben oder Rechte können Zeilen ausblenden.
Das gilt auch bei gesperrten Belegen im Betreff oder in der zugehörigen
Vorgängermail. Daher kann
auch eine leere Seite noch „Weiter“ anbieten. Gruppenmails, Mails mit CC/BCC,
abweichende Postfachadressen und Mails ohne eindeutige Message-ID können
als „Nur Anzeige“ erscheinen. Sie haben weder Textvorschau noch Labelauswahl.
Für die vollständige Nachricht und Anhänge eM Client öffnen.

## Variante Serveretiketten

Für diese Variante `KZ_MAIL_MODE=server` setzen. Die folgenden beiden
optionalen Einstellungen zeigen die Standardwerte.

```dotenv
KZ_MAIL_LABEL=OpenXE
KZ_MAIL_LABEL_OPEN=OpenXE-Offen
```

In eM Client per Rechtsklick auf die Mail ein
[Serveretikett](https://de.emclient.com/blog/alles-synchron-halten-serverseitige-etiketten-regeln-und-signaturen-579)
wählen. Lokale Etiketten und Mail-Header zählen nicht. Auch beim eigenen
Mailserver müssen Client und Server die Etiketten als
[IMAP-Keywords](https://www.rfc-editor.org/rfc/rfc9051.html#section-6.4.4)
synchronisieren und durchsuchbar machen. Bei abweichenden Etikettennamen
die beiden Standardwerte durch die tatsächlichen, unterschiedlichen
Keywords ersetzen. Zulässig sind
bis zu 64 ASCII-Zeichen aus Buchstaben, Ziffern, `_`, `$`, Punkt und
Bindestrich. Punkt und Bindestrich dürfen nicht an erster Stelle stehen.

Nur bei Serveretiketten mit `labels` die Trefferzahlen prüfen. Dieser
Befehl verbindet sich lesend mit dem Server und importiert keine Mails.

```sh
php tools/kommunikation/mail.php labels /etc/openxe/postfach/710/.env
```

1. Eine unmarkierte Mail mit fiktiven Testdaten ab `KZ_MAIL_SINCE` verwenden.
   Die Ausgangswerte für Eingang (`in`) und Gesendet (`out`) festhalten.
2. `OpenXE` setzen, synchronisieren und `labels` wiederholen. Im betroffenen
   Ordner muss `archive` um eins steigen. Mit `OpenXE-Offen` genauso für
   `open` prüfen. Bei beiden Etiketten zählt die Mail in beiden Gruppen.
3. Testetiketten entfernen und erneut prüfen. Bleiben die erwarteten
   Änderungen aus, vor dem Import Ordner, Datum, Keywords und Unterstützung
   durch Client und Server prüfen.

## Automatischer Import in beiden Varianten

```sh
php tools/kommunikation/mail.php sync /etc/openxe/postfach/710/.env
```

Nach Freigabe `sync` über den bestehenden Scheduler regelmäßig ausführen.
Das Öffnen der Postfachseite startet keinen Abgleich. Ab dem Startdatum
verarbeitet das Modul je Lauf und Ordner bis zu 100 neue UIDs. Entwürfe
und als gelöscht markierte Mails bleiben außen vor. Das Modul prüft die
Flags sowohl beim Abruf der Kopfzeilen als auch vor der Speicherung.
Nur bei `server` prüft das Modul zusätzlich bis zu 100 nachträglich
markierte ältere UIDs je Lauf und Ordner über IMAP-Keywords.
Fehlt bei der Abfrage der älteren Mail das Etikett bereits wieder,
überspringt das Modul sie.
Es merkt sich die erste Etikettenentscheidung pro UID, Ordner und UIDVALIDITY
auch bei abgelehnten Mails. Ein späterer Wechsel oder das Entfernen eines
Etiketts ändert oder löscht bereits importierte Mails nicht.

Bei einem technischen Fehler den Lauf wiederholen.
Der Zähler `skipped` umfasst ungeeignete oder nicht lesbare Nachrichten.
Beim Abschalten den Scheduler-Eintrag entfernen und den Zugang widerrufen.
Bereits importierte Daten bleiben in OpenXE. Aufbewahrung und Löschung
in die betriebliche Datenpflege einbeziehen.

## Zuordnung und Antwort

- Eingänge mit `Importance: high`, `Priority: urgent` oder `X-Priority: 1` bzw.
  `2` erscheinen in der Arbeitsliste als dringend. Ein passender Header genügt.
  Betreff, Alter und frühere Nachrichten beeinflussen die Einstufung nicht.
  Gesendete Nachrichten bleiben ohne Dringlichkeit.
- Nur direkte Nachrichten zwischen genau zwei Adressen mit eindeutiger
  Message-ID werden übernommen. Nachrichten mit CC/BCC, mehreren Empfängern,
  abweichender Postfachadresse oder fehlender ID werden nicht importiert.
  Pro Besitzer und Postfach zählt eine Message-ID einmal.
- Gespeichert werden Metadaten, Betreff und bis zu 500 Zeichen Klartext aus
  den ersten 64 KiB. Der Ausschnitt kann bei großen oder verschachtelten
  Nachrichten fehlen. Anhänge und HTML-Quelltext werden nicht abgelegt.
- Gehört die Haupt-E-Mail-Adresse eindeutig zu einem Kunden mit Kundennummer,
  genügen einmalige E-Mail-Freigabe und Projektzugriff. Direkte Mails landen
  auch ohne Beleg automatisch in der Kundenakte. Etiketten haben hier keine
  Wirkung. Bei einem offenen, automatisch nur dem Kunden zugeordneten Eingang
  lässt sich einmalig ein Vorgang ergänzen, solange noch keine direkte
  Antwort zugeordnet ist.
- Eine eindeutige Belegnummer im Betreff verbindet die Mail mit Angebot, Auftrag, Rechnung,
  Lieferschein oder Gutschrift. Die Nummer muss als eigenes Wort mit
  mindestens drei Zeichen und einer Ziffer vorkommen. Eine direkte
  `In-Reply-To`-Verknüpfung im selben Postfach mit derselben Gegenstelle
  kann den Bezug übernehmen. Fehlt die direkte Elternmail noch, bleibt
  der Bezug bis zu deren Import oder einer manuellen Wahl offen. Widersprüche
  erfordern eine manuelle Wahl, auch wenn der Eingang vor „Gesendet“ eintrifft.
- Nur wenn kein ungelöschter Adressdatensatz diese Haupt-E-Mail-Adresse hat, erlaubt ein
  Etikett den Import. Ohne Etikett prüft der Abgleich nur die Kopfzeilen.
  Er ruft für diese unbekannte Adresse keinen Nachrichtentext ab und legt
  keinen Maildatensatz an. Die Spamfilterung bleibt beim Mailserver.
  Doppelte Adressen, Nichtkunden und fehlende Rechte oder Freigaben lassen
  sich mit Etiketten nicht umgehen.
- Markierte unbekannte Mails erscheinen beim berechtigten Besitzer unter
  „Zuordnen“. Die passende Adresse im ERP pflegen und freigeben, dann der
  Kundenakte und optional einem Vorgang zuordnen. OpenXE prüft die Adresse
  erneut. Bei `OpenXE` wird der Eingang danach ohne Antwortaufgabe archiviert.
  Mit `OpenXE-Offen` bleibt die Antwort offen. Bei beiden Etiketten gewinnt
  `OpenXE-Offen` im Modus `server`. Gesendete Mails erzeugen keine Antwortaufgabe.
- OpenXE antwortet nie automatisch. Erst eine passende gesendete
  direkte Antwort mit gleichem Bezug oder die manuelle Bestätigung
  „Als beantwortet markieren“ schließt die Aufgabe. Gleicher Betreff
  oder eine bloße Nennung in `References` reicht dafür nicht.

## Fehler beheben

- **„Postfach“ fehlt.** Modus `openxe`, Benutzer-ID, Rechte, `KZ_MAIL_DIR`
  im Webprozess und Lesbarkeit der geschützten Datei prüfen. Ein erfolgreicher
  CLI-Test allein bestätigt den Webzugriff nicht.
- **Keine Verbindung oder keine Treffer.** Host, TLS-Zertifikat, IMAP-Login,
  Ordnernamen und Startdatum prüfen. Den Suchbegriff leeren und
  „Aktualisieren“ wählen. „Mail nicht verfügbar“ kann nach Verschieben,
  Löschen oder einer geänderten Berechtigung auftreten. Die Liste neu laden.
- **„Kunde erkannt“, aber kein Eintrag in der Akte.** Den Scheduler,
  das Ergebnis von `sync` und offene Zuordnungen prüfen. Der Abgleich
  merkt sich je Ordner die letzte verarbeitete UID. Eine spätere
  Adresspflege oder Freigabe startet keinen erneuten Import bereits
  übersprungener unmarkierter Mails. Im Modus `openxe` die betreffende
  Mail im Postfach öffnen und „Jetzt übernehmen“ wählen.
- **Serveretiketten werden nicht gefunden.** Im Modus `openxe` ignoriert
  der Abgleich Serveretiketten. Bei `server` den Test mit `labels` wiederholen.
  Unterstützt der Server keine durchsuchbaren Keywords, die Postfachseite
  einrichten und unbekannte Nachrichten dort markieren.

## Lokale Tests

```sh
php tests/Kommunikation/MailTest.php
php tests/Kommunikation/MailReaderTest.php
php tests/Kommunikation/MailLabelCheck.php
php -d extension=pdo_sqlite tests/Kommunikation/MailCheck.php
```

Die Tests verwenden fiktive MIME-Nachrichten, simulierte IMAP-Antworten
und eine SQLite-Datenbank im Arbeitsspeicher. Wenn PDO SQLite bereits
geladen ist, den letzten Aufruf ohne `-d extension=pdo_sqlite` ausführen.
