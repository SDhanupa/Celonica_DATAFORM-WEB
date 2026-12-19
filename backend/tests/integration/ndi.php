<?php
// NDI rules that must hold: scope, validation, versioning, verification, append-only logs, aggregation maths.
// NDI is PostgreSQL-only (schema, grouping sets, triggers), so this runs against the configured database
// inside ONE transaction that is always rolled back. Run: php tests/integration/ndi.php
$root = getenv('CEYLONICA_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Ndi\Aggregator;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Observations;
use App\Services\Ndi\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); echo "ok - $message\n"; }
function fails(callable $fn, string $type): bool { try { $fn(); return false; } catch (Throwable $e) { return $e instanceof $type; } }

if (DB::getDriverName() !== 'pgsql' || !DB::selectOne("SELECT 1 AS x FROM information_schema.schemata WHERE schema_name = 'ndi'")) {
    fwrite(STDERR, "Needs PostgreSQL with the ndi schema migrated.\n");
    exit(1);
}

DB::beginTransaction();
try {
    // Two GNs in one DS, one GN in another district.
    $ds = DB::selectOne('SELECT ds_code, district_code FROM ndi.gn_units GROUP BY ds_code, district_code HAVING count(*) >= 2 ORDER BY ds_code LIMIT 1');
    [$gnA, $gnB] = array_column(DB::select('SELECT gn_code FROM ndi.gn_units WHERE ds_code = ? ORDER BY gn_code LIMIT 2', [$ds->ds_code]), 'gn_code');
    $gnFar = DB::selectOne('SELECT gn_code FROM ndi.gn_units WHERE district_code <> ? LIMIT 1', [$ds->district_code])->gn_code;

    $org = fn (string $code, string $type) => DB::table('ndi.organizations')->insertGetId(['code' => $code, 'name' => $code, 'org_type' => $type]);
    $cdc = $org('T_CDC', 'cdc');
    $dsOffice = $org('T_DSO', 'divisional_secretariat');
    DB::table('ndi.org_scopes')->insert([
        ['organization_id' => $cdc, 'geo_level' => 'gn', 'geo_code' => $gnA, 'subject_prefix' => null, 'max_access_level' => 'internal'],
        ['organization_id' => $dsOffice, 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'subject_prefix' => null, 'max_access_level' => 'restricted'],
    ]);
    DB::table('ndi.org_members')->insert([
        ['organization_id' => $cdc, 'keycloak_sub' => 't-collector', 'role' => 'contributor'],
        ['organization_id' => $cdc, 'keycloak_sub' => 't-cdc-verifier', 'role' => 'verifier'],
        ['organization_id' => $dsOffice, 'keycloak_sub' => 't-officer', 'role' => 'verifier'],
        ['organization_id' => $dsOffice, 'keycloak_sub' => 't-expired', 'role' => 'verifier'],
    ]);
    DB::table('ndi.org_members')->where('keycloak_sub', 't-expired')->update(['valid_from' => '2020-01-01', 'valid_to' => '2020-12-31']);

    $collector = new NdiAccess('t-collector', 'Collector', false);
    $cdcVerifier = new NdiAccess('t-cdc-verifier', 'CDC verifier', false);
    $officer = new NdiAccess('t-officer', 'DS officer', false);
    $expired = new NdiAccess('t-expired', 'Expired', false);
    $steward = new NdiAccess('t-steward', 'Steward', true);

    // ── Scope ──
    check($collector->can('submit', $gnA, null, 'public'), 'contributor can submit in their GN');
    check(!$collector->can('submit', $gnB, null, 'public'), 'contributor cannot submit in a neighbouring GN');
    check(!$collector->can('submit', $gnA, null, 'restricted'), 'contributor cannot reach a data class above their scope');
    check($officer->can('verify', $gnB, null, 'restricted') && !$officer->can('verify', $gnFar, null, 'public'), 'DS verifier covers its DS only');
    check(!$officer->can('submit', $gnA, null, 'public'), 'verifier role cannot submit (separation of duties)');
    check(!$expired->isMember(), 'expired membership grants nothing');

    $ind = fn (array $f) => DB::table('ndi.indicators')->insertGetId($f + ['name_en' => $f['code'], 'direction' => 'neutral', 'access_level' => 'public']);
    $households = $ind(['code' => 'T_HH', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'households']);
    $withWater = $ind(['code' => 'T_HH_WATER', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'households']);
    $waterShare = $ind(['code' => 'T_WATER_SHARE', 'value_type' => 'percent', 'aggregation' => 'ratio', 'numerator_id' => $withWater, 'denominator_id' => $households]);
    $hasTank = $ind(['code' => 'T_TANK', 'value_type' => 'boolean', 'aggregation' => 'count_true']);

    $service = new Observations(new Aggregator());
    $submit = fn (NdiAccess $who, array $d) => $service->submit($who, $d + ['period' => '2031', 'source' => 'Test survey']);

    // ── Validation ──
    check(fails(fn () => $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnA]), ValidationException::class), 'a row needs a value or a missing reason');
    check(fails(fn () => $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnA, 'value' => 5, 'missing_reason' => 'no_data']), ValidationException::class), 'value and missing reason are exclusive');
    check(fails(fn () => $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnA, 'value' => -3]), ValidationException::class), 'negative counts are rejected');
    check(fails(fn () => $submit($collector, ['indicator_id' => $waterShare, 'gn_code' => $gnA, 'value' => 40]), ValidationException::class), 'ratio indicators cannot be entered directly');
    check(fails(fn () => $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnB, 'value' => 10]), HttpException::class), 'out-of-scope submission is refused');
    $missing = $submit($collector, ['indicator_id' => $hasTank, 'gn_code' => $gnA, 'missing_reason' => 'not_applicable']);
    check($missing->value_numeric === null && $missing->missing_reason === 'not_applicable', 'missing is stored as missing, not zero');
    check(fails(fn () => DB::transaction(fn () => DB::insert("INSERT INTO ndi.observations (indicator_id, gn_code, period, source, access_level, collected_by_sub) VALUES (?, ?, '2031', 's', 'public', 'x')", [$hasTank, $gnB])), Throwable::class), 'database itself refuses a row with neither value nor reason');

    // ── Versioning ──
    $first = $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnA, 'value' => 100]);
    $second = $submit($collector, ['indicator_id' => $households, 'gn_code' => $gnA, 'value' => 120]);
    $current = DB::select('SELECT id FROM ndi.observations WHERE indicator_id = ? AND gn_code = ? AND period = ? AND is_current', [$households, $gnA, '2031']);
    check(count($current) === 1 && $current[0]->id == $second->id && $second->supersedes_id == $first->id, 'a new value supersedes the old one and history is kept');

    // ── Verification ──
    check(fails(fn () => $service->verify($collector, $second->id, 'community_verified', null), HttpException::class), 'contributors cannot verify');
    check(fails(fn () => $service->verify($cdcVerifier, $second->id, 'officially_verified', null), HttpException::class), 'a CDC cannot grant official verification');
    $service->verify($cdcVerifier, $second->id, 'community_verified', 'Checked at CDC meeting');
    check(fails(fn () => $service->verify($officer, $second->id, 'community_verified', null), HttpException::class), 'status cannot be lowered or repeated');
    check(fails(fn () => $service->verify($officer, $second->id, 'rejected', ''), ValidationException::class), 'rejection needs a reason');
    $service->verify($officer, $second->id, 'officially_verified', null);
    check(DB::table('ndi.observations')->where('id', $second->id)->value('status') === 'officially_verified', 'official verification recorded');
    check(Verification::transitionAllowed('expert_verified', 'rejected') && !Verification::transitionAllowed('rejected', 'unverified'), 'rejected is final; verified can still be rejected');
    $own = $submit($steward, ['indicator_id' => $withWater, 'gn_code' => $gnB, 'value' => 1]);
    check(fails(fn () => $service->verify($steward, $own->id, 'expert_verified', ''), ValidationException::class), 'a steward verifying their own entry must give a reason');
    check(fails(fn () => DB::transaction(fn () => DB::update('UPDATE ndi.verification_log SET comment = ? WHERE observation_id = ?', ['edited', $second->id])), Throwable::class), 'verification log is append-only');
    check(fails(fn () => DB::transaction(fn () => DB::delete('DELETE FROM ndi.audit_log WHERE record_id = ?', [(string) $second->id])), Throwable::class), 'audit log is append-only');

    // ── Aggregation ──
    // gnA: 120 households, 30 with water (25%); gnB: 20 households, 19 with water (95%).
    $submit($collector, ['indicator_id' => $withWater, 'gn_code' => $gnA, 'value' => 30]);
    $submit($steward, ['indicator_id' => $households, 'gn_code' => $gnB, 'value' => 20]);
    $submit($steward, ['indicator_id' => $withWater, 'gn_code' => $gnB, 'value' => 19]);
    $result = fn (int $id, string $level, string $code, string $basis = 'all') => DB::selectOne('SELECT * FROM ndi.indicator_results WHERE indicator_id = ? AND period = ? AND basis = ? AND geo_level = ? AND geo_code = ?', [$id, '2031', $basis, $level, $code]);
    $dsTotal = $result($households, 'ds', $ds->ds_code);
    check((float) $dsTotal->value_numeric === 140.0 && (int) $dsTotal->sample_size === 2, 'DS total is the sum of its GNs (120 + 20)');
    check((float) $result($households, 'national', 'LK')->value_numeric === 140.0, 'national equals the sum of the same source records');
    $share = (float) $result($waterShare, 'ds', $ds->ds_code)->value_numeric;
    check(abs($share - 35.0) < 0.0001, "DS water share is 49/140 = 35% (got $share), not the mean of 25% and 95% (60%)");
    $verifiedOnly = $result($households, 'ds', $ds->ds_code, 'verified');
    check((float) $verifiedOnly->value_numeric === 120.0 && (int) $verifiedOnly->sample_size === 1, 'verified basis counts only verified records');
    $expected = (int) DB::selectOne("SELECT gn_count FROM ndi.geo_units WHERE level = 'ds' AND code = ?", [$ds->ds_code])->gn_count;
    check(abs((float) $dsTotal->coverage_pct - round(200 / $expected, 2)) < 0.01, 'coverage = reporting GNs / GNs in the area');
    $submit($collector, ['indicator_id' => $hasTank, 'gn_code' => $gnA, 'value' => 'yes']);
    check((float) $result($hasTank, 'ds', $ds->ds_code)->value_numeric === 1.0, 'yes/no indicators aggregate as a count of yes answers');

    // ── Visibility of aggregates and rows ──
    DB::table('ndi.indicators')->where('id', $households)->update(['access_level' => 'internal']);
    $internal = DB::selectOne('SELECT * FROM ndi.indicators WHERE id = ?', [$households]);
    $outsider = new NdiAccess('t-nobody', 'Nobody', false);
    check(!$outsider->canSeeArea('ds', $ds->ds_code, $internal, 2) && $officer->canSeeArea('ds', $ds->ds_code, $internal, 2), 'internal results are hidden outside the scope');
    check($officer->canSeeArea('gn', $gnA, $internal, 1) && !$collector->canSeeArea('ds', $ds->ds_code, $internal, 2), 'a GN scope does not reveal the whole DS');
    $rows = $collector->constrain(DB::table('ndi.observations as o')->where('o.is_current', true)->whereIn('o.gn_code', [$gnA, $gnB]), 'view', 'o.gn_code', null, 'o.access_level')->pluck('gn_code')->unique()->values()->all();
    check($rows === [$gnA], 'row queries return only GNs inside the scope');

    // ── Mapping uniqueness (NULLS NOT DISTINCT) ──
    $map = ['ceycode' => 'TSTX01', 'target_type' => 'pillar', 'pillar_id' => 1, 'relation_type' => 'direct', 'rationale' => 'Test rationale text', 'proposed_by_sub' => 'x'];
    DB::table('ndi.factor_mappings')->insert($map);
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.factor_mappings')->insert($map)), Throwable::class), 'the same mapping cannot be proposed twice');

    // ── Part 2: questionnaire drafts and the village profile workflow ──
    $required = $ind(['code' => 'T_REQ', 'value_type' => 'number', 'aggregation' => 'sum', 'profile_section' => 'natural', 'required' => true]);
    $gate = $ind(['code' => 'T_GATE', 'value_type' => 'boolean', 'aggregation' => 'count_true', 'profile_section' => 'natural']);
    $conditional = $ind(['code' => 'T_COND', 'value_type' => 'number', 'aggregation' => 'sum', 'profile_section' => 'natural', 'required' => true, 'show_if' => json_encode(['indicator_code' => 'T_GATE', 'equals' => 'yes'])]);
    DB::table('ndi.indicators')->whereNotIn('id', [$required, $gate, $conditional])->where('required', true)->update(['required' => false]);
    $profiles = new App\Services\Ndi\VillageProfiles(new Aggregator(), new App\Services\Ndi\QualityScanner());
    $profile = $profiles->open($collector, $gnA, '2031');
    check($profile->status === 'draft', 'a village profile starts as a draft');
    check(fails(fn () => $profiles->submit($collector, $profile->id), ValidationException::class), 'a profile with unanswered required questions cannot be submitted');
    $draft = $submit($collector, ['indicator_id' => $required, 'gn_code' => $gnA, 'value' => 7, 'draft' => true]);
    check($draft->status === 'draft' && !DB::table('ndi.indicator_results')->where('indicator_id', $required)->exists(), 'a draft answer is saved but never aggregated');
    check(fails(fn () => $service->verify($cdcVerifier, $draft->id, 'community_verified', null), HttpException::class), 'a draft cannot be verified');
    $again = $submit($collector, ['indicator_id' => $required, 'gn_code' => $gnA, 'value' => 8, 'draft' => true]);
    check($again->id === $draft->id && (float) $again->value_numeric === 8.0, 'saving a draft again edits it in place, without a new version');
    $submit($collector, ['indicator_id' => $gate, 'gn_code' => $gnA, 'value' => 'no', 'draft' => true]);
    check($profiles->missingRequired($gnA, '2031') === [], 'a conditional question whose condition is not met is not required');
    $submitted = $profiles->submit($collector, $profile->id);
    check($submitted->status === 'submitted' && DB::table('ndi.observations')->where(['gn_code' => $gnA, 'period' => '2031', 'status' => 'draft'])->doesntExist(), 'submitting publishes every draft answer');
    check(DB::table('ndi.indicator_results')->where(['indicator_id' => $required, 'geo_level' => 'gn', 'geo_code' => $gnA])->value('value_numeric') == 8, 'published answers are aggregated on submission');
    check(DB::table('ndi.verification_log')->where('observation_id', $draft->id)->where('from_status', 'draft')->exists(), 'publishing a draft is written to the verification log');
    check(fails(fn () => $submit($collector, ['indicator_id' => $required, 'gn_code' => $gnA, 'value' => 9, 'draft' => true]), ValidationException::class), 'a published answer cannot go back to draft');
    check(fails(fn () => $profiles->review($collector, $profile->id, 'community_validated', null), HttpException::class), 'a contributor cannot review profiles');
    check(fails(fn () => $profiles->review($cdcVerifier, $profile->id, 'verified', null), HttpException::class), 'a CDC validates; it cannot officially verify');
    check($profiles->review($cdcVerifier, $profile->id, 'community_validated', null)->status === 'community_validated', 'the CDC validates the submitted profile');
    check(fails(fn () => $profiles->review($officer, $profile->id, 'needs_correction', ''), ValidationException::class), 'sending a profile back needs a note');
    check($profiles->review($officer, $profile->id, 'verified', null)->status === 'verified', 'an official body verifies the profile');

    // ── Area-level permissions ──
    check($officer->canAtArea('verify', 'ds', $ds->ds_code) && !$officer->canAtArea('verify', 'district', $ds->district_code), 'area rights stop at the scope boundary (a DS scope is not its district)');
    check($officer->canAtArea('view', 'gn', $gnB) && !$officer->canAtArea('view', 'gn', $gnFar), 'area rights include descendants only');

    // ── SDG progress uses the indicator's direction ──
    $sdg = new App\Services\Ndi\SdgProgress();
    $row = fn (array $f) => (object) ($f + ['indicator_id' => null, 'geo_level' => 'national', 'geo_code' => 'LK', 'baseline_year' => 2020, 'target_year' => 2030, 'current_source' => 'test']);
    $up = $sdg->evaluate($row(['baseline_value' => 40, 'target_value' => 80, 'current_value' => 60, 'current_period' => '2025', 'direction' => 'higher_better']));
    check($up['progress_pct'] == 50.0 && $up['status'] === 'on_track', 'higher-is-better: halfway at mid-term is on track');
    $down = $sdg->evaluate($row(['baseline_value' => 30, 'target_value' => 10, 'current_value' => 20, 'current_period' => '2025', 'direction' => 'lower_better']));
    check($down['progress_pct'] == 50.0 && $down['status'] === 'on_track', 'lower-is-better: a fall from 30 to 20 towards 10 is 50% progress');
    check($sdg->evaluate($row(['baseline_value' => 30, 'target_value' => 10, 'current_value' => 35, 'current_period' => '2025', 'direction' => 'lower_better']))['status'] === 'regressing', 'lower-is-better: a rise is regression, not progress');
    check($sdg->evaluate($row(['baseline_value' => 50, 'target_value' => 50, 'current_value' => 51, 'current_period' => '2025', 'direction' => 'maintain']))['status'] === 'achieved', 'maintain targets are judged by distance from the target');
    check($sdg->evaluate($row(['baseline_value' => 40, 'target_value' => 80, 'current_value' => null, 'current_period' => null, 'direction' => 'higher_better']))['status'] === 'no_data', 'no current value is reported as no data, not zero progress');

    // ── Quality scanner: a share's part larger than its whole is flagged ──
    DB::table('ndi.indicators')->where('id', $waterShare)->update(['unit' => '%']);
    $submit($officer->steward ? $officer : $steward, ['indicator_id' => $withWater, 'gn_code' => $gnB, 'value' => 500]);
    $flagged = (new App\Services\Ndi\QualityScanner())->scan($withWater, '2031');
    $wwObs = DB::table('ndi.observations')->where(['indicator_id' => $withWater, 'gn_code' => $gnB, 'is_current' => true])->value('id');
    check($flagged >= 1 && DB::table('ndi.quality_flags')->where(['observation_id' => $wwObs, 'flag_type' => 'inconsistent', 'status' => 'open'])->exists(), 'households with water (500) above all households (20) is flagged for review');
    check(DB::table('ndi.observations')->where('id', $wwObs)->value('status') === 'unverified', 'a flag never changes the data or its status');

    // ── Database rules on the new registers ──
    $asset = ['gn_code' => $gnA, 'section' => 'natural', 'asset_type' => 'tank', 'name' => 'Maha Wewa', 'collected_by_sub' => 't-collector'];
    DB::table('ndi.resource_assets')->insert($asset);
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.resource_assets')->insert(['name' => ' maha wewa '] + $asset)), Throwable::class), 'the same resource cannot be registered twice in one GN');
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.resource_assets')->insert(['name' => 'Far tank', 'latitude' => 40.1, 'longitude' => 80.2] + $asset)), Throwable::class), 'coordinates outside Sri Lanka are refused');
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.data_requests')->insert(['kind' => 'data', 'from_organization_id' => $cdc, 'geo_level' => 'gn', 'geo_code' => $gnA, 'title' => 'Need data', 'description' => 'Please', 'status' => 'declined', 'requested_by_sub' => 'x'])), Throwable::class), 'a request cannot be declined without a response');
    $plan = DB::table('ndi.development_plans')->insertGetId(['gn_code' => $gnA, 'title' => 'VDP', 'created_by_sub' => 'x']);
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.development_plans')->insert(['gn_code' => $gnA, 'title' => 'VDP 2', 'created_by_sub' => 'x'])), Throwable::class), 'one plan per GN division per plan period');
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.plan_capital_assessments')->insert(['plan_id' => $plan, 'capital_id' => 1, 'score' => 6])), Throwable::class), 'capital assessment scores are 1–5');
    $project = DB::table('ndi.projects')->insertGetId(['code' => 'T-P1', 'title' => 'Test', 'created_by_sub' => 'x']);
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.project_funding')->insert(['project_id' => $project, 'source_type' => 'donor', 'funder' => 'X', 'amount' => 10, 'status' => 'received'])), Throwable::class), 'received funding needs its receipt date');
    check(fails(fn () => DB::transaction(fn () => DB::table('ndi.cdc_proposals')->insert(['cdc_id' => DB::table('ndi.cdcs')->insertGetId(['gn_code' => $gnA, 'name' => 'T CDC']), 'title' => 'P', 'status' => 'rejected'])), Throwable::class), 'a proposal cannot be rejected without a note');

    // ── Administration reference bridge: versions are kept, never overwritten ──
    $sync = new App\Services\Ndi\AdminRefSync();
    $sync->run();
    $adminId = DB::table('public.administrations')->insertGetId(['section' => 'Process', 'ceycode' => 'TQ0001', 'name_en' => 'Test process', 'cey_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
    check($sync->run()['added'] === 1, 'a new Administration row gets a first reference version');
    DB::table('public.administrations')->where('id', $adminId)->update(['name_en' => 'Renamed process']);
    check($sync->run()['changed'] === 1, 'a renamed row gets a new reference version');
    $versions = DB::table('ndi.admin_item_refs')->where('admin_id', $adminId)->orderBy('version')->get();
    check(count($versions) === 2 && $versions[0]->valid_to !== null && $versions[1]->valid_to === null && $versions[1]->name_en === 'Renamed process'
        && in_array('name_en', explode(',', trim($versions[1]->changed_fields, '{}')), true), 'the old version is closed, not overwritten, and the changed field is named');
    DB::table('public.administrations')->where('id', $adminId)->delete();
    check($sync->run()['removed'] === 1 && DB::table('ndi.admin_item_refs')->where(['admin_id' => $adminId, 'change_type' => 'removed'])->whereNull('valid_to')->exists(), 'a removed row is recorded as removed, its history kept');
    DB::table('public.administrations')->insert(['id' => $adminId, 'section' => 'Process', 'ceycode' => 'TQ0001', 'name_en' => 'Renamed process', 'cey_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
    check($sync->run()['restored'] === 1 && DB::table('ndi.admin_item_refs')->where('admin_id', $adminId)->count() === 4, 'a row that comes back is restored as a new version');
    check($sync->run()['added'] + $sync->run()['changed'] === 0, 're-running the sync writes nothing new');

    // AI mapping suggestions: model output is filtered before anyone sees it; without a key the feature is off.
    $ai = App\Services\Ndi\AiMappingSuggester::class;
    $targets = ['capital:1' => ['label' => 'Human Capital', 'goal_id' => null], 'pillar:2' => ['label' => 'Food Security', 'goal_id' => null]];
    [$kept, $dropped] = $ai::validate([
        ['target_type' => 'capital', 'target_id' => 1, 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.7, 'rationale' => 'Schools build human capital directly.'],
        ['target_type' => 'capital', 'target_id' => 1, 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.6, 'rationale' => 'Duplicate of the first suggestion.'],
        ['target_type' => 'capital', 'target_id' => 99, 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.9, 'rationale' => 'An id the catalogue does not have.'],
        ['target_type' => 'pillar', 'target_id' => 2, 'relation_type' => 'sideways', 'relevance' => 'high', 'confidence' => 0.5, 'rationale' => 'Relation type is not allowed.'],
        ['target_type' => 'pillar', 'target_id' => 2, 'relation_type' => 'enabling', 'relevance' => 'low', 'confidence' => 1.4, 'rationale' => 'Confidence is out of range.'],
        ['target_type' => 'pillar', 'target_id' => 2, 'relation_type' => 'enabling', 'relevance' => 'low', 'confidence' => 0.4, 'rationale' => 'short'],
        'not an object',
    ], $targets, []);
    check(count($kept) === 1 && $kept[0]['label'] === 'Human Capital' && count($dropped) === 6, 'AI output keeps only known, valid, unique targets');
    [$kept] = $ai::validate([['target_type' => 'capital', 'target_id' => 1, 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.7, 'rationale' => 'Schools build human capital directly.']], $targets, ['capital:1' => true]);
    check($kept === [], 'AI never re-suggests a target already proposed');
    $factorCode = DB::scalar('SELECT ceycode FROM public.administrations ORDER BY excel_row LIMIT 1');
    config(['services.anthropic.key' => null]);
    check((new App\Services\Ndi\AiMappingSuggester())->suggest($factorCode, 'test', 'Test', true)['status'] === 'disabled', 'AI suggestions report "disabled" without an API key');
    $capitalId = (int) DB::scalar('SELECT id FROM ndi.capitals ORDER BY id LIMIT 1');
    $runId = DB::table('ndi.ai_suggestion_runs')->insertGetId(['ceycode' => $factorCode, 'method' => 'claude-v1', 'model' => 'test', 'input_hash' => str_repeat('0', 64), 'status' => 'ok',
        'suggestions' => json_encode([['target_type' => 'capital', 'target_id' => $capitalId, 'confidence' => 0.62]])]);
    $steward = Illuminate\Http\Request::create('/', 'POST');
    $stewardAdmin = App\Models\Admin::where('role', 'super_admin')->where('is_active', true)->first();
    if ($stewardAdmin) {
        $steward->attributes->set('current_admin', $stewardAdmin);
        $steward->attributes->set('keycloak_sub', $stewardAdmin->keycloak_sub);
        $propose = fn (array $body) => app(App\Http\Controllers\Ndi\NdiMappingController::class)->store(tap(clone $steward, fn ($r) => $r->merge($body)));
        $base = ['ceycode' => $factorCode, 'target_type' => 'capital', 'target_id' => $capitalId, 'relation_type' => 'enabling', 'rationale' => 'Test rationale for an AI suggestion.'];
        check(fails(fn () => $propose($base + ['suggestion_run_id' => $runId, 'suggestion_confidence' => 0.99]), ValidationException::class), 'an AI suggestion cannot also carry a browser-sent confidence');
        $otherCapital = (int) DB::scalar('SELECT id FROM ndi.capitals WHERE id <> ? ORDER BY id LIMIT 1', [$capitalId]);
        check($propose(['target_id' => $otherCapital] + $base + ['suggestion_run_id' => $runId])->getStatusCode() === 422, 'an AI run cannot be credited for a target it did not suggest');
        $res = $propose($base + ['suggestion_run_id' => $runId]);
        $row = DB::table('ndi.factor_mappings')->where('id', $res->getData()->id ?? 0)->first();
        check($res->getStatusCode() === 201 && $row && $row->suggested && (float) $row->confidence === 0.62 && $row->suggestion_method === 'claude-v1' && (int) $row->suggestion_run_id === $runId, 'a proposed AI suggestion takes its confidence from the logged run');
    } else {
        echo "skip - no active super admin to propose as\n";
    }

    // Row-level security: as ndi_web, a restricted record is visible only to the steward or a grant covering its area and class.
    $farDistrict = DB::scalar('SELECT district_code FROM ndi.gn_units WHERE gn_code = ?', [$gnFar]);
    $rlsId = DB::scalar("INSERT INTO ndi.observations (indicator_id, gn_code, period, value_numeric, unit, source, method, status, access_level, is_current, collected_by_sub)
        SELECT indicator_id, ?, '2099-01', 1, unit, 'rls test', method, 'unverified', 'restricted', true, 'test' FROM ndi.observations LIMIT 1 RETURNING id", [$gnFar]);
    $asWeb = function (bool $steward, array $scope, callable $fn) {
        DB::select("SELECT set_config('ndi.steward', ?, true), set_config('ndi.scope', ?, true)", [$steward ? '1' : '0', json_encode($scope)]);
        DB::statement('SET LOCAL ROLE ndi_web');
        try { return $fn(); } finally { DB::statement('RESET ROLE'); }
    };
    $sees = fn (bool $steward, array $scope) => $asWeb($steward, $scope, fn () => (int) DB::scalar('SELECT count(*) FROM ndi.observations WHERE id = ?', [$rlsId]));
    check($sees(false, []) === 0, 'RLS hides a restricted record from someone without a grant');
    check($asWeb(false, [], fn () => (int) DB::scalar("SELECT count(*) FROM ndi.observations WHERE access_level = 'public' LIMIT 1")) > 0, 'RLS still shows public records to everyone');
    check($sees(false, [['level' => 'district', 'code' => $farDistrict, 'rank' => 2]]) === 1, 'RLS shows it to a restricted-class grant on its district');
    check($sees(false, [['level' => 'district', 'code' => $farDistrict, 'rank' => 1]]) === 0, 'RLS hides it from an internal-class grant on the same district');
    check($sees(false, [['level' => 'ds', 'code' => $ds->ds_code, 'rank' => 3]]) === 0, 'RLS hides it from a grant on another area');
    check($sees(true, []) === 1, 'RLS shows everything to the steward');
    $rlsIndicator = (int) DB::scalar('SELECT indicator_id FROM ndi.observations WHERE id = ?', [$rlsId]);
    check(fails(fn () => DB::transaction(fn () => $asWeb(false, [], fn () => DB::insert(
        "INSERT INTO ndi.observations (indicator_id, gn_code, period, value_numeric, status, access_level, is_current, collected_by_sub) VALUES (?, ?, '2099-02', 1, 'unverified', 'restricted', true, 'test')", [$rlsIndicator, $gnFar]))), Throwable::class),
        'RLS refuses to write a restricted record outside the caller\'s grants');
    check(DB::scalar('SELECT current_user') !== 'ndi_web', 'the test connection is back on the owner role');

    // Encryption at rest: evidence is unreadable on disk, readable with the key, tamper-evident, and rotatable.
    $vault = App\Services\Ndi\EvidenceVault::class;
    $oldKey = $vault::generate(); $newKey = $vault::generate();
    config(['services.ndi_data.key' => $oldKey, 'services.ndi_data.previous_keys' => null]);
    $plain = "evidence bytes \x00\xff " . str_repeat('x', 5000);
    $path = 'ndi-evidence/test/' . Illuminate\Support\Str::uuid() . '.enc';
    $kid = $vault::put($path, $plain);
    check(!str_contains(Illuminate\Support\Facades\Storage::disk('local')->get($path), 'evidence bytes'), 'evidence is not stored in plaintext');
    check($vault::get($path, $vault::SCHEME, $kid) === $plain, 'evidence decrypts with its key');
    $evId = DB::table('ndi.evidence')->insertGetId(['gn_code' => $gnFar, 'original_name' => 't.bin', 'storage_path' => $path, 'sha256' => hash('sha256', $plain), 'mime' => 'application/octet-stream',
        'size_bytes' => strlen($plain), 'access_level' => 'restricted', 'uploaded_by_sub' => 'test', 'encryption' => $vault::SCHEME, 'key_id' => $kid]);
    config(['services.ndi_data.key' => $newKey]);
    check(fails(fn () => $vault::get($path, $vault::SCHEME, $kid), RuntimeException::class), 'a file cannot be read once its key is gone');
    config(['services.ndi_data.previous_keys' => $oldKey]);
    check(Illuminate\Support\Facades\Artisan::call('ndi:encrypt-evidence', ['--id' => [$evId]]) === 0, 'rotation re-encrypts evidence under the new key');
    $ev = DB::table('ndi.evidence')->find($evId);
    check($ev->key_id === $vault::keyId(base64_decode(substr($newKey, 7))) && !Illuminate\Support\Facades\Storage::disk('local')->exists($path), 'the record points at the re-keyed file and the old file is gone');
    config(['services.ndi_data.previous_keys' => null]);
    check($vault::get($ev->storage_path, $ev->encryption, $ev->key_id) === $plain, 'the re-keyed file reads with only the new key');
    $stored = Illuminate\Support\Facades\Storage::disk('local')->get($ev->storage_path);
    $payload = json_decode(base64_decode($stored), true); $payload['value'] = base64_encode(strrev(base64_decode($payload['value'])));
    Illuminate\Support\Facades\Storage::disk('local')->put($ev->storage_path, base64_encode(json_encode($payload)));
    check(fails(fn () => $vault::get($ev->storage_path, $ev->encryption, $ev->key_id), Illuminate\Contracts\Encryption\DecryptException::class), 'a tampered file is refused (GCM authentication)');
    // Through the endpoints: upload stores ciphertext, download returns the original bytes.
    $evCtl = app(App\Http\Controllers\Ndi\NdiEvidenceController::class);
    $upload = Illuminate\Http\UploadedFile::fake()->createWithContent('proof.csv', "gn,value\n{$gnFar},1\n");
    $req = tap(clone $steward, function ($r) use ($upload, $rlsId) { $r->files->set('file', $upload); $r->merge(['owner' => 'observation', 'owner_id' => $rlsId]); });
    $up = $evCtl->store($req);
    $row = DB::table('ndi.evidence')->find($up->getData()->id ?? 0);
    check($up->getStatusCode() === 201 && $row->encryption === $vault::SCHEME && !str_contains(Illuminate\Support\Facades\Storage::disk('local')->get($row->storage_path), 'gn,value'), 'an uploaded evidence file is stored encrypted');
    $down = $evCtl->download(clone $steward, $row->id);
    ob_start(); $down->sendContent(); $body = ob_get_clean();
    check($body === "gn,value\n{$gnFar},1\n", 'downloading it returns the original file');
    Illuminate\Support\Facades\Storage::disk('local')->delete($row->storage_path);
    Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('ndi-evidence/test');
    Illuminate\Support\Facades\Storage::disk('local')->delete($ev->storage_path);

    echo "\nAll NDI checks passed.\n";
} finally {
    DB::rollBack();
}
