<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Minimal .xlsx writer (one sheet, bold frozen header with filters) built on PHP's zip extension, so exports need
 * no extra Composer package. Rows are streamed to a temporary file, so 100k rows do not have to fit in memory.
 *
 *   $xlsx = new SimpleXlsxWriter('Administration');
 *   $xlsx->header(['Id', 'Name']);  $xlsx->row([1, 'Western']);  $path = $xlsx->finish();
 */
class SimpleXlsxWriter
{
    private const MAX_CELL = 32767; // Excel's limit for text in one cell

    private $sheet;
    private string $sheetPath;
    private int $rows = 0;
    private int $columns = 0;
    private array $widths = [];

    public function __construct(private string $sheetName = 'Sheet1')
    {
        $this->sheetPath = tempnam(sys_get_temp_dir(), 'xlsx-sheet-');
        $this->sheet = fopen($this->sheetPath, 'w');
    }

    public function header(array $titles): void
    {
        $this->columns = count($titles);
        foreach ($titles as $i => $title) $this->widths[$i] = min(60, max(10, mb_strlen((string) $title) + 2));
        $this->write($titles, true);
    }

    /** A bold row further down, for a sheet that holds more than one table. */
    public function heading(array $titles): void
    {
        $this->write(array_values($titles), true);
    }

    public function row(array $values): void
    {
        foreach (array_values($values) as $i => $value) {
            if ($value !== null && $this->rows < 500) { // size columns from the first rows only
                $this->widths[$i] = min(60, max($this->widths[$i] ?? 10, mb_strlen((string) $value) + 2));
            }
        }
        $this->write(array_values($values), false);
    }

    /** Build the .xlsx and return its temporary path (the caller deletes it). */
    public function finish(): string
    {
        fclose($this->sheet);
        $last = self::column(max(1, $this->columns)) . max(1, $this->rows);
        $cols = '';
        foreach ($this->widths as $i => $width) $cols .= sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $i + 1, $i + 1, $width);

        $path = tempnam(sys_get_temp_dir(), 'xlsx-');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create the Excel file.');

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xml(mb_substr($this->sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'' . self::xml(mb_substr($this->sheetName, 0, 31)) . '\'!$A$1:$' . preg_replace('/\d+/', '', $last) . '$' . max(1, $this->rows) . '</definedName></definedNames>'
            . '</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // style 0 = normal, style 1 = bold header with a light fill
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF5"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="A1:' . $last . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . $cols . '</cols><sheetData>';
        $tail = '</sheetData><autoFilter ref="A1:' . $last . '"/></worksheet>';
        $full = tempnam(sys_get_temp_dir(), 'xlsx-full-');
        $out = fopen($full, 'w'); fwrite($out, $head);
        $in = fopen($this->sheetPath, 'r'); stream_copy_to_stream($in, $out); fclose($in);
        fwrite($out, $tail); fclose($out);
        $zip->addFile($full, 'xl/worksheets/sheet1.xml');
        $zip->close();

        @unlink($full);
        @unlink($this->sheetPath);
        return $path;
    }

    private function write(array $values, bool $bold): void
    {
        $this->rows++;
        $line = '<row r="' . $this->rows . '">';
        foreach ($values as $i => $value) {
            if ($value === null || $value === '') continue;
            $ref = self::column($i + 1) . $this->rows;
            $style = $bold ? ' s="1"' : '';
            if (!$bold && (is_int($value) || is_float($value))) {
                $line .= '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>';
            } else {
                $text = mb_substr((string) $value, 0, self::MAX_CELL);
                $line .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">' . self::xml($text) . '</t></is></c>';
            }
        }
        fwrite($this->sheet, $line . '</row>');
    }

    // 1 -> A, 27 -> AA
    private static function column(int $n): string
    {
        $s = '';
        for (; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s;
        return $s;
    }

    private static function xml(string $text): string
    {
        // drop characters XML does not allow (control characters), then escape
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
