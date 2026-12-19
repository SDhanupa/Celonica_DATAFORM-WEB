<?php

namespace App\Services\Ndi;

use App\Support\SimpleXlsxReader;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Loads a CEYSTEM component scraper workbook (CEYSTEM_Location_*, CEYSTEM_Organisation_*): one row per
 * Administration item, with a short description, its source and up to two photos.
 *
 * A row is loaded only when its CEYSTEM_ID and CEYSTEM_CODE name the same master item, and only when its source
 * or description names the item: a page about another place is held back, never attached. Photos are kept only
 * with their licence and attribution. Everything loads as a draft for the steward to accept.
 */
class ProfileImport
{
    private const SHEETS = ['Location', 'Person', 'Organisation', 'Goods', 'Services', 'Knowledge', 'Process', 'Time', 'Management'];
    private const HEADER_ROW = 3;
    private const CHUNK = 500;

    private array $skipped = [];

    /** @return array{batch_id:?int, loaded:int, images:int, shared_sources:int, skipped:array, dry_run:bool} */
    public function run(string $path, string $importedBy, bool $dryRun = false, bool $reload = false): array
    {
        $hash = hash_file('sha256', $path);
        $batch = DB::selectOne('SELECT id FROM ndi.kb_batches WHERE sha256 = ?', [$hash]);
        if ($batch && !$reload) throw new RuntimeException("This exact file was already imported as batch #$batch->id. Use --reload to load it again.");
        $book = new SimpleXlsxReader($path);
        if (!in_array('START_HERE', $book->sheetNames(), true)) throw new RuntimeException('This is not a CEYSTEM component scraper workbook: the START_HERE sheet is missing.');

        $this->skipped = [];
        DB::beginTransaction();
        try {
            $batchId = $batch->id ?? DB::table('ndi.kb_batches')->insertGetId(['file_name' => mb_substr(basename($path), 0, 255), 'sha256' => $hash, 'imported_by' => $importedBy]);
            $rows = [];
            foreach (array_intersect(self::SHEETS, $book->sheetNames()) as $sheet) {
                foreach ($book->rows($sheet, self::HEADER_ROW) as $n => $r) {
                    if ($row = $this->row($sheet, $n, $r, $batchId)) $rows[$row['admin_id']] = $row;
                }
            }
            foreach (array_chunk(array_values($rows), self::CHUNK) as $chunk) $this->upsert($chunk);
            $shared = $this->markSharedSources();
            $images = array_sum(array_map(fn ($r) => count(json_decode($r['images'], true)), $rows));
            DB::table('ndi.kb_batches')->where('id', $batchId)->update(['counts' => json_encode(['profiles' => count($rows), 'images' => $images, 'skipped' => array_sum(array_map('count', $this->skipped))])]);
            $result = ['batch_id' => $dryRun ? null : $batchId, 'loaded' => count($rows), 'images' => $images, 'shared_sources' => $shared, 'skipped' => $this->skipped, 'dry_run' => $dryRun];
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        return $result;
    }

    private function row(string $sheet, int $n, array $r, int $batch): ?array
    {
        $id = $r['CEYSTEM_ID'] ?? null;
        $code = $r['CEYSTEM_CODE'] ?? null;
        if (!is_numeric($id) && $code === null) return null;
        $m = is_numeric($id) ? DB::selectOne('SELECT ceycode, section, name_en, name_si FROM public.administrations WHERE id = ?', [(int) $id]) : null;
        if (!$m || $m->ceycode !== $code) { $this->skip($sheet, $n, "Id $id and code $code do not name the same master item"); return null; }
        if ($m->section !== ($r['Component'] ?? $sheet)) { $this->skip($sheet, $n, "$code is a {$m->section} item, the row says " . ($r['Component'] ?? $sheet)); return null; }

        $description = $r['Basic_Description_100_150w'] ?? null;
        [$images, $heldPhotos] = $this->images($r, $m);
        if ($description === null && !$images && !$heldPhotos) return null; // not researched yet

        if ($description !== null && !$this->namesItem($m, $r, $description)) {
            $this->skip($sheet, $n, "$code '{$m->name_en}': the source and description do not name the item (source '" . mb_substr((string) ($r['Source_Title'] ?? ''), 0, 60) . "'); held back");
            return null;
        }
        $url = $r['Source_URL'] ?? null;
        $confidence = $r['Confidence'] ?? null;
        $confidence = is_numeric($confidence) ? (float) $confidence : null;
        if ($confidence !== null && $confidence > 1 && $confidence <= 100) $confidence /= 100;
        $facts = array_values(array_filter(array_map(fn ($i) => $r["Key_Facts_$i"] ?? null, range(1, 5))));

        return ['batch_id' => $batch, 'admin_id' => (int) $id, 'ceycode' => $code, 'description' => $description,
            'key_facts' => json_encode($facts, JSON_UNESCAPED_UNICODE), 'source_title' => $r['Source_Title'] ?? null,
            'source_url' => $url && preg_match('#^https?://#i', $url) ? $url : null, 'source_name' => $r['Source_Name'] ?? null,
            'retrieved_on' => $this->date($r['Retrieved_Date'] ?? null),
            'ai_confidence' => $confidence !== null && $confidence >= 0 && $confidence <= 1 ? round($confidence, 3) : null,
            'scraper_status' => mb_substr((string) ($r['Review_Status'] ?? ''), 0, 24) ?: null,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'flags' => json_encode($heldPhotos ? ['photos_held_back' => $heldPhotos] : new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * Photos with an https address, a licence and an attribution, whose file name or credit names the item.
     * The scraper often picked a picture of something nearby (a mountain for a village, a politician for the village
     * that shares his name, a logo): those are held back in flags.photos_held_back, never shown.
     * @return array{0: array, 1: array} shown photos, held-back photos
     */
    private function images(array $r, object $m): array
    {
        $shown = $held = [];
        foreach (['Image', 'Image_2'] as $p) {
            $url = $r["{$p}_URL"] ?? null;
            if (!$url) continue;
            $page = $r["{$p}_Page_URL"] ?? null;
            $img = ['url' => $url, 'page' => $page && preg_match('#^https://#i', $page) ? $page : null, 'creator' => $r["{$p}_Creator"] ?? null,
                'licence' => $r["{$p}_Licence"] ?? null, 'attribution' => $r["{$p}_Attribution"] ?? null];
            $why = match (true) {
                !preg_match('#^https://#i', $url) => 'not an https address',
                empty($img['licence']) || empty($img['attribution']) => 'no licence or credit',
                !$this->photoNamesItem($m, $url . ' ' . $page . ' ' . $img['attribution']) => 'the photo does not name the item',
                default => null,
            };
            if ($why) $held[] = ['url' => $url, 'reason' => $why];
            else $shown[] = $img;
        }
        return [$shown, $held];
    }

    private function photoNamesItem(object $m, string $text): bool
    {
        $flat = fn (?string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(rawurldecode((string) $s)));
        $hay = $flat($text);
        foreach ([$m->name_en, $m->name_si] as $name) {
            $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $name)), fn ($w) => mb_strlen($w) >= 3));
            if (!$words) continue;
            if (str_contains($hay, $flat($name)) || str_contains($hay, $words[0])) return true;
        }
        return false;
    }

    /** The source title or the description must contain the item's name (its first word, ignoring case and marks). */
    private function namesItem(object $m, array $r, string $description): bool
    {
        $norm = fn (?string $s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $s)));
        $haystack = $norm(($r['Source_Title'] ?? '') . ' ' . $description);
        foreach ([$m->name_en, $m->name_si, $r['Name_EN'] ?? null] as $name) {
            $first = explode(' ', $norm($name))[0] ?? '';
            if ($first !== '' && preg_match('/(^| )' . preg_quote($first, '/') . '/u', $haystack)) return true;
        }
        return false;
    }

    /** A general article used for several items (the town page for each of its GN divisions, the "Pradeshiya Sabha" page for
     *  every council) describes the item only loosely. Flagged when the same page and title serve several items and the
     *  title does not carry this item's full name; sixteen GN divisions all called Medagama, each cited by name, are fine. */
    private function markSharedSources(): int
    {
        DB::statement("UPDATE ndi.item_profiles p SET flags = p.flags - 'shared_source' WHERE jsonb_exists(p.flags, 'shared_source')");
        return DB::update(<<<'SQL'
            UPDATE ndi.item_profiles p SET flags = p.flags || jsonb_build_object('shared_source', s.n)
            FROM (SELECT source_url, source_title, count(*) n FROM ndi.item_profiles WHERE source_url IS NOT NULL GROUP BY 1, 2 HAVING count(*) > 1) s,
                 public.administrations a
            WHERE p.source_url = s.source_url AND p.source_title IS NOT DISTINCT FROM s.source_title AND a.id = p.admin_id
              AND strpos(lower(coalesce(p.source_title, '')), lower(btrim(a.name_en))) = 0
            SQL);
    }

    private function upsert(array $chunk): void
    {
        $cols = array_keys($chunk[0]);
        $marks = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, count($cols), '?')) . ')'));
        $changed = '(item_profiles.description, item_profiles.images) IS DISTINCT FROM (EXCLUDED.description, EXCLUDED.images)';
        // Changed content needs a new review; unchanged content keeps its decision.
        DB::insert('INSERT INTO ndi.item_profiles (' . implode(',', $cols) . ") VALUES $marks
            ON CONFLICT (admin_id) DO UPDATE SET batch_id = EXCLUDED.batch_id, ceycode = EXCLUDED.ceycode, description = EXCLUDED.description,
              key_facts = EXCLUDED.key_facts, source_title = EXCLUDED.source_title, source_url = EXCLUDED.source_url, source_name = EXCLUDED.source_name,
              retrieved_on = EXCLUDED.retrieved_on, ai_confidence = EXCLUDED.ai_confidence, scraper_status = EXCLUDED.scraper_status,
              images = EXCLUDED.images, flags = EXCLUDED.flags, updated_at = now(),
              review_status = CASE WHEN $changed THEN 'pending' ELSE item_profiles.review_status END,
              review_note = CASE WHEN $changed THEN NULL ELSE item_profiles.review_note END,
              reviewed_by_sub = CASE WHEN $changed THEN NULL ELSE item_profiles.reviewed_by_sub END,
              reviewed_by_name = CASE WHEN $changed THEN NULL ELSE item_profiles.reviewed_by_name END,
              reviewed_at = CASE WHEN $changed THEN NULL ELSE item_profiles.reviewed_at END",
            array_merge(...array_map('array_values', $chunk)));
    }

    private function date(?string $v): ?string
    {
        if ($v === null) return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) return substr($v, 0, 10);
        if (is_numeric($v) && $v > 20000 && $v < 80000) return gmdate('Y-m-d', (int) (((float) $v - 25569) * 86400));
        return null;
    }

    private function skip(string $what, int $row, string $why): void
    {
        $this->skipped[$what][] = "row $row: $why";
    }
}
