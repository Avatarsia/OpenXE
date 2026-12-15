<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

use Xentral\Components\Database\Database;
use Xentral\Modules\Verzugskosten\Data\VerzugskostenErgebnis;

final class VerzugskostenLog
{
    public function __construct(private Database $db)
    {
    }

    public function schreiben(int $rechnungId, int $mahnwesenId, string $stufeName, VerzugskostenErgebnis $e, string $stichtag, string $frist, int $dateiId, string $user): int
    {
        $perioden = json_encode($e->perioden, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->db->beginTransaction();
        try {
            $this->db->perform('INSERT INTO mahnwesen_verzugskosten_log
                (rechnung_id, mahnwesen_id, stufe_name, kundentyp, verzugsbeginn, stichtag, offen,
                 perioden_json, zinsen, pauschale, gesamt, frist, datei_id, erstellt_am, erstellt_von)
                VALUES (:rechnung_id, :mahnwesen_id, :stufe_name, :kundentyp, :verzugsbeginn, :stichtag, :offen,
                 :perioden_json, :zinsen, :pauschale, :gesamt, :frist, :datei_id, NOW(), :erstellt_von)',
                ['rechnung_id' => $rechnungId, 'mahnwesen_id' => $mahnwesenId, 'stufe_name' => $stufeName,
                 'kundentyp' => $e->kundentyp, 'verzugsbeginn' => $e->verzugsbeginn, 'stichtag' => $stichtag,
                 'offen' => $e->offen, 'perioden_json' => $perioden, 'zinsen' => $e->zinsen,
                 'pauschale' => $e->pauschale, 'gesamt' => $e->gesamt, 'frist' => $frist,
                 'datei_id' => $dateiId, 'erstellt_von' => $user]);
            $id = $this->db->lastInsertId();
            $grund = 'Verzugskosten: ' . $stufeName . ', Zinsen ' . number_format($e->zinsen, 2, ',', '.')
                . ' EUR, Pauschale ' . number_format($e->pauschale, 2, ',', '.') . ' EUR';
            $this->db->perform('INSERT INTO rechnung_protokoll (rechnung, zeit, bearbeiter, grund)
                VALUES (:rechnung, NOW(), :bearbeiter, :grund)',
                ['rechnung' => $rechnungId, 'bearbeiter' => $user, 'grund' => $grund]);
            $this->db->commit();
            return $id;
        } catch (\Throwable $ex) {
            $this->db->rollBack();
            throw $ex;
        }
    }

    public function ersteMahnungVersendet(int $rechnungId): ?string
    {
        // Earliest dunning across both sources: the log (since module install) and the core protocol (also older dunnings).
        $dates = [];
        $date = $this->db->fetchValue('SELECT MIN(stichtag) FROM mahnwesen_verzugskosten_log WHERE rechnung_id = :rechnung_id', ['rechnung_id' => $rechnungId]);
        if (!empty($date) && !str_starts_with((string)$date, '0000-00-00')) {
            $dates[] = substr((string)$date, 0, 10);
        }
        $date = $this->db->fetchValue("SELECT DATE(MIN(zeit)) FROM rechnung_protokoll
            WHERE rechnung = :rechnung_id AND (grund LIKE 'Mahnung versendet%' OR grund LIKE 'Mahnung gedruckt%')", ['rechnung_id' => $rechnungId]);
        if (!empty($date) && !str_starts_with((string)$date, '0000-00-00')) {
            $dates[] = substr((string)$date, 0, 10);
        }
        return $dates === [] ? null : min($dates);
    }
}
