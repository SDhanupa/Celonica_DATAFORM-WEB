<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── CEYSTEM NDI (docs/ceystem-ndi-integration-plan.md) ──────────────────────
use App\Services\Ndi\Aggregator;
use App\Services\Ndi\Census;
use App\Services\Ndi\JobRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ndi:aggregate {--indicator= : Only this indicator id}', function (Aggregator $aggregator) {
    $count = $aggregator->rebuild($this->option('indicator') ? (int) $this->option('indicator') : null);
    $this->info("Recalculated $count indicator-periods.");
})->purpose('Rebuild NDI aggregation results from GN observations');

Artisan::command('ndi:refresh-geography', function (Aggregator $aggregator) {
    DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY ndi.gn_units');
    DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY ndi.geo_units');
    $this->info('Geography refreshed: ' . DB::table('ndi.gn_units')->count() . ' GN divisions.');
    // Area sizes may have changed, so coverage percentages must be recalculated.
    $this->info('Recalculated ' . $aggregator->rebuild() . ' indicator-periods.');
})->purpose('Reload NDI geography from grama_niladharis after GN data changes');

Artisan::command('ndi:import-census {--period= : Census year the p_gns figures describe, e.g. 2024} {--status=unverified : unverified or officially_verified}', function (Aggregator $aggregator) {
    $period = (string) $this->option('period');
    $status = (string) $this->option('status');
    if (!preg_match('/^\d{4}$/', $period)) { $this->error('Give the census year with --period=YYYY.'); return 1; }
    if (!in_array($status, ['unverified', 'officially_verified'], true)) { $this->error('--status must be unverified or officially_verified.'); return 1; }

    $human = DB::table('ndi.capitals')->where('code', 'HUMAN')->value('id');
    $counts = [
        'POP_TOTAL' => ['population_both', 'Population'], 'POP_MALE' => ['population_male', 'Male population'], 'POP_FEMALE' => ['population_female', 'Female population'],
        'POP_AGE_0_14' => ['age_0_14', 'Population aged 0–14'], 'POP_AGE_15_59' => ['age_15_59', 'Population aged 15–59'],
        'POP_AGE_60_64' => ['age_60_64', 'Population aged 60–64'], 'POP_AGE_65_PLUS' => ['age_65_above', 'Population aged 65 and above'],
    ];
    $ids = [];
    foreach ($counts as $code => [, $name]) {
        DB::table('ndi.indicators')->updateOrInsert(['code' => $code], ['name_en' => $name, 'unit' => 'persons', 'value_type' => 'number', 'direction' => 'neutral',
            'aggregation' => 'sum', 'profile_section' => 'human', 'capital_id' => $human, 'access_level' => 'public', 'frequency' => 'once', 'updated_at' => now()]);
        $ids[$code] = (int) DB::table('ndi.indicators')->where('code', $code)->value('id');
    }
    // Shares are ratios of the summed counts, so they are correct at every level (never an average of percentages).
    foreach (['POP_FEMALE_SHARE' => ['POP_FEMALE', 'Share of women in the population'], 'POP_AGE_0_14_SHARE' => ['POP_AGE_0_14', 'Share of children aged 0–14'],
              'POP_AGE_65_PLUS_SHARE' => ['POP_AGE_65_PLUS', 'Share of people aged 65 and above']] as $code => [$numerator, $name]) {
        DB::table('ndi.indicators')->updateOrInsert(['code' => $code], ['name_en' => $name, 'unit' => '%', 'value_type' => 'percent', 'direction' => 'neutral',
            'aggregation' => 'ratio', 'numerator_id' => $ids[$numerator], 'denominator_id' => $ids['POP_TOTAL'], 'profile_section' => 'human',
            'capital_id' => $human, 'access_level' => 'public', 'frequency' => 'once', 'updated_at' => now()]);
    }

    $inserted = 0;
    DB::transaction(function () use ($counts, $ids, $period, $status, &$inserted) {
        $source = Census::sourceId($period);
        foreach ($counts as $code => [$column]) {
            // One p_gns row per GN (newest wins); CCODE is ambiguous, so the link is grama_niladhari_id → P-code.
            $inserted += DB::affectingStatement(<<<SQL
                WITH src AS (
                    SELECT DISTINCT ON (g.code) g.code AS gn_code, p.id AS pid, p.$column AS v
                    FROM public.p_gns p JOIN public.grama_niladharis g ON g.id = p.grama_niladhari_id
                    WHERE p.$column IS NOT NULL AND g.code IN (SELECT gn_code FROM ndi.gn_units)
                    ORDER BY g.code, p.id DESC
                ), ins AS (
                    INSERT INTO ndi.observations (indicator_id, gn_code, period, value_numeric, unit, source, method, status, access_level, collected_by_sub, collected_by_name, source_table, source_key, source_id)
                    SELECT ?, src.gn_code, ?, src.v, 'persons', 'Census figures held in CEYSTEM (public.p_gns)', 'census', ?, 'public', 'system:import', 'Census import', 'p_gns', src.pid::text, ?::bigint
                    FROM src
                    ON CONFLICT DO NOTHING
                    RETURNING id, status
                )
                INSERT INTO ndi.verification_log (observation_id, from_status, to_status, actor_sub, actor_name, comment)
                SELECT id, NULL, status, 'system:import', 'Census import', 'Imported from public.p_gns' FROM ins
                SQL, [$ids[$code], $period, $status, $source]);
        }
        Census::assertFits($period);
        DB::table('ndi.audit_log')->insert(['table_name' => 'observations', 'record_id' => 'import:p_gns:' . $period, 'action' => 'import',
            'new_values' => json_encode(['period' => $period, 'status' => $status, 'rows' => $inserted]), 'actor_sub' => 'system:import', 'actor_name' => 'Census import']);
    });

    foreach ($ids as $id) $aggregator->run($id, $period);
    $this->info("Imported $inserted observations for $period and recalculated the aggregates.");
})->purpose('Load p_gns census figures into NDI as GN observations');

Artisan::command('ndi:correct-census-year {from : Year the figures are stored under now} {to : Census year they really describe}', function (Aggregator $aggregator) {
    $moved = Census::correctYear($aggregator, (string) $this->argument('from'), (string) $this->argument('to'));
    $this->info("$moved census records moved from {$this->argument('from')} to {$this->argument('to')} and the results recalculated.");
})->purpose('Correct the year of imported census figures, after checking them against the published census');

Artisan::command('ndi:import-sdg {file : CSV with goal,target_code,target_description,indicator_code,indicator_description,unit,custodian,direction (optional columns may be blank)}', function () {
    $handle = fopen($this->argument('file'), 'r');
    if (!$handle) { $this->error('Cannot read the file.'); return 1; }
    $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), fgetcsv($handle));
    $required = ['goal', 'target_code', 'target_description'];
    if (array_diff($required, $header)) { $this->error('Missing columns: ' . implode(', ', array_diff($required, $header))); return 1; }

    $targets = 0; $indicators = 0; $line = 1;
    DB::transaction(function () use ($handle, $header, &$targets, &$indicators, &$line) {
        while (($values = fgetcsv($handle)) !== false) {
            $line++;
            $row = array_combine($header, array_pad(array_map('trim', $values), count($header), ''));
            if ($row['target_code'] === '') continue;
            $goal = (int) $row['goal'];
            if ($goal < 1 || $goal > 17 || !str_starts_with($row['target_code'], $goal . '.')) throw new RuntimeException("Line $line: target {$row['target_code']} does not belong to goal {$row['goal']}.");
            DB::table('ndi.sdg_targets')->updateOrInsert(['code' => $row['target_code']], ['goal_id' => $goal, 'description_en' => $row['target_description']]);
            $targets++;
            if (($row['indicator_code'] ?? '') !== '') {
                if (!str_starts_with($row['indicator_code'], $row['target_code'] . '.')) throw new RuntimeException("Line $line: indicator {$row['indicator_code']} does not belong to target {$row['target_code']}.");
                $direction = $row['direction'] ?? '';
                if ($direction !== '' && !in_array($direction, ['higher_better', 'lower_better', 'maintain'], true)) throw new RuntimeException("Line $line: direction must be higher_better, lower_better or maintain.");
                $targetId = DB::table('ndi.sdg_targets')->where('code', $row['target_code'])->value('id');
                // Blank optional columns leave existing values alone, so a re-import never erases a steward's edits.
                $optional = array_filter(['unit' => $row['unit'] ?? '', 'custodian' => $row['custodian'] ?? '', 'direction' => $direction], fn ($v) => $v !== '');
                DB::table('ndi.sdg_indicators')->updateOrInsert(['code' => $row['indicator_code']], ['target_id' => $targetId,
                    'description_en' => $row['indicator_description'] ?: $row['indicator_code']] + $optional);
                $indicators++;
            }
        }
    });
    fclose($handle);
    $this->info("Loaded $targets target rows and $indicators indicator rows.");
})->purpose('Load SDG targets and indicators from the SDG tracker (CSV export)');

// Tier, disaggregation and official metadata page of every SDG indicator. Fills blanks only, so a steward's edits stay. Safe to re-run.
Artisan::command('ndi:sdg-metadata', function () {
    $filled = 0;
    foreach (file(database_path('data/ndi_sdg_metadata.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        [$code, $tier, $disaggregation, $url] = explode('|', $line);
        $filled += DB::update("UPDATE ndi.sdg_indicators SET tier = coalesce(tier, ?), disaggregation = coalesce(nullif(disaggregation, ''), nullif(?, '')), calculation_method = coalesce(nullif(calculation_method, ''), ?)
            WHERE code = ? AND (tier IS NULL OR coalesce(calculation_method, '') = '' OR (coalesce(disaggregation, '') = '' AND ? <> ''))", [$tier, $disaggregation, "Official metadata: $url", $code, $disaggregation]);
    }
    $this->info("Filled blank details on $filled SDG indicators.");
})->purpose('Fill the blank tier, disaggregation and methodology of the SDG indicators');

// Sinhala and Tamil names missing from the sources. Fills blanks only. Safe to re-run.
Artisan::command('ndi:names', function () {
    $filled = 0;
    foreach (\App\Services\Ndi\Labels::all() as $key => [, $si, $ta]) {
        [$group, $code] = explode('.', $key, 2) + [1 => ''];
        if ($group === 'indicator') $filled += DB::update('UPDATE ndi.indicators SET name_si = coalesce(name_si, ?), name_ta = coalesce(name_ta, ?) WHERE code = ? AND (name_si IS NULL OR name_ta IS NULL)', [$si, $ta, $code]);
        if ($group === 'goal') $filled += DB::update('UPDATE ndi.sdg_goals SET title_si = coalesce(title_si, ?), title_ta = coalesce(title_ta, ?) WHERE id = ? AND (title_si IS NULL OR title_ta IS NULL)', [$si, $ta, (int) $code]);
        // The circular's own Sinhala names (7.2.3); no official Tamil ones were supplied, so that column stays blank.
        if ($group === 'pillar') $filled += DB::update('UPDATE ndi.pillars SET name_si = ? WHERE code = ? AND name_si IS NULL', [$si, $code]);
    }
    foreach (file(database_path('data/ndi_sdg_targets.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        [$code, $si, $ta] = explode('|', $line);
        $filled += DB::update('UPDATE ndi.sdg_targets SET description_si = coalesce(description_si, ?), description_ta = coalesce(description_ta, ?) WHERE code = ? AND (description_si IS NULL OR description_ta IS NULL)', [$si, $ta, $code]);
    }
    $this->info("Filled the missing names of $filled indicators, goals, targets and pillars.");
})->purpose('Fill the blank Sinhala and Tamil names of indicators, pillars, SDG goals and targets');

// The two documents that found the councils: dates, key provisions, council positions and the national structure. All
// enter as proposals for the steward to check against the official copy; what people have changed is kept. Safe to re-run.
Artisan::command('ndi:praja-shakthi', function () {
    $added = 0;
    $documents = DB::table('ndi.governance_documents')->pluck('id', 'code');
    $bodies = [];
    DB::transaction(function () use (&$added, &$bodies, $documents) {
        foreach (file(database_path('data/ndi_praja_shakthi.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line[0] === '#') continue;
            $c = explode('|', $line);
            if ($c[0] === 'document') $added += DB::update('UPDATE ndi.governance_documents SET issued_on = ? WHERE code = ? AND issued_on IS NULL', [$c[2], $c[1]]);
            elseif (!isset($documents[$c[1]])) continue;
            elseif ($c[0] === 'provision') $added += DB::table('ndi.governance_provisions')->insertOrIgnore(['document_id' => $documents[$c[1]], 'provision_no' => $c[2], 'geo_level' => $c[3], 'responsible' => $c[4], 'body' => $c[5], 'created_by_sub' => 'system']);
            elseif ($c[0] === 'role') $added += DB::table('ndi.cdc_roles')->insertOrIgnore(['source_document_id' => $documents[$c[1]], 'source_provision' => $c[2], 'code' => $c[3], 'member_group' => $c[4], 'max_holders' => (int) $c[5], 'term_months' => 36,
                'name_en' => $c[6], 'name_si' => $c[7], 'name_ta' => $c[8], 'responsibility' => $c[9]])
                + DB::update('UPDATE ndi.cdc_roles SET member_group = ? WHERE code = ? AND member_group IS NULL', [$c[4], $c[3]]);
            elseif ($c[0] === 'body') {
                $id = DB::table('ndi.coordination_bodies')->where(['geo_level' => 'national', 'name' => $c[4]])->value('id');
                if (!$id) { $id = DB::table('ndi.coordination_bodies')->insertGetId(['name' => $c[4], 'body_type' => $c[3], 'geo_level' => 'national', 'geo_code' => 'LK', 'mandate' => $c[6], 'reports_to_id' => $bodies[$c[5]] ?? null, 'source_reference' => "$c[1] §$c[2]"]); $added++; }
                $bodies[$c[4]] = $id;
            }
        }
    });
    $this->info("Added $added entries from the Praja Shakthi circular and the council guideline, all awaiting the steward's check.");
})->purpose('Load council positions, provisions and bodies from the Praja Shakthi documents');

// The client's work breakdown (CDC_VDP_Process_Activity_Action_Database.xlsx). Safe to re-run: names and sources follow the file.
Artisan::command('ndi:work-breakdown', function () {
    $rows = [];
    foreach (file(database_path('data/ndi_work_breakdown.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        $c = array_map(fn ($v) => $v === '' ? null : $v, explode('|', $line));
        if (count($c) !== 10) { $this->error("Wrong number of columns: $line"); return 1; }
        $rows[] = array_combine(['work_id', 'work_type', 'parent_id', 'name_en', 'name_si', 'name_ta', 'functional_area', 'source_document', 'source_pages', 'note'], $c) + ['sort_order' => count($rows) + 1];
    }
    // A step's parent comes before it in the file, so each row can be stored as it is read.
    DB::transaction(function () use ($rows) { foreach ($rows as $r) DB::table('ndi.work_items')->upsert([$r], ['work_id']); });
    $this->info(count($rows) . ' steps of the work breakdown are in place.');
})->purpose('Load the work breakdown of councils and village plans from the client\'s workbook');

// Simplified GN boundaries for the NDI map, from public.gn_divisions (read-only). Safe to re-run.
Artisan::command('ndi:build-shapes', function (\App\Services\Ndi\GnShapeBuilder $builder) {
    ini_set('memory_limit', '1024M');
    @set_time_limit(0);
    $result = $builder->build(fn ($n) => $this->line("  $n boundary rows read"));
    \Illuminate\Support\Facades\Cache::forget('ndi:shapes:version');
    $this->call('ndi:check-boundaries');
    $this->info("Built {$result['built']} GN shapes; {$result['unmatched']} boundary rows had no matching GN code; {$result['skipped']} were unusable.");
})->purpose('Build simplified GN map shapes for NDI from the official boundaries');

// Boundary alignment (Proposal §11): pairs of GN divisions whose mapped areas cover the same ground by 5% or more of the smaller one.
// Below that the overlaps come from simplifying the boundaries for the web map.
Artisan::command('ndi:check-boundaries', function (\App\Services\Ndi\GnShapeBuilder $builder) {
    @set_time_limit(0);
    $r = JobRun::record('boundary_check', fn () => ['overlaps' => $builder->findOverlaps()]);
    $this->info("{$r['overlaps']} pairs of GN boundaries overlap by 5% or more. They are listed in the data quality report.");
})->purpose('Find GN boundaries that overlap');

// Everything an existing installation needs after an update. Each step can be repeated without changing people's work.
Artisan::command('ndi:setup', function () {
    foreach (['ndi:seed-resource-profile', 'ndi:sdg-metadata', 'ndi:names', 'ndi:praja-shakthi', 'ndi:work-breakdown', 'ndi:laws', 'ndi:sync-admin-refs', 'ndi:aggregate', 'ndi:quality-scan', 'ndi:insights', 'ndi:check-boundaries'] as $command) {
        $this->comment($command);
        if ($this->call($command) !== 0) { $this->error("$command failed; fix the cause and run ndi:setup again."); return 1; }
    }
    return 0;
})->purpose('Load and refresh the NDI catalogue, results and checks after an update');

// ── Running the system (the scheduler container runs these; docs/ndi-operations-guide.md) ──
Artisan::command('ndi:backup', function (\App\Services\Ndi\Backup $backup) {
    $r = JobRun::record('backup', fn () => $backup->create());
    $this->info(sprintf('Backup %s written (%.1f MB). %d old backups removed.', $r['backup'], $r['bytes'] / 1048576, $r['removed']));
})->purpose('Write an encrypted backup of the databases and uploaded files');

Artisan::command('ndi:restore-test', function (\App\Services\Ndi\Backup $backup) {
    $r = JobRun::record('restore_test', fn () => $backup->verify());
    $this->info("Backup {$r['backup']} restores: {$r['tables']} tables and {$r['rows']} rows match.");
})->purpose('Restore the newest backup into a temporary database and compare it');

Artisan::command('ndi:health', function () {
    JobRun::record('health', function () {
        $response = \Illuminate\Support\Facades\Http::timeout(15)->acceptJson()->get(config('services.ndi_health_url'));
        if (!$response->ok()) throw new RuntimeException("The health check answered {$response->status()}: " . $response->body());
        return ['ms' => (int) ($response->transferStats?->getTransferTime() * 1000)];
    });
    DB::delete("DELETE FROM ndi.job_runs WHERE job = 'health' AND started_at < now() - interval '90 days'");
})->purpose('Check that the site answers, for the availability measure');

Schedule::command('ndi:health')->everyFiveMinutes()->withoutOverlapping(10);
foreach (['ndi:backup' => '01:30', 'ndi:sync-admin-refs' => '02:30', 'ndi:quality-scan' => '03:00', 'ndi:insights' => '04:00'] as $command => $at) {
    Schedule::command($command)->dailyAt($at)->timezone('Asia/Colombo')->withoutOverlapping(180);
}
Schedule::command('ndi:restore-test')->weeklyOn(0, '04:30')->timezone('Asia/Colombo')->withoutOverlapping(240);

// Analytic consistency checks; flags are proposals for people to confirm or dismiss.
Artisan::command('ndi:quality-scan {--indicator=} {--period=}', function (\App\Services\Ndi\QualityScanner $scanner) {
    @set_time_limit(0);
    $indicator = $this->option('indicator');
    $period = $this->option('period');
    $new = ($indicator && $period) ? $scanner->scan((int) $indicator, $period) : JobRun::record('quality_scan', fn () => ['new_flags' => $scanner->scanAll()])['new_flags'];
    $this->info("$new new quality flags opened for review.");
})->purpose('Scan NDI observations for outliers, sudden changes, inconsistencies and copy-paste patterns');

Artisan::command('ndi:laws', function () {
    $r = \App\Services\Ndi\LawRegister::load();
    $this->info("Added {$r['laws']} laws and {$r['links']} links that wait for the steward.");
    if ($r['unknown']) $this->warn('Not in the master: ' . implode(', ', $r['unknown']));
})->purpose('Load the main laws of Sri Lanka and propose their links to items');

// Not part of ndi:setup: it contacts iNaturalist and Wikimedia Commons, one question a second, and takes hours the first time.
Artisan::command('ndi:pictures {--groups : Only the chosen pictures of groups} {--limit=0 : Look at this many plants}', function (\App\Services\Ndi\CataloguePictures $pictures) {
    @set_time_limit(0);
    $pictures->tell = fn (string $what) => $this->line(now()->format('H:i:s ') . $what);
    $wanted = $this->option('groups') ? $pictures->groups() : $pictures->groups()->concat($pictures->plants((int) $this->option('limit')));
    $this->info($wanted->count() . ' pictures found by name.');
    $r = $pictures->store($wanted);
    $this->info("Stored {$r['stored']}. Left out: {$r['licence']} by licence, {$r['size']} too small, {$r['missing']} not readable, {$r['twice']} already there.");
})->purpose('Find openly licensed pictures for Data Cards that have none');

// Trends and risk concentrations; like the flags, proposals for a person to confirm or dismiss.
Artisan::command('ndi:insights', function (\App\Services\Ndi\Insights $insights) {
    @set_time_limit(0);
    $r = JobRun::record('insights', fn () => $insights->scan());
    $this->info("{$r['trends']} trends and {$r['risks']} risk concentrations are supported by the data; {$r['withdrawn']} earlier findings were withdrawn.");
})->purpose('Look for trends and risk concentrations in NDI data, for review');

// Appendix 4 village resource profile questionnaire. Answers and steward edits are kept. Safe to re-run.
Artisan::command('ndi:seed-resource-profile', function (\App\Services\Ndi\ResourceProfileCatalog $catalog) {
    $r = $catalog->seed();
    $this->info("{$r['questions']} questions: {$r['added']} added, {$r['updated']} brought up to date, {$r['filled']} with blank fields filled. {$r['links']} Administration links proposed for review.");
    foreach ($r['notes'] as $note) $this->line("  $note");
})->purpose('Load the Appendix 4 village resource profile questionnaire into NDI');

// Versioned bridge to the Administration master (Architecture §12 step 2). Safe to re-run; only differences are written.
Artisan::command('ndi:sync-admin-refs {--source-version= : Label of the Administration file or release being reconciled}', function (\App\Services\Ndi\AdminRefSync $sync) {
    @set_time_limit(0);
    $r = JobRun::record('reference_sync', fn () => $sync->run(null, null, $this->option('source-version') ?: null));
    $this->info("Reconciled {$r['rows_seen']} Administration rows: {$r['added']} added, {$r['changed']} changed, {$r['removed']} removed, {$r['restored']} restored.");
    if ($r['duplicate_ceycodes']) $this->warn("{$r['duplicate_ceycodes']} CEYCODEs are used by more than one row.");
})->purpose('Reconcile NDI Administration references with the master, keeping every version');

Artisan::command('ndi:data-key', function () {
    $this->line(\App\Services\Ndi\EvidenceVault::generate());
    $this->comment('Put this in the server .env as NDI_DATA_KEY. Keep a copy in your secret store: files it encrypts cannot be read without it.');
})->purpose('Generate a new NDI evidence encryption key (prints it; changes nothing)');

Artisan::command('ndi:encrypt-evidence {--id=* : Only these evidence ids}', function () {
    // Encrypts plaintext evidence and re-encrypts files under an older key. Each file is written to a new path
    // first and the old one deleted only after the record points at the new one, so a crash loses nothing.
    [, $current] = \App\Services\Ndi\EvidenceVault::current();
    $done = 0; $failed = 0;
    foreach (\Illuminate\Support\Facades\DB::table('ndi.evidence')->where(fn ($q) => $q->whereNull('encryption')->orWhere('key_id', '<>', $current))
        ->when($this->option('id'), fn ($q, $ids) => $q->whereIn('id', array_map('intval', $ids)))->orderBy('id')->cursor() as $e) {
        try {
            $plain = \App\Services\Ndi\EvidenceVault::get($e->storage_path, $e->encryption, $e->key_id);
            if (!hash_equals($e->sha256, hash('sha256', $plain))) throw new RuntimeException('checksum does not match the record');
            $path = dirname($e->storage_path) . '/' . \Illuminate\Support\Str::uuid() . '.enc';
            $keyId = \App\Services\Ndi\EvidenceVault::put($path, $plain);
            \Illuminate\Support\Facades\DB::table('ndi.evidence')->where('id', $e->id)->update(['storage_path' => $path, 'encryption' => \App\Services\Ndi\EvidenceVault::SCHEME, 'key_id' => $keyId]);
            \Illuminate\Support\Facades\Storage::disk('local')->delete($e->storage_path);
            $done++;
        } catch (Throwable $ex) {
            $failed++;
            $this->error("Evidence #{$e->id}: {$ex->getMessage()}");
        }
    }
    $this->info("Encrypted or re-keyed $done file(s); $failed failed.");
    return $failed ? 1 : 0;
})->purpose('Encrypt plaintext NDI evidence and re-encrypt files under older keys');

Artisan::command('ndi:import-scraper {file : CEYSTEM AI data scraper workbook (.xlsx)} {--dry-run : Check and report without saving} {--reload : Load a file that was imported before, updating its rows in place}', function () {
    $path = (string) $this->argument('file');
    if (!is_file($path)) { $this->error("No file at $path."); return 1; }
    try {
        $r = app(\App\Services\Ndi\ScraperImport::class)->run($path, 'console', (bool) $this->option('dry-run'), (bool) $this->option('reload'));
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->table(['What', 'Rows loaded'], collect($r['counts'])->map(fn ($n, $k) => [$k, $n])->values()->all());
    foreach ($r['skipped'] as $what => $reasons) {
        $this->line(sprintf('Skipped %s: %d (%s)', $what, count($reasons), implode('; ', array_slice($reasons, 0, 3)) . (count($reasons) > 3 ? '; …' : '')));
    }
    if ($r['master_mismatches']) $this->warn("{$r['master_mismatches']} rows of the workbook's Administration reference differ from the master. The master was not changed.");
    $this->info($r['dry_run'] ? 'Dry run: nothing was saved.' : "Imported as batch #{$r['batch_id']}. Every record is an AI draft awaiting the steward's review.");
    return 0;
})->purpose('Load a CEYSTEM AI scraper workbook into the NDI knowledge base, as drafts for review');

Artisan::command('ndi:import-profiles {file : CEYSTEM component scraper workbook (CEYSTEM_Location_*.xlsx, CEYSTEM_Organisation_*.xlsx)} {--dry-run : Check and report without saving} {--reload : Load a file that was imported before, updating its rows in place}', function () {
    $path = (string) $this->argument('file');
    if (!is_file($path)) { $this->error("No file at $path."); return 1; }
    try {
        $r = app(\App\Services\Ndi\ProfileImport::class)->run($path, 'console', (bool) $this->option('dry-run'), (bool) $this->option('reload'));
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->line("Profiles loaded: {$r['loaded']}, with {$r['images']} photos. Profiles sharing one source page with another item: {$r['shared_sources']}.");
    foreach ($r['skipped'] as $what => $reasons) {
        $this->line(sprintf('Held back %s: %d', $what, count($reasons)));
        foreach (array_slice($reasons, 0, (int) ($this->getOutput()->isVerbose() ? 1000 : 5)) as $why) $this->line("  $why");
    }
    $this->info($r['dry_run'] ? 'Dry run: nothing was saved.' : "Imported as batch #{$r['batch_id']}. Every profile is an AI draft awaiting the steward's review.");
    return 0;
})->purpose('Load CEYSTEM item profiles (description and licensed photos) as drafts for review');
