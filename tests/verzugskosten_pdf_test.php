<?php
declare(strict_types=1);

if (!class_exists('PDF_EPS')) {
    class PDF_EPS
    {
        public float $x = 15.0;
        public float $y = 100.0;
        public float $lMargin = 15.0;
        public float $rMargin = 15.0;
        public float $PageBreakTrigger = 270.0;
        public string $CurOrientation = 'P';

        public function __construct($orientation = 'P', $unit = 'mm', $format = 'A4')
        {
        }

        public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = 0, $link = '')
        {
            $this->x += (float)$w;
        }

        public function Ln($h = null)
        {
            $this->x = $this->lMargin;
            $this->y += $h !== null ? (float)$h : 5.0;
        }

        public function Line($x1, $y1, $x2, $y2)
        {
        }

        public function SetFont($family, $style = '', $size = 0)
        {
        }

        public function SetTextColor($r, $g = null, $b = null)
        {
        }

        public function SetDrawColor($r, $g = null, $b = null)
        {
        }

        public function SetY($y, $resetX = true)
        {
            $this->y = (float)$y;
            if ($resetX) {
                $this->x = $this->lMargin;
            }
        }

        public function GetY()
        {
            return $this->y;
        }

        public function GetX()
        {
            return $this->x;
        }

        public function AcceptPageBreak()
        {
            return true;
        }

        public function AddPage($orientation = '')
        {
            $this->x = $this->lMargin;
            $this->y = 50.0;
        }
    }
}

require_once __DIR__ . '/../www/lib/dokumente/class.briefpapier.php';
require_once __DIR__ . '/../www/lib/dokumente/class.rechnung.php';

class VerzugskostenPdfTestStub extends RechnungPDF
{
    /** @var array<int, array<string, mixed>> */
    public array $recordedCells = [];
    /** @var array<int, array<string, float>> */
    public array $recordedLines = [];
    public string $currentStyle = '';
    public float $currentFontSize = 9.0;
    /** @var array{int, int, int} */
    public array $currentTextColor = [0, 0, 0];
    /** @var array{int, int, int} */
    public array $currentDrawColor = [0, 0, 0];

    public function __construct()
    {
        $this->doctype = 'rechnung';
        $this->waehrung = 'EUR';
        $this->anzahlkomma = 2;
        $this->projekt = 0;
        $this->id = 1;
        $this->table = 'rechnung';
        $this->anrede = 'firma';
        $this->ust_befreit = 0;
        $this->app = new class {
            public object $DB;
            public object $erp;

            public function __construct()
            {
                $this->DB = new class {
                    public function Select($sql)
                    {
                        return 0;
                    }
                };
                $this->erp = new class {
                    public function Beschriftung($key)
                    {
                        $map = [
                            'dokument_gesamtnetto' => 'Gesamt Netto',
                            'dokument_gesamt_total' => 'Gesamtsumme',
                            'dokument_zzglmwst' => 'zzgl. MwSt.',
                            'dokument_inklmwst' => 'inkl. MwSt.',
                        ];
                        return $map[$key] ?? $key;
                    }

                    public function RunHook(...$args)
                    {
                    }

                    public function AnzeigeBelegNettoAdresse(...$args)
                    {
                        return true;
                    }

                    public function formatMoney($value, $currency, $decimals = 2)
                    {
                        $dec = ($currency === 'CHF') ? '.' : ',';
                        $thou = ($currency === 'CHF') ? '\'' : '.';
                        return number_format((float)$value, (int)$decimals, $dec, $thou);
                    }

                    public function Firmendaten($key)
                    {
                        $styles = [
                            'abstand_gesamtsumme_lr' => 100,
                            'abstand_seitenrandrechts' => 15,
                            'abstand_seitenrandlinks' => 15,
                            'schriftgroesse_gesamt' => 9,
                            'schriftgroesse_gesamt_steuer' => 8,
                            'kleinunternehmer' => '0',
                            'briefpapier_ohnedoppelstrich' => '0',
                        ];
                        return $styles[$key] ?? '';
                    }
                };
            }
        };
        $this->setStyleData([
            'abstand_gesamtsumme_lr' => 100,
            'abstand_seitenrandrechts' => 15,
            'abstand_seitenrandlinks' => 15,
            'schriftgroesse_gesamt' => 9,
            'schriftgroesse_gesamt_steuer' => 8,
            'kleinunternehmer' => '0',
            'briefpapier_ohnedoppelstrich' => '0',
        ]);
    }

    public function GetFont()
    {
        return 'Arial';
    }

    public function SetFont($family, $style = '', $size = 0)
    {
        $this->currentStyle = (string)$style;
        if ($size > 0) {
            $this->currentFontSize = (float)$size;
        }
    }

    public function SetTextColor($r, $g = null, $b = null)
    {
        $this->currentTextColor = [
            (int)$r,
            $g === null ? (int)$r : (int)$g,
            $b === null ? (int)$r : (int)$b,
        ];
    }

    public function SetDrawColor($r, $g = null, $b = null)
    {
        $this->currentDrawColor = [
            (int)$r,
            $g === null ? (int)$r : (int)$g,
            $b === null ? (int)$r : (int)$b,
        ];
    }

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = 0, $link = '')
    {
        $startX = $this->x;
        $this->recordedCells[] = [
            'x' => $startX,
            'y' => $this->y,
            'w' => (float)$w,
            'h' => (float)$h,
            'txt' => (string)$txt,
            'align' => (string)$align,
            'style' => $this->currentStyle,
            'size' => $this->currentFontSize,
            'textColor' => $this->currentTextColor,
        ];
        parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
    }

    public function Line($x1, $y1, $x2, $y2)
    {
        $this->recordedLines[] = [
            'x1' => (float)$x1,
            'y1' => (float)$y1,
            'x2' => (float)$x2,
            'y2' => (float)$y2,
            'drawColor' => $this->currentDrawColor,
        ];
    }

    public function getTotalsArray(): ?array
    {
        return isset($this->totals) && is_array($this->totals) ? $this->totals : null;
    }
}

function assertSameValue($expected, $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($context . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrueValue(bool $cond, string $context): void
{
    if (!$cond) {
        throw new RuntimeException($context);
    }
}

$passed = 0;

try {
    // 1. B2B-Beispiel (offen 1000, zinsen 5.90, pauschale 40, gesamt 1045.90, 2 Perioden)
    $b2bDaten = [
        'kostenBerechnet' => true,
        'grund' => null,
        'kundentyp' => 'b2b',
        'offen' => 1000.0,
        'zinsen' => 5.90,
        'pauschale' => 40.0,
        'gesamt' => 1045.90,
        'verzugsbeginn' => '2026-06-21',
        'perioden' => [
            [
                'von' => '2026-06-21',
                'bis' => '2026-06-30',
                'tage' => 10,
                'basiszins' => 2.27,
                'aufschlag' => 9.0,
                'satz' => 11.27,
                'betrag' => 1000.0 * 11.27 / 100 * 10 / 365,
            ],
            [
                'von' => '2026-07-01',
                'bis' => '2026-07-10',
                'tage' => 10,
                'basiszins' => 1.27,
                'aufschlag' => 9.0,
                'satz' => 10.27,
                'betrag' => 1000.0 * 10.27 / 100 * 10 / 365,
            ],
        ],
    ];

    $rows = Briefpapier::buildVerzugskostenRows($b2bDaten, 'EUR');
    assertSameValue(6, count($rows), 'B2B row count');
    assertSameValue('Rechnungsbetrag', $rows[0]['label'], 'B2B row 0 label');
    assertSameValue('1.000,00 EUR', $rows[0]['betrag'], 'B2B row 0 betrag');
    assertSameValue(false, $rows[0]['fett'], 'B2B row 0 fett');

    assertSameValue('bereits bezahlt', $rows[1]['label'], 'B2B row 1 label');
    assertSameValue('0,00 EUR', $rows[1]['betrag'], 'B2B row 1 betrag');

    assertSameValue("Pauschale \xC2\xA7 288 Abs. 5 BGB", $rows[2]['label'], 'B2B row 2 label');
    assertSameValue('40,00 EUR', $rows[2]['betrag'], 'B2B row 2 betrag');

    assertSameValue('Verzugszinsen', $rows[3]['label'], 'B2B row 3 label');
    assertSameValue('21.06.-30.06.2026 (11,27 %)', $rows[3]['sublabel'], 'B2B row 3 sublabel');
    assertSameValue('3,09 EUR', $rows[3]['betrag'], 'B2B row 3 betrag');

    assertSameValue('Verzugszinsen', $rows[4]['label'], 'B2B row 4 label');
    assertSameValue('01.07.-10.07.2026 (10,27 %)', $rows[4]['sublabel'], 'B2B row 4 sublabel');
    assertSameValue('2,81 EUR', $rows[4]['betrag'], 'B2B row 4 betrag');

    assertSameValue('Gesamtforderung', $rows[5]['label'], 'B2B row 5 label');
    assertSameValue('(nicht umsatzsteuerbar)', $rows[5]['sublabel'], 'B2B row 5 sublabel');
    assertSameValue('1.045,90 EUR', $rows[5]['betrag'], 'B2B row 5 betrag');
    assertSameValue(true, $rows[5]['fett'], 'B2B row 5 fett');
    assertSameValue(true, $rows[5]['trennlinieVorher'], 'B2B row 5 trennlinieVorher');
    ++$passed;

    // 2. Teilzahlung (testPdfBlockMitTeilzahlung: rechnungsbetrag 1000, bezahlt 400, offen 600)
    $teilzahlungDaten = [
        'kostenBerechnet' => true,
        'grund' => null,
        'kundentyp' => 'b2b',
        'rechnungsbetrag' => 1000.0,
        'bezahlt' => 400.0,
        'offen' => 600.0,
        'zinsen' => 3.54,
        'pauschale' => 40.0,
        'gesamt' => 643.54,
        'verzugsbeginn' => '2026-06-21',
        'perioden' => [
            [
                'von' => '2026-06-21',
                'bis' => '2026-06-30',
                'tage' => 10,
                'basiszins' => 2.27,
                'aufschlag' => 9.0,
                'satz' => 11.27,
                'betrag' => 600.0 * 11.27 / 100 * 10 / 365,
            ],
            [
                'von' => '2026-07-01',
                'bis' => '2026-07-10',
                'tage' => 10,
                'basiszins' => 1.27,
                'aufschlag' => 9.0,
                'satz' => 10.27,
                'betrag' => 600.0 * 10.27 / 100 * 10 / 365,
            ],
        ],
    ];

    $rowsTz = Briefpapier::buildVerzugskostenRows($teilzahlungDaten, 'EUR');
    assertSameValue('1.000,00 EUR', $rowsTz[0]['betrag'], 'Teilzahlung Rechnungsbetrag');
    assertSameValue('bereits bezahlt', $rowsTz[1]['label'], 'Teilzahlung bezahlt label');
    assertSameValue('400,00 EUR', $rowsTz[1]['betrag'], 'Teilzahlung bezahlt betrag');
    assertSameValue('1,85 EUR', $rowsTz[3]['betrag'], 'Teilzahlung Periode 1');
    assertSameValue('1,69 EUR', $rowsTz[4]['betrag'], 'Teilzahlung Periode 2');
    assertSameValue('643,54 EUR', $rowsTz[5]['betrag'], 'Teilzahlung Gesamtforderung');
    ++$passed;

    // 3. B2C ohne Pauschale (pauschale = 0 -> Zeile entfaellt)
    $b2cDaten = [
        'kostenBerechnet' => true,
        'grund' => null,
        'kundentyp' => 'b2c',
        'rechnungsbetrag' => 1000.0,
        'bezahlt' => 0.0,
        'offen' => 1000.0,
        'zinsen' => 5.15,
        'pauschale' => 0.0,
        'gesamt' => 1005.15,
        'verzugsbeginn' => '2026-11-01',
        'perioden' => [
            [
                'von' => '2026-11-01',
                'bis' => '2026-11-30',
                'tage' => 30,
                'basiszins' => 1.27,
                'aufschlag' => 5.0,
                'satz' => 6.27,
                'betrag' => 1000.0 * 6.27 / 100 * 30 / 365,
            ],
        ],
    ];

    $rowsB2c = Briefpapier::buildVerzugskostenRows($b2cDaten, 'EUR');
    assertSameValue(4, count($rowsB2c), 'B2C row count without Pauschale');
    foreach ($rowsB2c as $r) {
        assertTrueValue(strpos($r['label'], 'Pauschale') === false, 'B2C must not include Pauschale row');
    }
    assertSameValue('Verzugszinsen', $rowsB2c[2]['label'], 'B2C period label');
    assertSameValue('01.11.-30.11.2026 (6,27 %)', $rowsB2c[2]['sublabel'], 'B2C period sublabel');
    assertSameValue('5,15 EUR', $rowsB2c[2]['betrag'], 'B2C period betrag');
    assertSameValue('1.005,15 EUR', $rowsB2c[3]['betrag'], 'B2C Gesamtforderung');
    ++$passed;

    // 4. null und kostenBerechnet=false -> kein Block
    assertSameValue([], Briefpapier::buildVerzugskostenRows(null, 'EUR'), 'null produces empty rows');
    assertSameValue([], Briefpapier::buildVerzugskostenRows(['kostenBerechnet' => false, 'grund' => 'stufe_ohne_kosten', 'offen' => 1000.0, 'gesamt' => 1000.0], 'EUR'), 'stufe_ohne_kosten produces empty rows');
    assertSameValue([], Briefpapier::buildVerzugskostenRows(['kostenBerechnet' => false, 'grund' => 'waehrung', 'offen' => 1000.0, 'gesamt' => 1000.0], 'CHF'), 'waehrung produces empty rows');
    ++$passed;

    // 5. renderTotals() mit Verzugskosten (B2B): Text, Fett, Trennlinie, buendige Ausrichtung am Summenblock
    $pdf = new VerzugskostenPdfTestStub();
    $pdf->setTotals(['totalArticles' => 840.34, 'total' => 1000.0, 'summen' => [19 => 159.66], 'totalTaxV' => 0, 'totalTaxR' => 0]);
    $pdf->setVerzugskosten($b2bDaten);
    $totalsAfterSet = $pdf->getTotalsArray();
    assertTrueValue(isset($totalsAfterSet['verzugskosten']), 'setVerzugskosten sets totals[verzugskosten]');
    assertSameValue(1000.0, $totalsAfterSet['verzugskosten']['rechnungsbetrag'], 'rechnungsbetrag fallback from total');
    assertSameValue(0.0, $totalsAfterSet['verzugskosten']['bezahlt'], 'bezahlt fallback');
    $pdf->renderTotals();

    $texts = array_map(static fn(array $c): string => $c['txt'], $pdf->recordedCells);
    assertTrueValue(in_array('Gesamtforderung', $texts, true), 'renderTotals outputs Gesamtforderung label');
    assertTrueValue(in_array('(nicht umsatzsteuerbar)', $texts, true), 'renderTotals outputs nicht umsatzsteuerbar sublabel');
    assertTrueValue(in_array('1.045,90 EUR', $texts, true), 'renderTotals outputs 1.045,90 EUR');
    assertTrueValue(in_array("Pauschale \xC2\xA7 288 Abs. 5 BGB", $texts, true), 'renderTotals outputs Pauschale label');

    $gesamtsummeLabelCell = null;
    $gesamtsummeAmountCell = null;
    $rechnungsbetragLabelCell = null;
    $gesamtforderungLabelCell = null;
    $gesamtforderungSublabelCell = null;
    $gesamtforderungAmountCell = null;
    foreach ($pdf->recordedCells as $cell) {
        if ($cell['txt'] === 'Gesamtsumme' && $cell['style'] === 'B') {
            $gesamtsummeLabelCell = $cell;
        }
        if ($cell['txt'] === '1.000,00 EUR' && $cell['style'] === 'B' && $cell['align'] === 'R') {
            $gesamtsummeAmountCell = $cell;
        }
        if ($cell['txt'] === 'Rechnungsbetrag') {
            $rechnungsbetragLabelCell = $cell;
        }
        if ($cell['txt'] === 'Gesamtforderung') {
            $gesamtforderungLabelCell = $cell;
        }
        if ($cell['txt'] === '(nicht umsatzsteuerbar)') {
            $gesamtforderungSublabelCell = $cell;
        }
        if ($cell['txt'] === '1.045,90 EUR') {
            $gesamtforderungAmountCell = $cell;
        }
    }
    assertTrueValue($gesamtsummeLabelCell !== null, 'Gesamtsumme label cell found');
    assertTrueValue($gesamtsummeAmountCell !== null, 'Gesamtsumme amount cell found');
    assertTrueValue($rechnungsbetragLabelCell !== null, 'Rechnungsbetrag label cell found');
    assertTrueValue($gesamtforderungLabelCell !== null && $gesamtforderungLabelCell['style'] === 'B', 'Gesamtforderung label is bold');
    assertTrueValue($gesamtforderungSublabelCell !== null && $gesamtforderungSublabelCell['style'] === '', 'Gesamtforderung sublabel is regular');
    assertTrueValue($gesamtforderungAmountCell !== null && $gesamtforderungAmountCell['style'] === 'B', 'Gesamtforderung amount is bold');
    assertSameValue(9.0, $gesamtforderungLabelCell['size'], 'Gesamtforderung label matches totals font size');
    assertSameValue(8.0, $gesamtforderungSublabelCell['size'], 'Gesamtforderung sublabel matches tax font size');
    assertSameValue([107, 114, 128], $rechnungsbetragLabelCell['textColor'], 'Detail label uses subtle gray from Briefpapier');
    assertSameValue([107, 114, 128], $gesamtforderungSublabelCell['textColor'], 'Sublabel uses subtle gray from Briefpapier');
    assertSameValue([0, 0, 0], $gesamtforderungLabelCell['textColor'], 'Gesamtforderung label is black');
    assertSameValue([0, 0, 0], $gesamtforderungAmountCell['textColor'], 'Gesamtforderung amount is black');
    assertSameValue(25.0, $gesamtforderungAmountCell['w'], 'Gesamtforderung amount column width is 25mm');
    assertSameValue('R', $gesamtforderungAmountCell['align'], 'Gesamtforderung amount column is right-aligned');
    assertSameValue(
        $gesamtsummeLabelCell['x'],
        $rechnungsbetragLabelCell['x'],
        'Detail label left edge aligns with Gesamtsumme'
    );
    assertSameValue(
        $gesamtsummeLabelCell['x'],
        $gesamtforderungLabelCell['x'],
        'Gesamtforderung label left edge aligns with Gesamtsumme'
    );
    assertSameValue(
        $gesamtsummeAmountCell['x'] + $gesamtsummeAmountCell['w'],
        $gesamtforderungAmountCell['x'] + $gesamtforderungAmountCell['w'],
        'Amount column right edge aligns with Gesamtsumme'
    );
    // Double line under Gesamtsumme (2 lines) + separator line before Gesamtforderung (1 line) = 3 lines;
    // the production Briefpapier branch adds a total line above Gesamt (4 lines). Separator is always last.
    assertTrueValue(in_array(count($pdf->recordedLines), [3, 4], true), 'Separator line drawn before Gesamtforderung');
    $separator = $pdf->recordedLines[count($pdf->recordedLines) - 1];
    assertSameValue($gesamtsummeLabelCell['x'], $separator['x1'], 'Separator line starts at label left edge');
    assertSameValue($gesamtsummeAmountCell['x'] + $gesamtsummeAmountCell['w'], $separator['x2'], 'Separator line ends at amount right edge');
    assertSameValue([0, 0, 0], $separator['drawColor'], 'Separator line is black');
    ++$passed;

    // 6. renderTotals() ohne Verzugskosten (null) -> kein Block, unveraendert
    $pdfOhne = new VerzugskostenPdfTestStub();
    $pdfOhne->setTotals(['totalArticles' => 840.34, 'total' => 1000.0, 'summen' => [19 => 159.66], 'totalTaxV' => 0, 'totalTaxR' => 0]);
    $pdfOhne->setVerzugskosten(null);
    $pdfOhne->renderTotals();
    $textsOhne = array_map(static fn(array $c): string => $c['txt'], $pdfOhne->recordedCells);
    assertTrueValue(!in_array('Gesamtforderung', $textsOhne, true), 'No Verzugskosten block when null');
    // 2 lines (double line), 3 with the production Briefpapier total line above Gesamt
    assertTrueValue(in_array(count($pdfOhne->recordedLines), [2, 3], true), 'Only standard double line when no Verzugskosten');
    ++$passed;

    echo "PASS verzugskosten_pdf: $passed cases, 0 failures\n";
} catch (Throwable $ex) {
    fwrite(STDERR, "FAIL verzugskosten_pdf after $passed cases: {$ex->getMessage()}\n");
    exit(1);
}
