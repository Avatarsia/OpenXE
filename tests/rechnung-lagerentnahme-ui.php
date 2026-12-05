<?php

// Included by rechnung-lagerentnahme.php after the inventory checks.
require_once __DIR__ . '/../www/pages/rechnung.php';

class RechnungPDFCustom
{
    public static array $copies = [];
    public static bool $failOnSecondCopy = false;
    private $app;
    private int $id;

    public function __construct($app, $project) { $this->app = $app; }
    public function GetRechnung($id) { $this->id = $id; }
    public function displayTMP() { return tempnam(sys_get_temp_dir(), 'invoice-ui'); }
    public function ArchiviereDocument($readonly, $force)
    {
        if (self::$failOnSecondCopy && count(self::$copies) === 1) {
            throw new RuntimeException('Simulated archive failure');
        }
        self::$copies[] = $this->app->DB->Select("SELECT strasse FROM rechnung WHERE id = $this->id");
        $this->app->DB->Update("UPDATE rechnung SET schreibschutz = 1 WHERE id = $this->id");
    }
}

$ui = clone $app;
$ui->Secure = new class {
    public string $token = '';
    public function GetGET($name) { return 99; }
    public function GetPOST($name) { return $this->token; }
};
$ui->Location = new class { public function execute($url) {} };
$ui->Tpl = new class {
    public string $html = 'Dokument versenden';
    public function Add($target, $text) { $this->html .= $text; }
};
$ui->erp = new class($ui) extends InvoiceStockTestErp {
    public bool $allowed = true;
    public function DokumentAbschicken() {}
    public function RechteVorhanden($module, $action) {
        return $this->allowed && $module === 'rechnung' && $action === 'schreibschutz';
    }
};
$page = new class($ui) extends Rechnung {
    public $app;
    public function __construct($app) { $this->app = $app; }
    public function RechnungMenu() {}
    public function renderNotice() { $this->RechnungSchreibschutzHinweis(99, true); }
};

// The upgrader supplies the document-format flag after loading struktur.sql.
$db->Query("ALTER TABLE rechnung ADD xmlrechnung int(1) DEFAULT 0");
$db->Query("INSERT INTO rechnung (id, adresse, projekt, status) VALUES (99, 1, 1, 'angelegt')");
$db->Query("INSERT INTO rechnung_position (rechnung, artikel, menge, sort) VALUES (99, 1, 1, 1)");
$db->Query("INSERT INTO lager_platz_inhalt (lager_platz, artikel, menge) VALUES (1, 1, 10)");
$baseline = $stock();
$ui->erp->BelegFreigabe('rechnung', 99);
expect($baseline - 1, $stock(), 'UI fixture has an active invoice debit');
$ui->erp->RechnungProtokoll(99, 'Fehlbestand: test <message>');
$page->renderNotice();
expect(true, str_contains($ui->Tpl->html, 'Dokument versenden'), 'Existing dispatch notice remains visible');
expect(true, str_contains($ui->Tpl->html, 'Fehlbestand: test &lt;message&gt;'), 'Shortage notice is escaped and visible');
expect(true, str_contains($ui->Tpl->html, 'Schreibschutz entfernen'), 'Unlock action coexists with the shortage');
preg_match('/name="token" value="([^"]+)"/', $ui->Tpl->html, $token);
$page->RechnungSchreibschutz();
expect($baseline - 1, $stock(), 'A request without the POST token cannot reverse inventory');
$ui->Secure->token = $token[1];
$ui->erp->allowed = false;
$page->RechnungSchreibschutz();
expect($baseline - 1, $stock(), 'A token does not grant the write-protection permission');
$ui->erp->allowed = true;
$ui->Tpl->html = '';
$page->renderNotice();
preg_match('/name="token" value="([^"]+)"/', $ui->Tpl->html, $token);
$ui->Secure->token = $token[1];
$ui->Tpl->html = '';
$page->renderNotice(); // A second view must not invalidate the first form.
$page->RechnungSchreibschutz();
expect($baseline, $stock(), 'Authorized POST unlocks and restores inventory');
expect(PHP_SESSION_NONE, session_status(), 'Unlock releases the session lock after the POST');
session_start();
expect(false, isset($_SESSION['rechnung_schreibschutz_99']), 'Successful POST consumes the persisted token');
session_write_close();
$db->Query("UPDATE rechnung SET strasse = 'Neue Adresse' WHERE id = 99");
$page->RechnungAbschicken();
expect($baseline, $stock(), 'Opening the dispatch dialog leaves inventory available');
expect(0, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 99'), 'Opening the dispatch dialog preserves editability');

RechnungPDFCustom::$failOnSecondCopy = true;
$page->RechnungArchivierePDF();
expect(0, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 99'), 'A failed second PDF rolls back the first PDF lock');
expect(1, (int)$db->Select('SELECT lager_neubuchung FROM rechnung WHERE id = 99'), 'Failed PDF leaves rebooking pending');
expect($baseline, $stock(), 'Failed archive does not consume stock');
RechnungPDFCustom::$failOnSecondCopy = false;
RechnungPDFCustom::$copies = [];
$page->RechnungArchivierePDF();
expect(['Neue Adresse', 'Neue Adresse'], RechnungPDFCustom::$copies, 'Both PDF variants contain the corrected address');
expect($baseline - 1, $stock(), 'Successful manual archive rebooks inventory');
expect(1, (int)$db->Select('SELECT schreibschutz FROM rechnung WHERE id = 99'), 'Successful manual archive locks the document');
$page->RechnungArchivierePDF();
expect($baseline - 1, $stock(), 'Repeated manual archive preserves the inventory balance');
