<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

final class BundesbankBasiszinsParser
{
    public function parse(string $body): array
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $lines = preg_split('/\r\n|\n|\r/', $body);
        $delimiter = str_contains($lines[0] ?? '', ';') ? ';' : ',';
        $rates = [];
        foreach ($lines as $line) {
            $row = str_getcsv($line, $delimiter, '"', '');
            if (!preg_match('/^\d{4}-(01|07)$/', trim($row[0] ?? ''))) {
                continue;
            }
            $date = trim($row[0]) . '-01';
            $value = str_replace(',', '.', trim($row[1] ?? ''));
            if (!preg_match('/^-?\d+(?:\.\d+)?$/', $value)) {
                throw new \UnexpectedValueException('Ungueltiger Bundesbank-Satz fuer ' . $date);
            }
            if (isset($rates[$date])) {
                throw new \UnexpectedValueException('Doppelter Bundesbank-Satz fuer ' . $date);
            }
            $rates[$date] = (float)$value;
        }
        if (!$rates) {
            throw new \UnexpectedValueException('Keine Basiszinssaetze in der Bundesbank-Antwort');
        }
        ksort($rates);
        return $rates;
    }
}
