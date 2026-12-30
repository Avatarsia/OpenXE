<?php

// Run against an empty, disposable database named openxe_invoice_test.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../phpwf/plugins/class.mysql.php';
require __DIR__ . '/../www/lib/class.erpapi.php';

class InvoiceStockTestErp extends erpAPI
{
    public bool $quickRelease = false;

    public function GetTMP()
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR;
    }

    public function GetNextNummer($type, $projekt = '', $data = '', $nummernsperre = null)
    {
        return 'R-' . $data;
    }

    public function SetXMLRechnung($id) {}
    public function LieferscheinProtokoll($id, $text) {}
    public function SeriennummernCheckLieferscheinWarnung(int $lieferschein_id) {}
    public function SeriennummernCheckBenachrichtigung(int $artikel_id) {}
    public function Verbrauchslagervorhanden() { return false; }
    public function Firmendaten($field, $projekt = '', $clearcache = false)
    {
        return $field === 'schnellanlegen_ohnefreigabe' && $this->quickRelease ? 1 : 0;
    }

    public function RunHook($name, $parametercount = 0, &$parameter1 = null, &$parameter2 = null, &$parameter3 = null,
        &$parameter4 = null, &$parameter5 = null, &$parameter6 = null, &$parameter7 = null, &$parameter8 = null,
        &$parameter9 = null, &$parameter10 = null, &$parameter11 = null, &$parameter12 = null, &$parameter13 = null) {}
}

function expect($expected, $actual, string $message): void
{
    global $checks;
    if ($expected !== $actual) {
        throw new RuntimeException("$message: expected $expected, got $actual");
    }
    ++$checks;
}

$checks = 0;
$port = (int)getenv('OPENXE_TEST_DB_PORT');
$password = getenv('OPENXE_TEST_DB_PASSWORD');
if (!$port || !$password) {
    throw new RuntimeException('Set OPENXE_TEST_DB_PORT and OPENXE_TEST_DB_PASSWORD for a disposable database.');
}
$db = new DB('127.0.0.1', 'openxe_invoice_test', 'root', $password, null, $port);
$app = (object)[
    'DB' => $db,
    'User' => new class {
        public function GetName() { return 'Invoice stock test'; }
        public function GetAdresse() { return 1; }
        public function GetParameter($name) { return ''; }
    },
    'Container' => new class {
        public function get($name) { return new Psr\Log\NullLogger(); }
    },
];
$erp = new InvoiceStockTestErp($app);
if (($argv[1] ?? '') === '--book-delivery') {
    echo "ready\n";
    flush();
    $erp->LieferscheinAuslagern((int)$argv[2]);
    exit;
}

$db->Query('SET SESSION innodb_strict_mode = OFF');
$schema = file_get_contents(__DIR__ . '/../database/struktur.sql');
foreach (['projekt', 'adresse', 'artikel', 'auftrag', 'auftrag_position', 'rechnung', 'rechnung_position', 'lieferschein',
    'lieferschein_position', 'lager', 'lager_platz', 'lager_platz_inhalt', 'lager_platz_vpe', 'lager_bewegung', 'lager_reserviert',
    'objekt_lager_platz', 'lager_charge', 'chargen_log', 'lager_mindesthaltbarkeitsdatum', 'mhd_log', 'artikel_onlineshops', 'beleg_chargesnmhd',
    'lager_rechnung_lieferschein', 'sammelrechnung_position', 'rechnung_protokoll', 'zahlungsweisen'] as $table) {
    if (!preg_match('/^CREATE TABLE `' . $table . '` \([^;]+;/m', $schema, $match)) {
        throw new RuntimeException("Missing table $table in schema");
    }
    $db->Query($match[0]);
}

// The upgrader adds this column after loading struktur.sql.
$db->Query("ALTER TABLE lager_platz ADD kommissionierlager tinyint(1) NOT NULL DEFAULT 0");

$db->Query("INSERT INTO projekt (id) VALUES (1)");
$db->Query("INSERT INTO lager (id) VALUES (1)");
$db->Query("INSERT INTO lager_platz (id, lager, kurzbezeichnung) VALUES (1, 1, 'A1')");
$db->Query("INSERT INTO artikel (id, lagerartikel, seriennummern) VALUES (1, 1, 'keine'), (2, 0, 'keine'), (3, 1, 'keine')");
$db->Query("INSERT INTO lager_platz_inhalt (lager_platz, artikel, menge) VALUES (1, 1, 20)");
$db->Query("INSERT INTO auftrag (id, adresse, projekt, belegnr) VALUES (1, 1, 1, 'A-1'), (2, 1, 1, 'A-2')");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, auftragid, status)
    VALUES (1, 1, 1, 1, 'angelegt'), (2, 1, 1, 2, 'angelegt'), (3, 1, 1, 0, 'angelegt'), (4, 1, 1, 0, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge, sort)
    VALUES (1, 1, 1.5, 1), (1, 1, 0.5, 2), (1, 2, 2, 3), (2, 1, 3, 1), (3, 1, 1, 1), (3, 3, 1, 2), (4, 1, 2, 1)");

$stock = fn(): float => (float)$db->Select("SELECT SUM(menge) FROM lager_platz_inhalt WHERE artikel = 1");
$makeDelivery = static function (int $id, int $order, float $quantity) use ($db): void {
    $db->Query("INSERT INTO lieferschein (id, adresse, projekt, auftragid, belegnr, status)
        VALUES ($id, 1, 1, $order, 'L-$id', 'freigegeben')");
    $db->Query("INSERT INTO lieferschein_position (lieferschein, artikel, menge) VALUES ($id, 1, $quantity)");
};

$db->Query('UPDATE rechnung SET ist = 20.00 WHERE id = 1');
$erp->BelegFreigabe('rechnung', 1);
expect('20.00', (string)$db->Select('SELECT angezahlt FROM rechnung WHERE id = 1'), 'Invoice release captures the advance payment');
expect(18.0, $stock(), 'Invoice release debits both stock positions by default');
expect(0, (int)$db->Select('SELECT COUNT(*) FROM lager_bewegung WHERE artikel = 2'), 'Services stay unbooked');
$db->Query('UPDATE rechnung SET ist = 226.00 WHERE id = 1');
$erp->BelegFreigabe('rechnung', 1);
expect('20.00', (string)$db->Select('SELECT angezahlt FROM rechnung WHERE id = 1'), 'Later payments do not change the issued invoice');
expect(18.0, $stock(), 'Release retry is idempotent');

$makeDelivery(1, 1, 1);
$erp->LieferscheinAuslagern(1);
expect(18.0, $stock(), 'A later partial delivery uses the invoice debit');
$makeDelivery(2, 1, 2);
$erp->LieferscheinAuslagern(2);
expect(17.0, $stock(), 'A second delivery debits only the quantity still open');
$erp->LieferscheinAuslagern(2);
expect(17.0, $stock(), 'Retry of a delivery credited by an invoice is idempotent');

$makeDelivery(3, 2, 3);
$erp->LieferscheinAuslagern(3);
$erp->BelegFreigabe('rechnung', 2);
expect(14.0, $stock(), 'A delivery created before release owns stock posting');

$erp->BelegFreigabe('rechnung', 3);
expect('freigegeben', $db->Select('SELECT status FROM rechnung WHERE id = 3'), 'Shortage does not block release');
expect('R-3', $db->Select('SELECT belegnr FROM rechnung WHERE id = 3'), 'Invoice receives its number despite shortage');
expect(1, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 3'), 'Invoice is locked despite shortage');
expect(14.0, $stock(), 'Shortage rolls back any debit already made');
expect(true, str_contains($erp->RechnungLagerwarnung(3), 'Artikel-ID: 3'), 'Invoice records the shortage warning');
expect(true, $erp->RechnungLagerAenderungenGesperrt(3), 'Shortage prevents lifting write protection');
$erp->BelegFreigabe('rechnung', 3);
expect(1, (int)$db->Select("SELECT COUNT(*) FROM rechnung_protokoll WHERE rechnung = 3 AND grund LIKE 'Fehlbestand:%'"),
    'Repeated release does not duplicate the warning');

$db->Query('UPDATE projekt SET rechnung_lagerentnahme = 0 WHERE id = 1');
$erp->BelegFreigabe('rechnung', 4);
expect(14.0, $stock(), 'Project opt-out releases without debiting stock');
$db->Query("UPDATE projekt SET rechnung_lagerentnahme = 1 WHERE id = 1");
$db->Query("INSERT INTO zahlungsweisen (type, bezeichnung, freitext, modul, einstellungen_json, aktiv, projekt, automatischbezahlt)
    VALUES ('stockpaid', 'Test', '', '', '{}', 1, 1, 1)");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status, zahlungsstatus, zahlungsweise)
    VALUES (5, 1, 1, 'angelegt', 'offen', 'stockpaid')");
$erp->quickRelease = true;
$erp->SchnellFreigabe('rechnung', 5);
expect('angelegt', $db->Select('SELECT status FROM rechnung WHERE id = 5'), 'Empty invoice stays a draft');
expect('offen', $db->Select('SELECT zahlungsstatus FROM rechnung WHERE id = 5'), 'An empty draft cannot be paid');
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (5, 1, 2)");
$erp->SchnellFreigabe('rechnung', 5);
expect(12.0, $stock(), 'Quick release with positions debits stock');
expect('bezahlt', $db->Select('SELECT zahlungsstatus FROM rechnung WHERE id = 5'), 'Release applies the payment method');
$erp->BelegFreigabe('rechnung', 5);
expect(1, (int)$db->Select("SELECT COUNT(*) FROM rechnung_protokoll WHERE rechnung = 5 AND grund LIKE 'Automatisch als bezahlt%'"),
    'Repeated release logs only one automatic payment');

$makeDelivery(4, 0, 2);
$db->Query('UPDATE lieferschein SET rechnungid = 5 WHERE id = 4');
$erp->LieferscheinAuslagern(4);
expect(12.0, $stock(), 'Explicitly linked delivery does not debit a standalone invoice twice');

$makeDelivery(5, 0, 1);
$erp->LieferscheinAuslagern(5);
expect(11.0, $stock(), 'Unrelated delivery of the same article still debits stock');

$db->Query("INSERT INTO rechnung (id, adresse, projekt, status, lieferschein) VALUES (6, 1, 1, 'angelegt', 6)");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (6, 1, 1)");
$makeDelivery(6, 0, 1);
$db->Query("UPDATE lieferschein SET status = 'angelegt' WHERE id = 6");
$erp->BelegFreigabe('rechnung', 6);
expect(11.0, $stock(), 'Existing linked draft delivery owns the stock posting');
$erp->LieferscheinAuslagern(6);
expect(10.0, $stock(), 'Delivery linked from the invoice debits once');

$db->Query("INSERT INTO artikel (id, lagerartikel, seriennummern, chargenverwaltung)
    VALUES (4, 1, 'keine', 1), (5, 1, 'vomprodukteinlagern', 0)");
$db->Query("INSERT INTO lager_platz_inhalt (lager_platz, artikel, menge) VALUES (1, 4, 2), (1, 5, 2)");
$db->Query("INSERT INTO lager_charge (artikel, lager_platz, menge, charge) VALUES (4, 1, 1, 'CH-1')");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status)
    VALUES (7, 1, 1, 'angelegt'), (8, 1, 1, 'angelegt'), (9, 1, 1, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (7, 4, 1), (8, 4, 1), (9, 5, 1)");
$erp->BelegFreigabe('rechnung', 7);
expect(1.0, (float)$db->Select('SELECT SUM(menge) FROM lager_platz_inhalt WHERE artikel = 4'), 'Batch item debits base stock');
expect(0.0, (float)$db->Select('SELECT SUM(menge) FROM lager_charge WHERE artikel = 4'), 'Batch item debits the batch');
$erp->BelegFreigabe('rechnung', 8);
expect('freigegeben', $db->Select('SELECT status FROM rechnung WHERE id = 8'), 'Batch shortage does not block release');
expect(true, str_contains($erp->RechnungLagerwarnung(8), 'Artikel-ID: 4'), 'Batch shortage is recorded');
$db->Query("UPDATE rechnung SET zahlungsweise = 'stockpaid', zahlungsstatus = 'offen' WHERE id = 9");
foreach ([9] as $invoice) {
    try {
        $erp->BelegFreigabe('rechnung', $invoice);
        throw new LogicException('Invoice release accepted incomplete tracking information');
    } catch (DomainException $e) {
        expect('angelegt', $db->Select("SELECT status FROM rechnung WHERE id = $invoice"), 'Tracking failure leaves invoice as draft');
        expect('offen', $db->Select("SELECT zahlungsstatus FROM rechnung WHERE id = $invoice"), 'Failed release cannot mark an invoice paid');
    }
}
expect(1.0, (float)$db->Select('SELECT SUM(menge) FROM lager_platz_inhalt WHERE artikel = 4'), 'Missing batch rolls back physical debit');
expect(2.0, (float)$db->Select('SELECT SUM(menge) FROM lager_platz_inhalt WHERE artikel = 5'), 'Serial tracked stock is retained');
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (10, 1, 1, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (10, 1, 2)");
$erp->BelegFreigabe('rechnung', 10);
$makeDelivery(7, 0, 2);
$makeDelivery(8, 0, 2);
$db->Query('UPDATE rechnung SET lieferschein = 7 WHERE id = 10');
$db->Query('UPDATE lieferschein SET rechnungid = 10 WHERE id = 8');
$erp->LieferscheinAuslagern(7);
$erp->LieferscheinAuslagern(8);
expect(6.0, $stock(), 'Two delivery links can only use one invoice debit');
$erp->LieferscheinAuslagern(8);
expect(6.0, $stock(), 'Delivery still cannot debit twice after its credit pool is exhausted');

$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (11, 1, 1, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (11, 1, 3)");
$pos = $db->GetInsertID();
$db->Query("INSERT INTO sammelrechnung_position (rechnung, rechnung_position_id, lieferschein_position_id, menge)
    SELECT 11, $pos, id, 1 FROM lieferschein_position WHERE lieferschein = 5");
$erp->BelegFreigabe('rechnung', 11);
expect(4.0, $stock(), 'Collective invoice debits only the part not linked to a delivery');
expect(1, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 11'), 'Stock posting protects invoice quantities');
$db->Query("INSERT INTO auftrag (id, adresse, projekt, belegnr) VALUES (3, 1, 1, 'A-3')");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, auftragid, status) VALUES (12, 1, 1, 3, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (12, 1, 1)");
$db->Query('START TRANSACTION');
$erp->BelegFreigabe('rechnung', 12);

$deliveryDb = $db->getClone();
$deliveryDb->Query("INSERT INTO lieferschein (id, rechnungid, adresse, projekt, belegnr, status)
    VALUES (9, 12, 1, 1, 'L-9', 'freigegeben')");
$deliveryDb->Query('INSERT INTO lieferschein_position (lieferschein, artikel, menge) VALUES (9, 1, 1)');
$worker = proc_open([PHP_BINARY, __FILE__, '--book-delivery', '9'], [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);
expect("ready\n", str_replace("\r", '', fgets($pipes[1])), 'Concurrent delivery worker starts');
$deadline = microtime(true) + 5;
do {
    $lockOwner = $deliveryDb->Select("SELECT IS_USED_LOCK(SHA2(CONCAT(DATABASE(), ':beleg-lagerentnahme'), 256))");
    if ($lockOwner) {
        break;
    }
    usleep(10000);
} while (microtime(true) < $deadline);
$db->Query('COMMIT');
$error = stream_get_contents($pipes[2]);
foreach ($pipes as $pipe) {
    fclose($pipe);
}
expect(0, proc_close($worker), 'Concurrent delivery completes ' . $error);
expect(true, (bool)$lockOwner, 'Delivery reached its lock before the invoice committed');
expect(3.0, $stock(), 'Delivery sees the committed invoice debit and does not debit again');

try {
    $erp->LieferscheinAuslagern(3, belegtyp: 'auftrag');
    throw new LogicException('Pre-picking accepted an already debited invoice');
} catch (DomainException $e) {
    expect(3.0, $stock(), 'Pre-picking does not debit an already posted invoice');
}

$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (13, 1, 1, 'angelegt')");
$db->Query('INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (13, 1, 2)');
$erp->BelegFreigabe('rechnung', 13);
expect(1.0, $stock(), 'First release books without an explicit finalization');
expect(true, method_exists($erp, 'RechnungLagerEntsperren'), 'Stock unlock is available');
$erp->RechnungLagerEntsperren(13);
expect(3.0, $stock(), 'Unlock restores the original withdrawal');
expect(0, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 13'), 'Unlocked positions are editable');
expect('R-13', $db->Select('SELECT belegnr FROM rechnung WHERE id = 13'), 'Unlock preserves the invoice number');
$erp->RechnungLagerEntsperren(13);
expect(3.0, $stock(), 'Retrying unlock returns nothing twice');
$db->Query('UPDATE rechnung_position SET menge = 0.75 WHERE rechnung = 13');
$erp->RechnungLagerErneutBuchen(13);
expect(2.25, $stock(), 'Finalization books the edited quantity');
expect(1, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 13'), 'Finalization locks positions');
$erp->RechnungLagerErneutBuchen(13);
expect(2.25, $stock(), 'Finalization retry preserves stock');

$erp->RechnungLagerEntsperren(13);
$db->Query('UPDATE rechnung_position SET menge = 10 WHERE rechnung = 13');
$erp->RechnungLagerErneutBuchen(13);
expect(3.0, $stock(), 'Shortage leaves no partial debit');
expect(true, str_contains($erp->RechnungLagerwarnung(13), 'Artikel-ID: 1'), 'Shortage after editing is visible');
$erp->RechnungLagerEntsperren(13);
$db->Query('UPDATE rechnung_position SET menge = 1.5 WHERE rechnung = 13');
$erp->RechnungLagerErneutBuchen(13);
expect(1.5, $stock(), 'Second correction books its current quantity');
expect('', $erp->RechnungLagerwarnung(13), 'Successful correction clears the active shortage warning');

$erp->RechnungLagerEntsperren(7);
expect(1.0, (float)$db->Select("SELECT SUM(menge) FROM lager_charge WHERE artikel = 4 AND lager_platz = 1 AND charge = 'CH-1'"),
    'Unlock restores the exact batch and bin');
$erp->RechnungLagerErneutBuchen(7);
expect(0.0, (float)$db->Select('SELECT SUM(menge) FROM lager_charge WHERE artikel = 4'), 'Finalization debits the batch once');

$db->Query("INSERT INTO lager_platz (id, lager, kurzbezeichnung) VALUES (2, 1, 'A2')");
$db->Query("INSERT INTO artikel (id, lagerartikel, seriennummern, mindesthaltbarkeitsdatum, chargenverwaltung)
    VALUES (6, 1, 'keine', 1, 1)");
$db->Query('INSERT INTO lager_platz_inhalt (lager_platz, artikel, menge) VALUES (2, 6, 1)');
$db->Query("INSERT INTO lager_charge (artikel, lager_platz, menge, charge) VALUES (6, 2, 1, 'CH-2')");
$db->Query("INSERT INTO lager_mindesthaltbarkeitsdatum (artikel, lager_platz, menge, mhddatum, charge)
    VALUES (6, 2, 1, '2030-01-15', 'CH-2')");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (14, 1, 1, 'angelegt')");
$db->Query('INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (14, 6, 1)');
$erp->BelegFreigabe('rechnung', 14);
$mhdStock = fn(): float => (float)$db->Select("SELECT SUM(menge) FROM lager_mindesthaltbarkeitsdatum
    WHERE artikel = 6 AND lager_platz = 2 AND mhddatum = '2030-01-15' AND charge = 'CH-2'");
expect(0.0, $mhdStock(), 'First release debits the dated batch');
$erp->RechnungLagerEntsperren(14);
expect(1.0, $mhdStock(), 'Unlock restores the date, batch, and bin together');
$erp->RechnungLagerErneutBuchen(14);
expect(0.0, $mhdStock(), 'Re-finalization debits the dated batch again');

$erp->RechnungLagerEntsperren(1);
expect(1.5, $stock(), 'Delivery quantities already fulfilled from invoice stock stay withdrawn');
$erp->RechnungLagerErneutBuchen(1);
expect(1.5, $stock(), 'Re-finalization preserves stock owned by deliveries');

$db->Query('INSERT INTO lager_platz_inhalt (lager_platz, artikel, menge) VALUES (2, 1, 5)');
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (15, 1, 1, 'angelegt')");
$db->Query('INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (15, 1, 2)');
$erp->BelegFreigabe('rechnung', 15);
$makeDelivery(10, 0, 1);
$db->Query('UPDATE lieferschein SET rechnungid = 15 WHERE id = 10');
$erp->LieferscheinAuslagern(10);
expect(4.5, $stock(), 'Partial delivery uses one of two withdrawn units');
$erp->RechnungLagerEntsperren(15);
expect(5.5, $stock(), 'Unlock restores only the undelivered unit');
expect(1.0, (float)$db->Select("SELECT SUM(o.menge) FROM objekt_lager_platz o
    JOIN rechnung_position p ON p.id = o.parameter
    WHERE o.objekt = 'rechnung' AND p.rechnung = 15 AND o.artikel = 1"), 'Delivered unit keeps its position allocation');
$db->Query('UPDATE rechnung_position SET menge = 3 WHERE rechnung = 15');
$erp->RechnungLagerErneutBuchen(15);
expect(3.5, $stock(), 'Finalization debits two open units after crediting the delivered unit');
$erp->LieferscheinAuslagern(10);
expect(3.5, $stock(), 'Retry of the credited delivery preserves the corrected stock');

$erp->RechnungLagerEntsperren(3);
expect(3.5, $stock(), 'Unlock after the original release shortage returns no stock');
$db->Query('DELETE FROM rechnung_position WHERE rechnung = 3 AND artikel = 3');
$db->Query('INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (3, 5, 1)');
try {
    $erp->RechnungLagerErneutBuchen(3);
    throw new LogicException('Finalization accepted incomplete serial tracking');
} catch (DomainException $e) {
    expect(3.5, $stock(), 'Tracking failure rolls back finalization');
    expect(0, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 3'), 'Tracking failure leaves corrections editable');
}
$db->Query('DELETE FROM rechnung_position WHERE rechnung = 3 AND artikel = 5');
$erp->RechnungLagerErneutBuchen(3);
expect(2.5, $stock(), 'Finalization after deleting the unavailable article books the remaining item');
expect('', $erp->RechnungLagerwarnung(3), 'The original shortage is resolved');

$erp->RechnungLagerEntsperren(15);
expect(4.5, $stock(), 'Second unlock restores the two unallocated units');
$db->Query("UPDATE lieferschein SET status = 'storniert' WHERE id = 10");
$db->Query('UPDATE rechnung_position SET menge = 1.5 WHERE rechnung = 15');
$erp->RechnungLagerErneutBuchen(15);
expect(4.0, $stock(), 'Delivery cancellation during editing frees its credit before finalization');

$db->Query("INSERT INTO artikel (id, lagerartikel, seriennummern) VALUES (7, 1, 'keine')");
$db->Query('INSERT INTO lager_platz_vpe (id, lager_platz, artikel, menge) VALUES (1, 2, 7, 2), (2, 2, 7, 3)');
$db->Query('INSERT INTO lager_platz_inhalt (lager_platz, artikel, lager_platz_vpe, menge) VALUES (2, 7, 1, 2), (2, 7, 2, 3)');
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (16, 1, 1, 'angelegt')");
$db->Query('INSERT INTO rechnung_position (rechnung, artikel, menge) VALUES (16, 7, 5)');
$erp->BelegFreigabe('rechnung', 16);
$vpeStock = fn(int $vpe): float => (float)$db->Select("SELECT SUM(menge) FROM lager_platz_inhalt
    WHERE artikel = 7 AND lager_platz = 2 AND lager_platz_vpe = $vpe");
foreach ([1, 2] as $cycle) {
    expect(0.0, $vpeStock(1) + $vpeStock(2), "Release consumes both packages in cycle $cycle");
    $erp->RechnungLagerEntsperren(16);
    expect(2.0, $vpeStock(1), "Unlock restores the first package in cycle $cycle");
    expect(3.0, $vpeStock(2), "Unlock restores the second package in cycle $cycle");
    $erp->RechnungLagerErneutBuchen(16);
}
expect(0.0, $vpeStock(1) + $vpeStock(2), 'Second finalization consumes the packages');

require __DIR__ . '/rechnung-lagerentnahme-ui.php';
echo "$checks invoice stock integration checks passed.\n";
