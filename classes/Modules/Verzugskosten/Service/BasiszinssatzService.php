<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

use Xentral\Components\Database\Database;
use Xentral\Modules\Verzugskosten\Exception\FehlenderBasiszinssatzException;

final class BasiszinssatzService
{
    public const BUNDESBANK_URL = 'https://api.statistiken.bundesbank.de/rest/data/BBIN1/M.DE.BBK.BBKBAS2.EUR.ME?format=bbk_csv&lang=en';

    private \Closure $download;

    public function __construct(private Database $db, private BundesbankBasiszinsParser $parser, ?callable $download = null)
    {
        $this->download = $download === null ? static function (): string {
            $curl = curl_init(self::BUNDESBANK_URL);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FAILONERROR => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
            $body = curl_exec($curl);
            if ($body === false) {
                throw new \RuntimeException('Bundesbank-Abruf fehlgeschlagen: ' . curl_error($curl));
            }
            return $body;
        } : \Closure::fromCallable($download);
    }

    public function alle(): array
    {
        $rates = [];
        foreach ($this->db->fetchAll('SELECT gueltig_ab, satz FROM mahnwesen_basiszinssatz ORDER BY gueltig_ab') as $row) {
            $rates[$row['gueltig_ab']] = (float)$row['satz'];
        }
        ksort($rates);
        return $rates;
    }

    public function abrufen(): int
    {
        $rates = $this->parser->parse(($this->download)());
        $known = $this->alle();
        $inserted = 0;
        foreach ($rates as $date => $rate) {
            if (array_key_exists($date, $known)) {
                continue;
            }
            $this->insert($date, $rate, 'Bundesbank BBK01.SU0115', 0, '');
            ++$inserted;
        }
        return $inserted;
    }

    public function manuellErfassen(string $gueltigAb, float $satz, string $user): void
    {
        self::validateDate($gueltigAb);
        if (!is_finite($satz) || abs($satz) >= 1000) {
            throw new \InvalidArgumentException('Ungueltiger Basiszinssatz');
        }
        if (array_key_exists($gueltigAb, $this->alle())) {
            throw new \InvalidArgumentException('Basiszinssatz fuer dieses Datum existiert bereits');
        }
        $this->insert($gueltigAb, $satz, 'Manuell', 1, $user);
    }

    public function sicherstellenAb(string $datum): array
    {
        self::validateDate($datum);
        $rates = $this->alle();
        $missing = $this->fehlendAb($rates, $datum);
        if ($missing !== null) {
            try {
                $this->abrufen();
            } catch (\Throwable $ex) {
                throw new FehlenderBasiszinssatzException($missing, $ex);
            }
            $rates = $this->alle();
            $missing = $this->fehlendAb($rates, $datum);
            if ($missing !== null) {
                throw new FehlenderBasiszinssatzException($missing);
            }
        }
        return $rates;
    }

    private function fehlendAb(array $rates, string $datum): ?string
    {
        if (!$rates || array_key_first($rates) > $datum) {
            return $datum;
        }
        // Jede Halbjahresgrenze braucht einen belegten Satz, auch bei unveraendertem Wert.
        $start = new \DateTimeImmutable(substr($datum, 0, 4) . (substr($datum, 5, 2) < '07' ? '-01-01' : '-07-01'));
        $end = max(new \DateTimeImmutable('today'), new \DateTimeImmutable($datum));
        for ($date = $start; $date <= $end; $date = $date->modify('+6 months')) {
            if (!isset($rates[$date->format('Y-m-d')])) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    private static function validateDate(string $datum): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if (!$date || $date->format('Y-m-d') !== $datum) {
            throw new \InvalidArgumentException('Ungueltiges Datum: ' . $datum);
        }
    }

    private function insert(string $date, float $rate, string $source, int $manual, string $user): void
    {
        $this->db->perform('INSERT INTO mahnwesen_basiszinssatz
            (gueltig_ab, satz, quelle, abgerufen_am, manuell, erfasst_von)
            VALUES (:gueltig_ab, :satz, :quelle, NOW(), :manuell, :erfasst_von)',
            ['gueltig_ab' => $date, 'satz' => $rate, 'quelle' => $source, 'manuell' => $manual, 'erfasst_von' => $user]);
    }
}
