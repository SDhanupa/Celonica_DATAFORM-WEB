<?php

namespace App\Services\Ndi;

use App\Support\SimpleXlsxReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

/**
 * Answers from a spreadsheet: one row per question, GN division and period.
 *
 * Every row goes through Observations::submit(), so an import can never store what the form would refuse, and every record
 * keeps the file and row it came from. A file is saved whole or not at all; a check run does the same work and saves nothing.
 */
class ObservationImport
{
    public const COLUMNS = ['indicator_code', 'gn_code', 'period', 'value', 'missing_reason', 'lower_bound', 'upper_bound', 'collected_on', 'respondent_role', 'notes'];
    public const MAX_ROWS = 2000;   // one request has to finish in the gateway's two minutes
    private const MAX_UNPACKED = 60 * 1024 * 1024;
    private const MAX_ERRORS = 200;
    private const YES = ['yes', 'true', '1', 'ඔව්', 'ஆம்'];
    private const NO = ['no', 'false', '0', 'නැත', 'இல்லை'];

    public function __construct(private Observations $observations, private Aggregator $aggregator, private QualityScanner $scanner) {}

    /** @param array{source_id:int, source:string, method:string, file_name:string} $meta */
    public function run(NdiAccess $access, string $path, string $extension, array $meta, bool $checkOnly): array
    {
        $rows = iterator_to_array($this->read($path, $extension));
        $indicators = DB::table('ndi.indicators')->where('active', true)->get(['id', 'code', 'value_type', 'options'])->keyBy(fn ($i) => strtoupper($i->code));
        $errors = [];
        $new = []; $unchanged = 0; $revised = 0; $blank = 0; $seen = []; $affected = [];

        DB::beginTransaction();
        try {
            foreach ($rows as $number => $row) {
                if ($row['value'] === null && $row['missing_reason'] === null) { $blank++; continue; } // a template row nobody answered
                try {
                    $indicator = $indicators[strtoupper((string) $row['indicator_code'])] ?? throw ValidationException::withMessages(['indicator_code' => "Unknown question code \"{$row['indicator_code']}\"."]);
                    if (!preg_match('/^\d{4}(-(0[1-9]|1[0-2]))?$/', (string) $row['period'])) throw ValidationException::withMessages(['period' => 'Write the period as 2026 or 2026-05.']);
                    if ($row['collected_on'] !== null && (!strtotime($row['collected_on']) || $row['collected_on'] > date('Y-m-d'))) throw ValidationException::withMessages(['collected_on' => 'Write the date as 2026-05-31; it cannot be in the future.']);
                    $key = "$indicator->id|{$row['gn_code']}|{$row['period']}";
                    if (isset($seen[$key])) throw ValidationException::withMessages(['indicator_code' => "This question is already answered for this division and period in row $seen[$key]."]);
                    $seen[$key] = $number;

                    $current = DB::table('ndi.observations')->where(['indicator_id' => $indicator->id, 'gn_code' => (string) $row['gn_code'], 'period' => $row['period'], 'is_current' => true])->whereNotIn('status', ['draft', 'rejected'])->first();
                    $value = self::answer($indicator, $row['value']);
                    if ($current && $this->same($current, $indicator, $value, $row)) { $unchanged++; continue; }
                    $saved = $this->observations->submit($access, ['indicator_id' => $indicator->id, 'gn_code' => (string) $row['gn_code'], 'value' => $value, 'source' => $meta['source'], 'source_id' => $meta['source_id'], 'method' => $meta['method']] + $row, false);
                    $new[$number] = $saved->id;
                    if ($current) $revised++;
                    $affected["$indicator->id|{$row['period']}"] = [$indicator->id, $row['period']];
                } catch (ValidationException $e) {
                    $errors[] = ['row' => $number, 'column' => array_key_first($e->errors()), 'message' => collect($e->errors())->flatten()->first()];
                } catch (HttpException $e) {
                    $errors[] = ['row' => $number, 'column' => 'gn_code', 'message' => $e->getMessage()];
                }
            }

            $batch = null;
            if ($checkOnly || $errors || !$new) {
                DB::rollBack();
            } else {
                $batch = DB::table('ndi.import_batches')->insertGetId(['file_name' => mb_substr($meta['file_name'], 0, 200), 'sha256' => hash_file('sha256', $path), 'source_id' => $meta['source_id'],
                    'rows_total' => count($new) + $unchanged, 'rows_saved' => count($new), 'rows_unchanged' => $unchanged, 'created_by_sub' => $access->sub ?? 'unknown', 'created_by_name' => $access->name]);
                foreach (array_chunk($new, 500, true) as $chunk) {
                    DB::update("UPDATE ndi.observations o SET source_table = 'import_batches', source_key = ? || ':' || x.row FROM jsonb_each_text(?::jsonb) AS x(row, id) WHERE o.id = x.id::bigint", [(string) $batch, json_encode((object) $chunk)]);
                }
                Audit::log($access, 'import_batches', $batch, 'import', null, ['file' => $meta['file_name'], 'rows_saved' => count($new), 'rows_unchanged' => $unchanged, 'source_id' => $meta['source_id']]);
                foreach ($affected as [$id, $period]) { $this->aggregator->run((int) $id, $period); $this->scanner->scan((int) $id, $period); }
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['batch_id' => $batch, 'saved' => $batch !== null, 'rows' => count($rows), 'blank' => $blank, 'ready' => count($new), 'revised' => $revised, 'unchanged' => $unchanged,
            'error_count' => count($errors), 'errors' => array_slice($errors, 0, self::MAX_ERRORS), 'indicators' => count(array_unique(array_column($affected, 0))),
            'divisions' => count(array_unique(array_map(fn ($k) => explode('|', $k)[1], array_keys($seen))))];
    }

    /** Yes/no and choice answers may be written as the label people see, in any of the three languages. */
    private static function answer(object $indicator, ?string $value): ?string
    {
        if ($value === null) return null;
        $text = mb_strtolower(trim($value));
        if ($indicator->value_type === 'boolean') return in_array($text, self::YES, true) ? '1' : (in_array($text, self::NO, true) ? '0' : $value);
        foreach ($indicator->value_type === 'category' ? json_decode($indicator->options ?? '[]', true) : [] as $option) {
            foreach ($option as $label) if (mb_strtolower(trim((string) $label)) === $text) return $option['value'];
        }
        return $value;
    }

    private function same(object $current, object $indicator, ?string $value, array $row): bool
    {
        if (($current->missing_reason ?? null) !== $row['missing_reason']) return false;
        if ($value === null) return true;
        return in_array($indicator->value_type, ['category', 'text'], true) ? $current->value_text === trim($value) : is_numeric($value) && $current->value_numeric !== null && (float) $current->value_numeric === (float) $value;
    }

    /** @return \Generator<int, array<string, ?string>> the rows with every known column present, keyed by spreadsheet row */
    private function read(string $path, string $extension): \Generator
    {
        $count = 0;
        foreach ($extension === 'csv' ? $this->csv($path) : $this->xlsx($path) as $number => $cells) {
            $row = [];
            foreach ($cells as $title => $value) {
                $value = trim((string) $value);
                $row[preg_replace('/[^a-z]+/', '_', strtolower(trim((string) $title)))] = $value === '' ? null : $value;
            }
            if ($missing = array_diff(['indicator_code', 'gn_code', 'period', 'value'], array_keys($row))) throw new RuntimeException('The first row must name the columns. Missing: ' . implode(', ', $missing) . '.');
            if (++$count > self::MAX_ROWS) throw new RuntimeException('A file can hold up to ' . number_format(self::MAX_ROWS) . ' rows. Split it and import the parts.');
            $row = array_intersect_key($row, array_flip(self::COLUMNS)) + array_fill_keys(self::COLUMNS, null);
            // Excel turns 2026-05 and 2026-05-31 into day numbers.
            if (preg_match('/^\d{5}(\.0+)?$/', (string) $row['period'])) $row['period'] = gmdate('Y-m', ((int) $row['period'] - 25569) * 86400);
            if (preg_match('/^\d{5}(\.0+)?$/', (string) $row['collected_on'])) $row['collected_on'] = gmdate('Y-m-d', ((int) $row['collected_on'] - 25569) * 86400);
            yield $number => $row;
        }
        if ($count === 0) throw new RuntimeException('The file has no rows under its header.');
    }

    private function csv(string $path): \Generator
    {
        $handle = fopen($path, 'r');
        $titles = array_map(fn ($t) => preg_replace('/^\xEF\xBB\xBF/', '', (string) $t), fgetcsv($handle) ?: []);
        for ($n = 2; ($cells = fgetcsv($handle)) !== false; $n++) {
            if (!array_filter($cells, fn ($c) => trim((string) $c) !== '')) continue;
            if (!mb_check_encoding(implode('', $cells), 'UTF-8')) throw new RuntimeException("Row $n is not UTF-8 text. Save the file as \"CSV UTF-8\" or as .xlsx.");
            yield $n => array_combine($titles, array_slice(array_pad($cells, count($titles), null), 0, count($titles)));
        }
        fclose($handle);
    }

    private function xlsx(string $path): \Generator
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new RuntimeException('This is not an Excel (.xlsx) file.');
        for ($i = 0, $size = 0; $i < $zip->numFiles; $i++) $size += $zip->statIndex($i)['size'];
        $zip->close();
        if ($size > self::MAX_UNPACKED) throw new RuntimeException('This workbook is too large. Keep only the sheet with the answers.');
        $book = new SimpleXlsxReader($path);
        yield from $book->rows($book->sheetNames()[0] ?? throw new RuntimeException('The workbook has no sheet.'));
    }
}
