<?php
declare(strict_types=1);

use Xentral\Modules\Verzugskosten\Service\BundesbankBasiszinsParser;
use Xentral\Modules\Verzugskosten\Service\BasiszinssatzService;
use Xentral\Modules\Verzugskosten\install\Migration;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

final class BasiszinsFakeDb
{
    public array $ddl = [];
    public array $saetze = [];
    public array $inserts = [];
    private array $schema = [];
    public function fetchAll(string $sql, array $params = []): array {
        if (str_starts_with($sql,'SHOW')) { return isset($this->schema[$sql]) ? [['exists'=>1]] : []; }
        $rows=[]; foreach ($this->saetze as $date=>$rate) { $rows[]=['gueltig_ab'=>$date,'satz'=>(string)$rate]; } return $rows;
    }
    public function exec(string $sql): void {
        $this->ddl[]=$sql;
        if (str_contains($sql,'ALTER TABLE')) { $this->schema["SHOW COLUMNS FROM `mahnwesen` LIKE 'verzugskosten'"]=true; }
        foreach (['mahnwesen_basiszinssatz','mahnwesen_verzugskosten_log'] as $table) {
            if (str_contains($sql,"CREATE TABLE `$table`")) { $this->schema["SHOW TABLES LIKE '$table'"]=true; }
        }
    }
    public function perform(string $sql,array $params=[]): void {
        if (isset($this->saetze[$params['gueltig_ab']])) { throw new RuntimeException('Duplicate date'); }
        $this->saetze[$params['gueltig_ab']]=$params['satz']; $this->inserts[]=$params;
    }
}
class_alias(BasiszinsFakeDb::class,'Xentral\Components\Database\Database');
function check(bool $value,string $message): void { if (!$value) { throw new RuntimeException($message); } }
$passed=0;
try {
    foreach (['Exception/FehlenderBasiszinssatzException','Service/BundesbankBasiszinsParser','install/Migration','Service/BasiszinssatzService'] as $file) {
        $path=__DIR__.'/../classes/Modules/Verzugskosten/'.$file.'.php';
        if (!is_file($path)) { throw new RuntimeException("Missing implementation: $file"); } require_once $path;
    }
    $body=file_get_contents(__DIR__.'/fixtures/bundesbank_basiszins.csv');
    $parser=new BundesbankBasiszinsParser(); $rates=$parser->parse($body);
    check($rates['2002-01-01']===2.57,'2002 January'); check($rates['2013-07-01']===-0.38,'Negative rate'); check(count($rates)>=49,'History'); check(!isset($rates['2002-02-01']),'Only half-year starts'); ++$passed;
    try { $parser->parse('<html>error</html>'); throw new LogicException('Invalid response accepted'); } catch (UnexpectedValueException $ex) {} ++$passed;
    $db=new BasiszinsFakeDb(); Migration::ensure($db); check(count($db->ddl)===3,'Three DDL statements'); Migration::ensure($db); check(count($db->ddl)===3,'Idempotent migration'); ++$passed;
    $calls=0; $service=new BasiszinssatzService($db,$parser,function () use (&$calls,$body): string { ++$calls; return $body; });
    check($service->abrufen()===count($rates),'Import all'); check($service->abrufen()===0,'No overwrite'); check($service->alle()===$rates,'Sorted float rates from DECIMAL strings'); check($db->inserts[0]['manuell']===0,'Source flag'); ++$passed;
    $service->manuellErfassen('2001-07-01',3.0,'tester'); check($service->alle()['2001-07-01']===3.0,'Manual insert');
    try { $service->manuellErfassen('2001-07-01',4.0,'tester'); throw new LogicException('Duplicate accepted'); } catch (InvalidArgumentException $ex) {} ++$passed;
    try { $service->manuellErfassen('2026-02-31',1.0,'tester'); throw new LogicException('Invalid date accepted'); } catch (InvalidArgumentException $ex) {} ++$passed;
    $empty=new BasiszinsFakeDb(); $auto=new BasiszinssatzService($empty,$parser,fn(): string=>$body); check(isset($auto->sicherstellenAb('2002-01-01')['2002-01-01']),'Auto fetch'); ++$passed;
    $bad=new BasiszinssatzService(new BasiszinsFakeDb(),$parser,function (): string { throw new RuntimeException('offline'); });
    try { $bad->sicherstellenAb('2002-01-01'); throw new LogicException('Offline not rejected'); } catch (FehlenderBasiszinssatzException $ex) { check($ex->getFehlendAb()==='2002-01-01','Missing date'); } ++$passed;
    $stale=new BasiszinsFakeDb(); $stale->saetze=['2002-01-01'=>2.57];
    $staleService=new BasiszinssatzService($stale,$parser,fn(): string=>$body); check(count($staleService->sicherstellenAb('2026-01-01'))===count($rates),'Stale rates refreshed'); ++$passed;
    $gap=new BasiszinsFakeDb(); $gap->saetze=$rates; unset($gap->saetze['2025-07-01']);
    $gapService=new BasiszinssatzService($gap,$parser,function (): string { throw new RuntimeException('offline'); });
    try { $gapService->sicherstellenAb('2025-06-21'); throw new LogicException('Missing half-year accepted'); }
    catch (FehlenderBasiszinssatzException $ex) { check($ex->getFehlendAb()==='2025-07-01','Precise missing half-year'); } ++$passed;
    $current=new BasiszinsFakeDb(); $current->saetze=$rates;
    $currentService=new BasiszinssatzService($current,$parser,function (): string { throw new LogicException('Unnecessary download'); });
    check($currentService->sicherstellenAb('2026-01-01')===$rates,'No download with complete current history'); ++$passed;
    check($parser->parse("date;rate;flags\n2002-01;2,57;\n2013-07;-0,38;\n")===['2002-01-01'=>2.57,'2013-07-01'=>-0.38],'German CSV decimals'); ++$passed;
    echo "PASS basiszins: $passed cases, 0 failures\n";
} catch (Throwable $ex) { fwrite(STDERR,"FAIL basiszins after $passed cases: {$ex->getMessage()}\n"); exit(1); }
