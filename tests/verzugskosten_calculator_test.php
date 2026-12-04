<?php
declare(strict_types=1);

use Xentral\Modules\Verzugskosten\Service\VerzugskostenCalculator;
use Xentral\Modules\Verzugskosten\Service\VerzugsbeginnResolver as R;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

function same($expected, $actual): void {
    if ($expected !== $actual) { throw new RuntimeException(var_export([$expected, $actual], true)); }
}
function near(float $expected, float $actual): void {
    if (abs($expected - $actual) > 0.001) { throw new RuntimeException("Expected $expected, got $actual"); }
}
function d(string $date): DateTimeImmutable { return new DateTimeImmutable($date); }
$passed = 0;
try {
    foreach (['Data/VerzugskostenErgebnis','Exception/FehlenderBasiszinssatzException','Service/VerzugskostenCalculator','Service/VerzugsbeginnResolver'] as $file) {
        $path = __DIR__ . '/../classes/Modules/Verzugskosten/' . $file . '.php';
        if (!is_file($path)) { throw new RuntimeException("Missing implementation: $file"); }
        require_once $path;
    }
    $c = new VerzugskostenCalculator();
    $e = $c->berechne('b2c',1000.0,'EUR',d('2026-11-01'),d('2026-11-30'),true,['2026-07-01'=>1.27]);
    near(5.15,$e->zinsen); near(0,$e->pauschale); near(1005.15,$e->gesamt); same(30,$e->perioden[0]['tage']); ++$passed;
    $e = $c->berechne('b2b',1000.0,'EUR',d('2026-06-21'),d('2026-07-10'),true,['2026-07-01'=>1.27,'2026-01-01'=>2.27]);
    same(2,count($e->perioden)); same(10,$e->perioden[0]['tage']); near(11.27,$e->perioden[0]['satz']); near(5.90,$e->zinsen); near(40,$e->pauschale); near(1045.90,$e->gesamt); ++$passed;
    same('2026-06-30',$e->perioden[0]['bis']); same('2026-07-01',$e->perioden[1]['von']); same($e->perioden,$e->toArray()['perioden']); ++$passed;
    $e = $c->berechne('b2c',1000.0,'EUR',d('2026-01-01'),d('2026-01-30'),true,['2013-01-01'=>-0.88]);
    near(4.12,$e->perioden[0]['satz']); near(3.39,$e->zinsen); ++$passed;
    $e = $c->berechne('b2b',1000.0,'EUR',d('2026-12-10'),d('2026-12-04'),true,[]);
    near(0,$e->zinsen); near(0,$e->pauschale); same(true,$e->kostenBerechnet); same('vor_verzug',$e->grund); ++$passed;
    $e = $c->berechne('b2b',1000.0,'EUR',d('2026-11-01'),d('2026-11-30'),false,[]);
    near(0,$e->zinsen); near(0,$e->pauschale); same(false,$e->kostenBerechnet); same('stufe_ohne_kosten',$e->grund); ++$passed;
    $e = $c->berechne('b2b',1000.0,'CHF',d('2026-11-01'),d('2026-11-30'),true,[]);
    same(false,$e->kostenBerechnet); same('waehrung',$e->grund); near(1000,$e->gesamt); ++$passed;
    try { $c->berechne('b2c',1000.0,'EUR',d('2026-06-20'),d('2026-07-10'),true,['2026-07-01'=>1.27]); throw new RuntimeException('Missing exception'); }
    catch (FehlenderBasiszinssatzException $ex) { same('2026-06-20',$ex->getFehlendAb()); } ++$passed;
    foreach (['firma'=>'b2b','herr'=>'b2c','frau'=>'b2c',''=>'b2c'] as $type=>$expected) { same($expected,$c->kundentyp($type)); } ++$passed;
    foreach ([['2026-10-20 09:00:00',0,null,'2026-11-20'],['2026-10-20 09:00:00',0,'2026-10-28','2026-10-29'],['0000-00-00 00:00:00',0,null,'2026-11-20'],['2026-10-20 09:00:00',45,null,'2026-12-05'],['2026-10-20 09:00:00',45,'2026-10-25','2026-12-05']] as [$sent,$days,$first,$expected]) {
        same($expected,R::ermittle($sent,'2026-10-20',$days,$first)->format('Y-m-d')); ++$passed;
    }
    $e = $c->berechne('b2c',1.0,'EUR',d('2024-06-30'),d('2024-07-01'),true,['2024-01-01'=>95.0,'2024-07-01'=>95.0]);
    near(0.01,$e->zinsen); same(1,$e->perioden[0]['tage']); ++$passed;
    $e = $c->berechne('b2b',600.0,'EUR',d('2026-06-21'),d('2026-07-10'),true,['2026-01-01'=>2.27,'2026-07-01'=>1.27]);
    near(3.54,$e->zinsen); near(643.54,$e->gesamt); ++$passed;
    $e = $c->berechne('b2c',1000.0,'EUR',d('2026-01-01'),d('2026-01-01'),true,['2026-01-01'=>-6.0]);
    near(-1.0,$e->perioden[0]['satz']); near(-0.03,$e->zinsen); ++$passed;
    $e = $c->berechne('b2c',1000.0,'EUR',d('2025-12-31'),d('2026-01-01'),true,['2025-07-01'=>1.0,'2026-01-01'=>2.0]);
    same(2,count($e->perioden)); same(1,$e->perioden[0]['tage']); same(1,$e->perioden[1]['tage']); near(0.36,$e->zinsen); ++$passed;
    echo "PASS calculator: $passed cases, 0 failures\n";
} catch (Throwable $ex) { fwrite(STDERR,"FAIL calculator after $passed cases: {$ex->getMessage()}\n"); exit(1); }
