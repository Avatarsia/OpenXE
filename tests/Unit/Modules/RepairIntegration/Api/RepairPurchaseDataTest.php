<?php
declare(strict_types=1);

namespace Tests\Unit\Modules\RepairIntegration\Api;

use PHPUnit\Framework\TestCase;
use Xentral\Modules\RepairIntegration\Api\RepairApiController;

final class RepairPurchaseDataTest extends TestCase
{
    private const FIELDS = ['order_number', 'po_number', 'invoice_number', 'purchase_date', 'seller'];

    private function map(array $serviceDetails): array
    {
        $class = new \ReflectionClass(RepairApiController::class);
        $mapped = $class->getMethod('mapInboundData')->invoke(
            $class->newInstanceWithoutConstructor(),
            ['request_number' => '202612270001', 'service_details' => $serviceDetails]
        );
        return array_intersect_key($mapped, array_flip(self::FIELDS));
    }

    public function testAllPurchaseFieldsAreMappedAndTrimmed(): void
    {
        self::assertSame([
            'order_number' => 'ORD-1', 'po_number' => '4711', 'invoice_number' => '0',
            'seller' => "O'Brien & Co", 'purchase_date' => '2024-02-29',
        ], $this->map([
            'order_number' => ' ORD-1 ', 'po_number' => 4711, 'invoice_number' => '0',
            'purchase_date' => ' 2024-02-29 ', 'seller' => "O'Brien & Co\n",
        ]));
    }

    public function testEmptyAndMissingValuesAreNotMapped(): void
    {
        self::assertSame([], $this->map([]));
        foreach (['', '   ', null] as $empty) {
            self::assertSame([], $this->map(array_fill_keys(self::FIELDS, $empty)));
        }
    }

    public function testNonScalarAndBooleanValuesAreIgnored(): void
    {
        foreach ([['x'], ['a' => 'b'], [], true, false, new \stdClass()] as $value) {
            self::assertSame([], $this->map(array_fill_keys(self::FIELDS, $value)));
        }
    }

    /** @dataProvider invalidDates */
    public function testInvalidPurchaseDateIsIgnoredWithoutLoggingItsValue($date): void
    {
        $log = tempnam(sys_get_temp_dir(), 'repair-log-');
        $previous = ini_set('error_log', $log);
        try {
            self::assertSame(['invoice_number' => 'R-1'], $this->map(['purchase_date' => $date, 'invoice_number' => 'R-1']));
            $written = (string)file_get_contents($log);
        } finally {
            ini_set('error_log', (string)$previous);
            unlink($log);
        }
        self::assertStringContainsString('invalid purchase_date ignored (202612270001)', $written);
        self::assertStringNotContainsString((string)$date, $written);
    }

    public static function invalidDates(): array
    {
        return [['2026-02-31'], ['2025-02-29'], ['0000-00-00'], ['13.05.2026'], ['2026-5-3'],
            ['2026-05-13 10:00:00'], ["2026-05-13\n2026"], [20260513]];
    }

    public function testOverlongValuesAreCutByCharactersNotBytes(): void
    {
        $long = str_repeat("\u{00FC}", 300);
        $mapped = $this->map(['order_number' => $long, 'po_number' => $long, 'invoice_number' => $long, 'seller' => $long]);
        foreach (['order_number' => 100, 'po_number' => 100, 'invoice_number' => 100, 'seller' => 255] as $field => $length) {
            self::assertSame(str_repeat("\u{00FC}", $length), $mapped[$field]);
        }
    }

    public function testOnlyCutValuesAreLoggedWithoutTheirContent(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'repair-log-');
        $previous = ini_set('error_log', $log);
        try {
            $this->map(['invoice_number' => str_repeat('R', 100), 'seller' => str_repeat('S', 255)]);
            self::assertSame('', (string)file_get_contents($log));
            $this->map(['invoice_number' => str_repeat("\u{00FC}", 101)]);
            $written = (string)file_get_contents($log);
        } finally {
            ini_set('error_log', (string)$previous);
            unlink($log);
        }
        self::assertStringContainsString('invoice_number cut from 101 to 100 characters (202612270001)', $written);
        self::assertStringNotContainsString("\u{00FC}", $written);
    }
}
