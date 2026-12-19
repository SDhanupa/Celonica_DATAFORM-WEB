<?php
// End-to-end acceptance of the CEYSTEM NDI proposal through the real HTTP stack: routes, validation, controllers,
// the row-level-security middleware and the database. Each check names the clause it proves:
//   P = Proposal (CEYSTEM_Proposal_English), D = Database Architecture, U = Web UI/UX.
// Only Keycloak token verification is replaced (an X-Test-Sub header names the caller) and rate limits are off.
// Everything runs in ONE transaction that is always rolled back. Run: php tests/integration/ndi_acceptance.php
$root = getenv('CEYLONICA_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); echo "ok - $message\n"; }

$stewardAdmin = Admin::where('role', 'super_admin')->where('is_active', true)->whereNotNull('keycloak_sub')->first();
if (DB::getDriverName() !== 'pgsql' || !$stewardAdmin) { fwrite(STDERR, "Needs PostgreSQL with the ndi schema and an active super admin.\n"); exit(1); }
$STEWARD = $stewardAdmin->keycloak_sub;

// Test identity: the header names the caller; the steward is the real super admin record, everyone else a plain account.
$app->instance(App\Http\Middleware\KeycloakAuthGuard::class, new class($STEWARD) {
    public function __construct(private string $steward) {}
    public function handle(Request $request, Closure $next)
    {
        $sub = $request->headers->get('X-Test-Sub');
        if (!$sub) { $request->attributes->set('is_guest', true); return $next($request); }
        $identity = ['keycloak_sub' => $sub, 'keycloak_first_name' => $sub];
        if ($sub === $this->steward) $identity['current_admin'] = Admin::where('keycloak_sub', $sub)->first();
        // Like the real guard: identity goes into attributes and the input, so a form field with one of these names collides here too.
        foreach ($identity as $k => $v) $request->attributes->set($k, $v);
        $request->merge($identity);
        return $next($request);
    }
});
$app->instance(Illuminate\Routing\Middleware\ThrottleRequests::class, new class { public function handle($r, Closure $next) { return $next($r); } });

/** One API call inside its own savepoint, so a refused or failed request never poisons the next one. */
$call = function (string $method, string $uri, ?string $sub = null, array $body = [], array $files = []) use ($kernel) {
    DB::beginTransaction();
    $server = ['HTTP_ACCEPT' => 'application/json'] + ($sub ? ['HTTP_X_TEST_SUB' => $sub] : []);
    $req = $method === 'GET' ? Request::create("/api/ndi$uri", 'GET', $body, [], [], $server)
        : Request::create("/api/ndi$uri", $method, [], [], $files, $server + ($files ? [] : ['CONTENT_TYPE' => 'application/json']), $files ? null : json_encode($body));
    if ($files) $req->request->add($body);
    $res = $kernel->handle($req);
    try { DB::select('SELECT 1'); DB::commit(); } catch (Throwable $e) { DB::rollBack(); }
    $content = $res instanceof Symfony\Component\HttpFoundation\BinaryFileResponse ? file_get_contents($res->getFile()->getPathname())
        : ($res instanceof Symfony\Component\HttpFoundation\StreamedResponse ? (function () use ($res) { ob_start(); $res->sendContent(); return ob_get_clean(); })() : $res->getContent());
    return (object) ['status' => $res->getStatusCode(), 'json' => json_decode((string) $content), 'raw' => $content, 'headers' => $res->headers];
};

$adminChecksum = fn () => DB::scalar("SELECT md5(string_agg(concat_ws('|', id, section, ceycode, parent_ceycode, cey_level, code, level, name_en, name_si, name_ta), ',' ORDER BY id)) FROM public.administrations");
$before = $adminChecksum();

DB::beginTransaction();
try {
    // ── Fixtures: one DS with two GNs, one GN elsewhere, and the organisations the proposal names (§15) ──
    $ds = DB::selectOne('SELECT ds_code, district_code FROM ndi.gn_units u WHERE EXISTS (SELECT 1 FROM ndi.gn_shapes s WHERE s.gn_code = u.gn_code) GROUP BY ds_code, district_code HAVING count(*) >= 2 ORDER BY ds_code LIMIT 1');
    [$gnA, $gnB] = array_column(DB::select('SELECT u.gn_code FROM ndi.gn_units u JOIN ndi.gn_shapes s ON s.gn_code = u.gn_code WHERE u.ds_code = ? ORDER BY u.gn_code LIMIT 2', [$ds->ds_code]), 'gn_code');
    $gnFar = DB::selectOne('SELECT u.gn_code FROM ndi.gn_units u JOIN ndi.gn_shapes s ON s.gn_code = u.gn_code WHERE u.district_code <> ? ORDER BY u.gn_code LIMIT 1', [$ds->district_code])->gn_code;
    // A factor with a child whose code does not start with its own, as everywhere in this master.
    $subject = DB::selectOne("SELECT p.ceycode, p.section, c.ceycode AS child FROM public.administrations p JOIN public.administrations c ON c.parent_ceycode = p.ceycode WHERE p.cey_level = 1 AND p.section = 'Organisation' AND left(c.ceycode, 6) <> p.ceycode ORDER BY c.excel_row LIMIT 1");
    $otherSubject = DB::selectOne("SELECT ceycode FROM public.administrations WHERE cey_level = 1 AND ceycode IS NOT NULL AND section <> ? ORDER BY excel_row LIMIT 1", [$subject->section])->ceycode;

    $org = fn (string $code, string $type) => DB::table('ndi.organizations')->insertGetId(['code' => $code, 'name' => "Test $code", 'org_type' => $type]);
    $scope = fn (int $o, string $lvl, string $code, string $max, ?string $prefix = null) => DB::table('ndi.org_scopes')->insert(['organization_id' => $o, 'geo_level' => $lvl, 'geo_code' => $code, 'subject_prefix' => $prefix, 'max_access_level' => $max]);
    $member = fn (int $o, string $sub, string $role) => DB::table('ndi.org_members')->insertGetId(['organization_id' => $o, 'keycloak_sub' => $sub, 'role' => $role, 'display_name' => $sub]);
    $cdcOrg = $org('ACC_CDC', 'cdc'); $scope($cdcOrg, 'gn', $gnA, 'internal');
    $gnOffice = $org('ACC_GNO', 'gn_office'); $scope($gnOffice, 'gn', $gnA, 'restricted');
    $dsOrg = $org('ACC_DSO', 'divisional_secretariat'); $scope($dsOrg, 'ds', $ds->ds_code, 'restricted');
    $farOrg = $org('ACC_FAR', 'cdc'); $scope($farOrg, 'gn', $gnFar, 'internal');
    $subjectOrg = $org('ACC_SUBJ', 'government_institution'); $scope($subjectOrg, 'ds', $ds->ds_code, 'restricted', $subject->ceycode);
    $member($cdcOrg, 'acc-collector', 'contributor');
    $member($cdcOrg, 'acc-cdc-verifier', 'verifier');
    $member($gnOffice, 'acc-gn-officer', 'verifier');
    $member($dsOrg, 'acc-ds-admin', 'org_admin');
    $member($dsOrg, 'acc-ds-analyst', 'analyst');
    $member($farOrg, 'acc-far', 'contributor');
    $member($subjectOrg, 'acc-subject', 'analyst');
    $expiredId = $member($dsOrg, 'acc-expired', 'verifier');
    DB::table('ndi.org_members')->where('id', $expiredId)->update(['valid_from' => '2020-01-01', 'valid_to' => '2020-12-31']);

    echo "\n# Identity and organisation scope (D §10, D §11, U §8)\n";
    $me = $call('GET', '/me', 'acc-ds-admin');
    check($me->status === 200 && $me->json->grants[0]->geo_level === 'ds' && in_array('manage', $me->json->actions, true), 'GET /me returns the organisation, role and geographic scope (organisation scope API)');
    check($call('GET', '/me', 'acc-expired')->json->grants === [], 'an expired membership grants nothing (U §8 time validity)');
    check($call('GET', '/me')->json->signed_in === false, 'a visitor is treated as public, not as a member');
    DB::table('public.users')->insert(['id' => (string) Str::uuid(), 'name' => 'Acc Invitee', 'email' => 'acc-invitee@example.org', 'keycloak_sub' => 'acc-invitee']);
    $added = $call('POST', "/admin/organizations/$gnOffice/members", $STEWARD, ['email' => 'Acc-Invitee@example.org', 'role' => 'viewer']);
    check($added->status === 201 && $added->json->keycloak_sub === 'acc-invitee' && $added->json->display_name === 'Acc Invitee', 'a member added by email is that person, not the steward adding them');
    check($call('POST', "/admin/organizations/$gnOffice/members", $STEWARD, ['email' => 'nobody@example.org', 'role' => 'viewer'])->status === 422, 'an email nobody signed up with is refused');

    echo "\n# Administration Explorer on the unchanged master (P §4, U §5, U §18)\n";
    $f = $call('GET', '/factors');
    check($f->status === 200 && count($f->json->data) > 0 && collect($f->json->data)->every(fn ($r) => $r->parent_ceycode === null), 'the tree opens at the master\'s own top level');
    $first = $f->json->data[0];
    $kids = $call('GET', "/factors?parent={$first->ceycode}");
    check($kids->json->count === (int) DB::scalar('SELECT count(*) FROM ndi.factor_links WHERE parent_ceycode = ?', [$first->ceycode]), 'children come from the parent links, none added or dropped');
    $deep = DB::selectOne("SELECT ceycode, name_si, cey_level FROM public.administrations WHERE cey_level >= 3 AND parent_ceycode IS NOT NULL AND coalesce(name_si, '') <> '' ORDER BY excel_row LIMIT 1");
    check(collect($call('GET', '/factors?q=' . urlencode($deep->ceycode))->json->data)->contains('ceycode', $deep->ceycode), 'search finds a factor by its existing CEYCODE');
    check(collect($call('GET', '/factors?q=' . urlencode(mb_substr($deep->name_si, 0, 6)))->json->data)->isNotEmpty(), 'search finds factors by their Sinhala name');
    $hits = fn (string $q) => collect($call('GET', '/factors?q=' . urlencode($q))->json->data);
    $milk = $hits('milk soy')->firstWhere('ceycode', 'GSM00F');
    check($milk !== null && $hits('GSM00F')->first()->ceycode === 'GSM00F', 'the words of a name are found in any order, and an exact code comes first');
    $sub = $hits($deep->ceycode)->firstWhere('ceycode', $deep->ceycode);
    check(count($sub->path) === $deep->cey_level - 1 && property_exists($sub->path[0], 'name_en'), 'every result shows where it sits in the classification (U §12)');
    $alias = $call('POST', '/factors/GSM00F/aliases', 'acc-ds-analyst', ['alias' => 'bean drink zzq', 'language' => 'en']);
    check($call('POST', '/factors/GSM00F/aliases', 'acc-collector', ['alias' => 'x1', 'language' => 'en'])->status === 403 && $alias->status === 201 && $call('POST', '/factors/GSM00F/aliases', $STEWARD, ['alias' => ' Bean drink ZZQ ', 'language' => 'en'])->status === 409, 'an analyst adds another name for an item once');
    check($hits('zzq bean')->pluck('ceycode')->all() === ['GSM00F'] && $call('DELETE', "/factor-aliases/{$alias->json->id}", 'acc-ds-admin')->status === 403 && $call('DELETE', "/factor-aliases/{$alias->json->id}", 'acc-ds-analyst')->status === 200 && $hits('zzq bean')->isEmpty(), 'search finds the item by it; the person who added it can take it away (U §5 aliases and keywords)');
    $profile = $call('GET', "/factors/{$deep->ceycode}");
    $raw = DB::selectOne('SELECT * FROM public.administrations WHERE ceycode = ?', [$deep->ceycode]);
    check($profile->json->factor->ceycode === $raw->ceycode && $profile->json->factor->cey_level == $raw->cey_level && count($profile->json->path) === $raw->cey_level - 1, 'the factor profile shows its code, level and full classification path as stored');

    echo "\n# Observations: minimum fields, scope, missing data (P §5, P App.2, A4.5, D §10)\n";
    $ind = fn (array $f) => DB::table('ndi.indicators')->insertGetId($f + ['name_en' => $f['code'], 'direction' => 'neutral', 'access_level' => 'public', 'frequency' => 'annual']);
    $hh = $ind(['code' => 'ACC_HH', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'households', 'ceycode' => $subject->child]);
    $water = $ind(['code' => 'ACC_HH_WATER', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'households']);
    $secret = $ind(['code' => 'ACC_WELFARE', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'persons', 'access_level' => 'restricted']);
    $obs = fn (string $sub, array $b) => $call('POST', '/observations', $sub, $b + ['period' => '2031', 'source' => 'Acceptance survey', 'method' => 'survey']);
    $o1 = $obs('acc-collector', ['indicator_id' => $hh, 'gn_code' => $gnA, 'value' => 120]);
    check($o1->status === 201 && $o1->json->gn_code === $gnA && $o1->json->period === '2031' && (float) $o1->json->value_numeric === 120.0 && $o1->json->unit === 'households'
        && $o1->json->source === 'Acceptance survey' && $o1->json->status === 'unverified' && $o1->json->access_level === 'public' && $o1->json->updated_at !== null, 'an observation carries item, GN, period, value, unit, source, status, access level and last update');
    check($obs('acc-collector', ['indicator_id' => $hh, 'gn_code' => $gnB, 'value' => 5])->status === 403, 'a CDC cannot submit for a neighbouring GN');
    check(in_array($obs('', ['indicator_id' => $hh, 'gn_code' => $gnA, 'value' => 5])->status, [401, 403], true), 'a visitor cannot submit');
    $na = $obs('acc-collector', ['indicator_id' => $water, 'gn_code' => $gnA, 'missing_reason' => 'no_data']);
    check($na->status === 201 && $na->json->value_numeric === null && $na->json->missing_reason === 'no_data', 'no data is stored as missing with its reason, never as 0');
    $zero = $obs('acc-collector', ['indicator_id' => $water, 'gn_code' => $gnA, 'value' => 0]);
    check($zero->json->value_numeric == 0, 'a real zero stays a zero, distinct from missing');
    check($obs('acc-collector', ['indicator_id' => $secret, 'gn_code' => $gnA, 'value' => 3])->status === 403, 'a CDC with an internal scope cannot enter restricted (welfare) data');
    $restricted = $obs('acc-gn-officer', ['indicator_id' => $secret, 'gn_code' => $gnA, 'value' => 3]);
    check($restricted->status === 403, 'a verifier role cannot submit (separation of duties)');
    $restricted = $obs($STEWARD, ['indicator_id' => $secret, 'gn_code' => $gnA, 'value' => 3]);
    check($restricted->status === 201 && $restricted->json->access_level === 'restricted', 'restricted records take the indicator\'s data class');

    echo "\n# Unauthorised data never reaches the browser (U §16, D §11, U §18)\n";
    $listed = fn (?string $sub) => collect($call('GET', '/observations?per_page=100&level=gn&code=' . $gnA, $sub)->json->data ?? [])->pluck('id')->all();
    check($listed(null) === [], 'GN-level source records need a read grant; the public gets aggregates and the village report instead (D §10)');
    check(in_array($o1->json->id, $listed('acc-far'), true) === false && in_array($o1->json->id, $listed('acc-collector'), true), 'a member sees records only inside their own geography');
    check(!in_array($restricted->json->id, $listed('acc-far'), true), 'an organisation scoped to another district cannot list it');
    check(in_array($restricted->json->id, $listed('acc-ds-admin'), true), 'the DS office whose scope covers the GN can list it');
    check($call('GET', "/observations/{$restricted->json->id}", 'acc-far')->status === 404, 'opening it directly outside scope answers "not found", not "forbidden"');
    check(in_array($o1->json->id, collect($call('GET', '/observations?per_page=100&level=ds&code=' . $ds->ds_code, 'acc-subject')->json->data)->pluck('id')->all(), true), 'a subject-limited analyst sees records of their factor and of everything below it');
    $waterRow = $call('GET', '/observations?per_page=100&indicator_id=' . $water . '&level=gn&code=' . $gnA, 'acc-subject');
    check($waterRow->json->total === 0 || collect($waterRow->json->data)->every(fn ($r) => $r->access_level === 'public'), 'and outside their subject only what is public');
    check($call('GET', "/observations/{$restricted->json->id}", 'acc-ds-admin')->status === 200
        && DB::table('ndi.audit_log')->where(['table_name' => 'observations', 'record_id' => (string) $restricted->json->id, 'action' => 'view'])->exists(), 'reading a restricted record is written to the access log (D §11)');

    echo "\n# Verification tiers and the append-only trail (P §14, D §7)\n";
    $v = fn (string $sub, int $id, string $to, ?string $c = null) => $call('POST', "/observations/$id/verify", $sub, ['status' => $to, 'comment' => $c]);
    check($v('acc-collector', $o1->json->id, 'community_verified')->status === 403, 'the collector cannot verify');
    check($v('acc-cdc-verifier', $o1->json->id, 'officially_verified')->status === 403, 'a CDC can only verify at community level');
    check($v('acc-cdc-verifier', $o1->json->id, 'community_verified')->status === 200, 'the CDC verifies at community level');
    check($v('acc-gn-officer', $o1->json->id, 'officially_verified')->status === 200, 'the GN officer verifies officially');
    check($v('acc-gn-officer', $o1->json->id, 'community_verified')->status >= 400, 'a status never goes back down');
    check($v($STEWARD, $o1->json->id, 'expert_verified', 'Checked against census')->status === 200, 'the steward records expert verification');
    $trail = $call('GET', "/observations/{$o1->json->id}", 'acc-ds-admin')->json->log;
    check(collect($trail)->pluck('to_status')->sort()->values()->all() === ['community_verified', 'expert_verified', 'officially_verified', 'unverified'], 'every status change is in the verification history with who and when');
    check($v('acc-gn-officer', $zero->json->id, 'rejected')->status === 422, 'a rejection needs a reason');
    $obs('acc-collector', ['indicator_id' => $hh, 'gn_code' => $gnA, 'value' => 90, 'period' => '2030']);
    $open = $call('GET', "/observations/{$o1->json->id}", 'acc-gn-officer')->json;
    check($open->earlier[0]->period === '2030' && $open->earlier[0]->value_numeric == 90 && $open->observation->can_verify === true && $call('GET', "/observations/{$o1->json->id}", 'acc-collector')->json->observation->can_verify === false, 'a reviewer sees earlier values beside the record, and what they may do with it (U §9)');
    check($v('acc-gn-officer', $na->json->id, 'officially_verified')->status >= 400, 'a superseded version cannot be verified');

    echo "\n# Aggregation: GN source records, rule per indicator (P §11, A4.7, D §8)\n";
    $obs('acc-collector', ['indicator_id' => $water, 'gn_code' => $gnA, 'value' => 30]);
    $obs($STEWARD, ['indicator_id' => $hh, 'gn_code' => $gnB, 'value' => 20]);
    $obs($STEWARD, ['indicator_id' => $water, 'gn_code' => $gnB, 'value' => 19]);
    $share = $call('POST', '/admin/indicators', $STEWARD, ['code' => 'ACC_WATER_SHARE', 'name_en' => 'Households with safe water', 'value_type' => 'percent', 'direction' => 'higher_better', 'aggregation' => 'ratio',
        'numerator_id' => $water, 'denominator_id' => $hh, 'unit' => '%', 'access_level' => 'public', 'frequency' => 'annual']);
    check($share->status === 201, 'the steward registers a percentage as a ratio of two counts');
    check($call('POST', '/admin/indicators', $STEWARD, ['code' => 'ACC_BAD', 'name_en' => 'Bad', 'value_type' => 'percent', 'direction' => 'neutral', 'aggregation' => 'mean', 'access_level' => 'public', 'frequency' => 'annual'])->status === 422, 'a percentage that would be averaged is refused');
    check($call('POST', '/admin/indicators', 'acc-ds-admin', ['code' => 'ACC_X', 'name_en' => 'X', 'value_type' => 'number', 'direction' => 'neutral', 'aggregation' => 'sum', 'access_level' => 'public', 'frequency' => 'annual'])->status === 403, 'only the steward edits the indicator registry');
    app(App\Services\Ndi\Aggregator::class)->run($share->json->id, '2031');
    $dsHh = $call('GET', "/analytics/indicators/$hh?level=ds&code={$ds->ds_code}&period=2031");
    check($dsHh->json->area->state === 'value' && $dsHh->json->area->value == 140 && $dsHh->json->area->sample_size === 2 && $dsHh->json->area->method === 'sum', 'DS households = 120 + 20 from the two GN source records, with method and sample size');
    check($dsHh->json->area->coverage_pct > 0 && $dsHh->json->area->coverage_pct <= 100 && property_exists($dsHh->json->area, 'verified_share'), 'every published result carries coverage and verified share (D §13)');
    $dsShare = $call('GET', "/analytics/indicators/{$share->json->id}?level=ds&code={$ds->ds_code}&period=2031")->json->area->value;
    check(abs($dsShare - 100 * 49 / 140) < 0.01, "DS water share is recalculated as 49/140 = 35% (got $dsShare), not the mean of the GN percentages");
    check($call('GET', "/analytics/indicators/$hh?level=national&period=2031")->json->area->value == 140, 'the national figure comes from the same GN records, nothing re-entered');
    $verifiedOnly = $call('GET', "/analytics/indicators/$hh?level=ds&code={$ds->ds_code}&period=2031&basis=verified")->json->area;
    check($verifiedOnly->value == 120, 'verified and unverified data can be separated (verified basis)');
    check(collect($dsHh->json->children)->firstWhere('code', $gnA)->value == 120, 'drill-down from DS to its GNs');
    $secretDs = $call('GET', "/analytics/indicators/$secret?level=ds&code={$ds->ds_code}&period=2031");
    check($secretDs->json->area->state === 'restricted' && !property_exists($secretDs->json->area, 'value'), 'a restricted aggregate is withheld from the public, not sent and hidden');

    echo "\n# Empty is never one thing: not applicable, not collected, awaiting verification, withheld (P App.4, U §7, U §20)\n";
    $figure = fn (int $i, string $q, ?string $sub = null) => $call('GET', "/analytics/indicators/$i?period=2031&$q", $sub)->json;
    $fishing = $ind(['code' => 'ACC_BOATS', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'boats']);
    $obs('acc-collector', ['indicator_id' => $fishing, 'gn_code' => $gnA, 'missing_reason' => 'not_applicable']);
    check($figure($fishing, "level=gn&code=$gnA")->area->state === 'not_applicable' && $figure($fishing, "level=gn&code=$gnB")->area->reason === 'not_collected', 'a division where the question does not apply is not the same as one nobody has visited');
    $obs($STEWARD, ['indicator_id' => $fishing, 'gn_code' => $gnB, 'value' => 10]);
    $gnCount = (int) DB::scalar("SELECT gn_count FROM ndi.geo_units WHERE level = 'ds' AND code = ?", [$ds->ds_code]);
    $boats = $figure($fishing, "level=ds&code={$ds->ds_code}")->area;
    check($boats->na_units === 1 && $boats->expected_units === $gnCount - 1 && abs($boats->coverage_pct - round(100 / ($gnCount - 1), 2)) < 0.01, 'coverage is measured against the divisions where the question applies');
    $waiting = $figure($water, "level=ds&code={$ds->ds_code}&basis=verified")->area;
    check($waiting->state === 'no_data' && $waiting->reason === 'awaiting_verification', 'on the verified basis, unverified answers read as awaiting verification, not as missing');
    check($figure($secret, "level=gn&code=$gnB")->area->state === 'restricted' && $figure($secret, "level=gn&code=$gnB", 'acc-ds-admin')->area->state === 'no_data', 'whether a restricted item has data is itself not public');
    $shareDs = $figure($share->json->id, "level=ds&code={$ds->ds_code}");
    check($shareDs->area->numerator == 49 && $shareDs->area->denominator == 140 && $shareDs->sources[0]->source === 'Acceptance survey' && $shareDs->sources[0]->records === 4, 'a percentage shows its numerator and denominator, and where its records came from (U §13 KPI card)');
    $obs('acc-collector', ['indicator_id' => $fishing, 'gn_code' => $gnA, 'value' => 2, 'period' => '2019']);
    check($shareDs->stale === false && $call('GET', "/analytics/indicators/$fishing?level=gn&code=$gnA&period=2019")->json->stale === true, 'an old yearly figure is marked out of date, a current one is not');

    echo "\n# Answer rules from the catalogue (D §5 data types, bounds, respondent)\n";
    $opts = json_encode([['value' => 'good', 'label_en' => 'In good order', 'label_si' => 'හොඳ තත්ත්වයේ'], ['value' => 'poor', 'label_en' => 'Poor']]);
    $cond = $ind(['code' => 'ACC_COND', 'value_type' => 'category', 'aggregation' => 'distribution', 'options' => $opts]);
    check($obs('acc-collector', ['indicator_id' => $cond, 'gn_code' => $gnA, 'value' => 'excellent'])->status === 422 && $obs('acc-collector', ['indicator_id' => $cond, 'gn_code' => $gnA, 'value' => 'good'])->status === 201, 'a choice question takes only its own answers');
    $rain = $ind(['code' => 'ACC_RAIN', 'value_type' => 'number', 'aggregation' => 'mean', 'min_value' => 0, 'max_value' => 100]);
    check($obs('acc-collector', ['indicator_id' => $rain, 'gn_code' => $gnA, 'value' => 101])->status === 422, 'a number outside the allowed range is refused');
    check($obs('acc-collector', ['indicator_id' => $rain, 'gn_code' => $gnA, 'value' => 50, 'lower_bound' => 40])->status === 422 && $obs('acc-collector', ['indicator_id' => $rain, 'gn_code' => $gnA, 'value' => 50, 'lower_bound' => 60, 'upper_bound' => 70])->status === 422, 'an estimate needs both bounds, around its value');
    $est = $obs('acc-collector', ['indicator_id' => $rain, 'gn_code' => $gnA, 'value' => 50, 'lower_bound' => 40, 'upper_bound' => 60, 'respondent_role' => 'farmer', 'covers' => [$gnB]]);
    check($est->status === 201 && $est->json->lower_bound == 40 && $est->json->respondent_role === 'farmer', 'an estimate keeps its bounds and who answered');
    check($call('GET', "/observations/{$est->json->id}", 'acc-collector')->json->covers[0]->gn_code === $gnB, 'one observation can cover several GN divisions, counted once');

    echo "\n# Roles and settings are data (D §5 roles/permissions, U §2 System Configuration)\n";
    check($call('GET', '/config')->json->default_language === 'si' && $call('PUT', '/admin/settings', 'acc-ds-admin', ['default_language' => 'en'])->status === 403, 'everyone reads the configuration, only the steward changes it');
    check($call('PUT', '/admin/settings', $STEWARD, ['date_format' => 'nonsense'])->status === 422 && $call('PUT', '/admin/settings', $STEWARD, ['date_format' => 'dmy'])->status === 200 && $call('GET', '/config')->json->date_format === 'dmy', 'a setting takes only valid values and applies at once');
    $matrix = $call('GET', '/admin/roles', $STEWARD)->json;
    $call('POST', '/observations/batch', 'acc-collector', ['gn_code' => $gnA, 'period' => '2035', 'source' => 'Draft', 'draft' => true, 'answers' => [['indicator_id' => $rain, 'value' => 1]]]);
    check($call('GET', '/analytics/overview')->json->period === '2031', 'somebody\'s draft for a later year does not change the period everybody sees');
    $call('PUT', '/admin/settings', $STEWARD, ['default_period' => '2012']);
    check($call('GET', '/analytics/overview')->json->period === '2012' && $call('GET', '/reports/coverage')->json->period === '2012', 'the steward can fix the period the dashboards open on');
    $call('PUT', '/admin/settings', $STEWARD, ['default_period' => '']);
    check(count($matrix->roles) === 5 && count($matrix->permissions) === 7, 'the permission matrix lists every role and permission');
    check($call('POST', '/admin/roles', $STEWARD, ['code' => 'enumerator', 'name' => 'Field enumerator', 'description' => 'Collects data in the field.', 'actions' => ['submit']])->json->errors->actions[0] !== '', 'a role that cannot even view is refused');
    $role = $call('POST', '/admin/roles', $STEWARD, ['code' => 'enumerator', 'name' => 'Field enumerator', 'description' => 'Collects data in the field.', 'actions' => ['view', 'submit']]);
    $member($cdcOrg, 'acc-enumerator', 'enumerator');
    check(in_array($role->status, [200, 201], true) && $obs('acc-enumerator', ['indicator_id' => $rain, 'gn_code' => $gnA, 'value' => 51])->status === 201 && $call('GET', '/exports/observations', 'acc-enumerator')->status === 403, 'a new role works at once with exactly its permissions');

    echo "\n# Village Resource Profile workflow (A4.5, U §9)\n";
    $req = $ind(['code' => 'ACC_REQ', 'value_type' => 'number', 'aggregation' => 'sum', 'profile_section' => 'natural', 'required' => true, 'unit' => 'ha']);
    DB::table('ndi.indicators')->where('id', '<>', $req)->where('required', true)->update(['required' => false]);
    $vp = $call('POST', '/profiles', 'acc-collector', ['gn_code' => $gnA, 'period' => '2031', 'life_code' => 'LIFE-001']);
    check($vp->status === 200 && $vp->json->status === 'draft', 'one profile per GN and period, opened as a draft');
    check($call('POST', "/profiles/{$vp->json->id}/submit", 'acc-collector')->status === 422, 'a profile with unanswered required questions cannot be submitted');
    $batch = $call('POST', '/observations/batch', 'acc-collector', ['gn_code' => $gnA, 'period' => '2031', 'source' => 'Village survey', 'draft' => true, 'answers' => [['indicator_id' => $req, 'value' => 42.5]]]);
    check($batch->status === 201 && count($batch->json->saved) === 1, 'answers are saved as a draft');
    check(!DB::table('ndi.indicator_results')->where('indicator_id', $req)->exists(), 'draft answers are never aggregated');
    $q = $call('GET', "/profile?gn_code=$gnA&period=2031&section=natural", 'acc-collector');
    check(collect($q->json->rows)->firstWhere('indicator.id', $req)->current->status === 'draft', 'the questionnaire shows the author their draft');
    check(collect($call('GET', "/profile?gn_code=$gnA&period=2031&section=natural")->json->rows)->firstWhere('indicator.id', $req)->current === null, 'and nobody else sees it');
    check($call('POST', "/profiles/{$vp->json->id}/submit", 'acc-collector')->json->status === 'submitted', 'submitting publishes the answers for review');
    check(DB::table('ndi.indicator_results')->where(['indicator_id' => $req, 'geo_level' => 'gn', 'geo_code' => $gnA])->value('value_numeric') == 42.5, 'approved data flows to the GN result');
    check($call('POST', "/profiles/{$vp->json->id}/review", 'acc-cdc-verifier', ['status' => 'verified'])->status === 403, 'a CDC validates a profile; it cannot verify it officially');
    check($call('POST', "/profiles/{$vp->json->id}/review", 'acc-cdc-verifier', ['status' => 'community_validated'])->json->status === 'community_validated', 'the CDC validates the profile');
    check($call('POST', "/profiles/{$vp->json->id}/review", 'acc-gn-officer', ['status' => 'verified'])->json->status === 'verified', 'the GN officer verifies it');

    $q = DB::table('ndi.indicators')->whereIn('code', ['RP_HUM_HOUSEHOLDS', 'RP_PHY_ELECTRICITY_HH', 'RP_HUM_STUDENTS', 'RP_HUM_MALE', 'RP_HUM_FEMALE'])->pluck('id', 'code');
    if ($q->count() === 5) {
        foreach (['RP_HUM_HOUSEHOLDS' => 120, 'RP_PHY_ELECTRICITY_HH' => 130, 'RP_HUM_MALE' => 200, 'RP_HUM_FEMALE' => 210, 'RP_HUM_STUDENTS' => 900] as $qc => $n) $answerIds[$qc] = $obs('acc-collector', ['indicator_id' => $q[$qc], 'gn_code' => $gnA, 'value' => $n])->json->id;
        app(App\Services\Ndi\QualityScanner::class)->scanGn($gnA, '2031');
        $flagged = DB::table('ndi.quality_flags')->where('flag_type', 'inconsistent')->whereIn('observation_id', $answerIds)->pluck('observation_id')->all();
        check($flagged === [$answerIds['RP_PHY_ELECTRICITY_HH']], 'more households with electricity than households is flagged for a person to check; pupils from other villages are not');
    } else {
        echo "skip - the questionnaire is not loaded (php artisan ndi:seed-resource-profile)\n";
    }

    echo "\n# Resource register and risk profile (A4.2, A4.5, A4.6, U §6)\n";
    $c = DB::selectOne('SELECT centroid_lat AS lat, centroid_lng AS lng FROM ndi.gn_shapes WHERE gn_code = ?', [$gnA]);
    $far = DB::selectOne('SELECT centroid_lat AS lat, centroid_lng AS lng FROM ndi.gn_shapes WHERE gn_code = ?', [$gnFar]);
    $asset = ['gn_code' => $gnA, 'section' => 'natural', 'asset_type' => 'tank', 'name' => 'Acceptance Wewa', 'quantity' => 12, 'unit' => 'ha', 'condition' => 'fair', 'ownership' => 'community',
        'operating_status' => 'operational', 'access_level' => 'public', 'latitude' => (float) $c->lat, 'longitude' => (float) $c->lng, 'capacity' => '40 acre-feet', 'attributes' => [['code' => 'tank_cascade', 'value' => 'Upper']]];
    $a1 = $call('POST', '/assets', 'acc-collector', $asset);
    check($a1->status === 201, 'a resource is registered with type, quantity/unit, condition, ownership, capacity, status and location');
    check($call('POST', '/assets', 'acc-collector', ['name' => 'Acceptance wewa '] + $asset)->status === 409, 'the same resource cannot be registered twice (deduplication, P §19)');
    $wrong = $call('POST', '/assets', 'acc-collector', ['name' => 'Elsewhere', 'latitude' => (float) $far->lat, 'longitude' => (float) $far->lng] + $asset);
    check($wrong->status === 422 && str_contains(json_encode($wrong->json), 'outside'), 'a point far outside its GN is refused and the GN it falls in is named (PostGIS)');
    $pub = collect($call('GET', "/assets?gn_code=$gnA")->json->data)->firstWhere('id', $a1->json->id);
    check($pub && !empty($pub->approximate) && !property_exists($pub, 'collected_by_name'), 'the public sees the resource with an approximate location and without the collector\'s name');
    $own = collect($call('GET', "/assets?gn_code=$gnA", 'acc-collector')->json->data)->firstWhere('id', $a1->json->id);
    check(empty($own->approximate) && abs($own->latitude - $c->lat) < 1e-6, 'people working in the GN see the exact location');
    check($call('POST', "/register/asset/{$a1->json->id}/verify", 'acc-collector', ['status' => 'community_verified'])->status === 403, 'a collector cannot verify their own resource');
    check($call('POST', "/register/asset/{$a1->json->id}/verify", 'acc-gn-officer', ['status' => 'officially_verified', 'location_verified' => true])->json->location_verified === true, 'the officer verifies it and its location');
    $risk = $call('POST', '/risks', 'acc-collector', ['gn_code' => $gnA, 'period' => '2031', 'hazard_type' => 'human_elephant_conflict', 'micro_location' => 'North fields', 'exposed_sectors' => ['paddy', 'homes'],
        'severity' => 'high', 'likelihood' => 'likely', 'households_exposed' => 35, 'mitigation_infrastructure' => 'Electric fence 2 km', 'response_capacity' => 'Early warning group', 'action_status' => 'in_progress', 'access_level' => 'public']);
    check($risk->status === 201, 'a risk is recorded with hazard, micro-location, exposed sectors, mitigation, response capacity and period');
    check($call('POST', "/register/risk/{$risk->json->id}/retire", 'acc-collector', ['reason' => 'dup'])->status === 422, 'retiring needs a reason');
    check(collect($call('GET', "/risks?gn_code=$gnA")->json->data)->firstWhere('id', $risk->json->id)->exposed_sectors === ['paddy', 'homes'], 'the risk register lists it');

    echo "\n# Community organisations, service coverage and verification history (P §4 Organization, A4.6, D observation_geo)\n";
    $coArr = ['gn_code' => $gnA, 'org_type' => 'funeral_aid', 'name' => 'Acceptance Maranadhara Samithiya', 'registration_no' => 'MS-12', 'registered_with' => 'Divisional Secretariat', 'established_on' => '1998-05-01',
        'members_total' => 140, 'members_female' => 80, 'activity_status' => 'active', 'last_meeting_on' => '2026-11-02', 'services' => 'Funeral aid, welfare loans', 'access_level' => 'public', 'covers' => [$gnB]];
    $co = $call('POST', '/community-organizations', 'acc-collector', $coArr);
    check($co->status === 201, 'a village organisation is registered with type, registration, membership, activity and services');
    check($call('POST', '/community-organizations', 'acc-collector', ['name' => ' acceptance maranadhara samithiya'] + $coArr)->status === 409, 'the same organisation is not registered twice');
    check($call('POST', '/community-organizations', 'acc-collector', ['name' => 'B', 'members_female' => 200] + $coArr)->status === 422, 'women members cannot outnumber all members');
    check($call('POST', '/community-organizations', 'acc-far', ['name' => 'C'] + $coArr)->status === 403, 'nobody registers organisations outside their area');
    check($call('POST', '/community-organizations', 'acc-collector', ['name' => 'D', 'roles' => [['role' => 'President', 'holder_name' => 'K. Silva']]] + $coArr)->status === 403, 'names of office holders are personal data: an internal scope cannot enter them');
    $call('PUT', "/community-organizations/{$co->json->id}", $STEWARD, ['roles' => [['role' => 'President', 'holder_name' => 'K. Silva', 'started_on' => '2024-01-01']]] + $coArr);
    $pubOrg = $call('GET', "/register/organization/{$co->json->id}")->json;
    check($pubOrg->roles === [] && $pubOrg->roles_visible === false && $pubOrg->covers[0]->gn_code === $gnB, 'the public sees the organisation and the GNs it serves, not who holds office');
    check($call('GET', "/register/organization/{$co->json->id}", 'acc-gn-officer')->json->roles[0]->holder_name === 'K. Silva', 'the GN office sees who holds office');
    $call('PUT', "/community-organizations/{$co->json->id}", 'acc-collector', ['services' => 'Funeral aid'] + $coArr);
    check(DB::table('ndi.community_organization_roles')->where('community_organization_id', $co->json->id)->count() === 1, 'someone who cannot see the office holders cannot wipe them by saving the form');
    check($call('POST', "/register/organization/{$co->json->id}/verify", 'acc-cdc-verifier', ['status' => 'community_verified'])->status === 200, 'the CDC verifies it');
    check(collect($call('GET', "/register/organization/{$co->json->id}")->json->log)->pluck('to_status')->all() === ['community_verified', 'unverified', 'unverified', 'unverified'], 'register records keep the same append-only verification history as answers (D §7)');
    check($call('GET', "/community-organizations?gn_code=$gnA&org_type=funeral_aid")->json->total === 1 && $call('GET', "/community-organizations?gn_code=$gnA&org_type=farmer")->json->total === 0, 'the register filters by type');
    check($call('POST', "/register/risk/{$risk->json->id}/verify", 'acc-gn-officer', ['status' => 'officially_verified', 'location_verified' => true])->json->location_verified === true, 'a risk\'s micro-location is verified too');
    $call('PUT', "/risks/{$risk->json->id}", 'acc-collector', ['gn_code' => $gnA, 'period' => '2031', 'hazard_type' => 'human_elephant_conflict', 'micro_location' => 'South fields', 'exposed_sectors' => ['paddy'], 'severity' => 'high', 'likelihood' => 'likely', 'action_status' => 'in_progress', 'access_level' => 'public']);
    $moved = DB::table('ndi.risk_profiles')->find($risk->json->id);
    check($moved->location_verified === false && $moved->status === 'unverified', 'editing a verified risk sends it back for verification, location included');
    check($call('POST', '/assets', 'acc-collector', ['name' => 'Clinic', 'section' => 'physical', 'asset_type' => 'clinic', 'covers' => [$gnB, 'XX0']] + $asset)->status === 422, 'a service area names only real GN divisions');

    echo "\n# Community validation (U §9)\n";
    check($call('POST', '/feedback', 'acc-collector', ['target_type' => 'asset', 'target_id' => $a1->json->id, 'kind' => 'dispute', 'body' => 'Tank is silted', 'participant_role' => 'gn_officer'])->status === 422, 'nobody can claim an official role they do not hold');
    $fb = $call('POST', '/feedback', 'resident-acc', ['target_type' => 'asset', 'target_id' => $a1->json->id, 'kind' => 'correction', 'body' => 'Capacity is lower after silting', 'proposed_value' => '30 acre-feet', 'participant_role' => 'resident']);
    check($fb->status === 201 && $fb->json->participant_role === 'resident' && $fb->json->created_at !== null, 'a resident proposes a correction, recorded with their role and date');
    check($call('POST', "/feedback/{$fb->json->id}/resolve", 'acc-far', ['status' => 'accepted', 'resolution_note' => 'Looks fine'])->status === 403, 'only a verifier for the GN closes feedback');
    check($call('POST', "/feedback/{$fb->json->id}/resolve", 'acc-gn-officer', ['status' => 'accepted', 'resolution_note' => 'Will re-measure'])->json->status === 'accepted', 'the GN officer accepts it with a note');

    echo "\n# Mappings: Capitals, Pillars, SDG targets (P §7–9, P §16, D §6, U §12)\n";
    $capital = (int) DB::scalar('SELECT id FROM ndi.capitals ORDER BY sort_order LIMIT 1');
    $mapping = ['ceycode' => $deep->ceycode, 'target_type' => 'capital', 'target_id' => $capital, 'relation_type' => 'direct', 'relevance' => 'high', 'rationale' => 'Directly builds this capital at village level.'];
    check($call('POST', '/mappings', 'acc-collector', $mapping)->status === 403, 'a contributor cannot propose mappings');
    $m = $call('POST', '/mappings', 'acc-ds-analyst', $mapping);
    check($m->status === 201 && $m->json->status === 'pending', 'an analyst proposes a mapping with relation type and rationale; it starts pending');
    check($call('POST', '/mappings', 'acc-ds-analyst', $mapping)->status === 409, 'the same mapping cannot be proposed twice');
    check(collect($call('GET', "/factors/{$deep->ceycode}")->json->mappings)->where('id', $m->json->id)->isEmpty(), 'a pending mapping is not shown to the public as if it applied');
    check($call('POST', "/mappings/review", 'acc-ds-admin', ['ids' => [$m->json->id], 'status' => 'approved'])->status === 403, 'only the national data steward approves');
    check($call('POST', "/mappings/review", $STEWARD, ['ids' => [$m->json->id], 'status' => 'rejected'])->status === 422, 'rejecting needs a reason');
    check($call('POST', "/mappings/review", $STEWARD, ['ids' => [$m->json->id], 'status' => 'approved', 'note' => 'Agreed'])->json->decided === 1 && DB::table('ndi.factor_mappings')->where('id', $m->json->id)->value('status') === 'approved', 'the steward approves it');
    check(collect($call('GET', "/factors/{$deep->ceycode}")->json->mappings)->firstWhere('id', $m->json->id)->relation_type === 'direct', 'the approved mapping appears on the factor with its relation type');
    check(collect($call('GET', "/analytics/frameworks/capital/$capital")->json->factors)->contains('id', $m->json->id), 'and on the Capital view');
    check($call('POST', "/mappings/{$m->json->id}/retire", $STEWARD, ['reason' => 'Framework revised'])->json->valid_to !== null && DB::table('ndi.factor_mappings')->where('id', $m->json->id)->exists(), 'retiring closes its validity; the record is kept (no overwritten history)');
    $toInd = ['ceycode' => $deep->ceycode, 'target_type' => 'indicator', 'target_id' => $rain, 'relation_type' => 'direct', 'relevance' => 'high', 'rationale' => 'This indicator measures the item directly.'];
    check($call('POST', '/mappings', 'acc-ds-analyst', ['assessed_on' => now()->addDays(3)->toDateString()] + $toInd)->status === 422, 'a mapping cannot be assessed in the future');
    $mi = $call('POST', '/mappings', 'acc-ds-analyst', ['assessed_on' => '2026-11-30'] + $toInd);
    $links = fn (?string $sub) => collect($call('GET', "/factors/{$deep->ceycode}", $sub)->json->indicators)->firstWhere('id', $rain);
    check($mi->status === 201 && $mi->json->assessed_on === '2026-11-30' && $links(null) === null && $links('acc-ds-analyst')->link_status === 'pending', 'a factor is linked to an indicator by the same reviewed route, with the date it was assessed (A4.1)');
    $approvedBefore = $call('GET', '/analytics/overview')->json->kpi->mappings_approved;
    $call('POST', "/mappings/review", $STEWARD, ['ids' => [$mi->json->id], 'status' => 'approved', 'note' => 'Agreed']);
    check($links(null)->link_status === 'approved' && DB::table('ndi.indicators')->where('id', $rain)->value('ceycode') === $deep->ceycode, 'once approved it shows on the factor and becomes the indicator\'s main factor');
    check($call('GET', '/analytics/overview')->json->kpi->mappings_approved === $approvedBefore, 'and is not counted as a Capital, Pillar or SDG mapping');
    $ai = $call('POST', '/mappings/suggest-ai', 'acc-ds-analyst', ['ceycode' => $deep->ceycode]);
    check(in_array($ai->json->status ?? null, ['disabled', 'ok'], true) && $ai->status === 200, 'AI suggestions run only on request and report whether they are switched on (P §16)');

    echo "\n# Component grid: one item shown in every component it relates to (P §4, client request: the chair)\n";
    $chair = 'GSC036'; $carpenter = 'PCA021'; $furniture = 'GFU008'; $repair = 'SRS018';
    $grid = $call('GET', "/factors/$chair/components")->json;
    check(collect($grid->components)->pluck('section')->all() === ['Location', 'Person', 'Organisation', 'Goods', 'Services', 'Knowledge', 'Process', 'Time', 'Management'], 'the grid always shows all nine components in the proposal order');
    check(collect($grid->components)->where('in_master', false)->pluck('section')->all() === ['Process', 'Time', 'Management'], 'components missing from the master are shown as missing, not hidden');
    check(collect($grid->components)->firstWhere('own', true)->section === 'Goods' && $grid->factor->ceycode === $chair, 'the item sits in its own component');
    $link = ['ceycode' => $chair, 'target_type' => 'component', 'target_ceycode' => $carpenter, 'relation_type' => 'direct', 'relevance' => 'high', 'rationale' => 'Carpenters and joiners make wooden chairs.'];
    check($call('POST', '/mappings', 'acc-collector', $link)->status === 403, 'a contributor cannot propose links');
    check($call('POST', '/mappings', 'acc-ds-analyst', ['target_ceycode' => $furniture] + $link)->status === 422, 'a link inside one component is refused: that is the master hierarchy');
    check($call('POST', '/mappings', 'acc-ds-analyst', ['target_ceycode' => 'ZZZZZZ'] + $link)->status === 422, 'a link to an unknown CEYCODE is refused');
    $l1 = $call('POST', '/mappings', 'acc-ds-analyst', $link);
    check($l1->status === 201 && $l1->json->status === 'pending', 'an analyst proposes chair ↔ carpenter as pending');
    check($call('POST', '/mappings', 'acc-ds-analyst', ['ceycode' => $carpenter, 'target_ceycode' => $chair] + $link)->status === 409, 'the same link proposed from the other side is a duplicate');
    $personCell = fn ($sub) => collect(collect($call('GET', "/factors/$chair/components", $sub)->json->components)->firstWhere('section', 'Person')->links);
    check($personCell(null)->isEmpty(), 'the public grid does not show a pending link');
    check($personCell('acc-ds-analyst')->pluck('ceycode')->contains($carpenter), 'people who propose links see it, marked pending');
    $call('POST', "/mappings/review", $STEWARD, ['ids' => [$l1->json->id], 'status' => 'approved', 'note' => 'Agreed']);
    $shown = $personCell(null)->firstWhere('ceycode', $carpenter);
    check($shown && $shown->status === 'approved' && count($shown->path) > 0, 'once approved, everyone sees the carpenter in the Person cell with its hierarchy');
    $back = collect(collect($call('GET', "/factors/$carpenter/components")->json->components)->firstWhere('section', 'Goods')->links)->firstWhere('ceycode', $chair);
    check($back && $back->direction === 'in', 'the same link shows on the carpenter, in its Goods cell');
    check(collect($call('GET', "/factors/$chair")->json->mappings)->where('target_type', 'component')->isEmpty() && $call('GET', "/factors/$chair/quality")->json->mappings->approved == 0,
        'component links are not counted as Capital, Pillar or SDG mappings');
    $kw = collect($call('GET', "/mappings/suggest-components?ceycode=$chair", 'acc-ds-analyst')->json->suggestions);
    check($kw->isNotEmpty() && $kw->where('component', 'Goods')->isEmpty() && !$kw->pluck('target_ceycode')->contains($carpenter), 'name-match suggestions come only from other components and skip existing links');
    check($call('GET', "/mappings/suggest-components?ceycode=$chair", 'acc-collector')->status === 403, 'only people who propose links get suggestions');
    $aic = $call('POST', '/mappings/suggest-components-ai', 'acc-ds-analyst', ['ceycode' => $chair]);
    check($aic->status === 200 && in_array($aic->json->status, ['disabled', 'ok'], true), 'AI component suggestions run on request and say whether they are switched on');
    [$kept, $dropped] = App\Services\Ndi\AiComponentSuggester::resolveAll([
        ['component' => 'Services', 'search_phrase' => 'furniture repair', 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.8, 'rationale' => 'Chairs are repaired by furniture repairers.'],
        ['component' => 'Goods', 'search_phrase' => 'chair', 'relation_type' => 'direct', 'relevance' => 'high', 'confidence' => 0.8, 'rationale' => 'Its own component is not a link.'],
        ['component' => 'Knowledge', 'search_phrase' => 'qqqzzz', 'relation_type' => 'direct', 'relevance' => 'low', 'confidence' => 0.2, 'rationale' => 'Nothing in the master is called this.'],
    ], ['Location', 'Person', 'Organisation', 'Services', 'Knowledge'], $chair);
    check(collect($kept)->pluck('target_ceycode')->contains($repair) && collect($dropped)->pluck('reason')->all() === ['not another component', 'no matching item'],
        'AI output becomes real master items only: its own component and invented items are dropped and logged');

    echo "\n# Administration Explorer: every tab reaches what is known about the item\n";
    $item = fn (string $c, ?string $sub) => $call('GET', "/factors/$c", $sub)->json;
    $w = $item('W', $STEWARD);
    check($w->area && $w->area->level === 'province' && $w->area->name_en === 'Western', 'a Location item knows the area it stands for');
    check($item('C', $STEWARD)->area->name_en === 'Central', 'a trailing space in the mapped code does not lose the area');
    $welioya = DB::selectOne("SELECT a.ceycode, p.ceycode AS ds FROM public.administrations a JOIN public.administrations p ON p.ceycode = a.parent_ceycode WHERE p.name_en = 'Welioya' AND p.category = 'GN' AND a.ceycode IS NOT NULL ORDER BY 1 LIMIT 1");
    if ($welioya) check($item($welioya->ceycode, $STEWARD)->area->parent_code === $item($welioya->ds, $STEWARD)->area->code, 'a DS division whose name is exchanged in GN mapping still holds its own villages');
    check($item('GSM00F', $STEWARD)->area === null, 'an item that is not a place has no area');
    if (DB::table('ndi.kb_records')->where(['ceycode' => 'W', 'category' => 'capital_map'])->exists()) {
        $rows = fn (object $f, string $place, string $type = 'capital') => array_values(array_filter($f->related, fn ($r) => $r->place === $place && $r->target_type === $type));
        $here = $rows($w, 'here');
        check($here && $here[0]->basis === 'research' && $here[0]->status === 'pending' && $here[0]->reason && $here[0]->source_url, 'researched Capitals are shown as unchecked, with the reason and the source');
        check($rows($w, 'below') && $rows($item('WC', $STEWARD), 'above')[0]->ceycode === 'W', 'links of the items below and of the item above are shown with where they come from');
        $unchecked = fn (?string $sub) => array_filter($item('W', $sub)->related, fn ($r) => $r->status !== 'approved');
        check(!$unchecked('acc-nobody') && !$unchecked(null) && $unchecked($STEWARD), 'unchecked research is not shown to people without a role');
        $first = $here[0];
        $made = $call('POST', '/mappings', $STEWARD, ['ceycode' => 'W', 'kb_record_id' => $first->kb_record_id, 'target_type' => 'capital', 'target_id' => $first->target_id, 'relation_type' => $first->relation_type, 'relevance' => $first->relevance, 'rationale' => $first->reason]);
        check($made->status === 201 && !array_filter($rows($item('W', $STEWARD), 'here'), fn ($r) => $r->target_id === $first->target_id), 'a researched Capital proposed as a link is no longer offered again');
        check($call('POST', "/mappings/review", $STEWARD, ['ids' => [$made->json->id], 'status' => 'rejected', 'note' => 'Not this one'])->status === 200
            && !array_filter($rows($item('W', $STEWARD), 'here'), fn ($r) => $r->target_id === $first->target_id), 'nor after the steward rejected it');
        $grid = $call('GET', '/factors/W/components', $STEWARD)->json;
        $found = array_merge(...array_map(fn ($c) => $c->links, $grid->components));
        check($found && $found[0]->mapping_id === null && $found[0]->status === 'pending' && $grid->linked_components === 0, 'researched related items appear in the component grid but do not count as linked');
        check($call('GET', '/factors/W/quality', $STEWARD)->json->research->facts > 0 && $call('GET', '/factors/W/quality', 'acc-nobody')->json->research->facts === 0, 'the quality tab counts the research the reader may see');
        // Any item without facts whose parent has some (WCCAD had none until the real workbooks were loaded).
        $bare = DB::scalar("SELECT a.ceycode FROM public.administrations a WHERE a.parent_ceycode IN (SELECT ceycode FROM ndi.kb_records WHERE ceycode IS NOT NULL) AND NOT EXISTS (SELECT 1 FROM ndi.kb_records r WHERE r.ceycode = a.ceycode) ORDER BY a.ceycode LIMIT 1") ?? 'WCCAD';
        check(count($call('GET', "/factors/$bare/knowledge", $STEWARD)->json->near) > 0, 'an item without web knowledge leads to the nearest one that has some');
    }

    echo "\n# Scraper knowledge base: AI drafts reviewed by the steward, mappings proposed by a person\n";
    check(DB::scalar("SELECT count(*) FROM ndi.kb_records r WHERE r.ceycode IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = r.ceycode)") == 0, 'every scraped fact names an item that is in the master');
    check(DB::scalar("SELECT count(*) FROM ndi.kb_records WHERE category IN ('capital_map','pillar_map','sdg_map','admin_link') AND attrs->'_target' IS NULL") == 0, 'every scraped mapping row says whether it can become a mapping');
    check(DB::scalar("SELECT count(*) FROM ndi.kb_records r WHERE r.attrs->'_target'->>'matched_by' = 'name' AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = r.attrs->'_target'->>'ceycode' AND a.section = r.attrs->>'Admin_Component' AND (lower(btrim(a.name_en)) = lower(btrim(r.attrs->>'Admin_Item_Name_EN')) OR btrim(a.name_si) = btrim(r.attrs->>'Admin_Item_Name_SI')))") == 0, 'a link matched by name points at the item with exactly that name in the named component');
    check(DB::scalar("SELECT count(*) FROM ndi.kb_records r WHERE r.attrs->'_target'->>'type' = 'component' AND (SELECT section FROM public.administrations WHERE ceycode = r.ceycode LIMIT 1) = (SELECT section FROM public.administrations WHERE ceycode = r.attrs->'_target'->>'ceycode' LIMIT 1)") == 0, 'no proposable link joins two items of the same component');
    if (!DB::table('ndi.kb_records')->where('ceycode', 'E')->exists()) {
        echo "skip - the scraper workbook is not imported (php artisan ndi:import-scraper <file>)\n";
    } else {
        $kb = fn (?string $sub) => $call('GET', '/factors/E/knowledge', $sub);
        $pending = DB::table('ndi.kb_records')->where('ceycode', 'E')->where('review_status', 'pending')->count();
        check($kb(null)->status === 200 && count($kb(null)->json->records) === DB::table('ndi.kb_records')->where('ceycode', 'E')->where('review_status', 'accepted')->count(), 'the public sees only facts the steward accepted');
        $m = $kb('acc-collector')->json;
        check(count($m->records) === $pending + DB::table('ndi.kb_records')->where('ceycode', 'E')->where('review_status', 'accepted')->count() && !$m->can_review, 'a member also sees drafts awaiting review, but cannot review them');
        $first = $m->records[0];
        check($first->source !== null && $first->evidence !== null, 'a fact carries its source and the quote behind it');
        $rv = fn (?string $sub, int $id, string $to, ?string $note = null) => $call('POST', "/kb/records/$id/review", $sub, ['status' => $to, 'note' => $note]);
        $ids = DB::table('ndi.kb_records')->where('ceycode', 'E')->where('review_status', 'pending')->whereNotIn('category', ['capital_map', 'pillar_map', 'sdg_map', 'admin_link'])->orderBy('id')->limit(2)->pluck('id');
        check($rv('acc-ds-admin', $ids[0], 'accepted')->status === 403, 'only the national steward reviews scraped facts');
        check($rv($STEWARD, $ids[0], 'rejected')->status === 422, 'a rejection needs a reason');
        check($rv($STEWARD, $ids[0], 'rejected', 'The page is a travel blog.')->status === 200, 'the steward rejects a fact with a reason');
        check(!collect($kb('acc-collector')->json->records)->contains('id', $ids[0]) && collect($kb($STEWARD)->json->records)->contains('id', $ids[0]), 'a rejected fact is hidden from members, kept for the steward');
        check($rv($STEWARD, $ids[1], 'accepted')->status === 200 && collect($kb(null)->json->records)->contains('id', $ids[1]), 'an accepted fact becomes public');
        check($rv($STEWARD, $ids[1], 'rejected', 'Second thoughts')->status === 409, 'a reviewed fact is not reviewed again');
        check(DB::table('ndi.audit_log')->where('table_name', 'kb_records')->whereIn('record_id', $ids->map(fn ($i) => (string) $i))->count() === 2, 'both reviews are in the audit log');

        $capRow = DB::table('ndi.kb_records')->where('ceycode', 'E')->where('category', 'capital_map')->where('review_status', 'pending')->whereRaw("(attrs->'_target'->>'ok')::boolean")->orderBy('id')->first();
        $t = json_decode($capRow->attrs, true)['_target'];
        $promote = fn (string $sub, int $record, array $over = []) => $call('POST', '/mappings', $sub, $over + ['ceycode' => 'E', 'kb_record_id' => $record, 'target_type' => 'capital', 'target_id' => $t['id'], 'relation_type' => $t['relation'], 'relevance' => $t['relevance'], 'rationale' => 'The scraped source shows this capital is affected.']);
        check($promote('acc-collector', $capRow->id)->status === 403, 'a contributor cannot propose mappings, scraped or not');
        $wrong = DB::table('ndi.capitals')->where('id', '<>', $t['id'])->value('id');
        check($promote('acc-ds-analyst', $capRow->id, ['target_id' => $wrong])->status === 422, 'the proposal must name the target the scraper found');
        check($promote('acc-ds-analyst', $capRow->id, ['suggestion_confidence' => 0.99, 'suggestion_method' => 'keyword-v1'])->status === 422, 'the browser cannot set the confidence of a scraped fact');
        $p = $promote('acc-ds-analyst', $capRow->id);
        $mapping = DB::table('ndi.factor_mappings')->find($p->json->id ?? 0);
        check($p->status === 201 && $mapping->status === 'pending' && $mapping->suggested && $mapping->suggestion_method === 'scraper-ceystem-v2' && (float) $mapping->confidence === (float) $capRow->ai_confidence, 'an analyst proposes it: a pending suggestion credited to the scraper with its own confidence');
        check(DB::table('ndi.kb_records')->where('id', $capRow->id)->value('mapping_id') == $mapping->id, 'the fact remembers the mapping it became');
        check($promote('acc-ds-analyst', $capRow->id)->status === 409, 'a fact is proposed only once');
        $twin = DB::table('ndi.kb_records')->where('category', 'capital_map')->where('ceycode', 'E')->where('id', '<>', $capRow->id)->whereNull('mapping_id')
            ->whereRaw("(attrs->'_target'->>'ok')::boolean AND (attrs->'_target'->>'id')::int = ? AND attrs->'_target'->>'relation' = ?", [$t['id'], $t['relation']])->value('id');
        if ($twin) check($promote('acc-ds-analyst', $twin)->status === 409 && DB::table('ndi.kb_records')->where('id', $twin)->value('mapping_id') == $mapping->id, 'a second fact naming the same link joins the existing mapping instead of duplicating it');
        $bad = DB::table('ndi.kb_records')->where('category', 'admin_link')->whereRaw("NOT (attrs->'_target'->>'ok')::boolean")->first();
        check($call('POST', '/mappings', 'acc-ds-analyst', ['ceycode' => $bad->ceycode, 'kb_record_id' => $bad->id, 'target_type' => 'component', 'target_ceycode' => 'LFO00I', 'relation_type' => 'indirect', 'rationale' => 'Trying to promote an unresolved link.'])->status === 422, 'a fact the importer could not resolve cannot become a mapping');
        $rejCap = DB::table('ndi.kb_records')->where('ceycode', 'E')->where('category', 'capital_map')->where('review_status', 'pending')->whereNull('mapping_id')->whereRaw("(attrs->'_target'->>'ok')::boolean")->where('id', '<>', $twin ?? 0)->orderByDesc('id')->first();
        $rt = json_decode($rejCap->attrs, true)['_target'];
        $rv($STEWARD, $rejCap->id, 'rejected', 'Not supported by the source.');
        check($promote('acc-ds-analyst', $rejCap->id, ['target_id' => $rt['id'], 'relation_type' => $rt['relation']])->status === 422, 'a rejected fact cannot be proposed');
        check(collect($kb('acc-collector')->json->records)->firstWhere('id', $capRow->id)->mapping->status === 'pending', 'the knowledge tab shows the mapping the fact became');
    }

    echo "\n# Data Item Detail: one item in one GN, every field sourced and verified (client layout, P §4, P §14, D §7)\n";
    $fish = 'LFO00I';
    $item = fn (?string $sub, string $code = 'LFO00I', ?string $gn = null) => $call('GET', "/items/$code/gn/" . ($gn ?? $gnA), $sub);
    $fieldOf = fn ($d, string $key) => collect($d->sections)->flatMap(fn ($s) => $s->fields)->firstWhere('key', $key);
    $d = $item(null)->json;
    check(count($d->sections) === 12 && collect($d->sections)->sum(fn ($s) => count($s->fields)) === 42, 'the record has the twelve profiles of the client layout, 42 fields');
    check($d->item->industry_code === '0321.02' && $d->item->code === '1.4.4.1.3.2.1.2' && $d->gn->gn_code === $gnA, 'the header carries the classification code, the industry code from the name and the GN');
    $steps = collect($d->item->path);
    check($steps->pluck('code')->all() === ['1.4', '1.4.4', '1.4.4.1', '1.4.4.1.3', '1.4.4.1.3.2', '1.4.4.1.3.2.1'] && $steps->last()->ceycode === 'LMA02I',
        'the field navigation follows the classification code even where the master has no parent link');
    $shared = $steps->firstWhere('code', '1.4.4.1.3.2');
    check($shared->ceycode === 'LAQ002' && $shared->source === 'code' && $shared->shared_by === 2, 'a code shared by two rows resolves to the one with children, and says it was inferred');
    check($fieldOf($d, 'sites.coordinates')->state === 'restricted' && $fieldOf($d, 'economic.cost')->state === 'restricted' && $d->summary->restricted === 3, 'a visitor sees restricted fields as restricted, not as empty');
    check($fieldOf($d, 'activity.definition')->state === 'not_recorded' && $d->summary->review === 'not_started' && $d->summary->verification === 'not_verified', 'nothing recorded reads as "not recorded", never as a value');
    check($call('GET', "/items/ZZZZZZ/gn/$gnA")->status === 404 && $call('GET', "/items/$fish/gn/XX0")->status === 404, 'an unknown item or GN is not found');

    $fact = fn (string $sub, array $b, ?string $gn = null) => $call('POST', "/items/$fish/gn/" . ($gn ?? $gnA) . '/facts', $sub, $b);
    $def = ['field_key' => 'activity.definition', 'value' => 'Breeding marine ornamental fish in tanks for the aquarium trade.', 'method' => 'field_visit'];
    check(in_array($fact('', $def)->status, [401, 403], true) && $fact('acc-collector', $def, $gnB)->status === 403, 'a visitor, or a CDC outside its GN, cannot record');
    check($fact('acc-cdc-verifier', $def)->status === 403, 'a verifier cannot record (separation of duties)');
    $f1 = $fact('acc-collector', $def);
    check($f1->status === 201 && $f1->json->status === 'unverified' && $f1->json->source_id === null, 'a contributor records a value');
    check($fieldOf($item(null)->json, 'activity.definition')->state === 'awaiting_source', 'a value with no source and no file is "awaiting source"');
    $vf = fn (string $sub, int $id, string $to, ?string $c = null) => $call('POST', "/item-facts/$id/verify", $sub, ['status' => $to, 'comment' => $c]);
    check($vf('acc-cdc-verifier', $f1->json->id, 'community_verified')->status === 422, 'it cannot be verified until it names a source or has a file');
    check($fieldOf($item('acc-cdc-verifier')->json, 'activity.definition')->settable === ['rejected'], 'so the verifier is offered only rejection');
    check($fact('acc-collector', $def)->status === 409, 'recording the same answer again is refused, not stored as a new version');
    $field = DB::table('ndi.data_sources')->where('code', 'CEYSTEM-FIELD')->value('id');
    $f2 = $fact('acc-collector', $def + ['source_id' => $field, 'collected_on' => now('Asia/Colombo')->toDateString()]);
    check($f2->status === 201 && $f2->json->supersedes_id === $f1->json->id && DB::table('ndi.item_facts')->where('id', $f1->json->id)->value('is_current') === false, 'adding the source makes a new version; the old one stays as history');
    check($fact('acc-collector', $def + ['source_id' => $field, 'collected_on' => now('Asia/Colombo')->addDay()->toDateString(), 'value' => 'x'])->status === 422, 'a collection date in the future is refused');
    check($vf('acc-collector', $f2->json->id, 'community_verified')->status === 403, 'nobody verifies what they recorded');
    check($vf('acc-cdc-verifier', $f1->json->id, 'community_verified')->status === 409, 'an old version cannot be verified');
    check($vf('acc-cdc-verifier', $f2->json->id, 'officially_verified')->status === 403, 'a CDC can only verify at community level');
    check($vf('acc-cdc-verifier', $f2->json->id, 'community_verified')->status === 200, 'the CDC verifies it at community level');
    check($vf('acc-gn-officer', $f2->json->id, 'officially_verified')->status === 200 && $vf('acc-cdc-verifier', $f2->json->id, 'rejected')->status === 422, 'the GN office raises it to official; a rejection needs a reason');
    $hist = $call('GET', "/items/$fish/gn/$gnA/fields/activity.definition", 'acc-ds-admin')->json;
    check(count($hist->versions) === 2 && collect($hist->versions[0]->log)->pluck('to_status')->all() === ['officially_verified', 'community_verified', 'unverified'], 'the field history lists both versions and every status change');

    check($fact('acc-collector', ['field_key' => 'sites.area', 'value' => 'twelve'])->status === 422 && $fact('acc-collector', ['field_key' => 'sites.area', 'value' => -2])->status === 422, 'a number field takes only a number of zero or more');
    check($fact('acc-collector', ['field_key' => 'sites.area', 'value' => 3, 'missing_reason' => 'no_data'])->status === 422, 'a value and a "no value" reason together are refused');
    check($fact('acc-collector', ['field_key' => 'sites.nope', 'value' => 1])->status === 422, 'an unknown field is refused');
    $area = $fact('acc-collector', ['field_key' => 'sites.area', 'value' => 2.5, 'source_id' => $field]);
    check($area->status === 201 && $area->json->unit === 'ha' && $area->json->value_numeric == 2.5, 'the field\'s unit is stored with the number');
    $na = $fact('acc-collector', ['field_key' => 'sites.water_source', 'missing_reason' => 'not_applicable']);
    check($na->status === 201 && $fieldOf($item(null)->json, 'sites.water_source')->state === 'not_applicable', '"not applicable" is stored as a reason, not a value');
    check($vf('acc-cdc-verifier', $na->json->id, 'community_verified')->status === 200, 'and can be verified without a source');
    check($fact('acc-collector', ['field_key' => 'sites.coordinates', 'latitude' => 6.0, 'longitude' => 80.8])->status === 403, 'a CDC with an internal scope cannot record exact coordinates (restricted)');
    check($fact($STEWARD, ['field_key' => 'sites.coordinates', 'latitude' => 12.0, 'longitude' => 80.8])->status === 422, 'a point outside Sri Lanka is refused');
    $pt = $fact($STEWARD, ['field_key' => 'sites.coordinates', 'latitude' => 5.95, 'longitude' => 80.69, 'source_id' => $field]);
    check($pt->status === 201 && $pt->json->access_level === 'restricted', 'the steward records the site position as restricted');
    check($fieldOf($item(null)->json, 'sites.coordinates')->fact === null && $fieldOf($item('acc-far')->json, 'sites.coordinates')->state === 'restricted', 'the position never reaches the public or another district');
    check($fieldOf($item('acc-ds-admin')->json, 'sites.coordinates')->fact->latitude == 5.95 && DB::table('ndi.audit_log')->where(['table_name' => 'item_facts', 'record_id' => "$fish:$gnA", 'action' => 'view', 'actor_sub' => 'acc-ds-admin'])->exists(), 'the DS office whose scope covers the GN sees it, and that is logged');
    check($call('GET', "/items/$fish/gn/$gnA/fields/sites.coordinates")->status === 403, 'its history is closed to the public too');
    $cost = $fact('acc-collector', ['field_key' => 'economic.cost', 'value' => 450000, 'source_id' => $field]);
    check($cost->status === 201 && $cost->json->access_level === 'internal' && $fieldOf($item('acc-collector')->json, 'economic.cost')->fact->value_numeric == 450000, 'internal economic figures are recorded and shown to the GN\'s own members');

    $queue = collect($call('GET', '/item-facts/queue', 'acc-cdc-verifier')->json->data)->pluck('id');
    check($queue->contains($area->json->id) && $queue->contains($cost->json->id) && !$queue->contains($f2->json->id) && !$queue->contains($pt->json->id), 'the review queue lists what the verifier can check now, not what is done or outside their class');
    check($call('GET', '/item-facts/queue', 'acc-collector')->json->total === 0 && collect($call('GET', '/item-facts/queue', 'acc-far')->json->data)->isEmpty(), 'contributors and other areas get an empty queue');
    $rej = $vf('acc-cdc-verifier', $area->json->id, 'rejected', 'The pond area is larger; re-measure.');
    $s = $item('acc-collector')->json->summary;
    check($rej->status === 200 && $s->review === 'needs_correction' && $s->verification === 'partly_verified' && $s->verified === 2 && $s->rejected === 1, 'the record rolls up: partly verified, one field needs correction');
    check($vf('acc-gn-officer', $area->json->id, 'officially_verified')->status === 422, 'a rejected value is final; it is corrected by recording a new version');

    $chairD = $item(null, $chair);
    check($chairD->status === 200 && $chairD->json->linked->persons === 1 && collect(collect($chairD->json->sections)->firstWhere('key', 'people')->links)->pluck('ceycode')->contains($carpenter),
        'approved component links appear in the matching profile and in the linked-data counts');
    check(collect($chairD->json->sections)->firstWhere('key', 'goods')->own_component === true, 'the profile of the item\'s own component is marked as such');
    check(DB::table('ndi.audit_log')->where('table_name', 'item_facts')->where('record_id', (string) $f2->json->id)->count() === 3, 'every recording and status change of a fact is audited');

    echo "\n# Village Development Plan: from the resource profile to an approved plan (P §6.1, §8, A4.8)\n";
    $pillar = (int) DB::scalar('SELECT id FROM ndi.pillars ORDER BY sort_order LIMIT 1');
    $plan = $call('POST', '/plans', 'acc-collector', ['gn_code' => $gnA, 'title' => 'Acceptance VDP', 'vision' => 'A resilient village by 2031', 'access_level' => 'public']);
    check($plan->status === 201, 'the community prepares a five-year plan for its GN');
    $pid = $plan->json->id;
    check(DB::table('ndi.development_plans')->where('id', $pid)->value('period_end') == 2031, 'the plan covers 2027–2031');
    check($call('PUT', "/plans/$pid/capitals/$capital", 'acc-collector', ['score' => 3, 'gaps' => 'Low skills', 'evidence' => 'Profile 2031'])->status === 200, 'an Eight-Capital assessment is recorded');
    $issue = $call('POST', "/plans/$pid/issues", 'acc-collector', ['kind' => 'problem', 'title' => 'Tank silting', 'capital_id' => $capital, 'priority' => 1]);
    check($issue->status === 200, 'problems and opportunities are recorded with their capital');
    $baseline = fn (?string $sub) => $call('GET', "/plans/$pid/baseline", $sub);
    $finding = fn (string $kind, int $id) => collect($baseline('acc-collector')->json->suggestions)->first(fn ($s) => $s->source_kind === $kind && $s->source_id === $id);
    check($finding('risk', $risk->json->id)->kind === 'problem' && $finding('organization', $co->json->id)->kind === 'opportunity', 'the resource profile proposes problems and opportunities, each naming its record (A4.8 profile → plan)');
    check($baseline(null)->status === 404 && $baseline('acc-far')->status === 404, 'the baseline of a draft plan is closed to the public and to other areas');
    $fromRisk = ['kind' => 'problem', 'title' => 'Elephants in the south fields', 'priority' => 2, 'source_kind' => 'risk', 'source_id' => $risk->json->id];
    check($call('POST', "/plans/$pid/issues", 'acc-collector', $fromRisk)->status === 200 && $call('POST', "/plans/$pid/issues", 'acc-collector', $fromRisk)->status === 409 && $finding('risk', $risk->json->id)->used === true, 'a finding enters the plan once and is then marked as used');
    $farAsset = $call('POST', '/assets', 'acc-far', ['gn_code' => $gnFar, 'name' => 'Far tank', 'latitude' => (float) $far->lat, 'longitude' => (float) $far->lng] + $asset);
    check($farAsset->status === 201 && $call('POST', "/plans/$pid/issues", 'acc-collector', ['source_kind' => 'asset', 'source_id' => $farAsset->json->id] + $fromRisk)->status === 422, 'a record of another GN cannot support this plan');
    check($call('POST', "/plans/$pid/status", 'acc-collector', ['status' => 'community_validated'])->status === 403, 'the plan writer cannot validate it for the community');
    $blocked = $call('POST', "/plans/$pid/status", 'acc-cdc-verifier', ['status' => 'community_validated']);
    check($blocked->status === 422 && array_diff(['council', 'situation', 'participation', 'capitals', 'objectives'], $blocked->json->missing) === [] && !in_array('vision', $blocked->json->missing, true), 'the template names what a plan still lacks; an incomplete one cannot be validated');
    $obj = $call('POST', "/plans/$pid/objectives", 'acc-collector', ['pillar_id' => $pillar, 'issue_id' => $issue->json->id, 'baseline' => '30% irrigated', 'strategic_objective' => 'Restore the tank', 'expected_outcome' => 'Two seasons', 'indicator_id' => $share->json->id, 'target_value' => 60, 'target_year' => 2031, 'capital_ids' => [$capital]]);
    check($obj->status === 200, 'a strategic objective links Pillar, baseline, outcome, capitals, indicator and target');
    $cdc = $call('POST', '/cdcs', 'acc-collector', ['gn_code' => $gnA, 'name' => 'Acceptance CDC', 'established_on' => '2025-10-01', 'status' => 'active']);
    check($cdc->status === 201, 'a CDC is registered against its GN');
    check($call('PUT', "/plans/$pid", 'acc-collector', ['title' => 'Acceptance VDP', 'vision' => 'A resilient village by 2031', 'access_level' => 'public', 'cdc_id' => $cdc->json->id, 'baseline_summary' => 'A farming village with a silted tank.', 'participation_process' => 'Three hamlet meetings.'])->status === 200, 'the council, the situation today and the participation are written down');
    foreach (DB::table('ndi.capitals')->where('active', true)->pluck('id') as $each) $call('PUT', "/plans/$pid/capitals/$each", 'acc-collector', ['score' => 3, 'gaps' => 'Low skills', 'evidence' => 'Profile 2031']);
    $objBody = ['pillar_id' => $pillar, 'strategic_objective' => 'Learn to keep accounts', 'approach' => 'empowerment'];
    $half = $call('POST', "/plans/$pid/objectives", 'acc-collector', $objBody);
    check($call('POST', "/plans/$pid/status", 'acc-cdc-verifier', ['status' => 'community_validated'])->json->missing === ['objectives_complete'], 'an objective needs its outcome, its year and somebody responsible');
    $call('DELETE', "/plan-items/objectives/{$half->json->id}", 'acc-collector');
    DB::table('ndi.plan_objectives')->where('id', $obj->json->id)->update(['responsible_text' => 'Farmer organisation']);
    check($call('POST', "/plans/$pid/status", 'acc-cdc-verifier', ['status' => 'community_validated'])->status === 200, 'the CDC validates the complete plan');
    check($call('POST', "/plans/$pid/issues", 'acc-collector', ['kind' => 'problem', 'title' => 'Children miss school in the flood season', 'priority' => 3, 'poverty_dimension' => 'education', 'affected_households' => 12])->status === 200
        && DB::table('ndi.development_plans')->where('id', $pid)->value('status') === 'draft', 'changing a validated plan sends it back to draft (what is validated is what gets approved)');
    $ready = collect($call('GET', "/plans/$pid", 'acc-collector')->json->readiness)->keyBy('code');
    check($ready['poverty']->met === true && $ready['approaches']->met === false && $ready['approaches']->required === false, 'what would make the plan stronger is shown, but does not hold it up (circular 10.2, 10.3)');
    $call('POST', "/plans/$pid/status", 'acc-cdc-verifier', ['status' => 'community_validated']);
    check($call('POST', "/plans/$pid/status", 'acc-collector', ['status' => 'submitted'])->status === 200, 'the validated plan is submitted');
    check($call('GET', "/plans/$pid")->status === 404, 'the public cannot read an unapproved plan');
    check($call('POST', "/plans/$pid/status", 'acc-collector', ['status' => 'approved'])->status === 403, 'the community cannot approve its own plan');
    check($call('POST', "/plans/$pid/status", 'acc-ds-analyst', ['status' => 'approved'])->status === 403, 'approving is its own permission: an analyst of the same office cannot');
    check($call('POST', "/plans/$pid/status", 'acc-ds-admin', ['status' => 'approved'])->status === 200, 'the DS administrator approves it');
    check($call('GET', "/plans/$pid")->json->plan->approved_by_name === 'acc-ds-admin', 'once approved it is public and names its approver');
    $planReport = fn (string $sub, array $b) => $call('POST', "/plans/$pid/reports", $sub, $b + ['kind' => 'monthly', 'achievements' => 'Tank survey done']);
    $lastMonth = date('Y-m-d', strtotime('first day of last month'));
    check($planReport('acc-collector', ['period_from' => date('Y-m-d')])->status === 422 && $planReport('acc-collector', ['period_from' => $lastMonth])->status === 422, 'progress is reported for finished periods after the approval');
    DB::table('ndi.development_plans')->where('id', $pid)->update(['approved_at' => date('Y-m-d', strtotime('-400 days')), 'first_approved_at' => date('Y-m-d', strtotime('-400 days')), 'status' => 'active', 'period_start' => (int) date('Y') - 2]);
    $dueKinds = fn () => array_column($call('GET', "/plans/$pid")->json->reports_due, 'kind');
    check($dueKinds() === ['monthly', 'quarterly', 'annual'], 'an active plan owes a monthly, a quarterly and an annual report (guideline 10.8)');
    check($planReport('acc-far', ['period_from' => $lastMonth])->status === 403 && $planReport('acc-collector', ['period_from' => $lastMonth])->status === 201 && $planReport('acc-collector', ['period_from' => $lastMonth])->status === 409 && $dueKinds() === ['quarterly', 'annual'], 'the council reports once on each period');
    $rep = $call('GET', "/plans/$pid")->json->reports[0];
    check($rep->period_from === substr($lastMonth, 0, 8) . '01' && count($rep->figures->objectives) === 1 && $rep->figures->objectives[0]->target == 60, 'the report keeps the figures of its day: projects, spending, meetings and each target');
    DB::table('ndi.development_plans')->where('id', $pid)->update(['approved_at' => now(), 'first_approved_at' => now(), 'status' => 'approved', 'period_start' => 2027]);
    check($call('PUT', "/plans/$pid", 'acc-collector', ['title' => 'Changed', 'access_level' => 'public'])->status === 409, 'an approved plan cannot be edited');

    echo "\n# Work breakdown: steps, tasks and the yearly update of a plan (client's workbook CDC_VDP_Process_Activity_Action_Database)\n";
    $items = collect($call('GET', '/work-items', 'acc-collector')->json)->keyBy('work_id');
    check($items->count() === 44 && $items->groupBy('work_type')->map->count()->all() == ['programme' => 1, 'process' => 5, 'activity' => 18, 'action' => 17, 'task' => 3]
        && $items->every(fn ($i) => $i->parent_id === null || $items->has($i->parent_id)) && $items['ACN-010']->parent_id === 'ACT-008' && $items['TSK-002']->source_document === null, 'the 44 steps of the workbook are loaded with their parents, and the suggested ones cite no document');
    check(!DB::table('public.administrations')->whereIn('ceycode', $items->keys())->exists(), 'a Work_ID is not a CEYCODE and enters no Administration table');
    // `$step` reads one step from the tree of a plan.
    $tree = fn (?string $sub) => $call('GET', "/plans/$pid/steps", $sub);
    $step = function (string $workId, ?string $sub = 'acc-collector') use ($tree) {
        $find = function (array $list) use (&$find, $workId) { foreach ($list as $i) { if ($i->work_id === $workId) return $i; if ($hit = $find($i->children)) return $hit; } return null; };
        return $find($tree($sub)->json->processes);
    };
    check(count($tree(null)->json->processes) === 5 && $step('ACN-009')->state === 'recorded' && $step('ACN-009')->of === 8 && $step('ACN-010')->state === 'none' && $step('TSK-002')->state === null, 'each step says what the records show; a step without records of its own is left to its tasks');

    $taskBody = ['gn_code' => $gnA, 'work_id' => 'TSK-002', 'title' => 'Write the membership register', 'plan_id' => $pid, 'start_date' => '2026-01-05', 'due_date' => '2026-02-05', 'budget_lkr' => 5000, 'beneficiaries' => 'Council members', 'output' => 'A signed register'];
    $task = fn (string $sub, array $b = []) => $call('POST', '/tasks', $sub, $b + $taskBody);
    check($task('acc-collector')->json->errors->responsible_name !== null && $task('acc-collector', ['work_id' => 'PRO-02', 'responsible_name' => 'K. Perera'])->json->errors->work_id !== null
        && $task('acc-collector', ['due_date' => '2025-12-31', 'responsible_name' => 'K. Perera'])->status === 422 && $call('POST', '/tasks', 'acc-collector', array_diff_key($taskBody, ['due_date' => 1]) + ['responsible_name' => 'K. Perera'])->status === 422,
        'a task is one step given to somebody, with a date that follows its start');
    check($task('acc-far', ['responsible_name' => 'X'])->status === 403 && $call('POST', '/tasks', null, ['responsible_name' => 'X'] + $taskBody)->status === 403 && $task('acc-collector', ['responsible_name' => 'X', 'evidence_url' => 'javascript:alert(1)'])->status === 422, 'only people who work in the division give out its tasks, and a link is a web address');
    $people = collect($call('GET', "/tasks/people?gn_code=$gnA", 'acc-collector')->json);
    $officer = $people->firstWhere('name', 'acc-gn-officer');
    check($officer && !$people->contains('name', 'acc-far') && !$people->contains('name', 'acc-expired') && !str_contains(json_encode($people), 'keycloak') && $call('GET', "/tasks/people?gn_code=$gnA", 'acc-far')->status === 403, 'a task can be given to people whose organisation works there; their accounts stay on the server');
    $far = DB::table('ndi.org_members')->where('keycloak_sub', 'acc-far')->value('id');
    check($task('acc-collector', ['responsible_member_id' => $far])->status === 422 && $task('acc-collector', ['responsible_member_id' => $officer->id, 'responsible_organization_id' => $cdcOrg])->status === 422, 'not to somebody from elsewhere, nor under another organisation');
    $given = $task('acc-collector', ['responsible_member_id' => $officer->id]);
    $tid = $given->json->id ?? 0;
    $one = $call('GET', "/tasks/$tid", 'acc-gn-officer');
    check($given->status === 201 && $one->json->task->mine === true && $one->json->task->overdue === true && $one->json->task->organization === 'Test ACC_GNO' && !property_exists($one->json->task, 'responsible_sub'), 'the person it was given to finds it, and a late task says so');
    check($call('GET', "/tasks/$tid")->status === 404 && $call('GET', "/tasks/$tid", 'acc-far')->status === 404 && $call('GET', '/tasks')->json->total === 0 && $call('GET', '/tasks?mine=1', 'acc-gn-officer')->json->counts->overdue === 1, 'tasks name people: the public and other areas do not see them');
    check($step('TSK-002')->tasks[0]->id === $tid && $step('TSK-002', null)->tasks === [] && $call('GET', '/tasks?work_id=PRO-02', 'acc-collector')->json->total === 1 && $call('GET', '/tasks?work_id=PRO-03', 'acc-collector')->json->total === 0, 'the plan shows the task at its step, and a process stands for everything below it');
    check($call('GET', '/portal', 'acc-gn-officer')->json->queues->tasks === 1 && $call('GET', '/portal', 'acc-gn-officer')->json->queues->tasks_overdue === 1 && $call('GET', '/portal', 'acc-ds-admin')->json->queues->tasks === 0, 'the portal counts the tasks waiting for a person');
    // A viewer who was given a task can report on it, and on nothing else.
    $viewer = $member($dsOrg, 'acc-viewer', 'viewer');
    $mineId = $task('acc-collector', ['work_id' => 'ACN-006', 'title' => 'Draw the resource map', 'responsible_member_id' => $viewer, 'due_date' => '2099-01-01'])->json->id;
    $move = fn (int $id, string $sub, array $b) => $call('POST', "/tasks/$id/progress", $sub, $b);
    check($move($mineId, 'acc-viewer', ['status' => 'in_progress'])->status === 200 && $move($tid, 'acc-viewer', ['status' => 'in_progress'])->status === 403 && $call('PUT', "/tasks/$mineId", 'acc-viewer', ['responsible_name' => 'Y'] + $taskBody)->status === 403, 'the person reports on their own task and cannot change what was asked');
    check($move($mineId, 'acc-viewer', ['status' => 'on_hold'])->status === 422 && $move($mineId, 'acc-viewer', ['status' => 'completed', 'completed_on' => '2099-01-01'])->status === 422
        && $move($mineId, 'acc-viewer', ['status' => 'completed', 'output' => 'One map', 'evidence_url' => 'https://example.org/map'])->status === 200 && DB::table('ndi.work_tasks')->find($mineId)->completed_on === now('Asia/Colombo')->toDateString(), 'stopping needs a reason, and finishing records the day');
    check($move($mineId, 'acc-viewer', ['status' => 'in_progress'])->status === 200 && DB::table('ndi.work_tasks')->find($mineId)->completed_on === null && $move($mineId, 'acc-collector', ['status' => 'cancelled', 'note' => 'The map exists already'])->status === 200 && $move($mineId, 'acc-viewer', ['status' => 'in_progress'])->status === 403, 'a finished task can be taken up again, a cancelled one only by those who give out work');
    check($call('PUT', "/tasks/$tid", 'acc-collector', ['responsible_name' => 'acc-gn-officer', 'responsible_organization_id' => $gnOffice, 'title' => 'Write the register'] + $taskBody)->status === 200 && $call('GET', "/tasks/$tid", 'acc-gn-officer')->json->task->mine === true
        && $call('PUT', "/tasks/$tid", 'acc-collector', ['responsible_name' => 'A volunteer'] + $taskBody)->status === 200 && $call('GET', '/tasks?mine=1', 'acc-gn-officer')->json->total === 0, 'editing a task keeps its person; naming another takes it away from them');
    $proof = $call('POST', '/evidence', 'acc-collector', ['owner' => 'task', 'owner_id' => $tid], ['file' => Illuminate\Http\UploadedFile::fake()->createWithContent('register.csv', "name\nA")]);
    check($proof->status === 201 && count($call('GET', "/tasks/$tid", 'acc-collector')->json->evidence) === 1 && $call('GET', "/evidence/{$proof->json->id}", 'acc-far')->status === 404 && $call('GET', "/evidence/{$proof->json->id}", 'acc-gn-officer')->status === 200, 'a file can be attached to a task, for those who may read the task');
    check($call('GET', '/tasks/export', 'acc-collector')->status === 403 && str_starts_with((string) $call('GET', '/tasks/export', 'acc-ds-analyst')->raw, 'PK'), 'the register can be saved as an Excel file by those who may export');
    check(DB::table('ndi.audit_log')->where(['table_name' => 'work_tasks', 'record_id' => (string) $tid])->count() >= 3, 'every change of a task is in the audit log');

    // The yearly review and the update of a plan in force.
    $year = (int) date('Y') - 1;
    DB::table('ndi.development_plans')->where('id', $pid)->update(['approved_at' => "$year-01-10", 'first_approved_at' => "$year-01-10", 'status' => 'active', 'period_start' => $year, 'period_end' => $year + 4]);
    $reopen = fn (string $sub, array $b) => $call('POST', "/plans/$pid/status", $sub, ['status' => 'draft'] + $b);
    check($step('ACT-016')->state === 'none' && $step('ACT-016')->of === 1 && !in_array('draft', $call('GET', "/plans/$pid", 'acc-ds-admin')->json->transitions, true) && $reopen('acc-ds-admin', ['note' => 'New targets'])->status === 403, 'a plan in force is not changed before its annual review');
    check($planReport('acc-collector', ['kind' => 'annual', 'period_from' => "$year-06-01"])->json->errors->lessons !== null && $planReport('acc-collector', ['kind' => 'annual', 'period_from' => "$year-06-01", 'missed_targets' => 'None', 'lessons' => 'Start before the rains'])->status === 201 && $step('ACN-017')->state === 'recorded', 'the annual report records achievements, missed targets and lessons');
    check($reopen('acc-collector', ['note' => 'New targets'])->status === 403 && $reopen('acc-ds-admin', [])->status === 422 && $reopen('acc-ds-admin', ['note' => 'The tank needs two more years'])->status === 200, 'then whoever approves plans reopens it, with a reason');
    $body = ['pillar_id' => $pillar, 'strategic_objective' => 'Restore the tank by 2031', 'expected_outcome' => 'Two seasons', 'target_year' => $year + 4, 'responsible_text' => 'Farmer organisation', 'capital_ids' => [$capital]];
    $measured = ['indicator_id' => $share->json->id, 'baseline_value' => 30, 'baseline_year' => $year, 'target_value' => 60];
    $save = fn (array $b) => $call('PUT', "/plans/$pid/objectives/{$obj->json->id}", 'acc-collector', $b + $body);
    check($save(['baseline_value' => 30, 'baseline_year' => $year])->status === 422 && $save($measured + ['yearly_targets' => [['year' => $year + 4, 'target_value' => 50]]])->status === 422
        && $save($measured + ['yearly_targets' => [['year' => $year, 'target_value' => 35], ['year' => $year + 1, 'target_value' => 45]]])->status === 200 && $step('ACN-016')->state === 'recorded' && $step('ACT-015')->state === 'recorded', 'an objective has a measured starting point and a target for each year');
    check($call('POST', "/plans/$pid/issues", 'acc-collector', ['kind' => 'risk', 'title' => 'Drought', 'priority' => 1, 'root_causes' => 'Forest loss upstream', 'affected_groups' => 'Paddy farmers'])->status === 200 && $step('ACN-010')->state === 'partly', 'risks stand beside problems and opportunities, with root causes and the groups affected');
    $public = $call('GET', "/plans/$pid");
    check($public->status === 200 && $public->json->earlier === true && $public->json->plan->status === 'active' && $public->json->objectives[0]->strategic_objective === 'Restore the tank' && !str_contains($public->raw, 'Drought') && !str_contains($public->raw, '_sub"') && $public->json->can_edit === false, 'meanwhile the public reads the version that was approved');
    check($call('GET', "/plans?level=gn&code=$gnA")->json->data[0]->status === 'active' && $call('GET', "/plans?level=gn&code=$gnA", 'acc-collector')->json->data[0]->status === 'draft' && $call('GET', "/plans/$pid/steps")->status === 404, 'and finds it in the list under its approved state');
    foreach ([['acc-cdc-verifier', 'community_validated'], ['acc-collector', 'submitted'], ['acc-ds-admin', 'approved']] as [$sub, $to]) check($call('POST', "/plans/$pid/status", $sub, ['status' => $to])->status === 200, "the update goes the same way again: $to");
    $now = $call('GET', "/plans/$pid")->json;
    check($now->plan->version === 2 && $now->versions[0]->reason === 'The tank needs two more years' && $now->objectives[0]->strategic_objective === 'Restore the tank by 2031' && $call('GET', "/plans/$pid/versions/1")->json->objectives[0]->strategic_objective === 'Restore the tank' && $call('GET', "/plans/$pid/versions/9")->status === 404
        && substr(DB::table('ndi.development_plans')->where('id', $pid)->value('first_approved_at'), 0, 4) === (string) $year && !in_array('draft', $call('GET', "/plans/$pid", 'acc-ds-admin')->json->transitions, true), 'the new version takes its place, the old one can still be read, and the next update waits for the next review');
    DB::table('ndi.development_plans')->where('id', $pid)->update(['period_start' => 2027, 'period_end' => 2031]);
    DB::table('ndi.plan_objectives')->where('id', $obj->json->id)->update(['strategic_objective' => 'Restore the tank', 'target_year' => 2031]);

    echo "\n# Projects: geography, budget without double counting, progress (P §2, U §10, A4.8)\n";
    $projectBody = ['code' => 'ACC-P1', 'title' => 'Tank restoration', 'status' => 'proposed', 'budget' => 1000000, 'currency' => 'LKR', 'start_date' => '2027-01-01', 'end_date' => '2028-12-31',
        'plan_id' => $pid, 'objective_id' => $obj->json->id, 'beneficiaries' => 120, 'factors' => [$deep->ceycode],
        'locations' => [['gn_code' => $gnA, 'coverage_share' => 0.6], ['gn_code' => $gnB, 'coverage_share' => 0.4]],
        'links' => [['target_type' => 'capital', 'target_id' => $capital, 'relation_type' => 'direct'], ['target_type' => 'pillar', 'target_id' => $pillar]],
        'indicators' => [['indicator_id' => $share->json->id, 'period' => '2031', 'baseline' => 35, 'target_value' => 60]],
        'budget_years' => [['year' => 2027, 'amount' => 600000], ['year' => 2028, 'amount' => 400000]]];
    check($call('POST', '/projects', 'acc-collector', $projectBody)->status === 403, 'a GN-level CDC cannot plan a project that also covers the neighbouring GN');
    check($call('POST', '/projects', 'acc-ds-admin', ['locations' => [['gn_code' => $gnA, 'coverage_share' => 0.8], ['gn_code' => $gnB, 'coverage_share' => 0.4]]] + $projectBody)->status === 422, 'coverage shares above 1 are refused, so a budget is never counted twice');
    check($call('POST', '/projects', 'acc-ds-admin', ['status' => 'active'] + $projectBody)->status === 422, 'new projects start as proposed');
    $p1 = $call('POST', '/projects', 'acc-ds-admin', $projectBody);
    check($p1->status === 201, 'the DS office registers a project linked to factors, GNs, Capital, Pillar, indicator and VDP objective');
    $prj = $p1->json->id;
    $project = fn (string $sub) => $call('GET', "/projects/$prj", $sub)->json;
    $topic = DB::selectOne('SELECT parent_ceycode FROM public.administrations WHERE ceycode = ?', [$deep->ceycode])->parent_ceycode;
    foreach (['ACC_TOP' => ['acc-topic', $topic, null], 'ACC_OFF' => ['acc-off-topic', $subject->ceycode, null], 'ACC_GRP' => ['acc-group', null, 'food_security']] as $officeCode => [$officeSub, $factor, $limitGroup]) {
        DB::table('ndi.org_scopes')->insert(['organization_id' => $office = $org($officeCode, 'government_institution'), 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'subject_prefix' => $factor, 'indicator_group' => $limitGroup, 'max_access_level' => 'restricted']);
        $member($office, $officeSub, 'org_admin');
    }
    check($project('acc-topic')->can_edit === true && $project('acc-off-topic')->can_edit === false && $project('acc-group')->can_edit === false, 'an office limited to a subject works on projects linked to that factor or anything below it, and on no others (U §8)');
    check($call('POST', '/projects', 'acc-off-topic', ['code' => 'ACC-P9'] + $projectBody)->status === 403 && $call('POST', '/projects', 'acc-ds-admin', ['code' => 'ACC-P9', 'factors' => []] + $projectBody)->status === 422, 'nor can it start one there; every project names at least one Administration factor (U §10)');
    DB::table('ndi.projects')->where('id', $prj)->update(['access_level' => 'internal']);
    $sees = fn (string $sub) => collect($call('GET', "/projects?level=ds&code={$ds->ds_code}", $sub)->json->data)->contains('id', $prj);
    check($sees('acc-topic') && !$sees('acc-off-topic') && !$sees('acc-group') && $call('GET', "/projects/$prj", 'acc-off-topic')->status === 404, 'the same rule decides which non-public projects it can list and open');
    DB::table('ndi.projects')->where('id', $prj)->update(['access_level' => 'public']);
    $group = $call('GET', '/portal', 'acc-group')->json;
    $food = DB::table('ndi.indicators')->where('profile_section', 'food_security')->pluck('id');
    check(collect($group->indicators)->isNotEmpty() && collect($group->indicators)->pluck('id')->diff($food)->isEmpty() && count($group->scopes[0]->indicator_ids) === $food->count(), 'an office limited to an indicator group sees the indicators of that group (U §8)');
    $mayEnter = collect($call('GET', "/profile?gn_code=$gnA&period=2031", 'acc-group')->json->rows ?? [])->filter(fn ($r) => $r->can_submit);
    check($mayEnter->isNotEmpty() && $mayEnter->every(fn ($r) => $r->indicator->profile_section === 'food_security'), 'and can answer only its questions');
    $scopePath = '/admin/organizations/' . $subjectOrg . '/scopes';
    $scopeBody = ['geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'max_access_level' => 'internal'];
    check($call('POST', $scopePath, $STEWARD, $scopeBody + ['subject_prefix' => 'ZZZZZ9'])->status === 422 && $call('POST', $scopePath, $STEWARD, $scopeBody + ['subject_prefix' => $topic, 'indicator_group' => 'risk'])->status === 422
        && $call('POST', $scopePath, $STEWARD, $scopeBody + ['indicator_group' => 'risk'])->status === 201, 'a scope takes a factor of the master or one indicator group, not both');
    check($call('PUT', "/projects/$prj", 'acc-far', ['locations' => [['gn_code' => $gnFar, 'coverage_share' => 1]], 'code' => 'ACC-P1', 'plan_id' => null, 'objective_id' => null] + $projectBody)->status === 403, 'nobody outside the project\'s area can take it over by moving it into their own GN');
    check($call('POST', "/projects/$prj/expenditures", 'acc-ds-admin', ['spent_on' => date('Y-m-d'), 'amount' => 100, 'description' => 'Survey'])->status === 409, 'no spending is recorded on a proposed project');
    check($call('PUT', "/projects/$prj", 'acc-ds-admin', ['status' => 'approved'] + $projectBody)->status === 200, 'the organisation administrator approves it');
    check($call('PUT', "/projects/$prj", 'acc-ds-admin', ['status' => 'completed'] + $projectBody)->status === 422, 'states follow proposed → approved → active → completed');
    $call('PUT', "/projects/$prj", 'acc-ds-admin', ['status' => 'active'] + $projectBody);
    $call('POST', "/projects/$prj/activities", 'acc-ds-admin', ['title' => 'Desilting', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30', 'status' => 'completed', 'progress_pct' => 100, 'completed_on' => '2026-06-01']);
    $call('POST', "/projects/$prj/funding", 'acc-ds-admin', ['source_type' => 'central_government', 'funder' => 'Praja Shakthi', 'contribution_type' => 'cash', 'amount' => 700000, 'status' => 'committed']);
    $call('POST', "/projects/$prj/expenditures", 'acc-ds-admin', ['spent_on' => date('Y-m-d'), 'amount' => 250000, 'description' => 'Desilting contract']);
    $detail = $call('GET', "/projects/$prj")->json;
    check($detail->progress->spent == 250000 && $detail->progress->execution_pct == 25 && $detail->progress->funding_gap == 300000 && $detail->progress->activities_done === 1, 'budget, spending, funding gap and activity progress are tracked');
    $gnBudget = collect($call('GET', "/projects?level=gn&code=$gnA")->json->data)->firstWhere('id', $prj)->area_budget;
    check($gnBudget == 600000, 'a GN sees only its 60% share of the budget');
    $dsOverview = $call('GET', "/analytics/overview?level=ds&code={$ds->ds_code}&period=2031")->json->kpi;
    check($dsOverview->projects_budget == 1000000 && $dsOverview->projects_active == 1, 'the DS total counts the two-GN project once, at its full budget');
    check(collect($call('GET', "/plans/$pid")->json->investment)->sum('amount') == 1000000, 'the plan\'s five-year investment plan comes from the yearly budget');
    $folio = fn (string $q, ?string $sub = null) => $call('GET', "/projects/portfolio?$q", $sub)->json;
    check($folio("level=gn&code=$gnA")->total->budget == 600000 && $folio("level=gn&code=$gnA")->total->spent == 150000 && $folio("level=ds&code={$ds->ds_code}")->total->budget == 1000000, 'the portfolio adds up money by area without counting a project twice (U §10)');
    $f = $folio("level=ds&code={$ds->ds_code}");
    check($f->by_pillar[0]->projects === 1 && $f->by_capital[0]->budget == 1000000 && collect($f->attention)->firstWhere('id', $prj)->no_recent_report === true, 'and by Pillar and Capital, and names the projects that need attention');
    check($folio("level=ds&code={$ds->ds_code}&pillar_id=" . (int) DB::scalar('SELECT id FROM ndi.pillars WHERE id <> ? LIMIT 1', [$pillar]))->total->projects === 0, 'the portfolio filters by Pillar');

    echo "\n# Progress reports: submitted by the implementer, accepted by someone else (P §6.2)\n";
    $member($dsOrg, 'acc-ds-head', 'org_admin');
    $report = ['period_from' => '2026-01-01', 'period_to' => date('Y-m-d'), 'physical_progress_pct' => 40, 'achievements' => 'Desilting finished'];
    check($call('POST', "/projects/$prj/reports", 'acc-collector', $report)->status === 403, 'only people who run the whole project report on it');
    $r1 = $call('POST', "/projects/$prj/reports", 'acc-ds-admin', $report);
    check($r1->status === 201 && $r1->json->spent_to_date == 250000, 'a progress report covers a period and takes the spending recorded up to its end');
    check($call('POST', "/projects/$prj/reports", 'acc-ds-admin', $report)->status === 409, 'one open report per period');
    $review = fn (string $sub, array $b) => $call('POST', "/project-reports/{$r1->json->id}/review", $sub, $b);
    check($review('acc-ds-admin', ['status' => 'accepted'])->status === 403 && $review('acc-gn-officer', ['status' => 'accepted'])->status === 403, 'neither the reporter nor someone responsible for only part of the project can accept it');
    check($call('GET', "/projects/$prj")->json->reports === [] && $call('GET', "/projects/$prj", 'acc-far')->json->reports === [] && count($call('GET', "/projects/$prj", 'acc-collector')->json->reports) === 1, 'until it is accepted, only people of the area see it');
    check($review('acc-ds-head', ['status' => 'returned'])->status === 422 && $review('acc-ds-head', ['status' => 'accepted'])->json->status === 'accepted' && $review('acc-ds-head', ['status' => 'accepted'])->status === 409, 'a colleague accepts it once; returning it needs a note');
    check($call('GET', "/projects/$prj")->json->reports[0]->physical_progress_pct === 40 && collect($folio("level=ds&code={$ds->ds_code}")->attention)->where('id', $prj)->isEmpty(), 'the accepted report is public and the project no longer lacks a report');
    $audit = $call('POST', '/social-audits', 'acc-collector', ['project_id' => $prj, 'audit_date' => date('Y-m-d'), 'participants' => 40, 'findings' => 'Work matches the plan', 'rating' => 'satisfactory']);
    check($audit->status === 201, 'the community records a social audit of the project');
    check($call('POST', "/social-audits/{$audit->json->id}/close", 'acc-collector', ['note' => 'All done'])->status === 403 && $call('POST', "/social-audits/{$audit->json->id}/close", 'acc-gn-officer', ['note' => 'Follow-up done'])->status === 200, 'only a verifier closes its follow-up');

    echo "\n# CDC governance register (P §6.3)\n";
    check($call('POST', "/cdcs/{$cdc->json->id}/members", 'acc-collector', ['member_name' => 'A. Perera', 'role' => 'Chairperson'])->status === 403, 'member names are personal data: an internal-only scope cannot add them');
    $mem = $call('POST', "/cdcs/{$cdc->json->id}/members", $STEWARD, ['member_name' => 'A. Perera', 'role' => 'Chairperson', 'appointed_on' => '2025-10-01']);
    check($mem->json->role_status === 'proposed', 'an official position starts as proposed until checked against the guideline');
    check($call('PATCH', "/cdc-members/{$mem->json->id}", 'acc-collector', ['role_status' => 'verified'])->status === 403 && $call('PATCH', "/cdc-members/{$mem->json->id}", 'acc-gn-officer', ['role_status' => 'verified'])->json->role_status === 'verified', 'only a verifier confirms it');
    $docs = $call('GET', '/governance-documents')->json;
    check(collect($docs->documents)->pluck('code')->intersect(['PS/DASA/Circular/7/2025', 'PS/DAD/PSS/01/25/G'])->count() === 2 && $docs->can_edit === false && collect($docs->documents)->every(fn ($d) => $d->status === 'proposed'), 'the circulars the proposal names are registered, unverified until the official copy is seen (P §6.2)');
    $doc = ['code' => 'ACC/CDC/1', 'title' => 'CDC guideline', 'doc_type' => 'guideline'];
    check($call('POST', '/governance-documents', 'acc-ds-admin', $doc)->status === 403, 'only the steward maintains official documents');
    $d1 = $call('POST', '/governance-documents', $STEWARD, $doc);
    check($d1->status === 201 && $call('POST', '/governance-documents', $STEWARD, $doc)->status === 422, 'a document is registered once under its number');
    $docPut = fn (array $more) => $call('PUT', "/governance-documents/{$d1->json->id}", $STEWARD, $more + $doc);
    check($docPut(['status' => 'verified'])->status === 422 && $docPut(['amends_id' => $d1->json->id])->status === 422, 'it is not verified without its date and official copy, and cannot amend itself');
    $clause = ['provision_no' => '4.2', 'body' => 'The council elects a chairperson for two years.', 'geo_level' => 'gn', 'responsible' => 'Community Development Council'];
    $c1 = $call('POST', "/governance-documents/{$d1->json->id}/provisions", $STEWARD, $clause);
    $clausePut = fn (array $more) => $call('PUT', "/governance-documents/{$d1->json->id}/provisions/{$c1->json->id}", $STEWARD, $more + $clause);
    $chair = ['code' => 'ACC_CHAIR', 'name_en' => 'Chairperson', 'name_si' => 'සභාපති', 'responsibility' => 'Leads the council.', 'term_months' => 24, 'max_holders' => 1, 'source_document_id' => $d1->json->id, 'source_provision' => '4.2'];
    $cr = $call('POST', '/cdc-roles', $STEWARD, $chair);
    check($cr->status === 201 && $call('POST', '/cdc-roles', 'acc-ds-admin', ['code' => 'X1'] + $chair)->status === 403, 'council positions are a steward-kept list with duties, term and source (P §6.3)');
    check($clausePut(['status' => 'verified'])->status === 422 && $call('PUT', "/cdc-roles/{$cr->json->id}", $STEWARD, ['status' => 'verified'] + $chair)->status === 422, 'neither a provision nor a position is verified before its document');
    check($docPut(['status' => 'verified', 'issued_on' => '2025-07-01', 'uri' => 'https://example.gov.lk/cdc-guideline.pdf'])->status === 200 && $clausePut(['status' => 'verified'])->status === 200 && $call('PUT', "/cdc-roles/{$cr->json->id}", $STEWARD, ['status' => 'verified'] + $chair)->status === 200, 'with the official copy registered, all three are');
    $appoint = fn (array $b) => $call('POST', "/cdcs/{$cdc->json->id}/members", $STEWARD, $b + ['role_id' => $cr->json->id, 'appointed_on' => '2025-10-01']);
    check($appoint(['member_name' => 'B. Fernando', 'person_ref' => '901234567V'])->status === 422 && $appoint(['member_name' => 'B. Fernando', 'person_ref' => '199012345678'])->status === 422, 'a national identity number is refused; the council uses its own register number');
    check($appoint(['member_name' => 'B. Fernando', 'person_ref' => 'CDC-14'])->json->role === 'Chairperson' && $appoint(['member_name' => 'C. Dias'])->status === 409, 'a position takes no more holders than the guideline allows');
    check(collect($call('GET', "/cdcs/{$cdc->json->id}", $STEWARD)->json->members)->firstWhere('person_ref', 'CDC-14')->term_ends_on === '2027-10-01', 'the end of the term follows from the position');
    check(DB::table('ndi.audit_log')->where(['table_name' => 'cdc_members', 'record_id' => "cdc:{$cdc->json->id}", 'action' => 'view'])->exists(), 'looking at the members of a council, personal data, is logged (D §11)');
    $pubCdc = $call('GET', "/cdcs/{$cdc->json->id}")->json;
    check($pubCdc->members_visible === false && $pubCdc->members === [], 'the public sees the CDC but not its members');
    $meet = $call('POST', "/cdcs/{$cdc->json->id}/meetings", 'acc-collector', ['meeting_date' => date('Y-m-d'), 'agenda' => 'Tank', 'decisions' => 'Proceed']);
    check($call('POST', "/cdc-meetings/{$meet->json->id}/decisions", 'acc-collector', ['decision' => 'Collect quotes', 'responsible' => 'Treasurer'])->status === 201, 'meetings and decisions with a responsible party are recorded');
    check($call('POST', "/cdcs/{$cdc->json->id}/subcommittees", $STEWARD, ['name' => 'Water', 'member_ids' => [$mem->json->id]])->status === 201, 'subcommittees with their members are recorded');
    $prop = $call('POST', "/cdcs/{$cdc->json->id}/proposals", 'acc-collector', ['title' => 'Tank restoration']);
    check($call('POST', "/cdc-proposals/{$prop->json->id}/decide", 'acc-gn-officer', ['status' => 'rejected'])->status === 422, 'rejecting a proposal needs a note');
    $call('POST', "/cdc-proposals/{$prop->json->id}/decide", 'acc-gn-officer', ['status' => 'approved']);
    $farProject = DB::table('ndi.projects')->insertGetId(['code' => 'ACC-FAR', 'title' => 'Elsewhere', 'created_by_sub' => 'x']);
    DB::table('ndi.project_locations')->insert(['project_id' => $farProject, 'gn_code' => $gnFar, 'coverage_share' => 1]);
    check($call('POST', "/cdc-proposals/{$prop->json->id}/decide", 'acc-gn-officer', ['status' => 'converted', 'project_id' => $farProject])->status === 422, 'a proposal can only become a project in its own GN');
    check($call('POST', "/cdc-proposals/{$prop->json->id}/decide", 'acc-gn-officer', ['status' => 'converted', 'project_id' => $prj])->status === 200, 'an approved proposal is converted into the VDP project');

    echo "\n# Councils by the guideline PS/DAD/PSS/01/25/G: nomination, quorum, removal, complaints, social audits\n";
    $cid = $cdc->json->id;
    $seat = DB::table('ndi.cdc_roles')->pluck('id', 'code');
    $rules = fn () => collect($call('GET', "/cdcs/$cid", $STEWARD)->json->rules)->keyBy('code');
    check($rules()['members']->state === 'not_met' && $rules()['women']->state === 'unknown' && $rules()['term']->actual === '2028-10-01', 'each rule is met, not met or, where the records do not say, unknown');
    $person = ['member_group' => 'community', 'person_name' => 'D. Silva', 'resident' => true, 'gender' => 'female', 'birth_year' => 2000, 'village' => 'North hamlet', 'represents' => ['very_poor'], 'reason' => 'Runs the savings group'];
    $nominate = fn (?string $sub, array $b = []) => $call('POST', "/cdcs/$cid/nominations", $sub, $b + $person);
    check($nominate(null)->status === 403 && $nominate('acc-citizen', ['resident' => false])->status === 422 && $nominate('acc-citizen', ['represents' => ['academic']])->status === 422, 'a nomination comes from somebody signed in; community representatives live in the division (5.3, 7.4)');
    $n1 = $nominate('acc-citizen');
    check($n1->status === 201 && $nominate('acc-citizen-2')->status === 409, 'a person is nominated once at a time');
    check(count($call('GET', "/cdcs/$cid", 'acc-citizen')->json->nominations) === 1 && $call('GET', "/cdcs/$cid")->json->nominations === [] && $call('GET', "/cdcs/$cid", 'acc-far')->json->nominations === [], 'the sender follows their own nomination; nobody else outside sees it');
    $member($gnOffice, 'acc-cdc-secretary', 'contributor');
    $member($dsOrg, 'acc-dcc', 'verifier');
    $rec = fn (int $id, string $sub, array $b) => $call('POST', "/cdc-nominations/$id/recommend", $sub, $b);
    $dec = fn (int $id, string $sub, array $b) => $call('POST', "/cdc-nominations/$id/decide", $sub, $b + ['appointed_on' => '2025-10-01']);
    check($dec($n1->json->id, 'acc-dcc', ['status' => 'appointed'])->status === 409 && $rec($n1->json->id, 'acc-collector', ['status' => 'recommended'])->status === 404 && $rec($n1->json->id, 'acc-cdc-secretary', ['status' => 'not_recommended'])->status === 422, 'the executive committee recommends first; a refusal says why (7.6)');
    check($rec($n1->json->id, 'acc-cdc-secretary', ['status' => 'recommended'])->status === 200 && $dec($n1->json->id, 'acc-cdc-secretary', ['status' => 'appointed'])->status === 403, 'who recommends does not appoint');
    $seated = $dec($n1->json->id, 'acc-dcc', ['status' => 'appointed', 'letter_on' => '2025-10-03', 'letter_ref' => 'DS/CDC/7']);
    check($seated->status === 200 && DB::table('ndi.cdc_members')->where(['id' => $seated->json->member_id, 'member_name' => 'D. Silva', 'letter_ref' => 'DS/CDC/7', 'gender' => 'female'])->exists() && $dec($n1->json->id, 'acc-dcc', ['status' => 'appointed'])->status === 409, 'the coordinating committee appoints, and the person becomes a member with the letter of appointment (7.7, 7.8)');
    $join = fn (string $role, array $b = []) => $call('POST', "/cdcs/$cid/members", $STEWARD, $b + ['member_name' => "Member $role", 'role_id' => $seat[$role], 'appointed_on' => '2025-10-01']);
    $chairM = $join('CHAIRPERSON')->json; $secM = $join('SECRETARY')->json;
    $com = $join('COMMUNITY_MEMBER', ['resident' => true, 'member_name' => 'E. Kumar'])->json;
    check($join('SECRETARY')->status === 409 && $join('COMMUNITY_MEMBER', ['resident' => false])->status === 409, 'one secretary; no community representative from elsewhere');
    $now = fn () => array_column(App\Services\Ndi\CdcRules::current($cid, date('Y-m-d')), 'id');
    $meeting = fn (string $sub, array $b) => $call('POST', "/cdcs/$cid/meetings", $sub, $b + ['venue_type' => 'community_hall', 'venue' => 'Village hall']);
    $all = fn (string $how, array $but = []) => $but + array_fill_keys($now(), $how);
    check($meeting('acc-collector', ['meeting_date' => date('Y-m-d'), 'attendance' => $all('present')])->status === 403, 'attendance names people, so it needs access to them');
    $noChair = $meeting($STEWARD, ['meeting_date' => date('Y-m-d'), 'attendance' => $all('present', [$chairM->id => 'excused'])]);
    check($noChair->json->quorate === false && $call('POST', "/cdc-meetings/{$noChair->json->id}/decisions", $STEWARD, ['decision' => 'Spend it all'])->status === 409, 'without the chairperson there is no quorum, and without a quorum no decision (17.1)');
    $plannedM = $meeting('acc-collector', ['status' => 'planned', 'meeting_date' => date('Y-m-d', strtotime('+30 days'))]);
    check($plannedM->status === 201 && $rules()['calendar']->state === 'met' && $call('POST', "/cdc-meetings/{$plannedM->json->id}/decisions", $STEWARD, ['decision' => 'Too early'])->status === 409, 'meetings are planned ahead (16.2) and decide only once held');
    $end = fn (int $id, string $sub, string $why) => $call('PATCH', "/cdc-members/$id", $sub, ['ended_on' => date('Y-m-d'), 'end_reason' => $why]);
    check($end($com->id, 'acc-dcc', 'absent')->status === 422 && $end($chairM->id, 'acc-dcc', 'moved_away')->status === 422 && $end($com->id, 'acc-cdc-secretary', 'convicted')->status === 403 && $call('PATCH', "/cdc-members/{$com->id}", $STEWARD, ['ended_on' => date('Y-m-d')])->status === 422, 'a membership ends for a stated reason, checked against the records, by the body entitled to it (18)');
    foreach (['-3 days', '-2 days', '-1 day'] as $when) $held = $meeting($STEWARD, ['meeting_date' => date('Y-m-d', strtotime($when)), 'attendance' => $all('present', [$com->id => 'absent'])]);
    check($held->json->quorate === true && $held->json->members_present === $held->json->members_total - 1, 'a meeting with the chairperson, the secretary and half of the members has a quorum');
    DB::table('ndi.cdc_meetings')->where('id', $noChair->json->id)->update(['meeting_date' => date('Y-m-d', strtotime('-9 days'))]);
    check($rules()['attendance']->actual === 1 && $end($com->id, 'acc-dcc', 'absent')->status === 200 && $rules()['attendance']->state === 'met' && $end($com->id, 'acc-dcc', 'absent')->status === 409, 'three meetings in a row missed without notice end it');
    $complain = fn (string $sub, bool $unnamed) => $call('POST', "/cdcs/$cid/complaints", $sub, ['body' => 'The accounts were never shown.', 'anonymous' => $unnamed]);
    $auditRows = fn () => DB::table('ndi.audit_log')->where('table_name', 'cdc_complaints')->count();
    $logged = $auditRows(); $quiet = $complain('acc-citizen', true);
    $unnamed = DB::table('ndi.cdc_complaints')->where('reference', $quiet->json->reference)->first();
    check($quiet->status === 201 && $unnamed->submitted_by_sub === null && $auditRows() === $logged, 'a complaint without a name leaves no trace of the sender (19.1)');
    $named = DB::table('ndi.cdc_complaints')->where('reference', $complain('acc-citizen', false)->json->reference)->first();
    $handle = fn (int $id, string $sub, array $b) => $call('POST', "/cdc-complaints/$id/handle", $sub, $b);
    $done = ['status' => 'resolved', 'action_taken' => 'Accounts are on the notice board.'];
    check($handle($named->id, 'acc-cdc-secretary', $done)->status === 403 && $handle($named->id, 'acc-dcc', $done)->status === 422 && $handle($named->id, 'acc-dcc', $done + ['reply' => 'They are shown now.'])->status === 200 && $handle($unnamed->id, 'acc-dcc', $done)->status === 200, 'the coordinating committee settles it, and a named person gets an answer (19.3)');
    $secView = collect($call('GET', "/cdcs/$cid", 'acc-cdc-secretary')->json->complaints)->firstWhere('id', $named->id);
    check($secView->body === null && $secView->submitted_by_name === null && $secView->action_taken === $done['action_taken'] && collect($call('GET', "/cdcs/$cid", 'acc-citizen')->json->complaints)->firstWhere('id', $named->id)->reply === 'They are shown now.', 'the council learns only what was done; the sender reads the answer');
    check(collect($call('GET', "/cdcs/$cid")->json->audits_due)->contains('id', $prj), 'a running project without an audit of this stage is named, with its estimate and cost (21)');
    $audit2 = fn (array $b) => $call('POST', '/social-audits', 'acc-collector', $b + ['project_id' => $prj, 'audit_date' => date('Y-m-d'), 'participants' => 30, 'findings' => 'Work goes on', 'rating' => 'satisfactory', 'satisfaction_pct' => 80]);
    check($audit2(['stage' => 'after'])->status === 422 && $audit2(['stage' => 'during'])->status === 201 && !collect($call('GET', "/cdcs/$cid")->json->audits_due)->contains('id', $prj), 'one audit while it runs; the final one waits for completion');

    echo "\n# Ground claimed by two GN divisions: the steward decides, on NDI's own map only (P §11, §19)\n";
    $pairOf = fn (float $from, float $to) => DB::selectOne('SELECT * FROM ndi.boundary_overlaps WHERE share >= ? AND share < ? ORDER BY gn_a LIMIT 1', [$from, $to]);
    $two = $pairOf(0.05, 0.9); $same = collect(DB::table('ndi.boundary_overlaps')->where('share', '>', 0.999)->get())->first(fn ($p) => !app(App\Services\Ndi\GnShapeBuilder::class)->survives($p->gn_b, $p->gn_a));
    $area = fn (string $gn) => (float) DB::scalar('SELECT ST_Area(geom) FROM ndi.gn_shapes WHERE gn_code = ?', [$gn]);
    $settle = fn (string $sub, object $p) => $call('POST', '/boundary-decisions', $sub, ['gn_a' => $p->gn_a, 'gn_b' => $p->gn_b, 'keeps' => $p->gn_a, 'note' => 'Survey plan 12 of 2024']);
    [$areaA, $areaB] = [$area($two->gn_a), $area($two->gn_b)];
    check($settle('acc-ds-admin', $two)->status === 403 && $settle($STEWARD, $same)->status === 422, 'only the steward decides, and never so that a division disappears');
    check($settle($STEWARD, $two)->status === 201 && abs($area($two->gn_a) - $areaA) < 1e-9 && $area($two->gn_b) < $areaB && !DB::table('ndi.boundary_overlaps')->where(['gn_a' => $two->gn_a, 'gn_b' => $two->gn_b])->exists(), 'the other division gives up the shared ground and the overlap is gone');
    check($call('DELETE', "/boundary-decisions/$two->gn_a/$two->gn_b", $STEWARD)->status === 200 && abs($area($two->gn_b) - $areaB) < 1e-9 && DB::table('ndi.boundary_overlaps')->where(['gn_a' => $two->gn_a, 'gn_b' => $two->gn_b])->exists(), 'taking the decision back restores both shapes from the official source');

    echo "\n# Government Portal, data requests and coordination (U §8, P §6.2)\n";
    check($call('GET', '/portal')->status === 403, 'the portal is for members of a registered organisation');
    $portal = $call('GET', '/portal', 'acc-ds-admin')->json;
    check($portal->scopes[0]->geo_code === $ds->ds_code && property_exists($portal->queues, 'observations_awaiting'), 'the portal shows the organisation\'s scope and its work queues');
    check($call('POST', '/requests', 'acc-ds-analyst', ['kind' => 'data', 'from_organization_id' => $dsOrg, 'to_organization_id' => $gnOffice, 'geo_level' => 'gn', 'geo_code' => $gnFar, 'title' => 'Water data', 'description' => 'Please send the latest figures'])->status === 403, 'a request cannot target an area outside the sender\'s scope');
    $r = $call('POST', '/requests', 'acc-ds-analyst', ['kind' => 'data', 'from_organization_id' => $dsOrg, 'to_organization_id' => $gnOffice, 'geo_level' => 'gn', 'geo_code' => $gnA, 'title' => 'Water data', 'description' => 'Please send the latest figures']);
    check($r->status === 201, 'an organisation sends a data request to another');
    check($call('POST', "/requests/{$r->json->id}/respond", 'acc-ds-analyst', ['status' => 'fulfilled', 'response' => 'x'])->status === 403, 'the sender cannot answer its own request');
    check($call('POST', "/requests/{$r->json->id}/respond", 'acc-gn-officer', ['status' => 'declined'])->status === 422 && $call('POST', "/requests/{$r->json->id}/respond", 'acc-gn-officer', ['status' => 'fulfilled', 'response' => 'Sent by email'])->status === 200, 'the receiver answers it, explaining the outcome');
    $body = $call('POST', '/coordination-bodies', 'acc-ds-admin', ['name' => 'DS Praja Shakthi committee', 'body_type' => 'committee', 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'mandate' => 'Coordination']);
    check($body->status === 201 && DB::table('ndi.coordination_bodies')->where('id', $body->json->id)->value('status') === 'proposed', 'a coordination body is recorded as proposed until checked against the circular');
    check($call('PUT', "/coordination-bodies/{$body->json->id}", 'acc-ds-admin', ['name' => 'x', 'body_type' => 'committee', 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'status' => 'verified'])->status === 403, 'only the steward marks it verified');

    echo "\n# SDG outcome monitoring (P §6.4, P §9)\n";
    $goal = (int) DB::scalar('SELECT id FROM ndi.sdg_goals ORDER BY id LIMIT 1');
    $target = DB::table('ndi.sdg_targets')->insertGetId(['goal_id' => $goal, 'code' => "$goal.9", 'description_en' => 'Acceptance target']);
    $sdgInd = $call('POST', '/sdg/indicators', $STEWARD, ['target_id' => $target, 'code' => "$goal.9.1", 'description_en' => 'Share in poverty', 'direction' => 'lower_better', 'unit' => '%']);
    check($sdgInd->status === 200, 'the steward keeps the SDG indicator definition, unit and direction');
    $mon = ['sdg_indicator_id' => $sdgInd->json->id, 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'baseline_value' => 30, 'baseline_year' => 2025, 'baseline_source' => 'HIES', 'target_value' => 40, 'target_year' => 2030];
    check($call('POST', '/sdg/monitoring', 'acc-ds-admin', $mon)->status === 422, 'for a lower-is-better indicator the target must be below the baseline');
    check($call('POST', '/sdg/monitoring', 'acc-ds-admin', ['target_value' => 10, 'current_value' => 20, 'current_period' => '2027', 'current_source' => 'Survey'] + $mon)->status === 201, 'baseline, target, current value, period and source are recorded');
    $row = collect($call('GET', "/sdg/monitoring?level=ds&code={$ds->ds_code}")->json)->firstWhere('sdg_indicator_id', $sdgInd->json->id);
    check($row->progress_pct == 50 && in_array($row->status, ['on_track', 'achieved', 'off_track'], true), 'progress is judged by the indicator\'s direction (30 → 20 towards 10 is 50%), apart from project progress');

    $sdgObs = fn (string $sub, array $b) => $call('POST', "/sdg/monitoring/{$row->id}/observations", $sub, $b + ['source' => 'Survey']);
    check($sdgObs('acc-far', ['period' => '2028', 'value' => 15])->status === 403 && $sdgObs('acc-ds-admin', ['period' => '2024', 'value' => 35])->status === 422, 'values come from the area\'s own office and not from before the baseline');
    $sdgObs('acc-ds-admin', ['period' => '2028', 'value' => 15]);
    $sdgObs('acc-ds-admin', ['period' => '2026', 'value' => 28]);
    $row = collect($call('GET', "/sdg/monitoring?level=ds&code={$ds->ds_code}")->json)->firstWhere('id', $row->id);
    check(collect($row->observations)->pluck('period')->all() === ['2026', '2027', '2028'] && $row->current_value == 15 && $row->current_period === '2028', 'each period keeps its own value; the newest is the current one, also when an older one is added later');
    check(DB::scalar("SELECT count(*) FROM ndi.sdg_indicators WHERE coalesce(calculation_method, '') = ''") <= 1, 'the official SDG indicators carry their methodology page (A4.4)');

    echo "\n# One profile for an area at every level (P §12, U §7)\n";
    $area = fn (string $level, string $code, ?string $sub = null, string $period = '2031') => $call('GET', "/area/$level/$code?period=$period", $sub)->json;
    $chain = DB::selectOne('SELECT ds_code, district_code, province_code FROM ndi.gn_units WHERE gn_code = ?', [$gnA]);
    foreach ([['gn', $gnA, 120], ['ds', $chain->ds_code, 140], ['district', $chain->district_code, 140], ['province', $chain->province_code, 140], ['national', 'LK', 140]] as [$lvl, $cd, $expected]) {
        check(collect($area($lvl, $cd)->figures)->firstWhere('id', $hh)->value == $expected, "the $lvl profile shows the same indicator from the same records ($expected households)");
    }
    $dsArea = $area('ds', $ds->ds_code);
    check(!collect($dsArea->figures)->contains('id', $secret) && $dsArea->withheld >= 1 && collect($area('ds', $ds->ds_code, 'acc-ds-admin')->figures)->contains('id', $secret), 'a restricted figure is only counted as withheld for the public, and shown to the DS office');
    check(collect($dsArea->risks)->firstWhere('hazard_type', 'human_elephant_conflict')->severe >= 1 && collect($dsArea->organizations)->firstWhere('org_type', 'funeral_aid')->members == 140 && $dsArea->plans->approved === 1, 'risks, organisations and approved plans are summed up for the area');
    $clinic = $call('POST', '/assets', $STEWARD, ['name' => 'Acceptance clinic', 'section' => 'physical', 'asset_type' => 'clinic', 'covers' => [$gnB]] + $asset);
    $served = collect($area('ds', $ds->ds_code)->services)->firstWhere('asset_type', 'clinic');
    check($clinic->status === 201 && $served->assets === 1 && $served->divisions === 1 && $served->served === 2 && collect($area('gn', $gnB)->services)->firstWhere('asset_type', 'clinic')->served === 1, 'a clinic in one division that serves two counts for both (A4.7 service coverage)');
    check($call('GET', '/area/ds/NOPE')->status === 404, 'an unknown area is not found');

    echo "\n# The public village page (U §1 Public Village Portal)\n";
    $public = $call('GET', "/village/$gnA");
    check($public->status === 200 && $public->json->period === '2031' && collect($public->json->answers)->contains('indicator_id', $hh) && !str_contains((string) $public->raw, 'ACC_WELFARE') && !str_contains((string) $public->raw, 'K. Silva'), 'a resident reads the village\'s public data without signing in: no restricted answers, no personal names');
    check($call('GET', "/village/$gnA", $STEWARD)->raw === $public->raw, 'an officer sees exactly the same page');
    $ccodeA = DB::table('ndi.gn_units')->where('gn_code', $gnA)->value('ccode');
    $brief = $call('GET', "/village/$ccodeA/summary");
    check($brief->status === 200 && $brief->json->gn_code === $gnA && $brief->json->public_page === true, 'the main site reaches a village of NDI by its own code for it (CCODE)');
    check($brief->json->period === $public->json->period && $brief->json->records >= 1 && $brief->json->verified <= $brief->json->records && $call('GET', "/village/$gnA/summary", $STEWARD)->raw === $brief->raw,
        'the summary speaks of the same period as the public page, counts public records only, and is the same for everyone');
    check($call('GET', '/geo?level=gn&code=' . $gnA, $STEWARD)->json->unit->ccode === $ccodeA, 'a village in NDI knows its page on the main site');
    check($brief->json->ds_en !== '' && $brief->json->area_km2 > 0 && is_numeric($brief->json->outline[0][0][0][0] ?? null), 'the summary says where the village is, how large it is and where its boundary runs');
    check($call('GET', '/village/NO-SUCH/summary')->status === 404, 'an unknown village code is refused');
    $call('PUT', '/admin/settings', $STEWARD, ['public_portal' => false]);
    check($call('GET', "/village/$gnA")->status === 403, 'the steward can switch the public pages off');
    $call('PUT', '/admin/settings', $STEWARD, ['public_portal' => true]);

    echo "\n# The reports of U §11, on screen, in print and in Excel\n";
    $build = fn (string $kind, string $q, ?string $sub = null) => $call('GET', "/reports/build/$kind?period=2031&$q", $sub);
    $table = fn ($r, string $key) => collect($r->json->sections)->firstWhere('key', $key);
    $inDs = "level=ds&code={$ds->ds_code}";
    $rv = $build('village', "id=$gnA");
    check($rv->status === 200 && collect($rv->json->sections)->pluck('key')->all() === ['summary', 'answers', 'resources', 'land', 'organizations', 'risks', 'hazard_land', 'plans', 'projects', 'gaps', 'sources', 'verification'] && count($table($rv, 'resources')->rows) >= 2, 'Village Resource Profile: summary, answers, register, risks, plans, gaps and sources');
    check(count($table($build('village', "id=$gnA&section=natural&status=verified"), 'answers')->rows) < count($table($rv, 'answers')->rows) && !str_contains((string) $rv->raw, 'ACC_WELFARE'), 'it filters by category and verification, and holds nothing the reader may not see');
    $rc = $build('capital', "id=$capital&$inDs");
    check($rc->status === 200 && $table($rc, 'projects')->rows[0][0] === 'ACC-P1' && $table($rc, 'gaps') !== null, 'Capital report: indicators, areas, resources, gaps and projects');
    $rp = $build('pillar', "id=$pillar&$inDs");
    check($table($rp, 'outcomes')->rows[0][2] === 'Restore the tank' && (float) $table($rp, 'distribution')->rows[0][2] > 0, 'Six Pillars report: objectives and outcomes, projects and their share by area');
    $rs = $build('sdg', "id=$goal&$inDs");
    check(collect($table($rs, 'monitoring')->rows)->contains(fn ($r) => $r[1] === "$goal.9.1" && $r[4] == 15) && count($table($rs, 'targets')->rows) > 5, 'SDG report: mapped factors, progress against targets and the official indicators');
    $rf = $build('factor', "id={$deep->ceycode}&$inDs");
    check(collect($table($rf, 'identity')->rows)->contains(fn ($r) => $r[1] === $deep->ceycode) && collect($table($rf, 'indicators')->rows)->contains(fn ($r) => $r[0] === 'ACC_RAIN'), 'Factor report: identity and path as stored, with its indicators');
    $rq = $build('quality', $inDs);
    check(count($table($rq, 'completeness')->rows) > 0 && collect($table($rq, 'missing')->rows)->isNotEmpty(), 'Data quality report: completeness, missing values, out-of-date data and flags');
    $ro = $build('organization', "id=$dsOrg", 'acc-ds-analyst');
    check($ro->status === 200 && count($table($ro, 'work')->rows) > 0 && $build('organization', "id=$dsOrg", 'acc-far')->status === 404 && $build('organization', "id=$dsOrg")->status === 404, 'Organisation report: for its own members, limited to its scope');
    $rd = $build('plan', "id=$pid");
    check(count($table($rd, 'capitals')->rows) === 8 && $table($rd, 'issues')->rows[0][2] === 'Tank silting' && $table($rd, 'investment')->rows[0] === [2027, 600000], 'the Village Development Plan prints as one document');
    $si = $build('capital', "id=$capital&$inDs&lang=si")->json;
    check($si->title === 'ප්‍රාග්ධන වාර්තාව' && $si->subject === 'මානව ප්‍රාග්ධනය', 'reports come in the reader\'s language');
    check(collect($table($rv, 'answers')->rows)->contains(fn ($r) => $r[3] === 'In good order') && str_contains((string) $build('village', "id=$gnA&lang=si")->raw, trim(json_encode('හොඳ තත්ත්වයේ'), '"')), 'a choice is printed in words, not as its stored code');
    check($build('village', "id=$gnA&format=xlsx", 'acc-collector')->status === 403 && str_starts_with((string) $build('village', "id=$gnA&format=xlsx", 'acc-ds-analyst')->raw, 'PK'), 'Excel needs the export permission, as on every other screen');
    $codes = DB::select("SELECT DISTINCT c.conrelid::regclass::text AS source, m[1] AS code FROM pg_constraint c CROSS JOIN LATERAL regexp_matches(pg_get_constraintdef(c.oid), '''([a-z0-9_]+)''::character varying', 'g') m
        WHERE c.connamespace = 'ndi'::regnamespace AND c.contype = 'c' AND cardinality(c.conkey) = 1 AND c.conrelid NOT IN ('ndi.ai_suggestion_runs'::regclass, 'ndi.factor_aliases'::regclass, 'ndi.classification_proposals'::regclass)");
    $labels = App\Services\Ndi\Labels::all();
    $plain = array_flip(array_map(fn ($k) => str_contains($k, '.') ? explode('.', $k)[1] : $k, array_keys($labels)));
    $without = collect($codes)->reject(fn ($c) => isset($plain[$c->code]))->map(fn ($c) => "$c->source: $c->code")->values()->all();
    check($without === [], 'every stored code has a label' . ($without ? ' (missing: ' . implode(', ', $without) . ')' : ''));
    check(collect($labels)->every(fn ($l) => count($l) === 3 && trim($l[0]) !== '' && trim($l[1]) !== '' && trim($l[2]) !== ''), 'in English, Sinhala and Tamil (U §13)');
    check($call('GET', '/config?lang=ta')->json->labels->flood === 'வெள்ளம்', 'and the screens use the same labels');
    check($call('GET', '/config?lang=si')->json->labels->{'area.Colombo'} === 'කොළඹ' && str_contains((string) $build('village', "id=$gnA&lang=si")->raw, trim(json_encode('පුද්ගලයන්'), '"')), 'area names and units follow the language too');

    $spoken = [];
    foreach ([...glob(base_path('app/Http/Controllers/Ndi/*.php')), ...glob(base_path('app/Services/Ndi/*.php'))] as $file) {
        preg_match_all("/(?:'message' => |abort(?:_if|_unless)?\(.*?\d{3}, |withMessages\(\[[^\]]*?=> |refuse\((?:\\\$\w+ \? )?|invalid\([^,]+, |fail\(.*?, '[a-z]+', )('(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\")/", file_get_contents($file), $found);
        foreach ($found[1] as $text) $spoken[] = preg_replace('/\{\$[^}]+\}|\$\w+(?:->\w+|\[[^\]]+\])?/', 'x', stripslashes(substr($text, 1, -1)));
    }
    $silent = array_values(array_unique(array_filter($spoken, fn ($m) => App\Services\Ndi\Labels::message($m, 'si') === $m && App\Services\Ndi\Labels::message("$m.", 'si') === "$m." && !preg_match('/ (is|:) ?$/', $m))));
    check(count($spoken) > 150 && $silent === [], 'every reason the server gives for a refusal exists in the three languages' . ($silent ? ': ' . implode(' / ', $silent) : ''));
    check(App\Services\Ndi\Labels::message('The ended on field must be a date before or equal to today.', 'en') === 'This date cannot be after today.' && App\Services\Ndi\Labels::message('Not in the list.', 'en') === 'Not in the list.', 'English readers get plain words for a refused field');
    check(App\Services\Ndi\Labels::message('The period field must be between 5 and 9.', 'si') === 'අගය 5 සහ 9 අතර විය යුතුය.' && App\Services\Ndi\Labels::message('Something new.', 'ta') === 'Something new.', 'with the numbers in their place; an unknown one stays readable');

    echo "\n# Trends and risk concentrations, decided by a person (P §16)\n";
    $point = fn (string $period, float $value, float $coverage = 100) => (object) ['period' => $period, 'value' => $value, 'coverage' => $coverage, 'verified_share' => null, 'sample_size' => 1];
    $up = App\Services\Ndi\Insights::trend([$point('2027', 10), $point('2028', 12), $point('2029', 15), $point('2030', 19)], 'higher_better');
    check($up['assessment'] === 'improving' && $up['confidence'] == 0.6 && $up['evidence']['per_year'] == 3.0, 'four rising years are a trend, with a confidence that says how few years there are');
    check(App\Services\Ndi\Insights::trend([$point('2027', 10), $point('2028', 12), $point('2029', 15)], 'lower_better')['assessment'] === 'worsening', 'the same rise is bad news for a lower-is-better measure');
    check(App\Services\Ndi\Insights::trend([$point('2027', 10, 10), $point('2028', 20, 45), $point('2029', 30, 90)], 'higher_better') === null, 'a total that grew because more divisions reported is not a trend');
    check(App\Services\Ndi\Insights::trend([$point('2027', 10), $point('2028', 30), $point('2029', 12), $point('2030', 11)], 'higher_better') === null && App\Services\Ndi\Insights::trend([$point('2030', 10), $point('2031', 12)], 'higher_better') === null, 'neither is a jumble, nor two points');
    $income = $ind(['code' => 'ACC_INCOME', 'value_type' => 'number', 'aggregation' => 'mean', 'unit' => 'LKR', 'direction' => 'higher_better']);
    foreach (['2027' => 100, '2028' => 110, '2029' => 125, '2030' => 140, '2031' => 150] as $year => $value) $obs('acc-collector', ['indicator_id' => $income, 'gn_code' => $gnA, 'value' => $value, 'period' => (string) $year]);
    $call('POST', '/risks', $STEWARD, ['gn_code' => $gnB, 'period' => '2031', 'hazard_type' => 'human_elephant_conflict', 'severity' => 'critical', 'likelihood' => 'likely', 'action_status' => 'none', 'access_level' => 'public']);
    $checked = $call('GET', '/signals', $STEWARD)->json->checked_at ?? null;
    check($call('POST', '/insights/scan', 'acc-ds-admin')->status === 403 && $call('POST', '/insights/scan', $STEWARD)->json->trends >= 2, 'the steward starts a scan; it also runs every night');
    $findings = fn (?string $sub, string $q = '') => collect($call('GET', "/insights?$q", $sub)->json->data ?? []);
    $trend = $findings('acc-collector', "kind=trend&level=gn&code=$gnA")->firstWhere('indicator_id', $income);
    check($trend->assessment === 'improving' && count($trend->evidence->series) === 5 && $trend->can_review === false, 'a finding shows the figures behind it');
    check($findings(null)->isEmpty(), 'the public does not see findings nobody has checked');
    $hazard = $findings('acc-ds-admin', 'kind=risk')->firstWhere('geo_code', $ds->ds_code);
    check($hazard->hazard_type === 'human_elephant_conflict' && $hazard->assessment === 'elevated' && $hazard->evidence->divisions === 2 && $findings('acc-far', 'kind=risk')->where('geo_code', $ds->ds_code)->isEmpty(), 'the same high risk in two divisions is reported to the DS office, not to other districts');
    $decide = fn (string $sub, int $id, array $b) => $call('POST', "/insights/$id/review", $sub, $b);
    $member($dsOrg, 'acc-ds-verifier', 'verifier');
    check($decide('acc-collector', $trend->id, ['status' => 'confirmed', 'note' => 'ok so'])->status === 403 && $decide('acc-gn-officer', $trend->id, ['status' => 'confirmed'])->status === 422, 'only a verifier decides, with a reason');
    check($decide('acc-gn-officer', $hazard->id, ['status' => 'confirmed', 'note' => 'Seen here'])->status === 404 && $decide('acc-ds-verifier', $hazard->id, ['status' => 'dismissed', 'note' => 'Same herd, counted twice'])->status === 200, 'a finding about a whole DS division is not decided by one GN office');
    check($decide('acc-gn-officer', $trend->id, ['status' => 'confirmed', 'note' => 'Matches our survey'])->status === 200 && $findings(null)->contains('id', $trend->id), 'once confirmed, a trend in public data is public');
    $obs('acc-collector', ['indicator_id' => $income, 'gn_code' => $gnA, 'value' => 20, 'period' => '2031']);
    $obs('acc-collector', ['indicator_id' => $income, 'gn_code' => $gnA, 'value' => 300, 'period' => '2030']);
    $obs('acc-collector', ['indicator_id' => $income, 'gn_code' => $gnA, 'value' => 10, 'period' => '2029']);
    $call('POST', '/insights/scan', $STEWARD);
    check(($call('GET', '/signals', $STEWARD)->json->checked_at ?? '') > (string) $checked, 'the page says when the system last looked, also after a scan by hand');
    $signals = $call('GET', "/signals?level=ds&code={$ds->ds_code}", 'acc-ds-admin');
    check($signals->status === 200 && count($signals->json->periods) >= 3 && $signals->json->peer_level === 'gn' && isset($signals->json->changes, $signals->json->standouts, $signals->json->risks->hazards), 'signals name what stands out, what changed and the hazards of an area');
    check($call('GET', '/signals?level=ds&code=NOWHERE', 'acc-ds-admin')->status === 404, 'signals of an unknown area are refused');
    check($findings('acc-ds-admin', "kind=trend&level=ds&code={$ds->ds_code}")->where('indicator_id', $income)->isEmpty() && DB::table('ndi.insights')->where('id', $trend->id)->value('status') === 'confirmed', 'corrected data withdraws an open finding; a decision stays on record');

    echo "\n# Answers from a spreadsheet: same rules as the form, whole file or nothing (P §14, D §7)\n";
    $csv = fn (array $lines) => Illuminate\Http\UploadedFile::fake()->createWithContent('answers.csv', "\xEF\xBB\xBF" . implode("\n", ['Indicator code,GN code,Period,Value,Missing reason,Collected on', ...$lines]));
    $upload = fn (string $sub, $file, array $more = []) => $call('POST', '/imports', $sub, $more + ['source_id' => $field ?? DB::table('ndi.data_sources')->value('id'), 'method' => 'survey'], ['file' => $file]);
    $rows = ["ACC_RAIN,$gnA,2032,61,,2026-12-01", "ACC_COND,$gnA,2032,In Good Order,,", "ACC_BOATS,$gnA,2032,,not_applicable,", "ACC_HH,$gnA,2031,120,,", "ACC_HH_WATER,$gnA,2032,,,"];
    $checked = $upload('acc-collector', $csv($rows), ['check_only' => '1']);
    check($checked->status === 200 && $checked->json->ready === 3 && $checked->json->unchanged === 1 && $checked->json->blank === 1 && $checked->json->saved === false && !DB::table('ndi.observations')->where('period', '2032')->exists(), 'a check run says what would change and saves nothing');
    $bad = $upload('acc-collector', $csv([$rows[0], "ACC_RAIN,$gnA,2032,61,,", "ACC_RAIN,$gnB,2032,5,,", "ACC_COND,$gnA,2032,excellent,,", "NOPE,$gnA,2032,1,,", "ACC_BOATS,$gnA,32,1,,"]));
    check($bad->status === 422 && $bad->json->error_count === 5 && collect($bad->json->errors)->pluck('row')->all() === [3, 4, 5, 6, 7] && !DB::table('ndi.observations')->where('period', '2032')->exists(), 'a duplicate, a foreign division, a wrong answer, an unknown question and a bad period are each named by row, and nothing is saved');
    $done = $upload('acc-collector', $csv($rows));
    $imported = DB::table('ndi.observations')->where(['indicator_id' => $rain, 'gn_code' => $gnA, 'period' => '2032'])->first();
    check($done->status === 201 && $imported->source_table === 'import_batches' && $imported->source_key === "{$done->json->batch_id}:2" && $imported->status === 'unverified' && $imported->collected_by_sub === 'acc-collector', 'imported answers keep their file and row and still have to be verified');
    check(DB::table('ndi.indicator_results')->where(['indicator_id' => $rain, 'geo_level' => 'ds', 'geo_code' => $ds->ds_code, 'period' => '2032'])->value('value_numeric') == 61, 'and the DS figures follow at once');
    $again = $upload('acc-collector', $csv($rows));
    check($again->status === 200 && $again->json->unchanged === 4 && $again->json->saved === false, 'importing the same file again changes nothing');
    $sheet = new App\Support\SimpleXlsxWriter('Answers');
    $sheet->header(['indicator_code', 'gn_code', 'period', 'value']);
    $sheet->row(['ACC_RAIN', $gnA, '2033', 44.5]);
    $xlsxFile = $sheet->finish();
    $fromXlsx = $upload('acc-collector', new Illuminate\Http\UploadedFile($xlsxFile, 'answers.xlsx', null, null, true));
    check($fromXlsx->status === 201 && DB::table('ndi.observations')->where(['indicator_id' => $rain, 'period' => '2033'])->value('value_numeric') == 44.5, 'an Excel file works the same way');
    @unlink($xlsxFile);
    check($upload('acc-cdc-verifier', $csv($rows))->status === 403 && $call('GET', '/imports', 'acc-far')->json->total === 0 && $call('GET', '/imports', 'acc-collector')->json->total === 2, 'only people who may submit import, and each sees their own files');
    check(str_starts_with((string) $call('GET', "/imports/template?level=gn&code=$gnA&period=2032&section=natural", 'acc-collector')->raw, 'PK') && $call('GET', "/imports/template?level=gn&code=$gnB&period=2032&section=natural", 'acc-collector')->status === 403, 'the template lists only what the person may answer');

    echo "\n# Items missing from the master are proposed here and added there (P §4 Process, Time, Management)\n";
    $propose = fn (string $sub, array $b) => $call('POST', '/classification-proposals', $sub, $b + ['section' => 'Process', 'rationale' => 'The proposal names this as a Process.']);
    check($propose('acc-collector', ['name_en' => 'Cultivation'])->status === 403, 'a contributor cannot propose classification items');
    $cult = $propose('acc-ds-analyst', ['name_en' => 'Cultivation', 'name_si' => 'වගා කිරීම']);
    check($cult->status === 201 && $cult->json->cey_level === 1 && $cult->json->status === 'pending' && $propose('acc-ds-analyst', ['name_en' => ' cultivation '])->status === 409, 'an analyst proposes a Process heading once');
    $harvest = $propose('acc-ds-analyst', ['name_en' => 'Harvesting', 'parent_proposal_id' => $cult->json->id]);
    check($harvest->json->cey_level === 2 && $propose('acc-ds-analyst', ['name_en' => 'Season', 'section' => 'Time', 'parent_proposal_id' => $cult->json->id])->status === 422, 'sub-items take the next level and stay inside their component');
    $goods = DB::selectOne("SELECT name_en FROM public.administrations WHERE section = 'Goods' AND cey_level = 1 AND ceycode IS NOT NULL AND parent_ceycode IS NULL ORDER BY excel_row LIMIT 1");
    check($propose('acc-ds-analyst', ['name_en' => $goods->name_en, 'section' => 'Goods'])->status === 409, 'what the master already has is not proposed again');
    $judge = fn (string $sub, int $id, array $b) => $call('POST', "/classification-proposals/$id/review", $sub, $b);
    check($judge('acc-ds-admin', $cult->json->id, ['status' => 'approved'])->status === 403 && $judge($STEWARD, $harvest->json->id, ['status' => 'approved'])->status === 409 && $judge($STEWARD, $cult->json->id, ['status' => 'rejected'])->status === 422, 'the steward decides, parents first, rejections with a reason');
    $judge($STEWARD, $cult->json->id, ['status' => 'approved']); $judge($STEWARD, $harvest->json->id, ['status' => 'approved']);
    $x = $call('GET', '/classification-proposals/export', $STEWARD);
    $file = tempnam(sys_get_temp_dir(), 'x'); file_put_contents($file, $x->raw);
    $sheetRows = iterator_to_array((new App\Support\SimpleXlsxReader($file))->rows('Administration'), false); unlink($file);
    check(count(array_keys($sheetRows[0])) === 35 && $sheetRows[0]['Name (English)'] === 'Cultivation' && $sheetRows[0]['CEYCODE'] === null && $sheetRows[1]['Level'] === 'Level 2' && str_contains($sheetRows[1]['Validation notes'], "#{$cult->json->id}"), 'approved items leave in the master\'s own layout, without invented codes');
    check($call('POST', "/classification-proposals/{$cult->json->id}/added", $STEWARD, ['ceycode' => $chair])->status === 422, 'a proposal is closed only with a code the master really gave that component');

    echo "\n# Reports, exports and the audit trail (U §11, U §16, P §14, P §18, P §20)\n";
    $int = $call('GET', '/reports/integrity')->json;
    check(count($int->components) === 9 && collect($int->components)->where('present', false)->pluck('component')->sort()->values()->all() === ['Management', 'Process', 'Time'], 'the integrity report checks all nine components and names the missing ones');
    $vr = $call('GET', "/reports/village?gn_code=$gnA&period=2031")->json;
    check(collect($vr->answers)->contains('indicator_id', $req) && collect($vr->assets)->contains('id', $a1->json->id) && property_exists($vr, 'appendix') && collect($vr->plans)->contains('id', $pid), 'the village report has answers, resources, plans and a source/verification appendix');
    check(!collect($vr->answers)->contains('indicator_id', $secret), 'the public village report leaves out restricted answers');
    check($call('GET', '/exports/observations', 'acc-collector')->status === 403, 'exports need the export permission');
    $x = $call('GET', '/exports/observations?period=2031', 'acc-ds-analyst');
    check($x->status === 200 && str_starts_with($x->raw, 'PK'), 'an analyst downloads an Excel export');
    $zip = tempnam(sys_get_temp_dir(), 'x'); file_put_contents($zip, $x->raw); $z = new ZipArchive(); $z->open($zip); $sheet = $z->getFromName('xl/worksheets/sheet1.xml'); $z->close(); unlink($zip);
    check(str_contains($sheet, $gnA) && !str_contains($sheet, $gnFar), 'the export repeats the screen\'s scope: only the analyst\'s DS');
    check(DB::table('ndi.audit_log')->where(['table_name' => 'exports', 'actor_sub' => 'acc-ds-analyst'])->exists(), 'every export is logged');
    $kp = $call('GET', '/reports/kpis')->json;
    check(property_exists($kp->coverage, 'gn_with_data_pct') && count($kp->system->jobs) === 5, 'the success measures cover every category the proposal lists (P §20)');
    DB::table('ndi.request_metrics')->delete(); DB::table('ndi.job_runs')->delete();
    $none = App\Services\Ndi\SystemHealth::summary();
    check($none['avg_ms'] === null && $none['availability_pct'] === null && $none['error_pct'] === null && $none['jobs'][0]['overdue'] === true, 'what was not measured stays empty, never 0, and a backup that never ran is overdue');
    DB::table('ndi.request_metrics')->insert(['hour' => now()->startOfHour(), 'requests' => 100, 'errors' => 1, 'total_ms' => 12000, 'buckets' => '{60,20,10,6,2,1,1,0}']);
    foreach (range(0, 11) as $slot) if ($slot !== 4) DB::table('ndi.job_runs')->insert(['job' => 'health', 'status' => 'ok', 'started_at' => now()->subMinutes(62 - 5 * $slot), 'finished_at' => now()]);
    DB::table('ndi.job_runs')->insert(['job' => 'backup', 'status' => 'ok', 'started_at' => now()->subHours(2), 'finished_at' => now()->subHours(2)]);
    $sys = App\Services\Ndi\SystemHealth::summary();
    check($sys['avg_ms'] === 120 && $sys['p95_ms'] === 500 && $sys['error_pct'] === 1.0 && $sys['availability_pct'] === 91.67 && $sys['jobs'][0]['overdue'] === false, 'response time, errors and availability are calculated; a check that never ran counts as down');
    check($call('GET', '/health')->json->ok === true && $call('GET', '/admin/system', 'acc-ds-admin')->status === 403 && count(($sysPage = $call('GET', '/admin/system', $STEWARD)->json)->recent) === 1 && $sysPage->days === 30 && count($sysPage->by_day) >= 1, 'monitors can ask whether the site works; job details are for the steward');
    check($call('GET', '/admin/audit', 'acc-ds-admin')->status === 403 && $call('GET', '/admin/audit?table=factor_mappings', $STEWARD)->json->total >= 3, 'the audit log records who changed what (steward only)');

    echo "\n# Map and geography (U §7, P §12, D §1 PostGIS)\n";
    $shapes = $call('GET', "/map/shapes?level=ds&code={$ds->ds_code}");
    check($shapes->status === 200 && $shapes->json->type === 'FeatureCollection' && collect($shapes->json->features)->pluck('properties.gn')->contains($gnA), 'GN boundaries for a DS come back as GeoJSON');
    $qr = $call('GET', '/reports/quality')->json->geography;
    check(property_exists($qr, 'overlaps') && $qr->gn_units > 13000 && (float) ($qr->overlap_list[0]->share ?? 1) >= 0.05, 'the quality report names GN boundaries that cover the same ground (P §11, §19)');
    check($call('GET', "/map/locate?lat={$c->lat}&lng={$c->lng}")->json->gn_code === $gnA, 'a point is located in its GN');
    $pts = collect($call('GET', "/map/points?layer=assets&level=gn&code=$gnA")->json->points)->firstWhere('id', $a1->json->id);
    check($pts && !empty($pts->approximate), 'public map points are approximate');
    $layer = fn (string $q, ?string $sub = null) => collect($call('GET', "/map/points?level=gn&code=$gnA&$q", $sub)->json->points)->pluck('id');
    $natural = (int) DB::scalar("SELECT id FROM ndi.capitals WHERE code = 'NATURAL'");
    $physical = (int) DB::scalar("SELECT id FROM ndi.capitals WHERE code = 'PHYSICAL'");
    check($layer("layer=assets&capital_id=$natural")->contains($a1->json->id) && !$layer("layer=assets&capital_id=$physical")->contains($a1->json->id), 'map layers filter by Capital');
    check($layer('layer=assets&verified=1')->contains($a1->json->id) && $layer("layer=projects&project_id=$prj")->all() === [$prj] && $layer("layer=projects&pillar_id=$pillar")->contains($prj) && $layer('layer=projects&ceycode=ZZZ')->isEmpty() && $layer("layer=projects&goal=$goal")->isEmpty(), 'and by verification, project, Pillar, factor and SDG goal (U §7)');
    $geo = $call('GET', "/geo?level=gn&code=$gnA")->json;
    check(collect($geo->breadcrumb)->pluck('level')->all() === ['national', 'province', 'district', 'ds'], 'every GN sits in the GN → DS → district → province → national chain');

    echo "\n# Evidence: encrypted, checksummed, scoped (D §5, D §11, U §6)\n";
    if (App\Services\Ndi\EvidenceVault::configured()) {
        $file = Illuminate\Http\UploadedFile::fake()->createWithContent('photo.csv', "acc,1\n");
        $attach = fn (string $sub, string $owner, int $id, array $more = [], ?string $text = null) => $call('POST', '/evidence', $sub, ['owner' => $owner, 'owner_id' => $id] + $more,
            $text === null ? [] : ['file' => Illuminate\Http\UploadedFile::fake()->createWithContent('scan.csv', $text)]);
        $ev = $call('POST', '/evidence', 'acc-collector', ['owner' => 'observation', 'owner_id' => $o1->json->id, 'title' => 'Survey form', 'evidence_type' => 'survey_form', 'document_date' => '2026-01-05'], ['file' => $file]);
        check($ev->status === 201 && strlen($ev->json->sha256) === 64 && $ev->json->title === 'Survey form' && !property_exists($ev->json, 'storage_path'), 'evidence is attached with its checksum, title, type and date');
        $path = DB::table('ndi.evidence')->where('id', $ev->json->id)->value('storage_path');
        check(!str_contains(Storage::disk('local')->get($path), 'acc,1'), 'and stored encrypted');
        check($call('GET', "/evidence/{$ev->json->id}", 'acc-ds-admin')->raw === "acc,1\n", 'an authorised user downloads the original file');
        check($ev->json->access_level === 'internal' && $call('GET', "/evidence/{$ev->json->id}", 'acc-far')->status === 404 && $call('GET', "/evidence/{$ev->json->id}")->status === 404, 'a file starts as internal: outside its scope, and for the public, it is not found');
        check($attach('acc-collector', 'observation', $o1->json->id, ['evidence_id' => $ev->json->id])->status === 409, 'the same file is not attached twice to one record');
        $again = $attach('acc-collector', 'asset', $a1->json->id, [], "acc,1\n");
        check($again->status === 201 && $again->json->id === $ev->json->id && DB::table('ndi.evidence_links')->where('evidence_id', $ev->json->id)->count() === 2, 'one scan supports several records: the same file is stored once and linked twice (D §6 many-to-many)');
        $lib = collect($call('GET', "/evidence?gn_code=$gnA", 'acc-ds-admin')->json->data)->firstWhere('id', $ev->json->id);
        check($lib && $lib->used_by === 2 && collect($call('GET', "/evidence?gn_code=$gnA", 'acc-far')->json->data)->isEmpty(), 'the files held for a GN are listed inside scope, with how many records use each');
        check($call('POST', "/evidence/{$ev->json->id}/verify", 'acc-collector')->status === 403 && $call('POST', "/evidence/{$ev->json->id}/verify", 'acc-cdc-verifier')->json->verified_at !== null, 'a file is verified by someone other than the person who uploaded it');
        $riskEv = $attach('acc-collector', 'risk', $risk->json->id, ['evidence_id' => $ev->json->id, 'relation_type' => 'contradicts']);
        check($riskEv->status === 201 && $call('GET', "/register/risk/{$risk->json->id}", 'acc-collector')->json->evidence[0]->relation_type === 'contradicts', 'evidence can also contradict a record, and says so');
        check($attach('acc-far', 'asset', $a1->json->id, [], "x\n")->status === 403 && $attach('acc-collector', 'asset', $a1->json->id, ['access_level' => 'confidential'], "y\n")->status === 422, 'nobody adds evidence outside their area or above their own data class');
        $gov = $attach($STEWARD, 'governance_document', (int) DB::scalar('SELECT id FROM ndi.governance_documents ORDER BY id LIMIT 1'), ['access_level' => 'public'], "circular\n");
        check($gov->status === 201 && $gov->json->gn_code === null && $call('GET', "/evidence/{$gov->json->id}")->raw === "circular\n", 'the official copy of a circular belongs to no single GN and can be published');

        // The catalogue can demand evidence before an answer is verified officially.
        $proof = $ind(['code' => 'ACC_PROOF', 'value_type' => 'number', 'aggregation' => 'sum', 'evidence_required' => true]);
        $po = $obs('acc-collector', ['indicator_id' => $proof, 'gn_code' => $gnA, 'value' => 4]);
        check($v('acc-gn-officer', $po->json->id, 'officially_verified')->status === 422, 'an indicator flagged "evidence required" cannot be officially verified without a file');
        $attach('acc-collector', 'observation', $po->json->id, ['evidence_id' => $ev->json->id]);
        check($v('acc-gn-officer', $po->json->id, 'officially_verified')->status === 200, 'with a file attached it can');
        $paths = DB::table('ndi.evidence')->whereIn('id', [$ev->json->id, $gov->json->id])->pluck('storage_path')->all();
        $kn = $fact('acc-collector', ['field_key' => 'knowledge.traditional', 'value' => 'Local divers know the reef species by season.']);
        $upload = fn (int $id) => $attach('acc-collector', 'item_fact', $id, [], "fish,1\n");
        $fe = $upload($kn->json->id);
        $paths[] = DB::table('ndi.evidence')->where('id', $fe->json->id)->value('storage_path');
        check($fe->status === 201 && $fieldOf($item(null)->json, 'knowledge.traditional')->state === 'unverified', 'a file on a fact makes it checkable: "awaiting source" becomes "no verified record yet"');
        check($call('GET', "/evidence/{$fe->json->id}", 'acc-ds-admin')->raw === "fish,1\n" && $call('GET', "/evidence/{$fe->json->id}", 'acc-far')->status === 404, 'fact evidence downloads inside scope only');
        check($upload($f1->json->id)->status === 409, 'evidence goes on the current version only');
        Storage::disk('local')->delete($paths);
    } else {
        echo "skip - evidence: NDI_DATA_KEY is not set\n";
    }

    echo "\n# Drawn areas: size measured, shared ground counted once, outlines kept private (P §11, P §12, P App.4, U §7)\n";
    $centre = DB::selectOne('SELECT ST_X(p) AS x, ST_Y(p) AS y FROM (SELECT ST_PointOnSurface(geom) AS p FROM ndi.gn_shapes WHERE gn_code = ?) q', [$gnA]);
    $square = function (float $dx, float $half = 0.0004) use ($centre) {
        [$x, $y] = [$centre->x + $dx, (float) $centre->y];
        return ['type' => 'Polygon', 'coordinates' => [[[$x - $half, $y - $half], [$x + $half, $y - $half], [$x + $half, $y + $half], [$x - $half, $y + $half]]]]; // left open: the server closes it
    };
    $landBody = fn (string $name, array $extra) => $extra + ['gn_code' => $gnA, 'section' => 'natural', 'asset_type' => 'acc_field', 'name' => $name, 'condition' => 'good', 'ownership' => 'private', 'operating_status' => 'operational', 'access_level' => 'public'];
    $l1 = $call('POST', '/assets', 'acc-collector', $landBody('Field one', ['area' => $square(0)]));
    $rec = $call('GET', "/register/asset/{$l1->json->id}", 'acc-collector')->json;
    check($l1->status === 201 && $rec->record->area->type === 'MultiPolygon' && abs((float) $rec->record->area_ha - 0.78) < 0.03, 'a drawn field is stored closed and its hectares are measured from the outline');
    check(abs($rec->record->latitude - $centre->y) < 0.0005 && abs($rec->record->longitude - $centre->x) < 0.0005, 'its position follows from the outline');
    $l2 = $call('POST', '/assets', 'acc-collector', $landBody('Field two', ['area' => $square(0.0004)]));
    check($l2->status === 201 && count($l2->json->overlaps) === 1 && $l2->json->overlaps[0]->id === $l1->json->id, 'a second field on the same ground is saved, and the overlap is named at once');
    $land = fn (string $lvl, string $cd, ?string $sub = null) => collect($call('GET', "/map/land?level=$lvl&code=$cd", $sub)->json->land)->firstWhere('kind', 'acc_field');
    $t = $land('gn', $gnA);
    check($t->records === 2 && abs($t->ha - 1.5 * (float) $rec->record->area_ha) < 0.03 && abs($t->overlap_ha - 0.5 * (float) $rec->record->area_ha) < 0.03, 'the total is the union: half a field claimed twice counts once');
    check(abs($land('ds', $ds->ds_code)->ha - $land('national', 'LK')->ha) < 0.02, 'the same ground adds up the same at DS and national level');
    $call('POST', '/assets', 'acc-collector', $landBody('Field without outline', []));
    check($land('gn', $gnA)->not_drawn === 1, 'a field without an outline is counted as not drawn, not as 0 ha');
    $bad = fn (array $area) => $call('POST', '/assets', 'acc-collector', $landBody('Bad field', ['area' => $area]));
    [$x, $y] = [(float) $centre->x, (float) $centre->y];
    check($bad(['type' => 'Polygon', 'coordinates' => [[[$x, $y], [$x + 0.001, $y + 0.001], [$x + 0.001, $y], [$x, $y + 0.001]]]])->status === 422, 'an outline that crosses itself is refused');
    check($bad(['type' => 'Polygon', 'coordinates' => [[[$y, $x], [$y + 0.001, $x], [$y, $x + 0.001]]]])->status === 422, 'latitude and longitude the wrong way round are refused');
    check($bad($square(0, 0.2))->status === 422 && $bad(['type' => 'Point', 'coordinates' => [$x, $y]])->status === 422 && $bad(['type' => 'Polygon', 'coordinates' => [[['a', 1]]]])->status === 422, 'an outline far outside the division, a point or broken input is refused');
    $outside = $call('GET', "/register/asset/{$l1->json->id}", 'acc-far');
    check($outside->status === 200 && !str_contains($outside->raw, '"geom"') && !str_contains($outside->raw, 'area_geom') && !str_contains($outside->raw, (string) $rec->record->latitude) && $outside->json->record->approximate === true, 'someone outside the area gets a rounded position, with no exact one hidden in the geometry or the history');
    $listed = $call('GET', "/assets?gn_code=$gnA", 'acc-far');
    check($listed->status === 200 && !str_contains($listed->raw, '"geom"') && !str_contains($listed->raw, 'area_geom'), 'nor in the list');
    $pts = collect($call('GET', "/map/points?layer=assets&level=gn&code=$gnA", 'acc-collector')->json->points)->firstWhere('id', $l1->json->id);
    $ptsFar = collect($call('GET', "/map/points?layer=assets&level=gn&code=$gnA", 'acc-far')->json->points)->firstWhere('id', $l1->json->id);
    check($pts->area !== null && json_encode($pts->area) !== json_encode($ptsFar->area), 'the map draws the outline exactly for people of the area and roughly for others');
    $keep = $call('PUT', "/assets/{$l1->json->id}", 'acc-collector', $landBody('Field one renamed', ['latitude' => 7.0, 'longitude' => 80.0]));
    check($keep->status === 200 && $call('GET', "/register/asset/{$l1->json->id}", 'acc-collector')->json->record->area !== null, 'an edit that does not mention the outline keeps it');
    $call('PUT', "/assets/{$l1->json->id}", 'acc-collector', $landBody('Field one renamed', ['area' => null]));
    check($call('GET', "/register/asset/{$l1->json->id}", 'acc-collector')->json->record->area_ha === null, 'and an edit can remove it');
    $z = $call('POST', '/risks', 'acc-collector', ['gn_code' => $gnA, 'period' => '2026', 'hazard_type' => 'flood', 'severity' => 'high', 'likelihood' => 'likely', 'action_status' => 'none', 'access_level' => 'public', 'area' => $square(0)]);
    $vr = collect($call('GET', "/reports/build/village?id=$gnA&period=2026", 'acc-collector')->json->sections);
    check($z->status === 201 && count($vr->firstWhere('key', 'hazard_land')->rows) >= 1 && count($vr->firstWhere('key', 'land')->rows) >= 1, 'the village report lists measured land and the ground under each hazard');

    $sorted = fn (string $path, string $key, string $col) => collect($call('GET', "$path&sort=$key", 'acc-ds-analyst')->json->data)->pluck($col)->filter(fn ($v) => $v !== null)->values()->all();
    $up = $sorted("/assets?gn_code=$gnA", 'name', 'name'); $down = $sorted("/assets?gn_code=$gnA", '-name', 'name');
    check(count($up) > 2 && $down === array_reverse($up) && $up !== $down, 'a list can be sorted by a column, both ways (U §12)');
    foreach (['/observations?period=2031', '/risks?period=2026', '/community-organizations?page=1', '/projects?page=1', '/plans?page=1'] as $path) foreach (['indicator', 'gn', 'value', 'by', 'severity', 'likelihood', 'action', 'households', 'members', 'activity', 'title', 'budget', 'start', 'years', 'status', "x'; drop table"] as $key) {
        if ($call('GET', "$path&sort=-" . urlencode($key), 'acc-ds-analyst')->status !== 200) throw new RuntimeException("FAILED: sorting $path by $key");
    }
    echo "ok - every sortable list answers, and an unknown column changes nothing\n";

    echo "\n# Calculation rules: versions and approval (D §5 aggregation_rule)\n";
    $ruleInd = $ind(['code' => 'ACC_RULE', 'value_type' => 'number', 'aggregation' => 'sum']);
    $rules = fn () => $call('GET', "/aggregation-rules?indicator_id=$ruleInd", 'acc-collector')->json;
    check(count($rules()) === 1 && $rules()[0]->approval_status === 'proposed', 'a new indicator has rule version 1, proposed');
    check($call('POST', '/admin/aggregation-rules/approve', 'acc-ds-admin', ['ids' => [$rules()[0]->id], 'note' => 'Meeting 4'])->status === 403, 'only the steward approves rules');
    check($call('POST', '/admin/aggregation-rules/approve', $STEWARD, ['ids' => [$rules()[0]->id], 'note' => 'Meeting 4'])->status === 200 && $call('GET', "/analytics/indicators/$ruleInd", 'acc-collector')->json->rule->approval_status === 'approved', 'the approval shows beside the figure');
    DB::table('ndi.indicators')->where('id', $ruleInd)->update(['name_en' => 'Renamed']);
    check(count($rules()) === 1, 'a new name is not a new rule');
    $was = $rules()[0]->id;
    DB::table('ndi.indicators')->where('id', $ruleInd)->update(['aggregation' => 'mean']);
    $now = $rules();
    check(count($now) === 2 && $now[0]->version === 2 && $now[0]->approval_status === 'proposed' && $now[1]->valid_to !== null && $now[1]->approval_status === 'approved', 'a changed rule is a new version awaiting approval, and the approved one keeps its dates');
    check($call('POST', '/admin/aggregation-rules/approve', $STEWARD, ['ids' => [$was], 'note' => 'Too late'])->status === 409, 'a rule that is no longer current cannot be approved');

    echo "\n# Pilot areas, baselines and approved targets (P §20, §21, §22)\n";
    // The copy may already hold real pilot areas and targets; these checks count from none. Rolled back at the end.
    DB::table('ndi.pilot_areas')->delete();
    DB::table('ndi.measure_targets')->delete();
    $pilot = fn (array $b, ?string $s = null) => $call('POST', '/admin/pilot-areas', $s ?? $STEWARD, $b + ['started_on' => '2026-01-01', 'decision' => 'Steering committee 3/2026']);
    check($pilot(['geo_level' => 'ds', 'geo_code' => $ds->ds_code], 'acc-ds-admin')->status === 403, 'only the steward chooses pilot areas');
    $pa = $pilot(['geo_level' => 'ds', 'geo_code' => $ds->ds_code]);
    check($pa->status === 201 && $pilot(['geo_level' => 'gn', 'geo_code' => $gnA])->status === 422 && $pilot(['geo_level' => 'district', 'geo_code' => $ds->district_code])->status === 422, 'no division enters the pilot twice');
    $n = (int) DB::scalar('SELECT count(*) FROM ndi.gn_units WHERE ds_code = ?', [$ds->ds_code]);
    $kp = $call('GET', '/reports/kpis?scope=pilot', $STEWARD)->json;
    check($kp->coverage->gn_total === $n && $kp->data_quality->observations < $call('GET', '/reports/kpis', $STEWARD)->json->data_quality->observations, 'the measures can be read for the pilot alone');
    check($call('GET', '/reports/kpis?scope=pilot', 'acc-far')->json->data_quality->observations === $kp->data_quality->observations, 'a member sees the same totals as the steward');
    $rb = $call('POST', '/admin/measures/baselines', $STEWARD, ['scope' => 'pilot']);
    check($rb->status === 200 && $rb->json->recorded > 0 && $call('POST', '/admin/measures/baselines', $STEWARD, ['scope' => 'pilot'])->json->recorded === 0, 'today becomes the baseline once and is never overwritten');
    $target = fn (array $b, string $m = 'verified_pct') => $call('PUT', "/admin/measures/pilot/$m", $STEWARD, $b + ['baseline_value' => 10, 'baseline_on' => '2026-01-01']);
    check($target(['target_value' => 60, 'target_on' => '2028-01-01'])->status === 422, 'a target needs the decision that approved it');
    check($target(['target_value' => 5, 'target_on' => '2028-01-01', 'decision' => 'Board 7/2026'])->status === 422 && $target(['target_value' => 160, 'target_on' => '2028-01-01', 'decision' => 'Board 7/2026'])->status === 422, 'a target worse than the baseline, or above 100%, is refused');
    check($target(['target_value' => 60, 'target_on' => '2028-01-01', 'decision' => 'Board 7/2026'])->status === 200, 'an approved target is stored');
    $m = collect($call('GET', '/reports/kpis?scope=pilot', $STEWARD)->json->measures)->firstWhere('measure', 'verified_pct');
    check($m->target_value == 60 && $m->status !== null && $m->decision === 'Board 7/2026', 'and progress is judged against it');
    check($call('PUT', '/admin/measures/pilot/availability_pct', $STEWARD, ['baseline_value' => 1, 'baseline_on' => '2026-01-01'])->status === 404, 'system-wide measures have no pilot target');
    check($call('POST', "/admin/pilot-areas/{$pa->json->id}/end", $STEWARD, ['ended_on' => '2026-02-01', 'reason' => 'Pilot finished'])->status === 200 && $call('GET', '/reports/kpis?scope=pilot', $STEWARD)->json->coverage->gn_total === 0, 'an ended pilot no longer counts');

    echo "\n# Data-sharing agreements (P §19)\n";
    $srcId = DB::table('ndi.data_sources')->insertGetId(['code' => 'ACC_AGREED', 'name' => 'Agreed source', 'source_type' => 'administrative', 'needs_agreement' => true]);
    $withSource = fn (string $name) => $call('POST', '/assets', 'acc-collector', $landBody($name, ['source_id' => $srcId]));
    check($withSource('No agreement yet')->status === 422, 'a source that needs an agreement accepts nothing without one');
    $agree = ['reference' => 'MOU/ACC/1', 'title' => 'Test agreement', 'source_id' => $srcId, 'provider' => 'A', 'recipient' => 'B', 'purpose' => 'Testing', 'data_covered' => 'Fields', 'personal_data' => false, 'max_access_level' => 'internal', 'frequency' => 'annual', 'starts_on' => '2026-01-01'];
    $doc = (int) DB::scalar('SELECT id FROM ndi.governance_documents ORDER BY id LIMIT 1');
    check($call('POST', '/admin/agreements', $STEWARD, $agree + ['status' => 'active'])->status === 422, 'an agreement cannot be in force without its signed document');
    check($call('POST', '/admin/agreements', $STEWARD, ['personal_data' => true] + $agree + ['status' => 'draft'])->status === 422, 'personal data needs a legal basis');
    check($call('POST', '/admin/agreements', 'acc-ds-admin', $agree + ['status' => 'draft'])->status === 403, 'only the steward records agreements');
    $ag = $call('POST', '/admin/agreements', $STEWARD, $agree + ['status' => 'active', 'document_id' => $doc]);
    check($ag->status === 201 && $withSource('Agreement in force')->status === 201, 'with the agreement in force, records can name the source');
    $call('PUT', "/admin/agreements/{$ag->json->id}", $STEWARD, $agree + ['status' => 'suspended', 'document_id' => $doc]);
    check($withSource('Agreement suspended')->status === 422, 'and no longer once it is suspended');

    echo "\n# Universal Data Card (Guideline §6–§15)\n";
    $card = fn (string $id, array $q = [], ?string $sub = null) => $call('GET', "/data-cards/$id?" . http_build_query($q), $sub);
    $topic = DB::selectOne("SELECT a.ceycode, a.category_id, a.name_en, a.parent_ceycode FROM public.administrations a JOIN public.categories c ON c.id = a.category_id WHERE a.section = 'Location' AND coalesce(a.category, '') <> 'GN' AND a.parent_ceycode IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM public.categories k WHERE k.parent_id = c.id) AND (SELECT count(*) FROM public.administrations o WHERE o.category_id = c.id) = 1
        AND EXISTS (SELECT 1 FROM ndi.factor_links l JOIN public.administrations p ON p.ceycode = l.parent_ceycode WHERE l.ceycode = a.ceycode AND p.section = 'Location' AND coalesce(p.category, '') <> 'GN' AND p.category_id IS NOT NULL) ORDER BY a.ceycode LIMIT 1");
    $villages = DB::table('ndi.gn_units')->whereIn('gn_code', [$gnA, $gnB, $gnFar])->pluck('ccode', 'gn_code');
    $empty = $card($topic->ceycode, ['geography_id' => $gnA]);
    check($empty->status === 200 && $empty->json->id === $topic->ceycode && end($empty->json->context->geography_path)->code === $gnA && count($empty->json->context->geography_path) === 5, 'a card opens in one place with the whole path to it');
    check($empty->json->quality->status === 'not_recorded' && $empty->json->answers->asked === true && $empty->json->answers->ccode === $villages[$gnA], 'nothing recorded is said as such, and the village can be asked');
    $areaItem = DB::scalar("SELECT ceycode FROM public.administrations WHERE section = 'Location' AND category = 'GN' AND ceycode IS NOT NULL ORDER BY excel_row LIMIT 1");
    $areaAnswers = $card($areaItem, [])->json->answers;
    check($areaAnswers->asked === false && $areaAnswers->reason === 'area', 'a province or other area in the Location list is not asked about, and the card says it is an area');
    $stray = DB::scalar("SELECT a.ceycode FROM public.administrations a JOIN public.administrations p ON p.ceycode = a.parent_ceycode
        WHERE a.code NOT LIKE p.code || '.%' AND p.parent_ceycode IS NOT NULL AND a.code ~ '^\\d+(\\.\\d+)+$' ORDER BY a.excel_row LIMIT 1");
    $chainOf = function (string $c) { $out = []; while ($c = DB::scalar('SELECT parent_ceycode FROM public.administrations WHERE ceycode = ?', [$c])) array_unshift($out, $c); return $out; };
    $strayPath = array_column($card($stray, [])->json->context->field_path, 'ceycode');
    check(array_slice($strayPath, -count($chainOf($stray)) - 1) === [...$chainOf($stray), $stray], 'the field path follows the master\'s parents even where the codes do not nest (Sigiriya under Dambulla, not under Colombo)');
    // Every path the card and the item page show is the tree's own: each step is a link of ndi.factor_links, from the top down to the item's parent.
    $treeLinks = collect(DB::select('SELECT ceycode, parent_ceycode FROM ndi.factor_links'))->pluck('parent_ceycode', 'ceycode')->all();
    $offTree = [];
    foreach (DB::select("SELECT * FROM public.administrations WHERE ceycode IS NOT NULL ORDER BY md5(ceycode) LIMIT 3000") as $r) {
        $steps = [...array_column(App\Services\Ndi\ItemProfile::classificationPath($r), 'ceycode'), $r->ceycode];
        $ok = !isset($treeLinks[$steps[0]]) || in_array($treeLinks[$steps[0]], $steps, true);
        for ($i = 1; $i < count($steps); $i++) $ok = $ok && ($treeLinks[$steps[$i]] ?? null) === $steps[$i - 1];
        if (!$ok) $offTree[] = $r->ceycode;
    }
    check($offTree === [], 'across 3,000 items of every component, each path is exactly the Explorer tree\'s, step by step' . ($offTree ? ': ' . implode(' ', array_slice($offTree, 0, 8)) : ''));
    $psa = DB::table('public.administrations')->where('ceycode', 'PSA001')->whereNull('parent_ceycode')->exists();
    if ($psa) check($card('PSA001', [])->json->context->field_path[0]->ceycode === 'PSA001', 'an item the master gives no parent is shown at the top, not under ancestors guessed from a code that skips levels');
    // The client asked for the three buttons on every Location item, groups too; Rapid Fire still deals only the end of each branch.
    $group = DB::selectOne("SELECT a.ceycode, a.category_id FROM public.administrations a WHERE a.section = 'Location' AND coalesce(a.category, '') <> 'GN' AND a.category_id IS NOT NULL
        AND EXISTS (SELECT 1 FROM public.categories k WHERE k.parent_id = a.category_id) ORDER BY a.ceycode LIMIT 1");
    $catalog = app(App\Services\RapidFire\TopicCatalog::class);
    $groupCard = $card($group->ceycode, ['geography_id' => $gnA])->json->answers;
    check($groupCard->asked === true && $groupCard->ccode === $villages[$gnA] && $catalog->answerableOf($group->ceycode) === (int) $group->category_id && $catalog->topicOf($group->ceycode) === null,
        'a Location group takes Yes / No / Not sure on its card, though Rapid Fire does not deal it');
    check($catalog->answerableOf((string) DB::scalar("SELECT ceycode FROM public.administrations WHERE section = 'Location' AND category = 'GN' ORDER BY ceycode LIMIT 1")) === null && $catalog->answerableOf('NO-SUCH-CODE') === null, 'a GN division row, or an unknown code, takes no answer');
    $say = fn (string $sub, string $gn, string $answer, string $status = 'approved', bool $hasty = false) => DB::table('public.village_topic_answers')->insert(['ccode' => $villages[$gn], 'category_id' => $topic->category_id, 'contributor_sub' => $sub,
        'answer' => $answer, 'status' => $status, 'is_hasty' => $hasty, 'points' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $nation = $card($topic->ceycode)->json->answers->summary->places_yes;
    $say('acc-v1', $gnA, 'yes'); $say('acc-v2', $gnA, 'yes'); $say('acc-v3', $gnA, 'no'); $say('acc-v4', $gnA, 'no', 'approved', true); $say('acc-v5', $gnA, 'no', 'pending'); $say('acc-v6', $gnA, 'no', 'rejected');
    $say('acc-v1', $gnFar, 'yes');
    $a = $card($topic->ceycode, ['geography_id' => $gnA])->json->answers->summary;
    check([$a->yes, $a->no, $a->unsure, $a->pending, $a->places_yes] === [2, 1, 0, 1, 1], 'approved answers are counted; a rushed, waiting or rejected one is not');
    check($card($topic->ceycode, ['geography_id' => $gnB])->json->answers->summary->answered === 0, 'an answer from one village never shows in another');
    $dsSum = $card($topic->ceycode, ['geography_id' => $ds->ds_code])->json->answers;
    check($dsSum->ccode === null && $dsSum->summary->yes === 2 && $card($topic->ceycode)->json->answers->summary->places_yes === $nation + 2, 'a wider area adds its villages up and cannot be answered as a whole');
    $mine = $card($topic->ceycode, ['geography_id' => $gnA], 'acc-v5')->json->answers->mine;
    check($mine->answer === 'no' && $mine->status === 'pending' && $card($topic->ceycode, ['geography_id' => $gnA], 'acc-far')->json->answers->mine === null && !str_contains($card($topic->ceycode, ['geography_id' => $gnA])->raw, 'acc-v'), 'a person sees their own answer and nobody else\'s');
    // One rule for a village's answer: more yes than no is Yes, more no than yes is No, anything else Not sure; nothing said is Not recorded, never No.
    check($a->verdict === 'yes' && $card($topic->ceycode, ['geography_id' => $gnB])->json->answers->summary->verdict === null, 'a village says yes by its checked answers; a village with none is not recorded, not no');
    $say('acc-v7', $gnB, 'yes'); $say('acc-v8', $gnB, 'no');
    check($card($topic->ceycode, ['geography_id' => $gnB])->json->answers->summary->verdict === 'unsure', 'as many yes as no is not sure');
    $ds2 = $card($topic->ceycode, ['geography_id' => $ds->ds_code])->json->answers->summary;
    check([$ds2->places_yes, $ds2->places_no, $ds2->places_unsure, $ds2->places_answered] === [1, 0, 1, 2] && $ds2->verdict === null, 'a wider area counts its villages by their answer and has none of its own');
    $parent = DB::scalar('SELECT parent_ceycode FROM ndi.factor_links WHERE ceycode = ?', [$topic->ceycode]);
    $group = $card($parent, ['geography_id' => $gnA])->json->answers->summary;
    check($group->verdict === 'yes' && in_array($topic->ceycode, array_column($group->found_below, 'ceycode'), true) && $group->yes === 0, 'a group is in a village when an item below it is, and the card says which');
    check($card($parent, ['geography_id' => $ds->ds_code])->json->answers->summary->places_yes === 1, 'and the area counts that village for the group too');
    $answers = App\Services\RapidFire\VillageAnswers::class;
    DB::table('public.village_topic_answers')->where(['contributor_sub' => 'acc-v1', 'ccode' => $villages[$gnA]])->update(['points' => 10]);
    $answers::save($villages[$gnA], $topic->category_id, 'acc-v1', 'yes');
    check($answers::mine($villages[$gnA], $topic->category_id, 'acc-v1')['status'] === 'approved', 'giving the same answer again keeps its approval');
    $answers::save($villages[$gnA], $topic->category_id, 'acc-v1', 'unsure', 10);
    $row = DB::table('public.village_topic_answers')->where(['contributor_sub' => 'acc-v1', 'ccode' => $villages[$gnA]])->get();
    check($row->count() === 1 && $row[0]->answer === 'unsure' && $row[0]->status === 'pending' && $row[0]->points === 10, 'a changed answer waits for approval again, in the same record, and earns nothing more');

    check($card($topic->ceycode, ['geography_id' => $gnA, 'field_id' => $topic->parent_ceycode])->json->context->mismatch === null && $card($topic->parent_ceycode, ['field_id' => $topic->ceycode])->json->context->mismatch === null, 'a subject inside or around the item narrows the card');
    $other = $card($topic->ceycode, ['geography_id' => $gnA, 'field_id' => $subject->ceycode])->json;
    check($other->context->mismatch === 'field' && $other->quality->status === 'not_applicable' && $other->answers->summary === null && !isset($other->summary->assets), 'an unrelated subject shows no records instead of somebody else\'s');
    check($card($topic->ceycode, ['geography_id' => 'NOPE'])->status === 422 && $card('ZZZZZZ')->status === 404, 'an unknown place or item is refused');

    $put = fn (string $gn, string $name, array $x = []) => $call('POST', '/assets', $STEWARD, $x + ['gn_code' => $gn, 'section' => 'natural', 'asset_type' => 'tank', 'name' => $name, 'ceycode' => $topic->ceycode, 'condition' => 'fair', 'ownership' => 'community', 'operating_status' => 'operational', 'access_level' => 'public', 'source' => 'Acceptance']);
    $n0 = $card($topic->ceycode, ['geography_id' => $ds->ds_code], $STEWARD)->json->summary->assets->count;
    $made = [$put($gnA, 'Card tank A'), $put($gnFar, 'Card tank far'), $put($gnA, 'Card tank closed', ['access_level' => 'restricted'])];
    check(collect($made)->every(fn ($r) => $r->status === 201), 'resources can be recorded about the item');
    $count = fn (array $q, ?string $sub = null) => $card($topic->ceycode, $q, $sub)->json->summary->assets->count;
    check($count(['geography_id' => $ds->ds_code], $STEWARD) === $n0 + 2 && $count(['geography_id' => $gnB], $STEWARD) === 0 && $count(['geography_id' => $gnFar]) === 1, 'a resource counts in its own village and the areas around it only');
    check($count(['geography_id' => $gnA]) === 1 && $count(['geography_id' => $gnA], 'acc-gn-officer') === 2, 'a restricted record is counted only for people allowed to see it');
    $assetsOf = fn (?string $sub) => $card($topic->ceycode, ['geography_id' => $gnA], $sub)->json->summary->assets;
    check($assetsOf(null)->restricted === true && $assetsOf('acc-gn-officer')->restricted === false && $assetsOf($STEWARD)->restricted === false, 'a record outside a person\'s access is said to exist there, never counted or shown (§12 Access restricted, §18 Partial data)');
    check(App\Services\Ndi\DataCards::state(0, 0, false, false, false, true) === 'restricted' && App\Services\Ndi\DataCards::state(0, 0) === 'not_recorded', 'with nothing visible and something restricted, the card says access restricted, not not recorded');
    $found = $call('GET', '/data-cards?' . http_build_query(['geography_id' => $gnA, 'field_id' => $topic->ceycode]))->json;
    check($found->total === 1 && $found->data[0]->ceycode === $topic->ceycode && $found->page_size === 20 && $found->has_more === false && $call('GET', '/data-cards?' . http_build_query(['geography_id' => $gnB, 'field_id' => $topic->ceycode]))->json->total === 0, 'the list of an area holds the items found there, with its page and total');
    check($call('GET', '/data-cards?' . http_build_query(['geography_id' => $gnA, 'field_id' => $topic->ceycode, 'below' => 1]))->json->total === 0, 'below an item, the item itself is not listed again');
    $c = $card($topic->ceycode, ['geography_id' => $gnA])->json;
    check(property_exists($c, 'primary_image') && ($c->primary_image === null || in_array($c->primary_image->url, array_column($c->images, 'url'), true)), 'the card names its main picture, one of its pictures, or none for the placeholder (§15.1)');
    $fileFor = $call('POST', '/evidence', $STEWARD, ['owner' => 'asset', 'owner_id' => $made[0]->json->id, 'title' => 'Card proof'], ['file' => Illuminate\Http\UploadedFile::fake()->createWithContent('card.csv', "card,1\n")]);
    $proofs = fn (string $gn, string $sub) => $call('GET', "/data-cards/{$topic->ceycode}/evidence?geography_id=$gn", $sub)->json;
    check($fileFor->status === 201 && $proofs($gnA, $STEWARD)->total === 1 && $proofs($gnFar, $STEWARD)->total === 0, 'evidence is listed only where the record it supports is');
    // A project, an evidence file or a figure outside a person's access is said to exist there, never counted or shown (§12, §18).
    $closedProject = DB::table('ndi.projects')->insertGetId(['code' => 'ACC-CARD-CLOSED', 'title' => 'Closed card project', 'created_by_sub' => 'acc', 'access_level' => 'restricted']);
    DB::table('ndi.project_factors')->insert(['project_id' => $closedProject, 'ceycode' => $topic->ceycode]);
    DB::table('ndi.project_locations')->insert(['project_id' => $closedProject, 'gn_code' => $gnA, 'coverage_share' => 1]);
    $closedFile = $call('POST', '/evidence', $STEWARD, ['owner' => 'asset', 'owner_id' => $made[2]->json->id, 'title' => 'Closed proof', 'access_level' => 'restricted'], ['file' => Illuminate\Http\UploadedFile::fake()->createWithContent('closed.csv', "closed,1\n")]);
    [$anyone, $all] = [$card($topic->ceycode, ['geography_id' => $gnA])->json->summary, $card($topic->ceycode, ['geography_id' => $gnA], $STEWARD)->json->summary];
    check($anyone->projects->restricted === true && $anyone->projects->count === $all->projects->count - 1 && $all->projects->restricted === false, 'a project outside a person\'s access is said to exist there, never counted');
    check($closedFile->status === 201 && $anyone->evidence->restricted === true && $anyone->evidence->count < $all->evidence->count && $all->evidence->restricted === false, 'so is an evidence file the database itself hides from them');
    $closedMeasure = $ind(['code' => 'ACC_CARD_CLOSED', 'value_type' => 'number', 'aggregation' => 'sum', 'unit' => 'persons', 'ceycode' => $topic->ceycode]);
    DB::table('ndi.observations')->insert(['indicator_id' => $closedMeasure, 'gn_code' => $gnA, 'period' => '2031', 'value_numeric' => 7, 'source' => 'Acceptance', 'access_level' => 'restricted', 'collected_by_sub' => 'acc', 'status' => 'unverified', 'is_current' => true]);
    [$anyone, $all] = [$card($topic->ceycode, ['geography_id' => $gnA])->json->summary->indicators, $card($topic->ceycode, ['geography_id' => $gnA], $STEWARD)->json->summary->indicators];
    check($anyone->restricted === true && $anyone->count < $all->count && $all->restricted === false, 'and so is a figure');
    check(DB::scalar('SELECT current_user') !== 'ndi_web', 'asking whether something is hidden hands the connection back on its own role');

    $law = (int) DB::scalar('SELECT id FROM ndi.governance_documents ORDER BY id LIMIT 1');
    $toLaw = ['ceycode' => $topic->parent_ceycode, 'target_type' => 'document', 'target_id' => $law, 'relation_type' => 'direct', 'rationale' => 'The Act governs this kind of place.'];
    $link = $call('POST', '/mappings', 'acc-ds-analyst', $toLaw);
    $laws = fn (?string $sub = null) => $call('GET', "/data-cards/{$topic->ceycode}/legal", $sub)->json;
    check($link->status === 201 && $call('POST', '/mappings', 'acc-ds-analyst', $toLaw)->status === 409 && $call('POST', '/mappings', 'acc-ds-analyst', ['target_id' => 99999999] + $toLaw)->status === 422, 'a law is linked to an item once, and only a registered one');
    check($laws()->total === 0 && $laws('acc-ds-analyst')->data[0]->link_status === 'pending', 'a waiting link is not shown to the public');
    check($call('POST', "/mappings/review", $STEWARD, ['ids' => [$link->json->id], 'status' => 'approved'])->status === 200 && $laws()->total === 1 && $laws()->data[0]->item_ceycode === $topic->parent_ceycode && $card($topic->ceycode)->json->summary->legal->count === 1, 'an approved law shows on the item and on everything below it');
    check($call('GET', "/mappings?target_type=document&ceycode={$topic->parent_ceycode}")->json->data[0]->document_title !== null, 'the review list names the law');

    $png = function (int $w, int $h, int $c) { $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, $c); $p = tempnam(sys_get_temp_dir(), 'pic'); imagepng($im, $p); return new Illuminate\Http\UploadedFile($p, 'p.png', 'image/png', null, true); };
    $about = ['alt_text' => 'The place from the road', 'owner' => 'Test person', 'licence' => 'own_work'];
    $picture = fn (string $sub, $file, array $x = []) => $call('POST', "/data-cards/{$topic->ceycode}/media", $sub, $x + $about, ['image' => $file]);
    check($picture('acc-collector', $png(640, 360, 1))->status === 403 && $picture('acc-ds-analyst', $png(100, 60, 1))->status === 422 && $picture('acc-ds-analyst', $png(640, 360, 1), ['licence' => 'unknown'])->status === 422, 'a picture needs a person who may propose, enough size and a known licence');
    check($picture('acc-ds-analyst', Illuminate\Http\UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;'))->status === 422, 'a file that only claims to be a picture is refused');
    $p1 = $picture('acc-ds-analyst', $png(640, 360, 0x087f5b)); $p2 = $picture('acc-ds-analyst', $png(640, 360, 0x334455));
    $pics = fn (?string $sub = null) => collect($card($topic->ceycode, [], $sub)->json->images)->where('origin', 'register')->values();
    check($p1->status === 201 && $picture('acc-ds-analyst', $png(640, 360, 0x087f5b))->status === 409 && $pics()->isEmpty() && $pics('acc-far')->isEmpty() && $pics('acc-ds-analyst')->count() === 2, 'a new picture waits, seen only by the person who added it and the steward');
    check($call('POST', "/media/review", 'acc-ds-admin', ['ids' => [$p1->json->id], 'status' => 'approved'])->status === 403 && $call('POST', "/media/review", $STEWARD, ['ids' => [$p1->json->id], 'status' => 'approved'])->json->decided === 1 && $pics()[0]->is_primary === true, 'only the steward approves, and the first approved picture is the main one');
    check($call('POST', "/media/{$p2->json->id}/primary", $STEWARD)->status === 409 && $call('POST', "/media/review", $STEWARD, ['ids' => [$p2->json->id], 'status' => 'rejected'])->status === 422, 'a waiting picture cannot be the main one, and a refusal needs its reason');
    $call('POST', "/media/review", $STEWARD, ['ids' => [$p2->json->id], 'status' => 'approved']);
    check($pics()->pluck('is_primary')->all() === [true, false] && $call('POST', "/media/{$p2->json->id}/primary", $STEWARD)->status === 200 && $pics()[0]->id === $p2->json->id && $pics()->where('is_primary', true)->count() === 1, 'there is always exactly one main picture');
    check($call('POST', '/media/review', $STEWARD, ['ids' => [$p2->json->id], 'status' => 'rejected', 'note' => 'The owner asked for it'])->json->decided === 1 && $pics()->count() === 1 && $pics()[0]->id === $p1->json->id && $pics()[0]->is_primary === true, 'an approved picture can be withdrawn, and the next one becomes the main one');

    $open = fn (string $ceycode) => DB::table('ndi.media_register')->insertGetId(['ceycode' => $ceycode, 'path' => 'cards/' . Illuminate\Support\Str::uuid() . '.jpg', 'sha256' => hash('sha256', $ceycode), 'mime' => 'image/jpeg', 'width' => 900, 'height' => 600, 'size_bytes' => 1, 'alt_text' => 'A test plant',
        'owner' => 'A photographer', 'source' => 'https://example.org/1', 'licence' => 'cc_by', 'licence_version' => 'CC BY 4.0', 'licence_url' => 'https://creativecommons.org/licenses/by/4.0/', 'origin' => 'catalogue', 'basis' => 'Scientific name Test, Wikidata Q1', 'added_by_sub' => 'system:catalogue', 'added_by_name' => 'iNaturalist']);
    $image = fn (string $ceycode) => $call('GET', "/data-cards/$ceycode")->json->images[0] ?? null;
    $free = "a.section = 'Location' AND a.ceycode NOT IN (SELECT ceycode FROM ndi.media_register) AND NOT EXISTS (SELECT 1 FROM public.categories c WHERE c.id = a.category_id AND c.image_path <> '')";
    [$plant, $sister] = DB::select("SELECT a.ceycode, a.parent_ceycode FROM public.administrations a WHERE a.code LIKE '1.10.1.%' AND $free ORDER BY a.ceycode LIMIT 2");
    $open($plant->ceycode); $open($plant->parent_ceycode);
    check($image($plant->ceycode)->origin === 'catalogue' && $image($plant->ceycode)->status === 'pending' && $image($plant->ceycode)->owner === 'A photographer' && $image($plant->ceycode)->licence_url !== null, 'a picture from an open catalogue shows at once, with its owner, licence and state');
    check($image($sister->ceycode) === null, 'a plant never borrows the picture of its group or of another plant');
    $made = DB::selectOne("SELECT a.ceycode, l.parent_ceycode FROM public.administrations a JOIN ndi.factor_links l ON l.ceycode = a.ceycode WHERE a.code LIKE '1.4.4.%' AND $free AND l.parent_ceycode NOT IN (SELECT ceycode FROM ndi.media_register) ORDER BY a.ceycode LIMIT 1");
    DB::table('ndi.media_register')->whereIn('ceycode', array_column(App\Services\Ndi\ComponentLinks::path($made->ceycode), 'ceycode'))->delete();
    check($image($made->ceycode) === null, 'the picture of a top group ("Building/Land") is not shown for what lies far below it');
    $open($made->parent_ceycode);
    check($image($made->ceycode)->id === null && $image($made->ceycode)->of->ceycode === $made->parent_ceycode, 'another item without a picture shows that of its nearest group, and says so');
    check($call('GET', '/media', 'acc-ds-analyst')->status === 403 && collect($call('GET', "/media?origin=catalogue&q=$plant->ceycode", $STEWARD)->json->data)->pluck('ceycode')->all() === [$plant->ceycode], 'the steward has one list of the pictures to check');
    $names = ['Panicum repens L.' => 'Panicum repens', 'Abies alba var. acutifolia (Turra) Mill.' => 'Abies alba var. acutifolia', 'Rice' => null, '#VALUE!' => null];
    check(array_map([App\Services\Ndi\CataloguePictures::class, 'scientificName'], array_keys($names)) === array_values($names), 'only a scientific name is looked up, without its author');
    $right = fn (string $s) => App\Services\Ndi\CataloguePictures::licence($s, null)[0] ?? null;
    check($right('CC BY-SA 4.0') === 'cc_by_sa' && $right('CC BY 2.0') === 'cc_by' && $right('Public domain') === 'public_domain' && $right('CC BY-NC 4.0') === null && $right('CC BY-ND 4.0') === null && $right('GFDL') === null, 'only pictures under a free licence are taken');
    $exif = "\xFF\xD8\xFF\xE1\x00\x08SECRET\xFF\xDB\x00\x04ab\xFF\xDA\x00\x02picture\xFF\xD9";
    check(App\Services\Ndi\CataloguePictures::withoutMetadata($exif) === "\xFF\xD8\xFF\xDB\x00\x04ab\xFF\xDA\x00\x02picture\xFF\xD9", 'what a camera wrote into a picture is left out');

    $kept = DB::table('ndi.governance_documents')->where('code', 'ACT-16/1907')->first();
    App\Services\Ndi\LawRegister::load();
    check($kept && $kept->status === 'proposed' && App\Services\Ndi\LawRegister::load() === ['laws' => 0, 'links' => 0, 'unknown' => []] && DB::table('ndi.factor_mappings')->where(['governance_document_id' => $kept->id, 'status' => 'approved'])->doesntExist(), 'the main laws are proposed once, and nothing is approved on the steward\'s behalf');
    $orphan = DB::selectOne("SELECT f.ceycode, f.parent_ceycode FROM ndi.factor_parents f JOIN public.administrations a ON a.ceycode = f.ceycode ORDER BY f.ceycode LIMIT 1");
    $seen = $call('GET', "/factors/$orphan->ceycode")->json;
    check(DB::table('public.administrations')->where('ceycode', $orphan->ceycode)->value('parent_ceycode') === null && $seen->factor->parent_by_code === $orphan->parent_ceycode && collect($seen->path)->contains('ceycode', $orphan->parent_ceycode), 'a parent missing from the master is found by the code, and shown as such, while the master stays as it is');
    check(DB::table('ndi.capitals')->orderBy('sort_order')->pluck('ref_code')->all() === array_map(fn ($n) => "CAP-0$n", range(1, 8)) && DB::table('ndi.pillars')->orderBy('sort_order')->pluck('ref_code')->all() === array_map(fn ($n) => "PIL-0$n", range(1, 6)), 'Capitals and Pillars carry the codes of the guideline');
    check(app(App\Services\RapidFire\TopicCatalog::class)->topicOf($topic->ceycode) === (int) $topic->category_id, 'Rapid Fire and the Data Card ask about the same item');
    foreach (DB::table('ndi.media_register')->where('ceycode', $topic->ceycode)->pluck('path') as $path) @unlink(public_path("uploads/$path"));

    echo "\n# Helpdesk (P §19)\n";
    $ask = $call('POST', '/support', 'acc-collector', ['kind' => 'question', 'subject' => 'How do I draw a field?', 'body' => 'I cannot find the button to draw.', 'page' => '/ndi/resources']);
    check($ask->status === 201 && $ask->json->reference !== '' && $call('GET', '/support', 'acc-collector')->json->total === 1, 'a request gets a reference and shows in the sender\'s list');
    check($call('GET', "/support/{$ask->json->id}", 'acc-far')->status === 404 && $call('GET', '/support?box=desk', 'acc-far')->json->total === 0, 'nobody else sees it');
    check($call('POST', "/support/{$ask->json->id}/replies", $STEWARD, ['body' => 'Open the form and choose Draw area.'])->status === 201, 'the steward answers');
    $seen = $call('GET', "/support/{$ask->json->id}", 'acc-collector')->json;
    check($seen->request->status === 'answered' && $seen->request->first_answer_at !== null && $seen->replies[0]->from_desk === true, 'the sender sees the answer, and the time of the first one is kept');
    $call('POST', "/support/{$ask->json->id}/replies", 'acc-collector', ['body' => 'Still not clear.']);
    check($call('GET', '/support?box=desk&status=open', $STEWARD)->json->data[0]->id === $ask->json->id, 'a follow-up question reopens it');
    $call('POST', "/support/{$ask->json->id}/close", 'acc-collector');
    check($call('POST', "/support/{$ask->json->id}/replies", 'acc-collector', ['body' => 'More'])->status === 409, 'a closed request takes no more messages');
    check($call('PUT', '/admin/settings', $STEWARD, ['idle_minutes' => 3])->status === 422 && $call('PUT', '/admin/settings', $STEWARD, ['idle_minutes' => 45])->status === 200 && $call('GET', '/config')->json->idle_minutes === 45, 'the idle sign-out time is a setting within safe limits (U §16)');

    check(DB::scalar('SELECT current_user') !== 'ndi_web', 'every request handed the connection back on the owner role');
    check($adminChecksum() === $before, 'the Administration master is byte-for-byte unchanged by all of the above (D §13, P §4)');
    echo "\nAll acceptance checks passed.\n";
} finally {
    while (DB::transactionLevel() > 0) DB::rollBack();
}
