<?php
declare(strict_types=1);

use Xentral\Modules\Verzugskosten\Service\VerzugskostenLog;
use Xentral\Modules\Verzugskosten\Service\VerzugskostenCalculator;

final class LogFakeDb
{
    public ?string $logDate = null;
    public ?string $protocolDate = null;
    public array $queries = [];
    public array $inserts = [];
    public array $transactions = [];
    public bool $failProtocol = false;
    public function fetchValue(string $sql,array $params=[]): ?string {
        $this->queries[]=[$sql,$params];
        return str_contains($sql,'mahnwesen_verzugskosten_log') ? $this->logDate : $this->protocolDate;
    }
    public function perform(string $sql,array $params=[]): void {
        if ($this->failProtocol && str_contains($sql,'rechnung_protokoll')) { throw new RuntimeException('Protocol failed'); }
        $this->inserts[]=[$sql,$params];
    }
    public function lastInsertId(): int { return count($this->inserts)===1 ? 42 : 99; }
    public function beginTransaction(): void { $this->transactions[]='begin'; }
    public function commit(): void { $this->transactions[]='commit'; }
    public function rollBack(): void { $this->transactions[]='rollback'; $this->inserts=[]; }
}
class_alias(LogFakeDb::class,'Xentral\Components\Database\Database');
function eq($expected,$actual): void { if ($expected!==$actual) { throw new RuntimeException(var_export([$expected,$actual],true)); } }
$passed=0;
try {
    foreach (['Data/VerzugskostenErgebnis','Exception/FehlenderBasiszinssatzException','Service/VerzugskostenCalculator','Service/VerzugskostenLog'] as $file) {
        $path=__DIR__.'/../classes/Modules/Verzugskosten/'.$file.'.php'; if (!is_file($path)) { throw new RuntimeException("Missing implementation: $file"); } require_once $path;
    }
    $db=new LogFakeDb(); $log=new VerzugskostenLog($db);
    $db->logDate='2026-10-28'; $db->protocolDate='2026-10-25'; eq('2026-10-25',$log->ersteMahnungVersendet(17)); ++$passed;
    $db->logDate='2026-10-20'; eq('2026-10-20',$log->ersteMahnungVersendet(17)); ++$passed;
    $db->logDate=null; eq('2026-10-25',$log->ersteMahnungVersendet(17)); ++$passed;
    $db->protocolDate=null; eq(null,$log->ersteMahnungVersendet(17)); ++$passed;
    $e=(new VerzugskostenCalculator())->berechne('b2c',1000.0,'EUR',new DateTimeImmutable('2026-11-01'),new DateTimeImmutable('2026-11-30'),true,['2026-07-01'=>1.27]);
    eq(42,$log->schreiben(17,2,'Mahnung 1',$e,'2026-11-30','2026-12-14',5,'tester'));
    eq(2,count($db->inserts)); eq($e->perioden,json_decode($db->inserts[0][1]['perioden_json'],true,512,JSON_THROW_ON_ERROR));
    eq('Verzugskosten: Mahnung 1, Zinsen 5,15 EUR, Pauschale 0,00 EUR',$db->inserts[1][1]['grund']);
    eq(17,$db->inserts[1][1]['rechnung']); eq('tester',$db->inserts[1][1]['bearbeiter']); eq(['begin','commit'],$db->transactions); ++$passed;
    $db2=new LogFakeDb(); $db2->failProtocol=true;
    try { (new VerzugskostenLog($db2))->schreiben(17,2,'Mahnung 1',$e,'2026-11-30','2026-12-14',5,'tester'); throw new LogicException('Failure swallowed'); }
    catch (RuntimeException $ex) { eq('Protocol failed',$ex->getMessage()); }
    eq(['begin','rollback'],$db2->transactions); eq([],$db2->inserts); ++$passed;
    $free=(new VerzugskostenCalculator())->berechne('b2b',1000.0,'EUR',new DateTimeImmutable('2026-11-01'),new DateTimeImmutable('2026-11-30'),false,[]);
    $db3=new LogFakeDb(); (new VerzugskostenLog($db3))->schreiben(17,1,'Erinnerung',$free,'2026-11-30','2026-12-14',0,'tester'); eq(2,count($db3->inserts)); eq(0.0,$db3->inserts[0][1]['pauschale']); ++$passed;
    echo "PASS log: $passed cases, 0 failures\n";
} catch (Throwable $ex) { fwrite(STDERR,"FAIL log after $passed cases: {$ex->getMessage()}\n"); exit(1); }
