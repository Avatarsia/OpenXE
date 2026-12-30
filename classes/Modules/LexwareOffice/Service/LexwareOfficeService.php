<?php

declare(strict_types=1);

namespace Xentral\Modules\LexwareOffice\Service;

use erpAPI;
use Xentral\Components\Database\Database;
use Xentral\Components\Document\DocumentDataService;
use Xentral\Components\Logger\Logger;
use Xentral\Modules\LexwareOffice\Bootstrap;
use Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException;

final class LexwareOfficeService
{
    /**
     * Lexware contacts-search requires at least 3 characters for name/email filters.
     */
    private const LEXWARE_MIN_SEARCH_LENGTH = 3;

    private LexwareOfficePayloadMapper $mapper;

    public function __construct(
        private Database $db,
        private LexwareOfficeConfigService $config,
        private LexwareOfficeApiClient $client,
        private Logger $logger,
        private ?erpAPI $erp = null,
        ?LexwareOfficePayloadMapper $mapper = null
    ) {
        $this->mapper = $mapper ?? new LexwareOfficePayloadMapper($this->erp, $this->logger);
    }

    public function hasApiKey(): bool
    {
        return $this->config->hasApiKey();
    }

    public function saveApiKey(string $apiKey): void
    {
        // Lazy-Migration: beim ersten Speichern eines API-Keys stellen wir sicher,
        // dass die Idempotenz-Spalten (lexware_contact_id, lexware_invoice_id,
        // lexware_uploaded_at) existieren. ensureSchema() ist idempotent via
        // SHOW COLUMNS-Check, also unbedenklich bei wiederholten Saves.
        Bootstrap::ensureSchema($this->db);
        $this->config->saveApiKey($apiKey);
    }

    public function deleteApiKey(): void
    {
        $this->config->deleteApiKey();
    }

    /**
     * Liefert die konfigurierte Default-Erloeskategorie (Voucher categoryId)
     * fuer die Settings-UI. Faellt intern auf den neutralen Default zurueck.
     */
    public function getDefaultCategoryId(): string
    {
        return $this->config->getDefaultCategoryId();
    }

    /**
     * Speichert die Default-Erloeskategorie aus der Settings-UI. Leerer String
     * setzt auf den Default zurueck; ein nicht-UUID-Wert wirft eine Exception.
     */
    public function saveDefaultCategoryId(string $id): void
    {
        $this->config->saveDefaultCategoryId($id);
    }

    /**
     * @param int $invoiceId
     *
     * @return array
     */
    public function pushInvoice(int $invoiceId): array
    {
        $apiKey = $this->config->getApiKey();
        if (empty($apiKey)) {
            throw new LexwareOfficeException('Es ist kein Lexware Office API-Schlüssel hinterlegt.');
        }

        $invoice = $this->fetchInvoice($invoiceId);
        if (empty($invoice)) {
            throw new LexwareOfficeException('Rechnung wurde nicht gefunden.');
        }

        // NOTE: Zwischen diesem Pre-Check und persistInvoiceMapping() existiert ein
        // kleines Race-Window. Akzeptiert fuer den manuellen UI-Trigger (Klick auf
        // "An Lexware Office senden"). Bei automatisiertem Bulk-Upload muesste hier
        // ein Row-Lock oder eine separate Status-Spalte mit UPDATE ... WHERE
        // lexware_invoice_id IS NULL ergaenzt werden.
        if (!empty($invoice['lexware_invoice_id'])) {
            throw new LexwareOfficeException(
                sprintf(
                    'Rechnung wurde bereits an Lexware Office uebertragen (Beleg-ID: %s, am %s).',
                    $invoice['lexware_invoice_id'],
                    $invoice['lexware_uploaded_at'] ?? 'unbekannt'
                )
            );
        }

        $positions = $this->fetchPositions($invoiceId);
        if (empty($positions)) {
            throw new LexwareOfficeException('Die Rechnung enthält keine Positionen.');
        }

        $type = $invoice['xmlrechnung'] ?? 0;
        $isXml = $this->erp !== null && $this->erp->GetXMLRechnungstypenDoctypeFromDBValueIsXML($type);
        if ($isXml) {
            // Dieselbe Steuerermittlung und Cent-Rundung pro Zeile wie im ausgestellten XML.
            $documents = new DocumentDataService((object)['erp' => $this->erp]);
            $lines = $documents->calculateDocument('rechnung', $invoice, $positions)['positionen'];
            $positions = [];
            foreach ($lines as $line) {
                if (empty($line['optional']) && empty($line['nicht_einrechnen'])) {
                    // Der Mapper darf Menge und Rabatt nicht erneut anwenden.
                    $positions[] = ['preis' => $line['umsatz_netto_gesamt'], 'menge' => 1, 'rabatt' => 0] + $line;
                }
            }
        }

        // Vor jedem Kontakt-Lookup einmalig mappen und gegen das Original pruefen.
        // Beim Kontaktwechsel bleibt der gepruefte Beleg unveraendert.
        $payload = $this->mapper->mapVoucherPayload(
            $invoice,
            $positions,
            '',
            $this->config->getDefaultCategoryId()
        );
        $xml = null;
        $withPdf = true;
        if ($isXml) {
            $xml = $this->readArchivedXml($invoiceId, $invoice, $payload);
            $payload['dueDate'] = $xml['dueDate'] ?? $payload['dueDate'];
            $withPdf = $this->erp->GetXMLRechnungstypFromDBValueHasPDF($type);
        } elseif ($this->erp === null && (int)$type > 0) {
            throw new LexwareOfficeException('XML-Rechnung kann ohne erpAPI nicht gelesen werden.');
        }
        $pdf = $withPdf ? $this->ensureArchivedPdf('rechnung', $invoiceId, $invoice) : null;

        $contactId = $this->resolveContact($apiKey, $invoice);
        $payload['contactId'] = $contactId;

        // D1: Deterministischer Idempotency-Key aus OpenXE-Invoice-ID + Belegnr.
        // Falls persistInvoiceMapping() nach erfolgreichem createVoucher() fehlschlaegt
        // und der User den Upload erneut ausloest, dedupliziert Lexware serverseitig
        // auf diesem Key (best effort — Header ist in der public Doku nicht
        // explizit bestaetigt, aber ein sicherer No-Op falls ignoriert).
        $idempotencyKey = sprintf('openxe-rechnung-%d-%s', $invoiceId, $invoice['belegnr'] ?? '');
        try {
            $invoiceResponse = $this->client->createVoucher($apiKey, $payload, $idempotencyKey);
        } catch (LexwareOfficeException $e) {
            // D2: Self-Heal bei toter persistierter contactId. Wenn wir eine
            // persistierte adresse.lexware_contact_id hatten und Lexware sie
            // mit 400/404 ablehnt, wurde der Kontakt vermutlich in Lexware
            // geloescht. Stale ID nullen, neu aufloesen, einmalig erneut versuchen.
            $persistedContactId = trim((string)($invoice['adresse_lexware_contact_id'] ?? ''));
            $status = $e->getCode();
            if ($persistedContactId !== '' && in_array($status, [400, 404], true)) {
                $this->logger->warning(
                    'Lexware Office: persistierte Contact-ID abgelehnt, Self-Heal-Versuch',
                    [
                        'invoice_id' => $invoiceId,
                        'stale_contact_id' => $persistedContactId,
                        'status' => $status,
                        'error' => $e->getMessage(),
                    ]
                );
                if (!empty($invoice['adresse'])) {
                    try {
                        $this->db->perform(
                            'UPDATE `adresse` SET `lexware_contact_id` = NULL WHERE `id` = :id',
                            ['id' => (int)$invoice['adresse']]
                        );
                    } catch (\Throwable $dbError) {
                        // Nicht blockierend, aber loggen. Der Retry laeuft trotzdem,
                        // da wir unten das In-Memory-Invoice-Array zuruecksetzen.
                        $this->logger->warning(
                            'Lexware Office: Konnte stale contact-ID nicht loeschen',
                            [
                                'adresse_id' => $invoice['adresse'],
                                'error' => $dbError->getMessage(),
                            ]
                        );
                    }
                }
                // In-Memory Invoice-Array aktualisieren, damit resolveContact()
                // Stufe 0 (persistierte ID) ueberspringt.
                $invoice['adresse_lexware_contact_id'] = '';
                $contactId = $this->resolveContact($apiKey, $invoice);
                $payload['contactId'] = $contactId;
                $invoiceResponse = $this->client->createVoucher($apiKey, $payload, $idempotencyKey);
            } else {
                throw $e;
            }
        }

        $lexwareInvoiceId = $this->assertInvoiceCreated($invoiceResponse);

        // Mapping persistieren fuer Idempotenz und Dedup
        $this->persistInvoiceMapping($invoiceId, $lexwareInvoiceId);
        if (!empty($invoice['adresse']) && empty($invoice['adresse_lexware_contact_id'])) {
            $this->persistContactMapping((int)$invoice['adresse'], $contactId);
        }

        // Bei Teilfehlern bleibt die Beleg-ID erhalten. Auch beim Stapel-Upload
        // darf ein fehlendes Original nicht als Erfolg gelten.
        $errors = [];
        if ($xml !== null) {
            try {
                $this->client->uploadXmlToVoucher($apiKey, $lexwareInvoiceId, $xml['filename'], $xml['contents']);
            } catch (\Throwable $e) {
                $errors[] = 'XML-Upload fehlgeschlagen: '.$e->getMessage();
            }
        }
        $pdfUploadError = $pdf ? $this->tryUploadInvoicePdf($apiKey, $invoiceId, $lexwareInvoiceId, $pdf) : null;
        if ($xml !== null && $pdfUploadError !== null) {
            $errors[] = $pdfUploadError;
        }
        if ($errors) {
            throw new LexwareOfficeException(sprintf(
                'Lexware-Beleg %s wurde angelegt. Bitte Anhaenge dort pruefen und ergaenzen. %s',
                $lexwareInvoiceId,
                implode(' ', $errors)
            ));
        }

        // B1/D5: notice enthaelt nur IDs, damit im Produktions-Logfile keine
        // Kunden-PII (Name, Adresse, Email, Telefon, Rechnungsposten) landen.
        // Troubleshooting-Details liegen im debug-Kanal und koennen temporaer
        // aktiviert werden, wenn noetig.
        $this->logger->notice(
            'Rechnung an Lexware Office gesendet',
            [
                'invoice_id' => $invoiceId,
                'lexware_invoice_id' => $lexwareInvoiceId,
                'contact_id' => $contactId,
            ]
        );
        $this->logger->debug(
            'Lexware Office payload details',
            [
                'invoice_id' => $invoiceId,
                'lexware_invoice_id' => $lexwareInvoiceId,
                'lexware_response' => $invoiceResponse,
                'lexware_payload' => $payload,
            ]
        );

        return [
            'invoiceId' => $lexwareInvoiceId,
            'contactId' => $contactId,
            'response' => $invoiceResponse,
            'pdfUploadError' => $pdfUploadError,
        ];
    }

    private function protectedDocumentPath(string $table, int $id, string $filename): ?string
    {
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT v.id
               FROM datei_stichwoerter s
               JOIN datei d ON d.id = s.datei
               JOIN datei_version v ON v.datei = d.id
              WHERE s.subjekt = :subject AND s.objekt = :object AND s.parameter = :document
                AND d.geschuetzt = 1 AND COALESCE(d.geloescht, 0) = 0
                AND v.dateiname = :filename
                AND v.version = (SELECT MAX(n.version) FROM datei_version n WHERE n.datei = d.id)
              LIMIT 2",
            ['subject' => $table, 'object' => $table, 'document' => (string)$id, 'filename' => $filename]
        );
        if (!$rows) {
            return null;
        }
        if (count($rows) !== 1 || preg_match('~[\x00-\x1f"/\\\\]~', $filename)) {
            throw new LexwareOfficeException('Kein eindeutiges geschuetztes Original im Dokumentenarchiv.');
        }
        $version = (int)$rows[0]['id'];
        $path = realpath($this->erp->GetDateiPfadVersion($version));
        $root = realpath($this->resolveUserdataDir().'/dms/'.$this->resolveDbName());
        if (!$path || !$root || !str_starts_with($path, $root.DIRECTORY_SEPARATOR)
            || !is_file($path) || basename($path) !== (string)$version) {
            throw new LexwareOfficeException('Original im DMS nicht gefunden.');
        }
        return $path;
    }

    /** @return array{filename: string, contents: string, dueDate: ?string} */
    private function readArchivedXml(int $invoiceId, array $invoice, array $payload): array
    {
        if (empty($invoice['schreibschutz']) || !empty($invoice['zuarchivieren'])) {
            throw new LexwareOfficeException('Bitte die aktuelle XML-Rechnung vor der Uebertragung archivieren.');
        }
        // RechnungArchiviereXML speichert die Originaldatei unter dieser DMS-Zuordnung.
        $filename = str_replace('-', '', $invoice['datum']).'_RE'.$invoice['belegnr'].'.xml';
        $path = $this->protectedDocumentPath('rechnung', $invoiceId, $filename);
        if ($path === null) {
            throw new LexwareOfficeException('Kein geschuetztes XML-Original zur Rechnung im Archiv.');
        }
        // Die geprueften Bytes hochladen, ohne erneutes Rendern oder Serialisieren.
        $limit = LexwareOfficeApiClient::MAX_UPLOAD_FILE_BYTES;
        $contents = @file_get_contents($path, false, null, 0, $limit + 1);
        $dom = new \DOMDocument();
        if (!$contents || strlen($contents) > $limit || !@$dom->loadXML($contents, LIBXML_NONET) || $dom->doctype) {
            throw new LexwareOfficeException('XML-Original unlesbar, ungueltig oder groesser als 5 MB.');
        }
        $xpath = new \DOMXPath($dom);
        $xpath->registerNodeNamespaces = false;
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('ubl', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        if ($xpath->evaluate('string(/ubl:Invoice/cbc:ID)') !== (string)$invoice['belegnr']
            || $xpath->evaluate('string(/ubl:Invoice/cbc:IssueDate)') !== $invoice['datum']) {
            throw new LexwareOfficeException('XML-Original passt nicht zu Belegnummer und Rechnungsdatum.');
        }

        $this->assertXmlAmounts($xpath, $payload);

        $dates = $xpath->query('/ubl:Invoice/cbc:DueDate');
        $due = $dates->length ? trim($dates->item(0)->textContent) : null;
        if ($dates->length > 1 || ($due !== null && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $d)
            || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])))) {
            throw new LexwareOfficeException('Ungueltige Faelligkeit im XML-Original.');
        }

        return ['filename' => $filename, 'contents' => $contents, 'dueDate' => $due];
    }

    private function assertXmlAmounts(\DOMXPath $xpath, array $payload): void
    {
        $currency = $xpath->query('/ubl:Invoice/cbc:DocumentCurrencyCode');
        if ($currency->length !== 1 || trim($currency->item(0)->textContent) !== 'EUR') {
            throw new LexwareOfficeException('Lexware Office erwartet eine XML-Rechnung in EUR.');
        }

        // Der Umsatz ist der Bruttobetrag vor Vorauszahlungen, nicht der offene Betrag.
        $gross = $this->xmlCents($xpath, '/ubl:Invoice/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount');
        $tax = $this->xmlCents($xpath, '/ubl:Invoice/cac:TaxTotal/cbc:TaxAmount');
        if ($gross !== (int)round($payload['totalGrossAmount'] * 100)
            || $tax !== (int)round($payload['totalTaxAmount'] * 100)) {
            throw new LexwareOfficeException('Brutto oder Steuer im XML-Original weicht vom Lexware-Beleg ab.');
        }

        $total = '/ubl:Invoice/cac:LegalMonetaryTotal/cbc:';
        $prepaid = $xpath->query($total.'PrepaidAmount')->length ? $this->xmlCents($xpath, $total.'PrepaidAmount') : 0;
        $rounding = $xpath->query($total.'PayableRoundingAmount')->length
            ? $this->xmlCents($xpath, $total.'PayableRoundingAmount') : 0;
        if ($this->xmlCents($xpath, $total.'PayableAmount') !== $gross - $prepaid + $rounding) {
            throw new LexwareOfficeException('Vorauszahlung und Restbetrag sind im XML-Original nicht konsistent.');
        }

        // Gleiche Summen koennen unterschiedliche Aufteilungen auf Steuersaetze verdecken.
        $groups = [];
        foreach ($xpath->query('/ubl:Invoice/cac:TaxTotal/cac:TaxSubtotal') as $subtotal) {
            $rate = trim($xpath->evaluate('string(cac:TaxCategory/cbc:Percent)', $subtotal));
            if (!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $rate)) {
                throw new LexwareOfficeException('Steuersatz im XML-Original fehlt oder ist ungueltig.');
            }
            $key = (int)round((float)$rate * 100);
            $net = $this->xmlCents($xpath, 'cbc:TaxableAmount', $subtotal);
            $vat = $this->xmlCents($xpath, 'cbc:TaxAmount', $subtotal);
            $groups[$key] ??= [0, 0];
            $groups[$key][0] += $net + $vat;
            $groups[$key][1] += $vat;
        }
        $items = [];
        foreach ($payload['voucherItems'] as $item) {
            $items[(int)round($item['taxRatePercent'] * 100)] = [
                (int)round($item['amount'] * 100), (int)round($item['taxAmount'] * 100),
            ];
        }
        ksort($groups);
        ksort($items);
        if ($groups !== $items) {
            throw new LexwareOfficeException('Steueraufteilung im XML-Original weicht vom Lexware-Beleg ab.');
        }
    }

    private function xmlCents(\DOMXPath $xpath, string $path, ?\DOMNode $context = null): int
    {
        $nodes = $xpath->query($path, $context);
        if ($nodes->length !== 1 || $nodes->item(0)->getAttribute('currencyID') !== 'EUR'
            || !preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/D', trim($nodes->item(0)->textContent), $parts)) {
            throw new LexwareOfficeException('Betrag im XML-Original fehlt oder ist kein eindeutiger EUR-Centbetrag.');
        }
        return (int)($parts[1].$parts[2].str_pad($parts[3] ?? '', 2, '0'));
    }

    /**
     * Haengt das vor Belegerstellung gepruefte PDF an den Lexware-Voucher.
     *
     * Liefert NULL bei Erfolg und ansonsten eine Fehlermeldung als String,
     * damit der Caller den Status in das UI-Echo aufnehmen kann ohne den
     * Upload-Vorgang abzubrechen.
     */
    private function tryUploadInvoicePdf(
        string $apiKey,
        int $invoiceId,
        string $lexwareInvoiceId,
        array $pdf
    ): ?string {
        try {
            $this->client->uploadFileToVoucher($apiKey, $lexwareInvoiceId, $pdf['path'], $pdf['filename']);
            $this->persistInvoicePdfUploadedAt($invoiceId);
            $this->logger->notice(
                'Lexware Office: PDF erfolgreich an Voucher angehaengt',
                [
                    'invoice_id' => $invoiceId,
                    'lexware_invoice_id' => $lexwareInvoiceId,
                ]
            );

            return null;
        } catch (LexwareOfficeException $e) {
            $this->logger->error(
                'Lexware Office: PDF-Upload fehlgeschlagen (Voucher bleibt ohne Anhang)',
                [
                    'invoice_id' => $invoiceId,
                    'lexware_invoice_id' => $lexwareInvoiceId,
                    'error' => $e->getMessage(),
                ]
            );

            return 'PDF-Upload nach Lexware Office fehlgeschlagen: '.$e->getMessage();
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Interner Fehler beim PDF-Upload',
                [
                    'invoice_id' => $invoiceId,
                    'lexware_invoice_id' => $lexwareInvoiceId,
                    'error' => $e->getMessage(),
                ]
            );

            return 'PDF-Upload nach Lexware Office fehlgeschlagen (intern): '.$e->getMessage();
        }
    }

    /**
     * Stellt sicher, dass zum Beleg eine aktuelle archivierte PDF existiert.
     *
     * Archiviert wie die Aktion "Manuell archivieren" (PDFArchivieren mit force
     * + Schreibschutz), wenn keine PDF-Datei vorhanden ist oder der Beleg als
     * zu archivieren markiert ist. Bricht ab, bevor ein Voucher angelegt wird,
     * wenn danach weiterhin keine PDF vorliegt.
     *
     * @return array{path:string, filename:string}
     */
    private function ensureArchivedPdf(string $tableName, int $tableId, array $document): array
    {
        $label = $tableName === 'gutschrift' ? 'Gutschrift' : 'Rechnung';
        $zuArchivieren = (int)$this->db->fetchValue(
            sprintf('SELECT `zuarchivieren` FROM `%s` WHERE `id` = :id', $tableName),
            ['id' => $tableId]
        );
        // Ab 1.14 liegen die geschuetzten Originale im DMS, aeltere Belege noch im pdfarchiv.
        // Nur den vom PDF-Generator vergebenen Namen zulassen, keine Mahnungen oder Fremdanhaenge.
        $kind = $tableName === 'gutschrift'
            ? (!empty($document['stornorechnung']) ? '_STORNO_' : '_GS')
            : ($this->erp && $this->erp->GetXMLRechnungstypenDoctypeFromDBValueIsXML($document['xmlrechnung'] ?? 0)
                ? '_RE_INFO_' : '_RE');
        $filename = str_replace('-', '', $document['datum']).$kind.$document['belegnr'].'.pdf';
        if ($this->erp !== null) {
            $filename = $this->erp->Dateinamen($filename);
        }
        if ($zuArchivieren === 0) {
            $pdf = $this->findArchivedPdf($tableName, $tableId, $filename, true);
            if ($pdf !== null) {
                return $pdf;
            }
        }

        if ($this->erp === null) {
            throw new LexwareOfficeException(sprintf(
                '%s ist nicht archiviert und kann ohne erpAPI nicht automatisch archiviert werden. '
                .'Uebertragung an Lexware Office abgebrochen.',
                $label
            ));
        }

        $archived = $this->erp->PDFArchivieren($tableName, $tableId, true);
        if ($archived) {
            $this->db->perform(
                sprintf('UPDATE `%s` SET `schreibschutz` = 1 WHERE `id` = :id', $tableName),
                ['id' => $tableId]
            );
        }

        $pdf = $archived ? $this->findArchivedPdf($tableName, $tableId, $filename, false) : null;
        if ($pdf === null) {
            $this->logger->error(
                'Lexware Office: Automatische Archivierung fehlgeschlagen, Upload abgebrochen',
                ['table' => $tableName, 'id' => $tableId]
            );
            throw new LexwareOfficeException(sprintf(
                '%s konnte nicht automatisch archiviert werden. Uebertragung an Lexware Office abgebrochen.',
                $label
            ));
        }

        $this->logger->notice(
            'Lexware Office: Beleg vor Upload automatisch archiviert',
            ['table' => $tableName, 'id' => $tableId]
        );
        return $pdf;
    }

    /** @return array{path:string, filename:string}|null */
    private function findArchivedPdf(string $table, int $id, string $filename, bool $allowLegacy): ?array
    {
        $path = $this->erp ? $this->protectedDocumentPath($table, $id, $filename) : null;
        if ($path === null && $allowLegacy) {
            $path = $this->resolveArchivedPdfPath($table, $id);
            if ($path !== null) {
                $filename = basename($path);
            }
        }
        if ($path === null) {
            return null;
        }
        $size = @filesize($path);
        if (!$size || $size > LexwareOfficeApiClient::MAX_UPLOAD_FILE_BYTES
            || @file_get_contents($path, false, null, 0, 5) !== '%PDF-') {
            throw new LexwareOfficeException('Archiviertes PDF unlesbar, ungueltig oder groesser als 5 MB.');
        }

        return ['path' => $path, 'filename' => $filename];
    }

    /**
     * Sucht den absoluten Pfad zur juengsten, schreibgeschuetzten PDF
     * im pdfarchiv fuer den uebergebenen OpenXE-Beleg.
     *
     * Spiegelt die Logik aus Briefpapier::inlineDocument() / getArchivByID():
     * pdfarchiv-Eintraege fuehren table_name + table_id, Datei liegt unter
     * userdata/pdfarchiv/{dbname}/{table_name}/[evtl. genestete tableid-Splits]/dateiname.
     */
    private function resolveArchivedPdfPath(string $tableName, int $tableId): ?string
    {
        $row = $this->db->fetchRow(
            'SELECT `dateiname`, `table_name`, `table_id`
                 FROM `pdfarchiv`
                WHERE `table_name` = :tn
                  AND `table_id`   = :tid
                  AND `schreibschutz` = 1
                  AND `dateiname` IS NOT NULL
                  AND `dateiname` <> ""
              ORDER BY zeitstempel DESC, keinhintergrund ASC, id DESC
              LIMIT 1',
            ['tn' => $tableName, 'tid' => $tableId]
        );
        if (empty($row) || empty($row['dateiname'])) {
            // Fallback: ohne schreibschutz-Filter, falls noch nicht final archiviert.
            $row = $this->db->fetchRow(
                'SELECT `dateiname`, `table_name`, `table_id`
                     FROM `pdfarchiv`
                    WHERE `table_name` = :tn
                      AND `table_id`   = :tid
                      AND `dateiname` IS NOT NULL
                      AND `dateiname` <> ""
                  ORDER BY zeitstempel DESC, keinhintergrund ASC, id DESC
                  LIMIT 1',
                ['tn' => $tableName, 'tid' => $tableId]
            );
        }
        if (empty($row) || empty($row['dateiname'])) {
            return null;
        }

        $userdata = $this->resolveUserdataDir();
        $dbname   = $this->resolveDbName();
        if ($userdata === '' || $dbname === '') {
            return null;
        }
        $baseDir = rtrim($userdata, '/\\').'/pdfarchiv/'.$dbname.'/'.$tableName;
        $dateiname = (string)$row['dateiname'];

        // 1) Direkter Pfad — alte/Flat-Layout-Dateien.
        $direct = $baseDir.'/'.$dateiname;
        if (is_file($direct)) {
            return $direct;
        }

        // 2) Genestetes Layout: getPDFfolder() spaltet die tableId zeichenweise
        // in Unterordner ("12345" -> "1/2/3/4/5/dateiname").
        $tableIdStr = (string)$tableId;
        $nestedSegments = $tableIdStr === '' ? [] : str_split($tableIdStr, 1);
        if (!empty($nestedSegments)) {
            $nested = $baseDir.'/'.implode('/', $nestedSegments).'/'.$dateiname;
            if (is_file($nested)) {
                return $nested;
            }
        }

        return null;
    }

    private function resolveUserdataDir(): string
    {
        // Die Conf wird vom Legacy-erpAPI bereitgestellt. Ohne erpAPI gibt es
        // keinen sinnvollen Standard — dann liefern wir leer und der Aufrufer
        // ueberspringt den Upload mit Warning.
        if ($this->erp === null || !isset($this->erp->app, $this->erp->app->Conf)) {
            return '';
        }
        $conf = $this->erp->app->Conf;
        return isset($conf->WFuserdata) ? (string)$conf->WFuserdata : '';
    }

    private function resolveDbName(): string
    {
        if ($this->erp === null || !isset($this->erp->app, $this->erp->app->Conf)) {
            return '';
        }
        $conf = $this->erp->app->Conf;
        return isset($conf->WFdbname) ? (string)$conf->WFdbname : '';
    }

    /**
     * Persistiert den Zeitpunkt des erfolgreichen PDF-Uploads. Loggt bei Fehlern,
     * blockiert aber den Upload-Erfolg nicht (PDF liegt dann zwar in Lexware,
     * OpenXE weiss es aber nicht — naechster Upload-Klick triggert ggf. ein
     * harmloses zweites File-Upload).
     */
    private function persistInvoicePdfUploadedAt(int $invoiceId): void
    {
        try {
            $this->db->perform(
                'UPDATE `rechnung` SET `lexware_pdf_uploaded_at` = NOW() WHERE `id` = :id',
                ['id' => $invoiceId]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Persist von lexware_pdf_uploaded_at fehlgeschlagen',
                [
                    'invoice_id' => $invoiceId,
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

    /**
     * Schiebt eine OpenXE-Gutschrift als Sales-Credit-Note nach Lexware Office.
     *
     * Spiegelt pushInvoice():
     *   - Idempotency-Pre-Check via gutschrift.lexware_creditnote_id
     *   - Contact-Resolve identisch zu Rechnungs-Pfad
     *   - createVoucher() mit type=salescreditnote
     *   - PDF-Upload via uploadFileToVoucher() (Best-Effort)
     *   - Persistierung in gutschrift-Tabelle
     *
     * @param int $creditNoteId OpenXE gutschrift.id
     */
    public function pushCreditNote(int $creditNoteId): array
    {
        $apiKey = $this->config->getApiKey();
        if (empty($apiKey)) {
            throw new LexwareOfficeException('Es ist kein Lexware Office API-Schlüssel hinterlegt.');
        }

        $creditNote = $this->fetchCreditNote($creditNoteId);
        if (empty($creditNote)) {
            throw new LexwareOfficeException('Gutschrift wurde nicht gefunden.');
        }

        // Idempotency-Pre-Check (gleiches Race-Window wie pushInvoice; akzeptiert
        // fuer den manuellen UI-Trigger).
        if (!empty($creditNote['lexware_creditnote_id'])) {
            throw new LexwareOfficeException(
                sprintf(
                    'Gutschrift wurde bereits an Lexware Office uebertragen (Beleg-ID: %s, am %s).',
                    $creditNote['lexware_creditnote_id'],
                    $creditNote['lexware_uploaded_at'] ?? 'unbekannt'
                )
            );
        }

        $positions = $this->fetchCreditNotePositions($creditNoteId);
        if (empty($positions)) {
            throw new LexwareOfficeException('Die Gutschrift enthält keine Positionen.');
        }

        $pdf = $this->ensureArchivedPdf('gutschrift', $creditNoteId, $creditNote);

        // resolveContact() arbeitet ausschliesslich mit gemeinsamen Feldnamen
        // (adresse, kundennummer, name, email, lookupCustomerNumber,
        // adresse_lexware_contact_id) — die in fetchCreditNote() identisch
        // bereitgestellt werden. Kein Code-Duplikat noetig.
        $contactId = $this->resolveContact($apiKey, $creditNote);
        $payload   = $this->mapper->mapVoucherCreditNotePayload(
            $creditNote,
            $positions,
            $contactId,
            $this->config->getDefaultCategoryId()
        );

        // Idempotency-Key nach gleichem Schema wie Rechnung, aber mit
        // 'gutschrift'-Praefix damit Server-seitig keine Kollision droht.
        $idempotencyKey = sprintf('openxe-gutschrift-%d-%s', $creditNoteId, $creditNote['belegnr'] ?? '');

        try {
            $cnResponse = $this->client->createVoucher($apiKey, $payload, $idempotencyKey);
        } catch (LexwareOfficeException $e) {
            // Self-Heal bei toter persistierter contactId — gleiches Muster wie pushInvoice().
            $persistedContactId = trim((string)($creditNote['adresse_lexware_contact_id'] ?? ''));
            $status = $e->getCode();
            if ($persistedContactId !== '' && in_array($status, [400, 404], true)) {
                $this->logger->warning(
                    'Lexware Office: persistierte Contact-ID abgelehnt (Gutschrift), Self-Heal-Versuch',
                    [
                        'creditnote_id' => $creditNoteId,
                        'stale_contact_id' => $persistedContactId,
                        'status' => $status,
                        'error' => $e->getMessage(),
                    ]
                );
                if (!empty($creditNote['adresse'])) {
                    try {
                        $this->db->perform(
                            'UPDATE `adresse` SET `lexware_contact_id` = NULL WHERE `id` = :id',
                            ['id' => (int)$creditNote['adresse']]
                        );
                    } catch (\Throwable $dbError) {
                        $this->logger->warning(
                            'Lexware Office: Konnte stale contact-ID (Gutschrift) nicht loeschen',
                            [
                                'adresse_id' => $creditNote['adresse'],
                                'error' => $dbError->getMessage(),
                            ]
                        );
                    }
                }
                $creditNote['adresse_lexware_contact_id'] = '';
                $contactId = $this->resolveContact($apiKey, $creditNote);
                $payload   = $this->mapper->mapVoucherCreditNotePayload(
                    $creditNote,
                    $positions,
                    $contactId,
                    $this->config->getDefaultCategoryId()
                );
                $cnResponse = $this->client->createVoucher($apiKey, $payload, $idempotencyKey);
            } else {
                throw $e;
            }
        }

        $lexwareCreditNoteId = $this->assertCreditNoteCreated($cnResponse);

        $this->persistCreditNoteMapping($creditNoteId, $lexwareCreditNoteId);
        if (!empty($creditNote['adresse']) && empty($creditNote['adresse_lexware_contact_id'])) {
            $this->persistContactMapping((int)$creditNote['adresse'], $contactId);
        }

        // PDF-Upload an den selben Voucher (Lexware fuehrt Gutschriften und
        // Rechnungen unter einer gemeinsamen voucher-Resource).
        $pdfUploadError = $this->tryUploadCreditNotePdf($apiKey, $creditNoteId, $lexwareCreditNoteId, $pdf);

        $this->logger->notice(
            'Gutschrift an Lexware Office gesendet',
            [
                'creditnote_id' => $creditNoteId,
                'lexware_creditnote_id' => $lexwareCreditNoteId,
                'contact_id' => $contactId,
            ]
        );
        $this->logger->debug(
            'Lexware Office payload details (Gutschrift)',
            [
                'creditnote_id' => $creditNoteId,
                'lexware_creditnote_id' => $lexwareCreditNoteId,
                'lexware_response' => $cnResponse,
                'lexware_payload' => $payload,
            ]
        );

        return [
            'creditNoteId' => $lexwareCreditNoteId,
            'contactId'    => $contactId,
            'response'     => $cnResponse,
            'pdfUploadError' => $pdfUploadError,
        ];
    }

    private function fetchCreditNote(int $creditNoteId): ?array
    {
        return $this->db->fetchRow(
            'SELECT
                g.*,
                COALESCE(g.kundennummer, adr.kundennummer) AS lookupCustomerNumber,
                adr.email AS adresse_email,
                adr.telefon AS adresse_telefon,
                adr.typ AS adresse_typ,
                adr.name AS adresse_name,
                adr.vorname AS adresse_vorname,
                adr.ansprechpartner AS adresse_ansprechpartner,
                adr.lexware_contact_id AS adresse_lexware_contact_id
            FROM `gutschrift` AS `g`
            LEFT JOIN `adresse` AS `adr` ON adr.id = g.adresse
            WHERE g.id = :id',
            ['id' => $creditNoteId]
        );
    }

    private function fetchCreditNotePositions(int $creditNoteId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM `gutschrift_position` WHERE `gutschrift` = :id ORDER BY `sort`',
            ['id' => $creditNoteId]
        );
    }

    private function assertCreditNoteCreated(array $response): string
    {
        $id = $this->extractInvoiceId($response);
        if ($id === null || $id === '') {
            $message = $response['message'] ?? $response['error'] ?? '';
            if ($message === '' && !empty($response)) {
                $message = json_encode($response, JSON_UNESCAPED_UNICODE) ?: '';
            }
            throw new LexwareOfficeException(
                sprintf(
                    'Gutschrift wurde nicht in Lexware Office angelegt. %s',
                    $message !== '' ? $message : 'Keine Beleg-ID erhalten.'
                )
            );
        }

        return $id;
    }

    private function persistCreditNoteMapping(int $creditNoteId, string $lexwareCreditNoteId): void
    {
        try {
            $this->db->perform(
                'UPDATE `gutschrift` SET `lexware_creditnote_id` = :lexware_id, `lexware_uploaded_at` = NOW() WHERE `id` = :id',
                ['lexware_id' => $lexwareCreditNoteId, 'id' => $creditNoteId]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Mapping-Persist fuer Gutschrift fehlgeschlagen',
                [
                    'creditnote_id' => $creditNoteId,
                    'lexware_creditnote_id' => $lexwareCreditNoteId,
                    'error' => $e->getMessage(),
                    'consequence' => 'duplicate_upload_possible',
                ]
            );
        }
    }

    private function tryUploadCreditNotePdf(string $apiKey, int $creditNoteId, string $lexwareCreditNoteId, array $pdf): ?string
    {
        try {
            $this->client->uploadFileToVoucher($apiKey, $lexwareCreditNoteId, $pdf['path'], $pdf['filename']);
            $this->persistCreditNotePdfUploadedAt($creditNoteId);
            $this->logger->notice(
                'Lexware Office: PDF erfolgreich an Gutschrift-Voucher angehaengt',
                [
                    'creditnote_id' => $creditNoteId,
                    'lexware_creditnote_id' => $lexwareCreditNoteId,
                ]
            );

            return null;
        } catch (LexwareOfficeException $e) {
            $this->logger->error(
                'Lexware Office: PDF-Upload fuer Gutschrift fehlgeschlagen',
                [
                    'creditnote_id' => $creditNoteId,
                    'lexware_creditnote_id' => $lexwareCreditNoteId,
                    'error' => $e->getMessage(),
                ]
            );

            return 'PDF-Upload nach Lexware Office fehlgeschlagen: '.$e->getMessage();
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Interner Fehler beim PDF-Upload (Gutschrift)',
                [
                    'creditnote_id' => $creditNoteId,
                    'lexware_creditnote_id' => $lexwareCreditNoteId,
                    'error' => $e->getMessage(),
                ]
            );

            return 'PDF-Upload nach Lexware Office fehlgeschlagen (intern): '.$e->getMessage();
        }
    }

    private function persistCreditNotePdfUploadedAt(int $creditNoteId): void
    {
        try {
            $this->db->perform(
                'UPDATE `gutschrift` SET `lexware_pdf_uploaded_at` = NOW() WHERE `id` = :id',
                ['id' => $creditNoteId]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Persist von gutschrift.lexware_pdf_uploaded_at fehlgeschlagen',
                [
                    'creditnote_id' => $creditNoteId,
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

    private function extractInvoiceId(array $invoiceResponse): ?string
    {
        foreach ([$invoiceResponse['id'] ?? null, $invoiceResponse['voucherId'] ?? null] as $id) {
            if ($id !== null && $id !== '') {
                return (string)$id;
            }
        }

        return null;
    }

    /**
     * Extrahiert die Lexware-Beleg-ID aus der Create-Response.
     *
     * Wirft eine sprechende Exception wenn die Response keine ID liefert,
     * inklusive gegebenenfalls enthaltener Lexware-Error-Details.
     */
    private function assertInvoiceCreated(array $invoiceResponse): string
    {
        $lexwareInvoiceId = $this->extractInvoiceId($invoiceResponse);
        if ($lexwareInvoiceId === null || $lexwareInvoiceId === '') {
            $message = $invoiceResponse['message'] ?? $invoiceResponse['error'] ?? '';
            if ($message === '' && !empty($invoiceResponse)) {
                $message = json_encode($invoiceResponse, JSON_UNESCAPED_UNICODE) ?: '';
            }
            throw new LexwareOfficeException(
                sprintf(
                    'Rechnung wurde nicht in Lexware Office angelegt. %s',
                    $message !== '' ? $message : 'Keine Beleg-ID erhalten.'
                )
            );
        }

        return $lexwareInvoiceId;
    }

    /**
     * @param string $apiKey
     * @param array  $invoice
     *
     * @return string
     */
    private function resolveContact(string $apiKey, array $invoice): string
    {
        // Stufe 0: Bereits persistierte Lexware-Contact-ID wiederverwenden
        $persistedContactId = trim((string)($invoice['adresse_lexware_contact_id'] ?? ''));
        if ($persistedContactId !== '') {
            return $persistedContactId;
        }

        // Stufe 1: exakter Match ueber Kundennummer (nur wenn numerisch, Lexware erwartet integer)
        $customerNumber = trim((string)($invoice['lookupCustomerNumber'] ?? ''));
        if ($customerNumber !== '' && ctype_digit($customerNumber)) {
            $response = $this->client->searchContacts($apiKey, [
                'customer' => 'true',
                'number' => (int)$customerNumber,
            ]);
            $matchId = $this->extractFirstContactId($response);
            if ($matchId !== null) {
                return $matchId;
            }
        }

        // Stufe 2: Email-Substring (Lexware verlangt mindestens 3 Zeichen)
        $email = trim((string)($invoice['email'] ?? $invoice['adresse_email'] ?? ''));
        if (mb_strlen($email, 'UTF-8') >= self::LEXWARE_MIN_SEARCH_LENGTH) {
            $response = $this->client->searchContacts($apiKey, [
                'customer' => 'true',
                'email' => $email,
            ]);
            $matchId = $this->extractFirstContactId($response);
            if ($matchId !== null) {
                return $matchId;
            }
        }

        // Stufe 3: Name-Substring (Lexware verlangt mindestens 3 Zeichen)
        $name = trim((string)($invoice['name'] ?? ''));
        if (mb_strlen($name, 'UTF-8') >= self::LEXWARE_MIN_SEARCH_LENGTH) {
            $response = $this->client->searchContacts($apiKey, [
                'customer' => 'true',
                'name' => $name,
            ]);
            $matchId = $this->extractFirstContactId($response);
            if ($matchId !== null) {
                return $matchId;
            }
        }

        // Stufe 4: kein Treffer -> neu anlegen
        $contactPayload = $this->mapper->mapContactPayload($invoice);
        $created = $this->client->createContact($apiKey, $contactPayload);
        if (empty($created['id'])) {
            throw new LexwareOfficeException('Kontakt konnte in Lexware Office nicht angelegt werden.');
        }

        return $created['id'];
    }

    /**
     * @param array $response
     *
     * @return string|null
     */
    private function extractFirstContactId(array $response): ?string
    {
        $content = $response['content'] ?? $response['items'] ?? [];
        if (!empty($content) && is_array($content)) {
            $first = reset($content);
            if (is_array($first) && !empty($first['id'])) {
                return (string)$first['id'];
            }
        }

        return null;
    }

    /**
     * @param int $invoiceId
     *
     * @return array|null
     */
    private function fetchInvoice(int $invoiceId): ?array
    {
        return $this->db->fetchRow(
            'SELECT
                r.*,
                COALESCE(r.kundennummer, adr.kundennummer) AS lookupCustomerNumber,
                adr.email AS adresse_email,
                adr.telefon AS adresse_telefon,
                adr.typ AS adresse_typ,
                adr.name AS adresse_name,
                adr.vorname AS adresse_vorname,
                adr.ansprechpartner AS adresse_ansprechpartner,
                adr.lexware_contact_id AS adresse_lexware_contact_id
            FROM `rechnung` AS `r`
            LEFT JOIN `adresse` AS `adr` ON adr.id = r.adresse
            WHERE r.id = :id',
            ['id' => $invoiceId]
        );
    }

    /**
     * @param int $invoiceId
     *
     * @return array
     */
    private function fetchPositions(int $invoiceId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM `rechnung_position` WHERE `rechnung` = :id ORDER BY `sort`',
            ['id' => $invoiceId]
        );
    }

    /**
     * Persistiert die Lexware-Invoice-ID und den Upload-Zeitpunkt.
     *
     * Loggt bei Fehlern auf error-Level, weil ein fehlgeschlagener Persist
     * den Duplicate-Check beim naechsten Upload umgeht — die Rechnung liegt
     * dann in Lexware, aber OpenXE weiss nichts davon.
     */
    private function persistInvoiceMapping(int $invoiceId, string $lexwareInvoiceId): void
    {
        try {
            $this->db->perform(
                'UPDATE `rechnung` SET `lexware_invoice_id` = :lexware_id, `lexware_uploaded_at` = NOW() WHERE `id` = :id',
                ['lexware_id' => $lexwareInvoiceId, 'id' => $invoiceId]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Mapping-Persist fuer Rechnung fehlgeschlagen',
                [
                    'invoice_id' => $invoiceId,
                    'lexware_invoice_id' => $lexwareInvoiceId,
                    'error' => $e->getMessage(),
                    'consequence' => 'duplicate_upload_possible',
                ]
            );
        }
    }

    /**
     * Persistiert die Lexware-Contact-ID auf der OpenXE-Adresse.
     *
     * Fehler werden als error geloggt: beim naechsten Upload wird sonst
     * erneut ein Lookup/Create versucht, was Duplikat-Kontakte in Lexware
     * produzieren kann.
     */
    private function persistContactMapping(int $adresseId, string $lexwareContactId): void
    {
        try {
            $this->db->perform(
                'UPDATE `adresse` SET `lexware_contact_id` = :lexware_id WHERE `id` = :id',
                ['lexware_id' => $lexwareContactId, 'id' => $adresseId]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Lexware Office: Mapping-Persist fuer Adresse fehlgeschlagen',
                [
                    'adresse_id' => $adresseId,
                    'lexware_contact_id' => $lexwareContactId,
                    'error' => $e->getMessage(),
                    'consequence' => 'duplicate_contact_possible',
                ]
            );
        }
    }
}
