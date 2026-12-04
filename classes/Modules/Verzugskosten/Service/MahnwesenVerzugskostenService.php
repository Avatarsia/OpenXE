<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

use Xentral\Modules\Verzugskosten\Data\VerzugskostenErgebnis;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

final class MahnwesenVerzugskostenService
{
    private \Closure $saetze;
    private \Closure $ersteMahnung;
    private \Closure $schreiben;
    private \Closure $formatMoney;

    public function __construct(private VerzugskostenCalculator $calculator, callable $saetze,
        callable $ersteMahnung, callable $schreiben, ?callable $formatMoney = null)
    {
        $this->saetze = \Closure::fromCallable($saetze);
        $this->ersteMahnung = \Closure::fromCallable($ersteMahnung);
        $this->schreiben = \Closure::fromCallable($schreiben);
        $this->formatMoney = \Closure::fromCallable($formatMoney ?? static fn ($value) => number_format($value, 2, ',', '.'));
    }

    public function fuerRechnung(array $rechnungarr, array $stufe, string $stichtag): VerzugskostenErgebnis
    {
        $beginn = VerzugsbeginnResolver::ermittle($rechnungarr['versendet_am'] ?? null,
            $rechnungarr['datum'], (int)$rechnungarr['zahlungszieltage'],
            ($this->ersteMahnung)((int)$rechnungarr['id']));
        $datum = new \DateTimeImmutable($stichtag);
        $aktiv = !empty($stufe['verzugskosten']);
        $waehrung = (string)$rechnungarr['waehrung'];
        $saetze = $aktiv && $waehrung === 'EUR' && $datum >= $beginn
            ? ($this->saetze)($beginn->format('Y-m-d')) : [];
        return $this->calculator->berechne($this->calculator->kundentyp((string)$rechnungarr['typ']),
            (float)$rechnungarr['offen'], $waehrung, $beginn, $datum, $aktiv, $saetze);
    }

    public function vorbereiten(array $rechnungarr, array $stufe, string $stichtag): array
    {
        try {
            return ['verzugskosten' => $this->fuerRechnung($rechnungarr, $stufe, $stichtag), 'fehler' => null];
        } catch (FehlenderBasiszinssatzException $ex) {
            return ['verzugskosten' => null, 'fehler' => $ex->getMessage()];
        }
    }

    public function platzhalter(VerzugskostenErgebnis $e, string $waehrung = 'EUR'): array
    {
        $money = fn ($value) => ($this->formatMoney)($value) . ' ' . $waehrung;
        $saetze = [];
        foreach ($e->perioden as $periode) {
            $saetze[] = number_format((float)$periode['satz'], 2, ',', '.') . ' %';
        }
        return [
            'verzugsbeginn' => $e->verzugsbeginn === null ? '' : (new \DateTimeImmutable($e->verzugsbeginn))->format('d.m.Y'),
            'verzugszinssatz' => implode(' bzw. ', array_unique($saetze)),
            'verzugszinsen' => $money($e->zinsen), 'pauschale' => $money($e->pauschale),
            'gesamtforderung' => $money($e->gesamt), 'mahngebuehr' => $money($e->pauschale),
        ];
    }

    public function vorlage(string $name, string $kundentyp, callable $lookup): string
    {
        if ($kundentyp === 'b2c') {
            $privat = $lookup($name . '_Privat');
            if ($privat !== '' && $privat !== null && $privat !== false) {
                return (string)$privat;
            }
        }
        return (string)$lookup($name);
    }

    public function nachVersand(array $mahnung, int $dateiId, string $user, bool $gedruckt, bool $gemailt): void
    {
        if (empty($mahnung['verzugskosten']) || (!$gedruckt && !$gemailt)
            || (!empty($mahnung['mail']) && !$gemailt) || (!empty($mahnung['fehler']))) {
            return;
        }
        $r = $mahnung['rechnung'];
        ($this->schreiben)((int)$r['id'], (int)$r['mahnwesen'], (string)$r['mahn_name'],
            $mahnung['verzugskosten'], $mahnung['stichtag'], $mahnung['frist_sql'], $dateiId, $user);
    }
}
