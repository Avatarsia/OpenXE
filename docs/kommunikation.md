# Kommunikation in OpenXE

Das Modul ergänzt **Kommunikation → Mein Tag** und einen Einstieg **Kommunikation** an der Adresse. Es verwendet die aktive OpenXE-Sitzung, die vorhandenen Adressen und die CRM-Tabellen. Es schreibt weder Belege noch Lagerbewegungen. Reparaturen bleiben im bestehenden Ablauf auf der Website und in der Werkstatt-App.

## Einbau und Aktualisierung

Für die Kundenanlage aus markierten Mails und die breite Ansicht den aktuellen Themenbranch verwenden. Vor dem ersten Aufruf mit diesem Stand den Mailabruf anhalten und im OpenXE-Hauptverzeichnis `php tools/kommunikation/install.php` erneut ausführen. Der Installer aktualisiert das Schema. Die folgenden Patchnamen beziehen sich auf das ältere Paket R03.

Der Themenbranch basiert auf `upstream/1.13`. Der aktuelle Fork verwendet `upstream/1.14.beta`. Die Moduländerungen lassen sich auf beiden Ständen einspielen. Das Modul braucht PHP ab 8.1 mit den OpenXE-Abhängigkeiten, mbstring und OpenSSL, MariaDB mit InnoDB und einen aktuellen Browser. Geprüft wurde die Standarddatenbank mit PHP 8.5 und MariaDB 11.8. Für HTTP-Zugriffe im Betrieb HTTPS verwenden.

1. Zunächst auf einer isolierten Kopie installieren. Vor Änderungen Datenbank und Code sichern. Einen eigenen Integrationszweig verwenden. Einen laufenden Mailabruf vor dem Update anhalten und das ZIP **außerhalb** des Webroots entpacken.
2. Im Ziel-Checkout **genau einen** Modulpatch prüfen und anwenden. Bei einer Erstinstallation die Befehle unten verwenden. Bei installiertem R02-Stand (`ed312b9d2`) in beiden Git-Befehlen `Update-R02-auf-R03.patch` einsetzen, bei R01 (`2116d1b1a`) entsprechend `Update-R01-auf-R03.patch`. Ist R03 bereits integriert, entfallen die Git-Befehle. Der Eingriff in `phpwf/plugins/class.acl.php` verhindert, dass die automatische Abfrage der Anrufkarte die Sitzungsdauer verlängert.
3. Das reguläre OpenXE-Datenbankupgrade abschließen. Dann den Modulinstaller im OpenXE-Hauptverzeichnis mit der DB-Konfiguration des Webprozesses ausführen. Die CLI braucht dafür auch DDL-Rechte. Beim Upgrade bleiben bisher importierte Mails erhalten. R03 ergänzt die Spalte `local_label`. Den Mailabruf erst nach erfolgreicher Installation und Prüfung des gewählten Modus wieder aktivieren.

```sh
git apply --check /pfad/zum/Paket/OpenXE-Kommunikation-R03.patch
git apply /pfad/zum/Paket/OpenXE-Kommunikation-R03.patch
php tools/kommunikation/install.php
```

4. Der Installer legt die sieben Tabellen `kommunikation_consent`, `kommunikation_crm`, `kommunikation_call_device`, `kommunikation_call`, `kommunikation_mail`, `kommunikation_mail_cursor` und `kommunikation_mail_label` an. Er registriert sechs Aktionen, den Menüpunkt und die Hooks `parse_menu` und `eproosystem_ende`. Nach jedem OpenXE- oder Modulupgrade erneut ausführen, insbesondere nach `-drop_keys`. Er ergänzt fehlende Spalten bzw. Indizes, meldet abweichende Indexdefinitionen und belässt bestehende Rechte und deaktivierte Hooks. Bei einem Fehler Aufrufe und Importe ausgesetzt lassen, Ursache beheben und den Installer erneut starten. DDL kann bereits wirksam sein.
5. PHP-Opcode- und OpenXE-Menücache der Zielinstallation erneuern. Rechte setzen, neu anmelden und den Browser neu laden. Unter **Kommunikation → Mein Tag** und aus der Adressansicht prüfen. Nutzer ohne Schreibrecht dürfen keine Notiz speichern. Die Adresse eines fremden Projekts darf weder in der Suche noch über einen Direktlink abrufbar sein.

## Dauerhafte Aufnahme in den Fork

Für den aktuellen Build den vollständigen Modulpatch auf einem eigenen Themenzweig `beta114/feature/kommunikationszentrale` ab `upstream/1.14.beta` einspielen. Ein direkter Merge des historischen 1.13-Zweigs in die Beta führt zu einem Versionskonflikt in `upgrade/data/remote.json`. Der Modulpatch lässt diese Datei unangetastet.

Nach Freigabe und Bereitstellung des Beta-Themenzweigs auf dem Remote den separaten Patch `CI/Manifest-R03.patch` auf `feature/ci-workflow` prüfen und anwenden. Er fügt den Zweig vor `beta114/config/production-remote-override` ein. Die reguläre CI erzeugt `production`. Für den lokalen Betrieb ist der Manifestpatch entbehrlich.

## Rechte und Freigaben

Im OpenXE-Benutzereditor die Rechte pro Benutzer nach Aufgabe vergeben. Die Installation vergibt keine Benutzerrechte. Für Notizen und Rückrufe eine aktive Benutzerbindung an eine Mitarbeiteradresse mit Mitarbeiternummer einrichten.

| Recht | Funktion |
| --- | --- |
| `kommunikation/list` | Arbeitsliste, Suche und Akte. Auch `adresse/list` und `adresse/brief` sind erforderlich. |
| `kommunikation/write` | Interne Notiz, Telefonnotiz und gezielt übernommene WhatsApp-Notiz |
| `kommunikation/remind` | Rückruf planen, eigene Rückrufe verschieben und abschließen. Bei installiertem Wiedervorlagemodul ist zusätzlich `wiedervorlage/list` erforderlich. |
| `kommunikation/consent` | Freigaben je Adresse und Kanal ändern |
| `kommunikation/mail` | Eigenes Geschäftspostfach anzeigen, markieren, importieren, zuordnen und Antwort bestätigen |
| `kommunikation/phone` | Gerätebindung, eingehende Anrufkarte und Schließen der Karte. Zum Speichern der Gesprächsnotiz auch `write` vergeben. |

Der Mitarbeiter braucht Projektzugriff auf Adresse und Bezug. Für jeden Beleg und jedes Ticket werden `list` und `edit` des jeweiligen Moduls geprüft. Zusatzdaten erfordern `repairintegration/list` bzw. `seriennummern/list`. Private, DSGVO-gesperrte und Spam-Tickets sind ausgeschlossen. Bei befristeten Rollen gelten sowohl die zeitliche Gültigkeit als auch die Bedingung von `ERPApi::UserProjektRecht` in 1.13. Diese Core-Version akzeptiert ein zukünftiges Enddatum für eine einzelne Projektrolle nicht. Im Zweifel fehlt dann der Zugriff. Abgelaufene Rollen reichen ebenfalls nicht.

In der Kundenakte unter **Kontakt** gezielt die gewünschten Kanäle freigeben. Telefon und WhatsApp sind an den aktuellen Stand von Festnetz, Mobilnummer und Land gebunden, E-Mail an die Hauptadresse. Nach Änderungen den Kontakt prüfen und erneut freigeben. Bei der [Kundenanlage aus einer Mail](kommunikation-mail.md#kundenanlage-aus-einer-markierten-mail) bestätigst du die E-Mail-Freigabe direkt. Telefon und WhatsApp bleiben unverändert. Manuell erfasste interne Notizen und Telefonnotizen sind auch ohne automatische Anruferkennung möglich.

## Tagesgeschäft

- **Mein Tag** zeigt die offenen Aufgaben einzeln. Heute fällige und überfällige eigene Rückrufe aus dem Modul, anstehende Zuordnungen, offene Antworten und frische Anrufe können getrennt bearbeitet werden. Termine und Anzeigen verwenden Europe/Berlin. **Aktualisieren** liest den Stand neu ein.
- **Breite Ansicht und 4K** – Ab 1380 CSS-Pixeln verfügbarer Modulbreite steht die aktive Aufgabe mit dem Formular in der Mitte. Links bleibt die Arbeitsliste, rechts kannst du Vorgänge und Verlauf unabhängig scrollen. Ohne aktive Aufgabe nutzt die Akte weiterhin die volle Breite neben der Liste.
- **Strg+K** sucht ab zwei Zeichen nach Name, Kundennummer, E-Mail, Telefonnummer, Beleg, Ticket oder vorhandenem Gerät. Angezeigt werden bis zu 30 Adressen. Reparaturdaten stammen aus der optionalen OpenXE-Ticketintegration. Eine Seriennummer kann auch über die Lieferscheinposition gefunden werden. Es gibt keinen zusätzlichen WordPress-Abruf.
- **Verlauf anzeigen** grenzt die Akte auf einen Vorgang ein. Belege und Reparaturtickets öffnen sich in einem neuen Tab. Der Verlauf berücksichtigt die jüngsten 100 Einträge je Belegart sowie alle älteren offenen Vorgänge, bis zu 200 CRM-Dokumente und berechtigte Mails. Ein Beleg mit reinem Datumsfeld wird zum Tagesbeginn einsortiert.
- Unter **Interne Notiz** oder **Telefonnotiz** wahlweise einen Vorgang auswählen und **Rückruf vormerken** aktivieren. Mit Termin und Verantwortlichem in einem Schritt speichern. Eine Wiedervorlage erscheint am Fälligkeitstag beim zuständigen Mitarbeiter. Verschiebung und Abschluss mit Ergebnis werden protokolliert. Derselbe Speichervorgang erzeugt bei Wiederholung keinen zweiten Rückruf.
- Eine reine Adressnotiz steht im nativen CRM. Bei Vorgangsbezug sehen allgemeine Adressvorschau und Wiedervorlage einen Hinweis. Die geschützten Texte und Ergebnisse stehen in der Kundenakte nach erneuter Rechteprüfung. Datum und Bearbeiter bleiben in den nativen Wiedervorlagentabellen.
- Entwürfe bleiben beim Wechsel zwischen Aufgaben, Kunden und Anrufen im aktuellen Tab getrennt. Über **Entwürfe** zurückkehren. Vor Neuladen, Schließen des Tabs oder Abmelden speichern. Texte werden nicht in dauerhaften Browser-Speichern abgelegt.
- Für gemischtes WhatsApp über **WhatsApp-Notiz** nur die geschäftlich relevante Passage oder eine Zusammenfassung eintragen. Das Modul liest keine Chats. Notiztexte sind auf 850 Zeichen begrenzt.

## Optional einschalten

**Mobilfunk** benötigt eine Gerätebindung der vorhandenen Werkstatt-App und einen per HTTPS erreichbaren OpenXE-Webroot. Einrichtung, Widerruf, Rotation und Bereinigung stehen in [Anrufannahme](kommunikation-anrufe.md). Das separate Android-Patchpaket ergänzt die vorhandene App. Bei sichtbarem OpenXE-Tab fragt die Sitzung etwa alle sieben Sekunden ab. In den ersten 90 Sekunden erscheint eine Karte, auch auf anderen OpenXE-Seiten mit dem Standard-Hook. Die Karte stiehlt den Fokus nicht. **Zur Gesprächsnotiz** öffnet dort einen neuen Tab. **Später** blendet die Karte in diesem Tab aus. In **Mein Tag** bleibt sie bis zu 15 Minuten verfügbar. **Verpasst · Rückruf** bereitet das Speichern vor. Nach Ablauf kann ein erfasster Entwurf über **Als Telefonnotiz übernehmen** geprüft und manuell gespeichert werden. Es gibt keine Aufzeichnung und keine automatische Gesprächsnotiz.

**E-Mail** benötigt ein separates Geschäftspostfach mit IMAP über TLS und eigenem Gesendet-Ordner. Den Abruf von privaten Konten und der Ticketzustellung trennen. Der automatische Abgleich läuft in beiden Varianten per CLI. Die Anleitung [Postfach einrichten](kommunikation-mail.md) beschreibt die Einrichtung und Auswahlregeln.

- **Auswahl in OpenXE** – Bei `KZ_MAIL_MODE=openxe` und eingerichtetem `KZ_MAIL_DIR` öffnet **Postfach** einen eigenen Tab. Dort kannst du Eingang und Gesendet durchsuchen, eine Textvorschau öffnen und einzelne Mails markieren. Die Auswahl gilt ausschließlich in OpenXE. Ein offener Entwurf in **Mein Tag** bleibt bestehen.
- **Auswahl in eM Client** – Bei `KZ_MAIL_MODE=server` (Standard) vorab mit `labels` prüfen, ob der Server die Etiketten erkennt. Die Postfachseite bleibt ausgeschaltet.

- **Bekannter Kunde** – Bei eindeutiger Hauptadresse, Kundennummer, E-Mail-Freigabe und passenden Rechten landen direkte Mails automatisch in der Akte. Ein Reparaturfall ist optional. Bei widersprüchlichem Bezug die Zuordnung prüfen.
- **Zuordnen** – Nach der Markierung einer direkten Mail mit `OpenXE` oder `OpenXE-Offen` kannst du den Kundenvorschlag prüfen und mit einem Klick bestätigen. Das Etikett allein legt keinen Kunden an. Nach der Zuordnung legt `OpenXE` den Eingang ohne Antwortaufgabe ab. Mit `OpenXE-Offen` bleibt eine Antwort fällig.
- **Antwort** – In eM Client antworten, dann den Versand synchronisieren oder **Als beantwortet markieren** wählen. Eine Zuordnung allein gilt nie als Antwort.

## Betrieb und Rücknahme

Die [Testanleitung](kommunikation-tests.md) verwendet nur eine isolierte Datenbank. Die Fixtures dürfen nie in einer Kundeninstallation ausgeführt werden. Die Modul- und CRM-Daten in die betriebliche Sicherungs- und Löschroutine aufnehmen. Beim Entfernen zuerst Mailjob und Gerätesender stoppen, Geräte widerrufen, Karten bereinigen, Benutzerrechte entziehen und die beiden Hook-Registrierungen sowie die Navigation für `kommunikation` deaktivieren. Danach den Modulcommit über den üblichen Integrationsweg zurücknehmen. Kein automatisches Löschen von Notizen, Protokollen, Maildaten oder Wiedervorlagen. Vor der Rücknahme noch benötigte geschützte Inhalte sichern, da sie ohne das Modul nicht in der Adressvorschau lesbar sind.
