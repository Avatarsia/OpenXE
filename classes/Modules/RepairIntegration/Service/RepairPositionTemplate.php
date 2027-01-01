<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Service;

use InvalidArgumentException;

final class RepairPositionTemplate
{
    public const VARIABLES = [
        'hersteller' => 'Hersteller', 'modell' => 'Modell', 'seriennummer' => 'Seriennummer',
        'fehlerbeschreibung' => 'Fehlerbeschreibung', 'kundenhinweise' => 'Kundenhinweise',
        'wartungspaket' => 'Wartungspaket', 'eingangsdiagnose' => 'Eingangsdiagnose',
        'reparaturarbeiten' => 'Reparatur-/Wartungsarbeiten', 'leistungsbeschreibung' => 'Leistungsbeschreibung',
        'endkontrolle' => 'Endkontrolle', 'vorgangsnummer' => 'Vorgangsnummer',
        'kva_preis' => 'KVA-Preis laut Formular', 'paketpreis' => 'Paketpreis laut Formular',
    ];

    public static function defaults(): array
    {
        $device = "Ger\u{00E4}t: {hersteller} {modell} | Fehlerbild: {fehlerbeschreibung}";
        return [
            'reparatur' => $device . "\n\n- Eingangsdiagnose: {eingangsdiagnose}\n- Geplante Arbeiten: {reparaturarbeiten}\n- Endkontrolle: {endkontrolle}",
            'reparatur_rechnung' => $device . "\n\n- Eingangsdiagnose: {eingangsdiagnose}\n- Durchgef\u{00FC}hrte Arbeiten: {reparaturarbeiten}\n- Endkontrolle: {endkontrolle}",
            'fee' => $device . "\n\n- Eingangsdiagnose: {eingangsdiagnose}\n- Diagnose und Erstellung des Kostenvoranschlags. Keine Reparatur durchgef\u{00FC}hrt. Abrechnung der vereinbarten KVA-Geb\u{00FC}hr.",
            'wartung' => "Ger\u{00E4}t: {hersteller} {modell} | Wartungspaket: {wartungspaket}\nKundenhinweise: {kundenhinweise}\n\n- Eingangsdiagnose: {eingangsdiagnose}\n- Leistungsumfang: {leistungsbeschreibung}\n- Endkontrolle: {endkontrolle}",
            'reverse_engineering' => "Anforderung: {fehlerbeschreibung}\n\nLeistungsumfang: {leistungsbeschreibung}\nVorgang: {vorgangsnummer}",
            'individualisierung' => "Anforderung: {fehlerbeschreibung}\n\nLeistungsumfang: {leistungsbeschreibung}\nVorgang: {vorgangsnummer}",
        ];
    }

    public static function serviceFieldDefaults(string $serviceType): array
    {
        if (!in_array($serviceType, ['reparatur', 'wartung'], true)) return [];
        return [
            'public_diagnosis' => 'Mechanik, Verkabelung/Elektronik, Hotend/Extruder, Achsen/Riemen, Firmware',
            'final_check' => 'Reinigung, Schmierung, Kalibrierung, Funktionstest & Testdruck',
        ];
    }

    public static function values(array $details, string $ticketKey): array
    {
        $fieldDefaults = self::serviceFieldDefaults((string)($details['service_type'] ?? ''));
        $package = (string)($details['wartung_paket'] ?? '');
        $package = ['basis' => 'Basiswartung', 'voll' => 'Vollwartung', 'komplett' => 'Komplettwartung'][$package] ?? $package;
        return [
            'hersteller' => $details['manufacturer'] ?? '', 'modell' => $details['model'] ?? '',
            'seriennummer' => $details['serial_number'] ?? '',
            'fehlerbeschreibung' => $details['issue_description'] ?? '',
            'kundenhinweise' => ($details['service_type'] ?? '') === 'wartung' ? ($details['wartung_notes'] ?? '') : ($details['issue_description'] ?? ''),
            'wartungspaket' => $package, 'eingangsdiagnose' => $details['public_diagnosis'] ?? ($fieldDefaults['public_diagnosis'] ?? ''),
            'reparaturarbeiten' => $details['service_work'] ?? '',
            'leistungsbeschreibung' => $details['service_work'] ?? '',
            'endkontrolle' => $details['final_check'] ?? ($fieldDefaults['final_check'] ?? ''), 'vorgangsnummer' => $ticketKey,
            'kva_preis' => self::displayAmount($details['diagnosis_cost_snapshot'] ?? null),
            'paketpreis' => self::displayAmount($details['wartung_paket_price_snapshot'] ?? null),
        ];
    }

    public static function validate(string $template): void
    {
        if (trim($template) === '' || strlen($template) > 12000) {
            throw new InvalidArgumentException('Produkttext-Vorlage muss 1 bis 12000 Bytes enthalten.');
        }
        preg_match_all('/\{([^{}\r\n]*)\}/', $template, $matches);
        foreach ($matches[1] as $name) {
            if (!isset(self::VARIABLES[$name])) {
                throw new InvalidArgumentException('Unbekannter Platzhalter: {' . $name . '}');
            }
        }
    }

    public static function render(string $template, array $details, string $ticketKey): string
    {
        self::validate($template);
        $values = self::values($details, $ticketKey);
        $missing = [];
        $text = preg_replace_callback('/\{([^{}\r\n]*)\}/', static function (array $match) use ($values, &$missing): string {
            $value = trim((string)$values[$match[1]]);
            if ($value === '') {
                $missing[] = self::VARIABLES[$match[1]];
            }
            return $value;
        }, $template);
        if ($missing !== []) {
            throw new InvalidArgumentException('Produkttext unvollstaendig: ' . implode(', ', array_unique($missing)) . '. Leistungsdaten ergaenzen oder Vorlage anpassen.');
        }
        if (strlen($text) > 50000) {
            throw new InvalidArgumentException('Produkttext ist zu lang (maximal 50000 Bytes).');
        }
        return $text;
    }

    public static function toDocumentHtml(string $text): string
    {
        return str_replace(["\r\n", "\r", "\n"], '<br>', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    public static function normalizeAmount($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Ungueltiger Betrag.');
        }
        $value = str_replace(' ', '', trim((string)$value));
        if ($value === '') {
            return null;
        }
        if (str_contains($value, ',')) {
            if (!preg_match('/^(?:\d+|\d{1,3}(?:\.\d{3})+),\d{1,2}$/', $value)) {
                throw new InvalidArgumentException('Ungueltiger Betrag.');
            }
            $value = str_replace(['.', ','], ['', '.'], $value);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $value)) {
            $value = str_replace('.', '', $value);
        }
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value) || (float)$value > 99999999.99) {
            throw new InvalidArgumentException('Betrag muss zwischen 0 und 99999999,99 liegen, mit maximal zwei Nachkommastellen.');
        }
        return number_format((float)$value, 2, '.', '');
    }

    public static function grossToNet(string $gross, float $taxRate): string
    {
        if (!is_finite($taxRate) || $taxRate < 0 || $taxRate > 100) {
            throw new InvalidArgumentException('ERP-Steuersatz ist ungueltig.');
        }
        return number_format((float)self::normalizeAmount($gross) / (1 + $taxRate / 100), 6, '.', '');
    }

    private static function displayAmount($value): string
    {
        return $value === null || $value === '' ? '' : number_format((float)$value, 2, ',', '.') . ' EUR';
    }
}
