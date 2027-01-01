<?php

namespace Xentral\Modules\Welcome\Service;

final class WorkplaceDocuments
{
    private $app;

    public function __construct($app)
    {
        $this->app = $app;
    }

    public function documents(): array
    {
        $erp = $this->app->erp;
        $documents = [];
        foreach (['rechnung' => 'soll', 'auftrag' => 'gesamtsumme', 'angebot' => 'gesamtsumme'] as $module => $amount) {
            if (!$erp->RechteVorhanden($module, 'list')) {
                continue;
            }

            // Match the respective list views. Only orders and invoices allow sales rep access.
            if ($module === 'angebot') {
                $rights = $erp->ProjektRechte();
            } elseif ($module === 'auftrag') {
                $rights = $erp->ProjektRechte('d.projekt', true, 'd.vertriebid');
            } else {
                $rights = $erp->ProjektRechte('p.id', true, 'd.vertriebid');
            }
            if ($erp->Firmendaten('kleinunternehmer')) {
                $amount = 'umsatz_netto';
            }
            $status = $module === 'rechnung'
                ? "CASE WHEN d.status = 'storniert' AND d.teilstorno = 1 THEN 'teilstorno'
                        WHEN d.status = 'storniert' THEN d.status
                        ELSE COALESCE(NULLIF(d.zahlungsstatus, ''), d.status) END"
                : 'd.status';

            $documents[$module] = $this->rows(
                "SELECT d.id, d.belegnr AS number, d.name, d.datum AS date, $status AS status,
                        d.$amount AS amount, d.waehrung AS currency
                 FROM $module d LEFT JOIN projekt p ON p.id = d.projekt
                 WHERE d.status <> 'angelegt' AND d.belegnr <> '' $rights
                 ORDER BY d.datum DESC, d.id DESC LIMIT 8"
            );
        }

        return $documents;
    }

    public function overdue(): ?array
    {
        $erp = $this->app->erp;
        if (!$erp->RechteVorhanden('rechnung', 'list')) {
            return null;
        }

        $rights = $erp->ProjektRechte('p.id', true, 'd.vertriebid');
        return $this->rows(
            "SELECT d.id, d.belegnr AS number, d.name, d.datum AS date, d.zahlungsstatus AS status,
                    d.soll - d.ist AS amount, d.waehrung AS currency,
                    DATEDIFF(CURRENT_DATE, d.datum) - d.zahlungszieltage AS days
             FROM rechnung d LEFT JOIN projekt p ON p.id = d.projekt
             WHERE d.status IN ('freigegeben', 'versendet', 'abgeschlossen') AND d.belegnr <> ''
               AND d.zahlungsstatus = 'offen' AND d.soll > d.ist AND d.mahnwesen_gesperrt = 0
               AND DATEDIFF(CURRENT_DATE, d.datum) > d.zahlungszieltage $rights
             ORDER BY days DESC, d.id DESC LIMIT 8"
        );
    }

    private function rows(string $sql): array
    {
        $result = [];
        foreach ($this->app->DB->SelectArr($sql) ?: [] as $row) {
            $document = [
                'id' => (int)$row['id'],
                'number' => (string)$row['number'],
                'name' => (string)$row['name'],
                'date' => (string)$row['date'],
                'status' => ucfirst((string)$row['status']),
                'amount' => (string)$row['amount'],
                'currency' => $row['currency'] ?: 'EUR',
            ];
            if (isset($row['days'])) {
                $document['days'] = (int)$row['days'];
            }
            $result[] = $document;
        }

        return $result;
    }
}
