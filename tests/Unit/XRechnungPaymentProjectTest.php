<?php

// Standalone: php -d extension=pdo_sqlite tests/Unit/XRechnungPaymentProjectTest.php
namespace Xentral\Components\Database {
    // Execute the service's actual SQL against a transient fixture.
    final class Database extends \PDO
    {
        public function fetchRow($sql, $params)
        {
            $statement = $this->prepare($sql);
            $statement->execute($params);
            return $statement->fetch(\PDO::FETCH_ASSOC);
        }
    }
}

namespace {
    use Xentral\Components\Database\Database;
    use Xentral\Components\Document\DocumentDataService;
    use Xentral\Modules\PaymentMethod\Data\PaymentMethodData;
    use Xentral\Modules\PaymentMethod\Exception\PaymentMethodNotFoundException;
    use Xentral\Modules\PaymentMethod\Service\PaymentMethodService;

    require_once __DIR__ . '/../../vendor/autoload.php';

    $db = new Database('sqlite::memory:');
    $db->exec('CREATE TABLE zahlungsweisen (
        id INTEGER PRIMARY KEY, type TEXT, projekt INTEGER, UNTDID4461 TEXT, konto INTEGER, einstellungen_json TEXT
    )');
    $insert = $db->prepare('INSERT INTO zahlungsweisen (type, projekt, UNTDID4461, konto, einstellungen_json)
        VALUES (?, ?, ?, ?, ?)');
    $service = new PaymentMethodService($db);
    $fixture = new class {
        public $paymentService;
        public $project;
        public function get($name) { return $this->paymentService; }
        public function SelectRow($sql)
        {
            return [
                'belegnr' => 'R1', 'datum' => '2026-01-01', 'waehrung' => 'EUR',
                'projekt' => (string)$this->project, 'zahlungsweise' => 'rechnung', 'bearbeiter' => 'Test',
                'name' => 'Test', 'strasse' => 'Weg 1', 'ort' => 'Berlin', 'plz' => '10115', 'land' => 'DE',
            ];
        }
        public function Select($sql) { return ''; }
        public function SelectArr($sql) { return []; }
        public function Firmendaten($key) { return ''; }
        public function Zahlungsweisetext($type, $id) { return ''; }
        public function getZahlungsweisenUNTDID4461codes()
        {
            return [58 => ['type' => PaymentMethodData::PaymentMethodClassCreditTransfer]];
        }
        public function getPaymentAccount($id)
        {
            return ['id' => [1 => 'DE89370400440532013000', 2 => 'DE75512108001245126199', 3 => 'FOREIGN'][$id]];
        }
    };
    $fixture->paymentService = $service;
    $documents = new DocumentDataService((object)['DB' => $fixture, 'Container' => $fixture, 'erp' => $fixture]);
    $smarty = new Smarty();
    $template = 'eval:' . file_get_contents(__DIR__ . '/../../www/lib/rechnung/xrechnung_smarty_template.xml');
    $passed = 0;
    foreach ([[0 => 1, 7 => 2], [7 => 2, 0 => 1]] as $order) {
        $db->exec('DELETE FROM zahlungsweisen');
        foreach ([99 => 3] + $order as $project => $account) {
            $insert->execute(['rechnung', $project, '58', $account, '{}']);
        }
        $expected = [7 => 'DE75512108001245126199', 8 => 'DE89370400440532013000', 0 => 'DE89370400440532013000'];
        foreach ($expected as $project => $iban) {
            $fixture->project = $project;
            $smarty->assign('rechnung', $documents->getBelegData('rechnung', 1));
            $dom = new DOMDocument();
            $dom->loadXML($smarty->fetch($template));
            $xpath = new DOMXPath($dom);
            $ids = $xpath->query('/ubl:Invoice/cac:PaymentMeans[cbc:PaymentMeansCode="58"]/cac:PayeeFinancialAccount/cbc:ID');
            if ($ids->length !== 1 || $ids->item(0)->textContent !== $iban) {
                throw new RuntimeException("Unexpected account for project $project: " . $xpath->evaluate('string(//cac:PayeeFinancialAccount/cbc:ID)'));
            }
            $passed++;
        }
    }
    $db->exec('DELETE FROM zahlungsweisen WHERE projekt <> 99');
    try {
        $service->getFromShortname('rechnung', 7);
        throw new RuntimeException('Foreign payment method accepted');
    } catch (PaymentMethodNotFoundException $e) {
        $passed++;
    }
    if ($service->getFromShortname('rechnung')['einstellungen'] !== []) {
        throw new RuntimeException('Legacy lookup failed');
    }
    $passed++;
    echo "Tests completed: $passed passed, 0 failed.\n";
}
