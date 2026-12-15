<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

use DateTimeImmutable;
use Xentral\Modules\Verzugskosten\Data\VerzugskostenErgebnis;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

final class VerzugskostenCalculator
{
    public function kundentyp(string $rechnungTyp): string
    {
        return $rechnungTyp === 'firma' ? 'b2b' : 'b2c';
    }

    public function berechne(string $kundentyp, float $offen, string $waehrung, DateTimeImmutable $verzugsbeginn, DateTimeImmutable $stichtag, bool $kostenAktiv, array $basiszinssaetze): VerzugskostenErgebnis
    {
        $verzugsbeginn = $verzugsbeginn->setTime(0, 0);
        $stichtag = $stichtag->setTime(0, 0);
        $grund = $waehrung !== 'EUR' ? 'waehrung' : (!$kostenAktiv ? 'stufe_ohne_kosten' : ($stichtag < $verzugsbeginn ? 'vor_verzug' : null));
        if ($grund !== null) {
            return new VerzugskostenErgebnis($grund === 'vor_verzug', $grund, $kundentyp, $offen, 0.0, 0.0, $offen, [], $verzugsbeginn->format('Y-m-d'));
        }
        ksort($basiszinssaetze);
        $start = $verzugsbeginn->format('Y-m-d');
        if (!$basiszinssaetze || array_key_first($basiszinssaetze) > $start) {
            throw new FehlenderBasiszinssatzException($start);
        }
        $aufschlag = $kundentyp === 'b2b' ? 9.0 : 5.0;
        $perioden = [];
        $summe = 0.0;
        $dates = array_keys($basiszinssaetze);
        foreach ($dates as $index => $ab) {
            $von = max($verzugsbeginn, new DateTimeImmutable($ab));
            $bis = isset($dates[$index + 1]) ? min($stichtag, (new DateTimeImmutable($dates[$index + 1]))->modify('-1 day')) : $stichtag;
            if ($von > $bis) {
                continue;
            }
            $tage = (int)$von->diff($bis)->days + 1;
            $basiszins = (float)$basiszinssaetze[$ab];
            $satz = $basiszins + $aufschlag;
            $betrag = $offen * $satz / 100 * $tage / 365;
            $summe += $betrag;
            $perioden[] = ['von' => $von->format('Y-m-d'), 'bis' => $bis->format('Y-m-d'), 'tage' => $tage, 'basiszins' => $basiszins, 'aufschlag' => $aufschlag, 'satz' => $satz, 'betrag' => $betrag];
        }
        $zinsen = round($summe, 2, PHP_ROUND_HALF_UP);
        $pauschale = $kundentyp === 'b2b' ? 40.0 : 0.0;
        return new VerzugskostenErgebnis(true, null, $kundentyp, $offen, $zinsen, $pauschale, round($offen + $zinsen + $pauschale, 2, PHP_ROUND_HALF_UP), $perioden, $start);
    }
}
