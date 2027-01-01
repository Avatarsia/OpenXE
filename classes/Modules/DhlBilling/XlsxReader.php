<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use InvalidArgumentException;
use RuntimeException;
use XMLReader;
use ZipArchive;

/** Read the single DHL worksheet as strings, without evaluating formulas or resolving relationships. */
final class XlsxReader
{
    public function rows(string $path): iterable
    {
        if (!class_exists(ZipArchive::class) || !class_exists(XMLReader::class)) {
            throw new RuntimeException('Fuer XLSX werden ZIP und XMLReader benoetigt.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('XLSX-Datei ist ungueltig.');
        }
        if ($zip->numFiles > 256) {
            throw new InvalidArgumentException('Zu viele Eintraege in XLSX-Datei.');
        }
        $sheet = null;
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $size += $entry['size'];
            if ($size > 32 * 1024 * 1024) {
                throw new InvalidArgumentException('XLSX-Datei entpackt groesser als 32 MiB.');
            }
            if (preg_match('~^xl/worksheets/[^/]+\.xml$~i', $entry['name'])) {
                if ($sheet !== null) {
                    throw new InvalidArgumentException('Bitte genau ein DHL-Tabellenblatt importieren.');
                }
                $sheet = $entry['name'];
            }
        }
        if ($sheet === null) {
            throw new InvalidArgumentException('XLSX-Tabellenblatt fehlt.');
        }

        $strings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach ($this->nodes($zip, 'xl/sharedStrings.xml') as $node) {
                if ($node->nodeType === XMLReader::ELEMENT && $node->localName === 'si') {
                    if ($node->depth !== 1 || count($strings) >= 200000) {
                        throw new InvalidArgumentException('Zu viele XLSX-Texte.');
                    }
                    $text = $node->readString();
                    if (strlen($text) > 4096) {
                        throw new InvalidArgumentException('Zu langer XLSX-Text.');
                    }
                    $strings[] = $text;
                }
            }
        }
        $row = null;
        $column = null;
        foreach ($this->nodes($zip, $sheet) as $node) {
            if ($node->nodeType === XMLReader::END_ELEMENT && $node->localName === 'row') {
                if ($row === null) {
                    throw new InvalidArgumentException('Ungueltige XLSX-Zeile.');
                }
                yield $row;
                $row = null;
            }
            if ($node->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($node->localName === 'row') {
                if ($row !== null) {
                    throw new InvalidArgumentException('Verschachtelte XLSX-Zeilen.');
                }
                $row = $node->isEmptyElement ? null : [];
            } elseif ($node->localName === 'c' && $row !== null) {
                if (!preg_match('/^([A-Z])?([A-Z])\d+$/D', $node->getAttribute('r') ?? '', $match)) {
                    throw new InvalidArgumentException('Ungueltige XLSX-Zelladresse.');
                }
                $column = ($match[1] === '' ? 0 : (ord($match[1]) - 64) * 26) + ord($match[2]) - 65;
                if (isset($row[$column]) || $column >= 128) {
                    throw new InvalidArgumentException('Ungueltige oder doppelte XLSX-Spalte.');
                }
                $type = $node->getAttribute('t');
                $row[$column] = '';
            } elseif ($node->localName === 'f') {
                throw new InvalidArgumentException('XLSX-Formeln sind nicht erlaubt.');
            } elseif (in_array($node->localName, ['v', 't'], true) && isset($row[$column])) {
                $value = $node->readString();
                if ($type === 's') {
                    if (!ctype_digit($value) || !isset($strings[$value])) {
                        throw new InvalidArgumentException('Ungueltiger XLSX-Textverweis.');
                    }
                    $value = $strings[$value];
                }
                $row[$column] .= $value;
                if (strlen($row[$column]) > 4096) {
                    throw new InvalidArgumentException('Zu langer XLSX-Zellinhalt.');
                }
            }
        }
    }

    private function nodes(ZipArchive $zip, string $name): iterable
    {
        $size = $zip->statName($name)['size'];
        $xml = $zip->getFromName($name, $size + 1);
        if (!$xml || strlen($xml) !== $size || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException('Ungueltige oder unsichere XLSX-XML-Daten.');
        }
        $reader = new XMLReader();
        $reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        unset($xml);
        $closed = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new InvalidArgumentException('XLSX-Dokumenttyp nicht erlaubt.');
            }
            if ($reader->depth === 0 && $reader->nodeType === XMLReader::END_ELEMENT) {
                $closed = true;
            }
            yield $reader;
        }
        if (!$closed) {
            throw new InvalidArgumentException('Unvollstaendige XLSX-Daten.');
        }
    }
}
