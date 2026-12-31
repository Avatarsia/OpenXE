<h2>DHL-Einstellungen</h2>
[DHL_MESSAGE]
<p>Für den manuellen Import laden Sie PDF und Positionsdatei in der <a href="https://geschaeftskunden.dhl.de/billing/invoice/overview?billing-q=PAKET" target="_blank" rel="noopener noreferrer">DHL-Rechnungsübersicht</a> herunter. Unter <a href="index.php?module=lexwareoffice&amp;action=dhl">DHL-Rechnungen</a> können Sie die Dateien jederzeit ohne Einrichtung hochladen.</p>
<form method="post" action="index.php?module=lexwareoffice&amp;action=dhl&amp;settings=1">
  <input type="hidden" name="token" value="[DHL_TOKEN]">
  <input type="hidden" name="operation" value="settings">
  <fieldset [DHL_DISABLED]>
    <legend>Rechnungseingang</legend>
    <div class="row">
      <div class="col-lg-4">
        <label>Quelle<br>
          <select name="source" id="dhl-source">
            <option value="manual" [DHL_SELECT_MANUAL]>Nur manueller Upload</option>
            <option value="folder" [DHL_SELECT_FOLDER]>Lokaler Eingangsordner</option>
            <option value="sftp" [DHL_SELECT_SFTP]>SFTP-Abruf in den Eingangsordner</option>
          </select>
        </label>
      </div>
      <div class="col-lg-8" id="dhl-folder">
        <label>Unterordner für lokale Dateien und SFTP-Downloads<br>
          <code>[DHL_DIRECTORY]/</code><input type="text" name="folder" maxlength="64" value="[DHL_FOLDER]">
        </label>
      </div>
    </div>
    <p id="dhl-folder-help">OpenXE legt den Eingangsordner beim Speichern an. Legen Sie dort Rechnungen und Positionen mit derselben Rechnungsnummer ab, etwa <code>12345678.pdf</code> und <code>12345678.csv</code>.</p>
    <div id="dhl-sftp">
      <h3>SFTP-Zugang</h3>
      <p>Verwenden Sie einen separaten SFTP-Zugang. OpenXE meldet sich nicht im DHL-Portal an. Geben Sie hier kein Portalpasswort ein.</p>
      [DHL_SFTP_HINT]
      <div class="row">
        <div class="col-lg-4">
          <label>Verzeichnis-URL ohne Zugangsdaten<br>
            <input type="text" name="url" size="38" placeholder="sftp://server.example:22/rechnungen" value="[DHL_URL]">
          </label>
        </div>
        <div class="col-lg-4">
          <label>Benutzername<br><input type="text" name="username" autocomplete="off" value="[DHL_USERNAME]"></label>
        </div>
        <div class="col-lg-4">
          <label>Passwort<br><input type="password" name="password" autocomplete="new-password"></label>
          <p><strong>Zugangsdaten nur über HTTPS eingeben.</strong> [DHL_PASSWORD_HINT] Der Wechsel zu einer anderen Quelle löscht das gespeicherte Passwort.</p>
        </div>
      </div>
      <label>Fingerabdruck des Server-Schlüssels<br>
        <input type="text" name="fingerprint" size="54" placeholder="SHA256:…" value="[DHL_FINGERPRINT]">
      </label>
      <p>Übernehmen Sie den geprüften Fingerabdruck vom Serverbetreiber. Bei leerem Feld verwendet OpenXE die Datei <code>known_hosts</code> im Konfigurationsverzeichnis ([DHL_HOSTS]).</p>
    </div>
    <div id="dhl-lexware">
      <h3>Lexware Office</h3>
      <label><input type="checkbox" name="auto_send" value="1" [DHL_AUTO_SEND]> Neue PDFs beim automatischen Import an Lexware Office senden</label>
      <p>Der Versand nutzt den vorhandenen API-Schlüssel unter <a href="index.php?module=lexwareoffice&amp;action=edit">Lexware Office</a>. Automatisch versendet werden nur neue, eindeutig erkannte DHL- oder Post-Rechnungen mit eingebetteten Rechnungsdaten. Manuell hochgeladene Rechnungen senden Sie einzeln.</p>
    </div>
    <p id="dhl-forget" hidden>Beim Speichern wird das bisherige SFTP-Passwort gelöscht.</p>
    <input type="submit" class="btnBlue" value="DHL-Einstellungen speichern">
  </fieldset>
</form>
<script>
(function () {
  const source = document.getElementById('dhl-source');
  if (source.matches(':disabled')) {
    return;
  }
  const wasSftp = source.value === 'sftp';
  function refreshSource() {
    const manual = source.value === 'manual';
    const sftp = source.value === 'sftp';
    document.getElementById('dhl-folder').hidden = manual;
    document.getElementById('dhl-folder-help').hidden = manual;
    document.getElementById('dhl-lexware').hidden = manual;
    document.getElementById('dhl-sftp').hidden = !sftp;
    document.getElementById('dhl-forget').hidden = !wasSftp || sftp;
  }
  source.addEventListener('change', refreshSource);
  refreshSource();
}());
</script>
<h3>Einmalige Einrichtung auf dem Server</h3>
<p>Richten Sie <code>[DHL_DIRECTORY]</code> als geschütztes, dauerhaftes Verzeichnis außerhalb des Webroots ein (Modus <code>0700</code>). Web und Cron benötigen denselben Benutzer und dasselbe Verzeichnis. Den Pfad legen Sie mit <code>DHL_BILLING_CONFIG_DIR</code> für beide Prozesse fest. OpenXE speichert die Einstellungen dort in <code>.env</code>.</p>
<p>Für den automatischen Import aktivieren Sie nach der Einrichtung den Prozessstarter <strong>DHL Abrechnungsimport</strong> (CLI, alle 15 Minuten). Nach dem Upgrade ist er standardmäßig deaktiviert.</p>
