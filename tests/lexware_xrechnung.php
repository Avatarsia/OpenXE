<?php

// Standalone offline test: php -d extension=pdo_sqlite tests/lexware_xrechnung.php
declare(strict_types=1);

namespace Xentral\Components\Database {
    class Database extends \PDO
    {
        public array $invoice = [
            'belegnr' => '42', 'datum' => '2026-12-30', 'xmlrechnung' => '1',
            'schreibschutz' => '1', 'adresse_lexware_contact_id' => '',
            'angezahlt' => '20.00', 'land' => 'DE', 'name' => 'Test GmbH',
        ];
        public array $writes = [];

        public function fetchRow($sql, $params)
        {
            return str_contains($sql, 'pdfarchiv') ? ['dateiname' => 'test.pdf'] : $this->invoice;
        }

        public function fetchAll($sql, $params)
        {
            if (str_contains($sql, '_position')) {
                return [
                    ['menge' => '2.0000', 'preis' => '50.0024', 'steuersatz' => '19.00'],
                    ['menge' => '1.0000', 'preis' => '100.0000', 'steuersatz' => '-1', 'id' => 2],
                ];
            }
            $stmt = $this->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }

        public function fetchValue() { return 0; }
        public function perform($sql, $params) { $this->writes[] = $params; }
    }
}

namespace Xentral\Components\Logger {
    class Logger { public function __call($method, $args) {} }
}

namespace Xentral\Modules\LexwareOffice\Service {
    class LexwareOfficeConfigService
    {
        public function getApiKey() { return 'offline'; }
        public function getDefaultCategoryId() { return 'category'; }
    }
}

namespace GuzzleHttp {
    class Client
    {
        public array $calls = [];
        public bool $failXml = false;
        public array $vouchers = [];

        public function request($method, $path, $options)
        {
            $file = $options['multipart'][0] ?? [];
            if (isset($file['contents']) && is_resource($file['contents'])) {
                $file['contents'] = stream_get_contents($file['contents']);
            }
            $this->calls[] = [$method, $path, $file];
            if ($path === 'vouchers') {
                $this->vouchers[] = $options['json'];
                if ($options['json']['contactId'] === 'stale') {
                    throw new \Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException('Contact missing', 404);
                }
            }
            if ($this->failXml && str_ends_with($file['filename'] ?? '', '.xml')) {
                throw new \RuntimeException('XML rejected');
            }
            return new class($path) {
                public function __construct(private string $path) {}
                public function getBody() { return $this->path === 'contacts' ? '{"id":"new"}' : '{"id":"voucher-42"}'; }
            };
        }
    }
}

namespace {
    use Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException;
    use Xentral\Modules\LexwareOffice\Service\LexwareOfficeApiClient;
    use Xentral\Modules\LexwareOffice\Service\LexwareOfficeConfigService;
    use Xentral\Modules\LexwareOffice\Service\LexwareOfficePayloadMapper;
    use Xentral\Modules\LexwareOffice\Service\LexwareOfficeService;

    if (!class_exists(\Psr\Log\NullLogger::class)) {
        require_once __DIR__.'/../vendor/autoload.php';
    }
    require __DIR__.'/../classes/Modules/LexwareOffice/Exception/LexwareOfficeException.php';
    require __DIR__.'/../classes/Modules/LexwareOffice/Service/LexwareOfficePayloadMapper.php';
    require __DIR__.'/../classes/Modules/LexwareOffice/Service/LexwareOfficeApiClient.php';
    require __DIR__.'/../classes/Modules/LexwareOffice/Service/LexwareOfficeService.php';

    class erpAPI
    {
        public object $app;
        public function GetSteuerPosition($type, $id, &$rate, &$text, &$account) { $rate = 7; }
        public function GetXMLRechnungstypenDoctypeFromDBValueIsXML($type) { return in_array($type, [1, 2]); }
        public function GetXMLRechnungstypFromDBValueHasPDF($type) { return $type == 2; }
        public function Dateinamen($name) { return $name; }
        public function GetDateiPfadVersion($id) { return $this->app->Conf->WFuserdata.'/dms/test/'.$id; }
    }

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
        echo "[PASS] $message\n";
    }

    $db = new Xentral\Components\Database\Database('sqlite::memory:');
    $db->exec("CREATE TABLE datei (id, geschuetzt, geloescht);
        CREATE TABLE datei_stichwoerter (datei, subjekt, objekt, parameter TEXT);
        CREATE TABLE datei_version (id, datei, version, dateiname);
        INSERT INTO datei VALUES (1,1,0),(2,0,0),(3,1,1),(4,1,0),(5,1,0);
        INSERT INTO datei_stichwoerter VALUES (1,'rechnung','rechnung','7'),(2,'rechnung','rechnung','7'),
            (3,'rechnung','rechnung','7'),(4,'rechnung','rechnung','8'),(5,'anhang','rechnung','7');
        INSERT INTO datei_version VALUES (10,1,1,'20261230_RE42.xml'),(11,1,2,'20261230_RE42.xml'),
            (12,2,1,'20261230_RE42.xml'),(13,3,1,'20261230_RE42.xml'),
            (14,4,1,'20261230_RE42.xml'),(15,5,1,'20261230_RE42.xml');");
    $dir = sys_get_temp_dir().'/lexware-'.bin2hex(random_bytes(6));
    $erp = new erpAPI();
    $erp->app = (object)['Conf' => (object)['WFuserdata' => $dir, 'WFdbname' => 'test']];
    $http = new GuzzleHttp\Client();
    $service = new LexwareOfficeService($db, new LexwareOfficeConfigService(), new LexwareOfficeApiClient($http),
        new Xentral\Components\Logger\Logger(), $erp, new LexwareOfficePayloadMapper());
    $xml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
        xmlns:b="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"
        xmlns:a="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">
        <b:ID><![CDATA[42]]></b:ID><b:IssueDate>2026-12-30</b:IssueDate>
        <b:DueDate>2027-01-13</b:DueDate>
        <b:DocumentCurrencyCode>EUR</b:DocumentCurrencyCode>
        <a:TaxTotal>
            <b:TaxAmount currencyID="EUR">26.00</b:TaxAmount>
            <a:TaxSubtotal>
                <b:TaxableAmount currencyID="EUR">100.00</b:TaxableAmount>
                <b:TaxAmount currencyID="EUR">7.00</b:TaxAmount>
                <a:TaxCategory><b:Percent>7.00</b:Percent></a:TaxCategory>
            </a:TaxSubtotal>
            <a:TaxSubtotal>
                <b:TaxableAmount currencyID="EUR">100.00</b:TaxableAmount>
                <b:TaxAmount currencyID="EUR">19.00</b:TaxAmount>
                <a:TaxCategory><b:Percent>19.00</b:Percent></a:TaxCategory>
            </a:TaxSubtotal>
        </a:TaxTotal>
        <a:LegalMonetaryTotal>
            <b:TaxInclusiveAmount currencyID="EUR">226.00</b:TaxInclusiveAmount>
            <b:PrepaidAmount currencyID="EUR">20.00</b:PrepaidAmount>
            <b:PayableAmount currencyID="EUR">206.00</b:PayableAmount>
        </a:LegalMonetaryTotal></Invoice>';
    $dirs = ['dms/test', 'pdfarchiv/test/rechnung', 'pdfarchiv/test/gutschrift'];
    foreach ($dirs as $subdir) {
        mkdir("$dir/$subdir", 0700, true);
    }
    try {
        foreach ([
            'missing' => null,
            'invalid' => '<xml>',
            'foreign' => str_replace('42', '43', $xml),
            'currency' => str_replace('>EUR<', '>USD<', $xml),
            'invalid due date' => str_replace('2027-01-13', '2027-02-31', $xml),
            'payable' => str_replace('206.00', '206.01', $xml),
            'gross' => str_replace('226.00', '225.99', $xml),
            'tax' => str_replace('>26.00<', '>26.01<', $xml),
            'tax split' => str_replace('>7.00</b:Percent>', '>8.00</b:Percent>', $xml),
            'fractional cent' => str_replace('226.00', '226.001', $xml),
        ] as $case => $data) {
            if ($data !== null) {
                file_put_contents($erp->GetDateiPfadVersion(11), $data);
            }
            try {
                $service->pushInvoice(7);
                throw new RuntimeException('Unexpected success');
            } catch (LexwareOfficeException $e) {
                check(!$http->calls && !$db->writes, "$case XML stops before voucher creation");
            }
        }
        $db->invoice['adresse_lexware_contact_id'] = 'contact';
        file_put_contents($erp->GetDateiPfadVersion(11), $xml);
        $service->pushInvoice(7);
        $payload = $http->vouchers[0];
        check($payload['totalGrossAmount'] === 226.0 && $payload['totalTaxAmount'] === 26.0
            && $payload['voucherStatus'] === 'open' && array_column($payload['voucherItems'], 'taxRatePercent') === [19.0, 7.0],
            'Mixed VAT and full gross revenue despite 20 EUR prepaid and 206 EUR payable');
        check($payload['dueDate'] === '2027-01-13', 'Due date comes from the issued invoice');
        check(count($http->calls) === 2 && $http->calls[0][1] === 'vouchers'
            && $http->calls[1] === ['POST', 'vouchers/voucher-42/files', [
                'name' => 'file', 'contents' => $xml, 'filename' => '20261230_RE42.xml',
                'headers' => ['Content-Type' => 'application/xml'],
            ]], 'Only latest protected XML, byte for byte, with archive name and MIME');
        check(count($db->writes) === 1 && $db->writes[0]['lexware_id'] === 'voucher-42', 'XML alone never marks PDF uploaded');
        $db->invoice['adresse_lexware_contact_id'] = 'stale';
        $service->pushInvoice(7);
        $payload['contactId'] = 'new';
        check($http->vouchers[2] === $payload, 'Retry after contact recreation changes only the contact ID');
        $db->invoice['adresse_lexware_contact_id'] = 'contact';
        foreach (['rechnung', 'gutschrift'] as $table) {
            file_put_contents("$dir/pdfarchiv/test/$table/test.pdf", '%PDF-'.$table);
        }
        $http->calls = [];
        $db->invoice['xmlrechnung'] = '2';
        $service->pushInvoice(7);
        check(count($http->calls) === 3 && $http->calls[1][1] === $http->calls[2][1]
            && $http->calls[1][2]['contents'] === $xml && $http->calls[2][2]['contents'] === '%PDF-rechnung',
            'XML and PDF on same voucher');
        $http->failXml = true;
        $db->writes = [];
        try {
            $service->pushInvoice(7);
            throw new RuntimeException('Missing upload exception');
        } catch (LexwareOfficeException $e) {
            check($db->writes[0]['lexware_id'] === 'voucher-42' && str_contains($e->getMessage(), 'voucher-42')
                && str_contains($e->getMessage(), 'XML-Upload'), 'Partial upload preserves ID and reports missing XML');
        }
        $db->invoice['xmlrechnung'] = '0';
        foreach (['rechnung' => 'pushInvoice', 'gutschrift' => 'pushCreditNote'] as $table => $method) {
            $http->calls = [];
            $service->$method(7);
            check(count($http->calls) === 2 && $http->calls[1][2]['contents'] === '%PDF-'.$table, "$table PDF only");
        }
        $http->failXml = false;
        $db->exec("INSERT INTO datei VALUES (6,1,0),(7,1,0),(8,1,0),(9,1,0);
            INSERT INTO datei_stichwoerter VALUES (6,'rechnung','rechnung','7'),(7,'rechnung','rechnung','7'),
                (8,'gutschrift','gutschrift','7'),(9,'gutschrift','gutschrift','7');
            INSERT INTO datei_version VALUES (20,6,1,'20261230_RE42.pdf'),(21,6,2,'20261230_RE42.pdf'),
                (22,7,1,'20261230_RE_INFO_42.pdf'),(23,8,1,'20261230_GS42.pdf'),(24,9,1,'20261230_STORNO_42.pdf'),
                (25,2,2,'20261230_RE42.pdf'),(26,3,2,'20261230_RE42.pdf'),(27,4,2,'20261230_RE42.pdf'),
                (28,5,2,'20261230_RE42.pdf');");
        foreach ([21,22,23,24] as $version) {
            file_put_contents($erp->GetDateiPfadVersion($version), '%PDF-'.$version);
        }
        foreach ([
            ['pushInvoice', 0, 0, 21, '20261230_RE42.pdf'],
            ['pushInvoice', 2, 0, 22, '20261230_RE_INFO_42.pdf'],
            ['pushCreditNote', 0, 0, 23, '20261230_GS42.pdf'],
            ['pushCreditNote', 0, 1, 24, '20261230_STORNO_42.pdf'],
        ] as [$method, $type, $cancel, $version, $name]) {
            $db->invoice['xmlrechnung'] = $type;
            $db->invoice['stornorechnung'] = $cancel;
            $http->calls = [];
            $service->$method(7);
            $file = end($http->calls)[2];
            check($file['contents'] === '%PDF-'.$version && $file['filename'] === $name
                && count($http->calls) === ($type === 2 ? 3 : 2), "DMS invoice or credit note $name before legacy PDF");
        }
        $http->calls = $db->writes = [];
        foreach (['broken', 'missing', 'ambiguous'] as $case) {
            if ($case === 'broken') {
                file_put_contents($erp->GetDateiPfadVersion(21), 'not a pdf');
            } elseif ($case === 'missing') {
                unlink($erp->GetDateiPfadVersion(21));
            } else {
                file_put_contents($erp->GetDateiPfadVersion(21), '%PDF-21');
                $db->exec("INSERT INTO datei VALUES (10,1,0);
                    INSERT INTO datei_stichwoerter VALUES (10,'rechnung','rechnung','7');
                    INSERT INTO datei_version VALUES (29,10,1,'20261230_RE42.pdf');");
            }
            try {
                $service->pushInvoice(7);
                throw new RuntimeException('Unexpected fallback to legacy PDF');
            } catch (LexwareOfficeException $e) {
                check(!$http->calls && !$db->writes, "$case DMS PDF stops before voucher creation");
            }
        }
    } finally {
        foreach ($dirs as $subdir) {
            foreach (glob("$dir/$subdir/*") as $file) {
                unlink($file);
            }
            rmdir("$dir/$subdir");
        }
        rmdir("$dir/pdfarchiv/test");
        rmdir("$dir/pdfarchiv");
        rmdir("$dir/dms");
        rmdir($dir);
    }
}
