<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\DataSources;
use App\Services\Ndi\Measures;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Decisions about the programme itself, all made by the national data steward and all audited: the approval of calculation rules
 * (Architecture §5), the pilot areas, the baselines and targets of the success measures (Proposal §20–22), and data-sharing agreements (§19).
 */
class NdiProgrammeController extends Controller
{
    // ── Calculation rules ────────────────────────────────────────────────────
    /** The current rule of every active indicator, or every version of one. */
    public function rules(Request $request): JsonResponse
    {
        $data = $request->validate(['indicator_id' => 'nullable|integer', 'status' => 'nullable|in:proposed,approved', 'method' => 'nullable|string|max:16', 'q' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1']);
        $query = DB::table('ndi.aggregation_rules as r')->join('ndi.indicators as i', 'i.id', '=', 'r.indicator_id')
            ->leftJoin('ndi.indicators as n', 'n.id', '=', 'r.numerator_id')->leftJoin('ndi.indicators as d', 'd.id', '=', 'r.denominator_id')->leftJoin('ndi.indicators as w', 'w.id', '=', 'r.weight_id')
            ->select('r.id', 'r.indicator_id', 'r.version', 'r.method', 'r.min_sample', 'r.approval_status', 'r.approved_by_name', 'r.approved_at', 'r.approval_note', 'r.valid_from', 'r.valid_to', 'i.code', 'i.name_en', 'i.name_si', 'i.name_ta', 'i.unit',
                'n.name_en as numerator_en', 'n.name_si as numerator_si', 'n.name_ta as numerator_ta', 'd.name_en as denominator_en', 'd.name_si as denominator_si', 'd.name_ta as denominator_ta', 'w.name_en as weight_en', 'w.name_si as weight_si', 'w.name_ta as weight_ta');
        if (!empty($data['indicator_id'])) return response()->json($query->where('r.indicator_id', $data['indicator_id'])->orderByDesc('r.version')->get());

        $counts = DB::table('ndi.aggregation_rules as r')->join('ndi.indicators as i', 'i.id', '=', 'r.indicator_id')->where('i.active', true)->whereNull('r.valid_to')
            ->groupBy('r.approval_status')->selectRaw('r.approval_status, count(*) AS n')->pluck('n', 'approval_status');
        $query->where('i.active', true)->whereNull('r.valid_to');
        if (!empty($data['status'])) $query->where('r.approval_status', $data['status']);
        if (!empty($data['method'])) $query->where('r.method', $data['method']);
        if (!empty($data['q'])) $query->where(function ($w) use ($data) {
            foreach (['i.code', 'i.name_en', 'i.name_si', 'i.name_ta'] as $column) $w->orWhere($column, 'ilike', '%' . $data['q'] . '%');
        });
        return response()->json($query->orderBy('i.code')->paginate(50)->toArray() + ['counts' => ['proposed' => (int) ($counts['proposed'] ?? 0), 'approved' => (int) ($counts['approved'] ?? 0)]]);
    }

    public function approveRules(Request $request): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer|distinct', 'note' => 'required|string|min:5|max:1000']);
        return DB::transaction(function () use ($access, $data) {
            $rows = DB::table('ndi.aggregation_rules')->whereIn('id', $data['ids'])->whereNull('valid_to')->where('approval_status', 'proposed')->orderBy('id')->lockForUpdate()->get();
            // All or nothing: a rule that changed while the list was open must be read again before it is approved.
            if (count($rows) !== count($data['ids'])) return response()->json(['message' => 'Some of these rules have changed or were already approved. Reload the list and choose again.'], 409);
            $note = trim($data['note']);
            DB::table('ndi.aggregation_rules')->whereIn('id', $data['ids'])->update(['approval_status' => 'approved', 'approved_by_sub' => $access->sub, 'approved_by_name' => $access->name, 'approved_at' => now(), 'approval_note' => $note]);
            foreach ($rows as $r) Audit::log($access, 'aggregation_rules', $r->id, 'approve', ['approval_status' => 'proposed'], ['approval_status' => 'approved', 'indicator_id' => $r->indicator_id, 'version' => $r->version], $note);
            return response()->json(['approved' => count($rows)]);
        });
    }

    // ── Pilot areas ──────────────────────────────────────────────────────────
    /** Every pilot area with how ready its divisions are. */
    public function pilotAreas(): JsonResponse
    {
        $inside = implode(' OR ', array_map(fn ($level, $column) => "(p.geo_level = '$level' AND p.geo_code = u.$column)", array_keys(NdiAccess::GEO_COLUMN), NdiAccess::GEO_COLUMN));
        return response()->json(DB::select(<<<SQL
            SELECT p.id, p.geo_level, p.geo_code, p.started_on, p.ended_on, p.decision, p.created_by_name, (p.ended_on IS NOT NULL AND p.ended_on <= current_date) AS ended,
                   g.name_en, g.name_si, g.name_ta, g.gn_count, x.with_profile, x.profiles_verified, x.with_cdc, x.with_plan
            FROM ndi.pilot_areas p JOIN ndi.geo_units g ON g.level = p.geo_level AND g.code = p.geo_code
            CROSS JOIN LATERAL (
                SELECT count(*) FILTER (WHERE EXISTS (SELECT 1 FROM ndi.village_profiles v WHERE v.gn_code = u.gn_code)) AS with_profile,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM ndi.village_profiles v WHERE v.gn_code = u.gn_code AND v.status = 'verified')) AS profiles_verified,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM ndi.cdcs c WHERE c.gn_code = u.gn_code AND c.status = 'active')) AS with_cdc,
                       count(*) FILTER (WHERE EXISTS (SELECT 1 FROM ndi.development_plans d WHERE d.gn_code = u.gn_code)) AS with_plan
                FROM ndi.gn_units u WHERE $inside) x
            ORDER BY ended, p.started_on DESC, p.id DESC
            SQL));
    }

    public function storePilotArea(Request $request): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['geo_level' => 'required|in:province,district,ds,gn', 'geo_code' => 'required|string|max:20', 'started_on' => 'required|date', 'decision' => 'required|string|min:5|max:1000']);
        if (!DB::table('ndi.geo_units')->where(['level' => $data['geo_level'], 'code' => $data['geo_code']])->exists()) return response()->json(['errors' => ['geo_code' => ['Unknown area.']]], 422);
        // No division may be chosen twice, whether by itself, by an area around it or by one inside it.
        $chain = $access->ancestry($data['geo_level'], $data['geo_code']);
        foreach (DB::select('SELECT geo_level, geo_code FROM ndi.pilot_areas WHERE ended_on IS NULL') as $open) {
            if (($chain[$open->geo_level] ?? null) === $open->geo_code || ($access->ancestry($open->geo_level, $open->geo_code)[$data['geo_level']] ?? null) === $data['geo_code']) {
                return response()->json(['errors' => ['geo_code' => ['This area is already part of the pilot, or contains a pilot area.']]], 422);
            }
        }
        $id = DB::table('ndi.pilot_areas')->insertGetId($data + ['created_by_sub' => $access->sub ?? 'unknown', 'created_by_name' => $access->name]);
        Audit::log($access, 'pilot_areas', $id, 'create', null, $data, $data['decision']);
        return response()->json(['id' => $id], 201);
    }

    public function endPilotArea(Request $request, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['ended_on' => 'required|date', 'reason' => 'required|string|min:5|max:1000']);
        $old = DB::table('ndi.pilot_areas')->where('id', $id)->whereNull('ended_on')->first();
        if (!$old) return response()->json(['message' => 'Not found.'], 404);
        if (strtotime($data['ended_on']) < strtotime($old->started_on)) return response()->json(['errors' => ['ended_on' => ['The end is before the start.']]], 422);
        DB::table('ndi.pilot_areas')->where('id', $id)->update(['ended_on' => $data['ended_on']]);
        Audit::log($access, 'pilot_areas', $id, 'update', ['ended_on' => null], ['ended_on' => $data['ended_on']], $data['reason']);
        return response()->json(['ok' => true]);
    }

    // ── Baselines and targets of the success measures ────────────────────────
    /** Today's value becomes the baseline of every measure that has none yet. An existing baseline is never replaced here. */
    public function recordBaselines(Request $request, Measures $measures): JsonResponse
    {
        $access = $this->steward($request);
        $scope = $request->validate(['scope' => 'required|in:national,pilot'])['scope'];
        if ($scope === 'pilot' && !Measures::pilotAreas()) return response()->json(['message' => 'Choose the pilot areas first.'], 422);
        $rows = array_filter($measures->withTargets($scope, $measures->figures($scope)), fn ($m) => $m['value'] !== null && $m['baseline_value'] === null);
        DB::transaction(function () use ($access, $scope, $rows) {
            $today = DB::scalar('SELECT current_date');
            foreach ($rows as $m) {
                $row = ['baseline_value' => $m['value'], 'baseline_on' => $today];
                $new = DB::table('ndi.measure_targets')->insertOrIgnore($row + ['measure' => $m['measure'], 'scope' => $scope, 'updated_by_sub' => $access->sub ?? 'unknown', 'updated_by_name' => $access->name]);
                if ($new) Audit::log($access, 'measure_targets', "$scope:{$m['measure']}", 'create', null, $row);
            }
        });
        return response()->json(['recorded' => count($rows)]);
    }

    public function saveTarget(Request $request, string $scope, string $measure): JsonResponse
    {
        $access = $this->steward($request);
        if (!in_array($scope, ['national', 'pilot'], true) || !Measures::applies($measure, $scope)) return response()->json(['message' => 'Not found.'], 404);
        [, , $unit, $direction] = Measures::TARGETABLE[$measure];
        $range = 'numeric|min:0|max:' . ($unit === '%' ? '100' : '1000000000');
        $data = $request->validate(['baseline_value' => "required|$range", 'baseline_on' => 'required|date|before_or_equal:today', 'target_value' => "nullable|$range",
            'target_on' => 'nullable|required_with:target_value|date|after:baseline_on', 'decision' => 'nullable|required_with:target_value|string|min:5|max:1000']);
        $data += ['target_value' => null, 'target_on' => null, 'decision' => null];
        if ($data['target_value'] !== null && ($direction === 'lower_better' ? $data['target_value'] > $data['baseline_value'] : $data['target_value'] < $data['baseline_value'])) {
            return response()->json(['errors' => ['target_value' => ['The target is worse than the baseline.']]], 422);
        }
        $key = ['measure' => $measure, 'scope' => $scope];
        $old = DB::table('ndi.measure_targets')->where($key)->first();
        DB::table('ndi.measure_targets')->updateOrInsert($key, $data + ['updated_by_sub' => $access->sub ?? 'unknown', 'updated_by_name' => $access->name, 'updated_at' => now()]);
        Audit::log($access, 'measure_targets', "$scope:$measure", $old ? 'update' : 'create', $old ? array_intersect_key((array) $old, $data) : null, $data, $data['decision']);
        return response()->json(['ok' => true]);
    }

    // ── Data-sharing agreements ──────────────────────────────────────────────
    public function agreements(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->isMember()) return response()->json(['message' => 'Only members of an organisation can see the agreements.'], 403);
        $inForce = DataSources::IN_FORCE;
        return response()->json(DB::select(<<<SQL
            SELECT g.*, ($inForce) AS in_force, (g.status = 'active' AND coalesce(g.ends_on BETWEEN current_date AND current_date + 60, false)) AS ending_soon,
                   s.name AS source_name, o.name AS organization_name, d.title AS document_title, d.code AS document_code
            FROM ndi.data_agreements g LEFT JOIN ndi.data_sources s ON s.id = g.source_id LEFT JOIN ndi.organizations o ON o.id = g.organization_id LEFT JOIN ndi.governance_documents d ON d.id = g.document_id
            ORDER BY in_force DESC, g.ends_on NULLS LAST, g.reference
            SQL));
    }

    public function saveAgreement(Request $request, ?int $id = null): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9\/._-]+$/', 'unique:pgsql.ndi.data_agreements,reference' . ($id ? ",$id" : '')], 'title' => 'required|string|max:300',
            'source_id' => 'nullable|integer|exists:pgsql.ndi.data_sources,id', 'organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id', 'document_id' => 'nullable|required_if:status,active|integer|exists:pgsql.ndi.governance_documents,id',
            'provider' => 'required|string|max:300', 'recipient' => 'required|string|max:300', 'purpose' => 'required|string|max:2000', 'data_covered' => 'required|string|max:4000',
            'personal_data' => 'required|boolean', 'legal_basis' => 'nullable|required_if:personal_data,true|string|max:1000', 'max_access_level' => 'required|in:public,internal,restricted,confidential',
            'frequency' => 'required|in:once,monthly,quarterly,annual,continuous', 'starts_on' => 'required|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on', 'status' => 'required|in:draft,active,suspended,ended',
        ], ['document_id.required_if' => 'An agreement in force needs its signed document.', 'legal_basis.required_if' => 'Personal data needs a legal basis.']);
        $old = $id ? DB::table('ndi.data_agreements')->find($id) : null;
        if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
        if ($old) DB::table('ndi.data_agreements')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('ndi.data_agreements')->insertGetId($data + ['created_by_sub' => $access->sub ?? 'unknown', 'created_by_name' => $access->name]);
        Audit::log($access, 'data_agreements', $id, $old ? 'update' : 'create', $old ? array_intersect_key((array) $old, $data) : null, $data);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    private function steward(Request $request): NdiAccess
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward makes this decision.');
        return $access;
    }
}
