<?php

namespace App\Support;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads the cell values of an .xlsx workbook, one sheet at a time, without loading the sheet XML into memory.
 * Values only: no formulas, styles or dates (a date comes back as its serial number). Enough for the data exports
 * the CEYSTEM tools produce; the pair of SimpleXlsxWriter.
 */
class SimpleXlsxReader
{
    private ZipArchive $zip;
    private array $strings = [];
    /** sheet name => zip path */
    private array $sheets = [];

    public function __construct(string $path)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) throw new RuntimeException("Cannot open $path as an .xlsx workbook.");

        $rels = [];
        $relXml = simplexml_load_string((string) $this->zip->getFromName('xl/_rels/workbook.xml.rels'), options: LIBXML_NONET);
        foreach ($relXml?->Relationship ?? [] as $r) $rels[(string) $r['Id']] = ltrim(preg_replace('#^/?xl/#', '', (string) $r['Target']), '/');
        $book = simplexml_load_string((string) $this->zip->getFromName('xl/workbook.xml'), options: LIBXML_NONET);
        if (!$book) throw new RuntimeException('The workbook has no sheet list.');
        foreach ($book->sheets->sheet as $s) {
            $rid = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($rels[$rid])) $this->sheets[(string) $s['name']] = 'xl/' . $rels[$rid];
        }

        $shared = $this->zip->getFromName('xl/sharedStrings.xml');
        if ($shared !== false) {
            $x = new XMLReader();
            $x->XML($shared, null, LIBXML_NONET);
            while ($x->read()) {
                if ($x->nodeType === XMLReader::ELEMENT && $x->name === 'si') {
                    $si = simplexml_load_string($x->readOuterXml(), options: LIBXML_NONET);
                    $this->strings[] = $si ? implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]'))) : '';
                }
            }
        }
    }

    public function sheetNames(): array
    {
        return array_keys($this->sheets);
    }

    /**
     * The rows of a sheet as arrays keyed by the header row's text; blank rows are skipped, blank cells are null.
     * @return \Generator<int, array<string, ?string>> keyed by the spreadsheet row number
     */
    /** @param int $headerRow the sheet row that holds the column names; 0 = the first row with any value */
    public function rows(string $sheet, int $headerRow = 0): \Generator
    {
        if (!isset($this->sheets[$sheet])) throw new RuntimeException("The workbook has no sheet '$sheet'.");
        $x = new XMLReader();
        $x->XML((string) $this->zip->getFromName($this->sheets[$sheet]), null, LIBXML_NONET);
        $header = null;
        while ($x->read()) {
            if ($x->nodeType !== XMLReader::ELEMENT || $x->name !== 'row') continue;
            $number = (int) $x->getAttribute('r');
            $cells = [];
            $row = simplexml_load_string($x->readOuterXml(), options: LIBXML_NONET);
            foreach ($row?->c ?? [] as $c) {
                $col = preg_replace('/\d+/', '', (string) $c['r']);
                $type = (string) $c['t'];
                $value = match ($type) {
                    's' => $this->strings[(int) $c->v] ?? null,
                    'inlineStr' => implode('', array_map('strval', $c->xpath('.//*[local-name()="t"]'))),
                    default => isset($c->v) ? (string) $c->v : null,
                };
                if ($value !== null && trim($value) !== '') $cells[$col] = trim($value);
            }
            if (!$cells || $number < $headerRow) continue;
            if ($header === null) { $header = $cells; continue; }
            $out = [];
            foreach ($header as $col => $name) $out[$name] = $cells[$col] ?? null;
            yield $number => $out;
        }
    }
}
