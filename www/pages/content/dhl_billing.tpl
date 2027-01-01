<h2>DHL-Rechnungen</h2>
[DHL_MESSAGE]
<p><a href="https://geschaeftskunden.dhl.de/billing/invoice/overview?billing-q=PAKET" target="_blank" rel="noopener noreferrer">DHL-Rechnungsübersicht öffnen</a> und das PDF herunterladen. Für den Paketabgleich auch die Positionsdatei auswählen.</p>
<form method="post" enctype="multipart/form-data" action="index.php?module=lexwareoffice&amp;action=dhl">
  <fieldset>
    <legend>Rechnung importieren oder ergänzen</legend>
    <input type="hidden" name="token" value="[DHL_TOKEN]">
    <input type="hidden" name="operation" value="import">
    <div class="row">
      <div class="col-lg-4">
        <label>Rechnung (PDF)<br><input type="file" name="pdf" accept=".pdf"></label>
      </div>
      <div class="col-lg-4">
        <label>Positionen (ESN 216 TXT, CSV oder XLSX)<br><input type="file" name="positions" accept=".txt,.csv,.xlsx"></label>
      </div>
      <div class="col-lg-4">
        <label>Rechnungsnummer (optional)<br><input type="text" name="number" inputmode="numeric" pattern="\d*" value="[DHL_NUMBER]"></label>
      </div>
    </div>
    <p>PDF und Positionen können Sie gemeinsam oder einzeln importieren. Geben Sie die Rechnungsnummer an, falls sie in der Datei fehlt.</p>
    <input type="submit" class="btnBlue" value="Importieren"> Der Import sendet keine Daten an Lexware Office.
  </fieldset>
</form>
[DHL_CONTENT]
