<?php

use Xentral\Modules\ShippingMethod\Model\CreateShipmentResult;
use Xentral\Modules\ShippingMethod\Model\Shipment;
use Xentral\Modules\ShippingMethod\Model\ShipmentStatus;

require_once __DIR__ . '/../www/lib/class.versanddienstleister.php';
foreach (['Package', 'CustomsDeclaration', 'Shipment', 'CreateShipmentResult'] as $model) {
    require_once __DIR__ . "/../classes/Modules/ShippingMethod/Model/$model.php";
}

class WeightRequest
{
    public function __construct(private object $payload) {}
    public function getMethod(): string { return 'POST'; }
    public function getContentType(): string { return 'json'; }
    public function getJson(): object { return $this->payload; }
}
class_alias(WeightRequest::class, Xentral\Components\Http\Request::class);

// Stop at the SQL boundary, before any label file or printer access.
class CapturedWeightSql extends RuntimeException {}
class ApplicationCore
{
    public function __construct(public object $DB, public object $ModuleScriptCache, public object $User, public object $erp) {}
}
class WeightCarrier extends Versanddienstleister
{
    public function __construct(object $payload)
    {
        $this->request = new WeightRequest($payload);
        $this->type = 'dhl_rest';
        $this->app = new ApplicationCore($this, $this, $this, $this);
    }

    public function IncludeJavascriptModules(array $modules): void {}
    public function Firmendaten(string $field): bool { return false; }
    public function Insert(string $sql): never { throw new CapturedWeightSql($sql); }
    public function Update(string $sql): never { throw new CapturedWeightSql($sql); }
    public function GetName(): string { return 'Test'; }
    public function AdditionalSettings(): array { return []; }
    protected function GetShipmentDefaults(int $lieferscheinId): Shipment { return new Shipment(); }
    protected function GetShippingProducts(): array { return []; }
    protected function GetShipmentStatus(string $tracking): ?ShipmentStatus { return null; }
    protected function CreateShipment(object $json): CreateShipmentResult
    {
        $result = new CreateShipmentResult();
        $result->Success = true;
        $result->TrackingNumber = '00340434123456789012';
        return $result;
    }
}

$checks = 0;
foreach ([
    ['{"submit":"print","productId":"V01PAK","package":{"weight":1.25}}', '1.25'],
    ['{"submit":"print","package":{"weight":"2.375"},"weight":9}', '2.375'],
    ['{"submit":"print","package":{"weight":0},"weight":9}', '0'],
    ['{"submit":"print","weight":"1.75"}', '1.75'],
    ['{"submit":"print","package":{}}', ''],
] as [$json, $expected]) {
    foreach ([null, 42] as $packageId) {
        $carrier = new WeightCarrier(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
        try {
            $carrier->Paketmarke('PAGE', 81, 3.5, $packageId);
            throw new RuntimeException('Missing package write');
        } catch (CapturedWeightSql $write) {
            $sql = trim(preg_replace('/\s+/', ' ', $write->getMessage()));
            $fragment = $packageId === null
                ? "VALUES ( 81, '$expected',"
                : "UPDATE versandpakete SET gewicht = '$expected',";
            if (!str_contains($sql, $fragment)) {
                throw new RuntimeException("Expected $fragment in $sql");
            }
            ++$checks;
        }
    }
}
echo "$checks package weight checks passed\n";
