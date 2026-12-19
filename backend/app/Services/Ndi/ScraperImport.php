<?php

namespace App\Services\Ndi;

use App\Support\SimpleXlsxReader;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Loads a CEYSTEM AI data scraper workbook ("පළමු ඩේටා ස්ක්‍රේපර් එක සදහා ලැයිස්තුව") into the knowledge base (ndi.kb_*).
 *
 * The workbook's own rule is kept: the Administration master is never changed and no code is created; topics are
 * matched to existing items by Id and classification code together. Every record stays an AI draft until the steward
 * reviews it. Mapping rows are resolved to real Capitals, Pillars, SDG targets and Administration items so a person can
 * propose them, but nothing is mapped by the import. Re-importing updates records in place; a record whose content
 * changed goes back to "pending" review.
 */
class ScraperImport
{
    public const METHOD = 'scraper-ceystem-v2';

    /** sheet => [category, id column, title columns, body columns, source column, evidence column, confidence column, status column] */
    private const SHEETS = [
        '04_Subject_Profile' => ['subject', 'Fact_ID', ['Field_Name'], ['Value_EN', 'Definition_or_Description'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Verification_Status'],
        '05_Technical_Profile' => ['technical', 'Technical_Record_ID', ['Parameter', 'Technical_Category'], ['Description_or_Value'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Verification_Status'],
        '06_Economic_Profile' => ['economic', 'Economic_Record_ID', ['Cost_or_Revenue_Item', 'Economic_Category'], ['Description'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Verification_Status'],
        '08_Location_Data' => ['location', 'Location_Record_ID', ['Place_Name', 'Location_Type'], ['Land_Use', 'Soil_or_Terrain', 'Water_Source', 'Ownership_or_Tenure'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '09_Person_Data' => ['person', null, ['Person_Role', 'Workforce_Category'], ['Skills_or_Qualification', 'Employment_Type'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '10_Organisation_Data' => ['organisation', null, ['Organisation_Name'], ['Mandate_or_Role', 'Services_or_Functions'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '11_Goods_Data' => ['goods', null, ['Goods_Name'], ['Specification', 'Quality_Standard'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '12_Services_Data' => ['services', null, ['Service_Name', 'Service_Type'], ['Service_Description'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '13_Knowledge_Data' => ['knowledge', 'Knowledge_Record_ID', ['Knowledge_Title'], ['Knowledge_Summary'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '14_Process_Data' => ['process', 'Process_ID', ['Process_Name', 'Process_Stage'], ['Activity_or_Method', 'Output'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '15_Time_Data' => ['time', 'Time_Record_ID', ['Period_or_Season', 'Time_Type'], ['Duration', 'Frequency'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '16_Management_Data' => ['management', 'Management_Record_ID', ['Management_Area'], ['Policy_or_Governance_Mechanism', 'Planning_or_Budget_Process', 'Risk_or_Control', 'Monitoring_Indicator'], 'Source_ID', 'Evidence_ID', null, 'Verification_Status'],
        '17_Legal_Register' => ['legal', 'Legal_Record_ID', ['Official_Title'], ['Relevance_to_Topic'], null, null, 'AI_Confidence_0_1', 'Legal_Review_Status'],
        '18_Legal_Provisions' => ['legal_provision', 'Provision_ID', ['Provision_Title', 'Section_Regulation_Rule_No'], ['Provision_Summary', 'Official_Text_Quote_Short'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Verification_Status'],
        '27_Cross_Cutting' => ['cross_cutting', null, ['Assessment_Area', 'Dimension'], ['Question_or_Finding', 'Risk_or_Gap'], 'Source_ID', 'Evidence_ID', 'Confidence_0_1', 'Verification_Status'],
        '20_Item_Capital_Map' => ['capital_map', null, ['Capital_Code'], ['Rationale', 'Contribution_Pathway'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Mapping_Status'],
        '22_Item_Pillar_Map' => ['pillar_map', null, ['Pillar_Code'], ['Rationale', 'Strategic_Objective'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Mapping_Status'],
        '26_Item_SDG_Map' => ['sdg_map', null, ['Target_Code', 'Goal_No'], ['Rationale', 'Contribution_Pathway'], 'Source_ID', 'Evidence_ID', 'AI_Confidence_0_1', 'Mapping_Status'],
        '07_Admin_Link_Staging' => ['admin_link', null, ['Admin_Item_Name_EN'], ['Relation_Rationale'], 'Source_ID', 'Evidence_ID', 'Confidence_0_1', 'Link_Status'],
    ];
    public const MAPPING_CATEGORIES = ['capital_map', 'pillar_map', 'sdg_map', 'admin_link'];
    private const CHUNK = 400;

    private array $skipped = [];
    private array $byName = [];
    // Every workbook numbers its topics, runs, sources and evidence from 000001, so one file's TOP-000515 is another
    // file's different subject. Stored IDs carry their batch ("B7/TOP-000515") so a second file cannot overwrite the first.
    private string $ns = '';

    /** @return array{batch_id:?int, counts:array, skipped:array, master_mismatches:int, dry_run:bool} */
    public function run(string $path, string $importedBy, bool $dryRun = false, bool $reload = false): array
    {
        $hash = hash_file('sha256', $path);
        $batch = DB::selectOne('SELECT id FROM ndi.kb_batches WHERE sha256 = ?', [$hash]);
        // Reloading the same file updates its rows in place; a fact whose content is unchanged keeps its review.
        if ($batch && !$reload) throw new RuntimeException("This exact file was already imported as batch #$batch->id. Use --reload to load it again.");
        $book = new SimpleXlsxReader($path);
        foreach (['03_Scraper_Queue', '28_Source_Register', '29_Evidence_Register', ...array_keys(self::SHEETS)] as $required) {
            if (!in_array($required, $book->sheetNames(), true)) throw new RuntimeException("This is not a CEYSTEM scraper workbook: the sheet '$required' is missing.");
        }

        $this->skipped = [];
        $result = null;
        DB::beginTransaction();
        try {
            $batchId = $batch->id ?? DB::table('ndi.kb_batches')->insertGetId(['file_name' => mb_substr(basename($path), 0, 255), 'sha256' => $hash, 'imported_by' => $importedBy]);
            // A file imported before IDs carried their batch keeps its plain IDs, so reloading it still updates in place.
            $legacy = $batch && DB::table('ndi.kb_topics')->where('batch_id', $batchId)->where('topic_id', 'not like', 'B%/%')->exists();
            $this->ns = $legacy ? '' : "B$batchId/";
            $counts = ['runs' => $this->runs($book, $batchId), 'sources' => $this->sources($book, $batchId)];
            $counts['evidence'] = $this->evidence($book, $batchId);
            $counts['topics'] = $this->topics($book, $batchId);
            $counts += $this->records($book, $batchId);
            $mismatches = $this->masterCheck($book);
            DB::table('ndi.kb_batches')->where('id', $batchId)->update(['counts' => json_encode($counts + ['skipped' => array_sum(array_map('count', $this->skipped)), 'master_mismatches' => $mismatches])]);
            $result = ['batch_id' => $dryRun ? null : $batchId, 'counts' => $counts, 'skipped' => $this->skipped, 'master_mismatches' => $mismatches, 'dry_run' => $dryRun];
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        return $result;
    }

    private function runs(SimpleXlsxReader $book, int $batch): int
    {
        $rows = [];
        foreach ($book->rows('30_Scraper_Run_Log') as $r) {
            if (!$this->id($r['Scraper_Run_ID'] ?? null, 'RUN')) continue;
            $rows[] = ['run_id' => $this->k($r['Scraper_Run_ID']), 'batch_id' => $batch, 'topic_id' => $this->k($r['Topic_ID'] ?? null), 'ran_at' => $r['Run_DateTime'], 'model' => $r['AI_Model_or_Version'],
                'prompt_version' => $r['Prompt_Template_Version'], 'search_query' => $r['Search_Query'], 'domains' => $r['Domains_Visited'],
                'records' => is_numeric($r['Records_Extracted'] ?? null) ? (int) $r['Records_Extracted'] : null, 'gaps' => $r['Errors_or_Gaps'], 'status' => $r['Run_Status']];
        }
        return $this->upsert('ndi.kb_runs', $rows, 'run_id');
    }

    private function sources(SimpleXlsxReader $book, int $batch): int
    {
        $rows = [];
        foreach ($book->rows('28_Source_Register') as $n => $r) {
            if (!$this->id($r['Source_ID'] ?? null, 'SRC')) { $this->skip('source', $n, 'no Source_ID'); continue; }
            $url = $r['URL_or_DOI'] ?? null;
            $rows[] = ['source_id' => $this->k($r['Source_ID']), 'batch_id' => $batch, 'source_type' => $r['Source_Type'], 'title' => $r['Source_Title'], 'publisher' => $r['Publisher_or_Author'],
                'published' => $r['Publication_Date'], 'accessed_on' => $this->date($r['Access_Date'] ?? null), 'official' => strtolower((string) ($r['Official_or_Primary_Source'] ?? '')) === 'yes',
                'url' => $url && preg_match('#^https?://#i', $url) ? $url : null, 'language' => $r['Language'], 'jurisdiction' => $r['Jurisdiction'], 'licence' => $r['Licence_or_Access_Notes'],
                'reliability' => $r['Source_Reliability'], 'scrape_method' => $r['Scrape_Method'], 'run_id' => $this->k($r['Scraper_Run_ID'] ?? null),
                'notes' => trim(($r['Notes'] ?? '') . ($url && !preg_match('#^https?://#i', $url) ? " Reference: $url" : '')) ?: null];
        }
        return $this->upsert('ndi.kb_sources', $rows, 'source_id');
    }

    private function evidence(SimpleXlsxReader $book, int $batch): int
    {
        $sources = array_flip(DB::table('ndi.kb_sources')->pluck('source_id')->all());
        $rows = [];
        foreach ($book->rows('29_Evidence_Register') as $n => $r) {
            if (!$this->id($r['Evidence_ID'] ?? null, 'EVD')) { $this->skip('evidence', $n, 'no Evidence_ID'); continue; }
            $source = $this->k($r['Source_ID'] ?? null);
            $rows[] = ['evidence_id' => $this->k($r['Evidence_ID']), 'batch_id' => $batch, 'source_id' => isset($sources[$source]) ? $source : null, 'evidence_type' => $r['Evidence_Type'],
                'title' => $r['File_or_Page_Title'], 'locator' => $r['Page_or_Section'], 'quote' => $r['Quoted_Text_or_Extract'], 'summary' => $r['Evidence_Summary'],
                'supports' => $r['Supports_Fact_ID_or_Map_ID'], 'captured_on' => $this->date($r['Capture_Date'] ?? null), 'access_class' => $r['Access_Class']];
            if ($source && !isset($sources[$source])) $this->skip('evidence_source', $n, "source $source is not in the register; evidence kept without it");
        }
        return $this->upsert('ndi.kb_evidence', $rows, 'evidence_id');
    }

    /** Topics are matched to the master by Id and classification code together; a mismatch is never guessed. */
    private function topics(SimpleXlsxReader $book, int $batch): int
    {
        $rows = [];
        foreach ($book->rows('03_Scraper_Queue') as $n => $r) {
            if (!$this->id($r['Topic_ID'] ?? null, 'TOP')) { $this->skip('topic', $n, 'no Topic_ID'); continue; }
            $ceycode = null;
            if (is_numeric($r['Admin_Item_ID'] ?? null)) {
                $item = DB::selectOne('SELECT ceycode, code FROM public.administrations WHERE id = ?', [(int) $r['Admin_Item_ID']]);
                if ($item && (string) $item->code === (string) $r['Admin_Item_Code']) $ceycode = $item->ceycode;
                else $this->skip('topic_link', $n, "{$r['Topic_ID']}: Id {$r['Admin_Item_ID']} and code {$r['Admin_Item_Code']} do not name the same master item; kept unlinked");
            }
            $rows[] = ['topic_id' => $this->k($r['Topic_ID']), 'batch_id' => $batch, 'ceycode' => $ceycode, 'admin_id' => is_numeric($r['Admin_Item_ID'] ?? null) ? (int) $r['Admin_Item_ID'] : null,
                'admin_code' => $r['Admin_Item_Code'], 'name_en' => $r['Topic_Name_EN'], 'name_si' => $r['Topic_Name_SI'], 'topic_type' => $r['Topic_Type'],
                'component' => $r['Primary_Admin_Component'], 'geo_level' => $r['Geographic_Level'], 'scrape_status' => $r['Scrape_Status'], 'notes' => $r['Notes']];
        }
        return $this->upsert('ndi.kb_topics', $rows, 'topic_id');
    }

    private function records(SimpleXlsxReader $book, int $batch): array
    {
        $topics = DB::table('ndi.kb_topics')->pluck('ceycode', 'topic_id')->all();
        $sources = array_flip(DB::table('ndi.kb_sources')->pluck('source_id')->all());
        $evidence = array_flip(DB::table('ndi.kb_evidence')->pluck('evidence_id')->all());
        $targets = $this->targetCatalogue($book);
        $counts = [];
        foreach (self::SHEETS as $sheet => [$category, $idCol, $titleCols, $bodyCols, $srcCol, $evdCol, $confCol, $statusCol]) {
            $rows = [];
            $keys = [];
            foreach ($book->rows($sheet) as $n => $r) {
                $topic = $this->k($r['Topic_ID'] ?? null);
                if (!array_key_exists((string) $topic, $topics)) { $this->skip($category, $n, "unknown topic '" . ($r['Topic_ID'] ?? '') . "'"); continue; }
                $title = $this->first($r, $titleCols);
                $body = $this->first($r, $bodyCols);
                $source = $srcCol ? $this->k($r[$srcCol] ?? null) : null;
                $ev = $evdCol ? $this->k($r[$evdCol] ?? null) : null;
                if ($title === null && $body === null) { $this->skip($category, $n, 'empty row'); continue; }
                $attrs = array_filter(array_diff_key($r, array_flip(array_filter([$idCol, 'Topic_ID', $srcCol, $evdCol, $confCol, $statusCol]))), fn ($v) => $v !== null);
                // Kept, but flagged: the AI cited nothing, so the reviewer has nothing to check it against.
                if ($srcCol && $source === null && $ev === null) $attrs['_unsourced'] = true;
                if ($source !== null && !isset($sources[$source])) { $attrs['_missing_source'] = $r[$srcCol]; $source = null; }
                if ($ev !== null && !isset($evidence[$ev])) { $attrs['_missing_evidence'] = $r[$evdCol]; $ev = null; }
                if (in_array($category, self::MAPPING_CATEGORIES, true)) $attrs['_target'] = $this->resolveTarget($category, $r, $topics[$topic], $targets);

                $id = $idCol ? ($r[$idCol] ?? null) : null;
                $key = $this->ns . ($id && preg_match('/^[A-Z]{3}-\d{4,}$/', $id) ? $id : $category . '-' . substr(sha1($topic . '|' . json_encode($r, JSON_UNESCAPED_UNICODE)), 0, 20));
                if (isset($keys[$key])) { $this->skip($category, $n, "duplicate record $key"); continue; }
                $keys[$key] = true;
                $confidence = $confCol && is_numeric($r[$confCol] ?? null) && $r[$confCol] >= 0 && $r[$confCol] <= 1 ? round((float) $r[$confCol], 3) : null;
                $rows[] = ['batch_id' => $batch, 'record_key' => $key, 'topic_id' => $topic, 'ceycode' => $topics[$topic], 'category' => $category,
                    'title' => $title, 'body' => $body, 'attrs' => json_encode($attrs, JSON_UNESCAPED_UNICODE), 'source_id' => $source, 'evidence_id' => $ev,
                    'ai_confidence' => $confidence, 'scraper_status' => mb_substr((string) ($r[$statusCol] ?? ''), 0, 24) ?: null];
            }
            $counts[$category] = $this->upsertRecords($rows);
        }
        return $counts;
    }

    /** What a mapping row points at in this system, or why it cannot be proposed. */
    private function resolveTarget(string $category, array $r, ?string $ceycode, array $t): array
    {
        if (!$ceycode) return ['ok' => false, 'reason' => 'The topic is not linked to an Administration item.'];
        $relation = ['DIRECT' => 'direct', 'INDIRECT' => 'indirect'][strtoupper((string) ($r['Relation_Type'] ?? ''))] ?? 'indirect';
        $relevance = in_array(strtolower((string) ($r['Relevance_Level'] ?? '')), ['high', 'medium', 'low'], true) ? strtolower($r['Relevance_Level']) : 'medium';
        switch ($category) {
            case 'capital_map':
                $id = $t['capitals'][$r['Capital_Code'] ?? ''] ?? null;
                return $id ? ['ok' => true, 'type' => 'capital', 'id' => $id, 'relation' => $relation, 'relevance' => $relevance] : ['ok' => false, 'reason' => "Unknown Capital code {$r['Capital_Code']}."];
            case 'pillar_map':
                $id = $t['pillars'][$r['Pillar_Code'] ?? ''] ?? null;
                return $id ? ['ok' => true, 'type' => 'pillar', 'id' => $id, 'relation' => $relation, 'relevance' => $relevance] : ['ok' => false, 'reason' => "Unknown Pillar code {$r['Pillar_Code']}."];
            case 'sdg_map':
                $relation = strtolower((string) ($r['Direct_or_Indirect'] ?? '')) === 'direct' ? 'direct' : 'indirect';
                if (empty($r['Target_Code'])) return ['ok' => false, 'reason' => 'Only a goal is named; a mapping needs an SDG target.'];
                $id = $t['sdg'][$r['Target_Code']] ?? null;
                return $id ? ['ok' => true, 'type' => 'sdg_target', 'id' => $id, 'relation' => $relation, 'relevance' => 'medium'] : ['ok' => false, 'reason' => "SDG target {$r['Target_Code']} is not in the catalogue."];
            default: // admin_link: a component link, only across components and only to an item that exists as named
                $matched = 'id';
                if (is_numeric($r['Admin_Item_ID_Existing'] ?? null)) {
                    $item = DB::selectOne('SELECT ceycode, code, section FROM public.administrations WHERE id = ?', [(int) $r['Admin_Item_ID_Existing']]);
                    if (!$item || (string) $item->code !== (string) ($r['Admin_Item_Code_Existing'] ?? '')) return ['ok' => false, 'reason' => 'The named Administration item does not match the master.'];
                } else {
                    // The scraper named the item but did not find it: match the exact name inside the named component, never guess.
                    [$item, $why] = $this->itemByName((string) ($r['Admin_Component'] ?? ''), (string) ($r['Admin_Item_Name_EN'] ?? ''), (string) ($r['Admin_Item_Name_SI'] ?? ''));
                    if (!$item) return ['ok' => false, 'reason' => $why];
                    $matched = 'name';
                }
                $own = DB::scalar('SELECT section FROM public.administrations WHERE ceycode = ?', [$ceycode]);
                if ($item->section === $own) return ['ok' => false, 'reason' => "Both items are in $own: that relation is the master's own hierarchy, not a component link."];
                return ['ok' => true, 'type' => 'component', 'ceycode' => $item->ceycode, 'relation' => $relation, 'relevance' => 'medium', 'matched_by' => $matched];
        }
    }

    /** @return array{0: ?object, 1: string} the one master item with this exact name in this component, or why there is none */
    private function itemByName(string $section, string $en, string $si): array
    {
        $en = trim($en); $si = trim($si);
        if ($en === '' && $si === '') return [null, 'The scraper named no item.'];
        $key = "$section|" . mb_strtolower($en) . "|$si";
        if (!array_key_exists($key, $this->byName)) {
            $hits = DB::select('SELECT DISTINCT ceycode, section FROM public.administrations WHERE section = ? AND ((? <> \'\' AND lower(btrim(name_en)) = lower(?)) OR (? <> \'\' AND btrim(name_si) = ?)) LIMIT 3', [$section, $en, $en, $si, $si]);
            $label = $en !== '' ? $en : $si;
            $this->byName[$key] = match (true) {
                !DB::table('public.administrations')->where('section', $section)->exists() => [null, "The master has no $section component yet."],
                count($hits) === 1 => [$hits[0], ''],
                count($hits) > 1 => [null, "Several $section items are named '$label': choose the right one in the master."],
                default => [null, "No $section item is named '$label'; it may need adding to the master."],
            };
        }
        return $this->byName[$key];
    }

    /** Workbook codes → ids here. Capitals and Pillars by name, so a renumbered workbook cannot map to the wrong one. */
    private function targetCatalogue(SimpleXlsxReader $book): array
    {
        $byName = fn (string $table) => DB::table($table)->get(['id', 'name_en'])->mapWithKeys(fn ($r) => [mb_strtolower($r->name_en) => $r->id])->all();
        $capitals = $byName('ndi.capitals');
        $pillars = $byName('ndi.pillars');
        $out = ['capitals' => [], 'pillars' => [], 'sdg' => DB::table('ndi.sdg_targets')->pluck('id', 'code')->all()];
        foreach ($book->rows('19_Capital_Master') as $r) if (isset($capitals[mb_strtolower((string) $r['Capital_Name_EN'])])) $out['capitals'][$r['Capital_Code']] = $capitals[mb_strtolower($r['Capital_Name_EN'])];
        foreach ($book->rows('21_Pillar_Master') as $r) if (isset($pillars[mb_strtolower((string) $r['Pillar_Name_EN'])])) $out['pillars'][$r['Pillar_Code']] = $pillars[mb_strtolower($r['Pillar_Name_EN'])];
        return $out;
    }

    /** Rows of the workbook's Administration reference that no longer match the master (reported, never applied). */
    private function masterCheck(SimpleXlsxReader $book): int
    {
        if (!in_array('01_Admin_Reference', $book->sheetNames(), true)) return 0;
        $bad = 0;
        foreach ($book->rows('01_Admin_Reference') as $n => $r) {
            if (!is_numeric($r['Id'] ?? null)) continue;
            $m = DB::selectOne('SELECT ceycode, code, name_en FROM public.administrations WHERE id = ?', [(int) $r['Id']]);
            if (!$m || $m->ceycode !== $r['CEYCODE'] || (string) $m->code !== (string) $r['Code'] || $m->name_en !== $r['Name (English)']) {
                $bad++;
                if ($bad <= 20) $this->skip('master_check', $n, "Id {$r['Id']} differs from the master (the master is kept)");
            }
        }
        return $bad;
    }

    private function upsertRecords(array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $cols = array_keys($chunk[0]);
            $marks = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, count($cols), '?')) . ')'));
            // Changed content needs a new review; unchanged content keeps its decision.
            DB::insert('INSERT INTO ndi.kb_records (' . implode(',', $cols) . ") VALUES $marks
                ON CONFLICT (record_key) DO UPDATE SET batch_id = EXCLUDED.batch_id, topic_id = EXCLUDED.topic_id, ceycode = EXCLUDED.ceycode, category = EXCLUDED.category,
                  title = EXCLUDED.title, body = EXCLUDED.body, attrs = EXCLUDED.attrs, source_id = EXCLUDED.source_id, evidence_id = EXCLUDED.evidence_id,
                  ai_confidence = EXCLUDED.ai_confidence, scraper_status = EXCLUDED.scraper_status, updated_at = now(),
                  review_status = CASE WHEN (kb_records.title, kb_records.body, kb_records.attrs) IS DISTINCT FROM (EXCLUDED.title, EXCLUDED.body, EXCLUDED.attrs) THEN 'pending' ELSE kb_records.review_status END,
                  review_note = CASE WHEN (kb_records.title, kb_records.body, kb_records.attrs) IS DISTINCT FROM (EXCLUDED.title, EXCLUDED.body, EXCLUDED.attrs) THEN NULL ELSE kb_records.review_note END,
                  reviewed_by_sub = CASE WHEN (kb_records.title, kb_records.body, kb_records.attrs) IS DISTINCT FROM (EXCLUDED.title, EXCLUDED.body, EXCLUDED.attrs) THEN NULL ELSE kb_records.reviewed_by_sub END,
                  reviewed_by_name = CASE WHEN (kb_records.title, kb_records.body, kb_records.attrs) IS DISTINCT FROM (EXCLUDED.title, EXCLUDED.body, EXCLUDED.attrs) THEN NULL ELSE kb_records.reviewed_by_name END,
                  reviewed_at = CASE WHEN (kb_records.title, kb_records.body, kb_records.attrs) IS DISTINCT FROM (EXCLUDED.title, EXCLUDED.body, EXCLUDED.attrs) THEN NULL ELSE kb_records.reviewed_at END",
                array_merge(...array_map('array_values', $chunk)));
        }
        return count($rows);
    }

    private function upsert(string $table, array $rows, string $key): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $cols = array_keys($chunk[0]);
            DB::table($table)->upsert($chunk, [$key], array_values(array_diff($cols, [$key])));
        }
        return count($rows);
    }

    private function first(array $r, array $cols): ?string
    {
        foreach ($cols as $c) if (($r[$c] ?? null) !== null && $r[$c] !== '') return $r[$c];
        return null;
    }

    /** A workbook ID as stored: with this batch's prefix. */
    private function k(?string $id): ?string
    {
        return $id === null || $id === '' ? $id : $this->ns . $id;
    }

    private function id(?string $value, string $prefix): bool
    {
        return $value !== null && preg_match('/^' . $prefix . '-\d{4,}$/', $value) === 1;
    }

    private function date(?string $v): ?string
    {
        if ($v === null) return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) return substr($v, 0, 10);
        if (is_numeric($v) && $v > 20000 && $v < 80000) return gmdate('Y-m-d', (int) (((float) $v - 25569) * 86400)); // Excel serial day
        return null;
    }

    private function skip(string $what, int $row, string $why): void
    {
        $this->skipped[$what][] = "row $row: $why";
    }
}
