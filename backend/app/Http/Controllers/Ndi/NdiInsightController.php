<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\Insights;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Settings;
use App\Services\Ndi\Signals;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Trend and risk findings and their review (Proposal §16). Until a person confirms one, only members of the area see it. */
class NdiInsightController extends Controller
{
    /** What stands out, what changed and which hazards are recorded in one area (Signals). */
    public function signals(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20|required_unless:level,national,null', 'period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/']]);
        $level = $data['level'] ?? 'national';
        $unit = DB::selectOne('SELECT level, code, parent_code, name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = ? AND code = ?', [$level, $level === 'national' ? 'LK' : $data['code']]);
        abort_unless($unit, 404, 'Unknown area.');
        return response()->json(Signals::of(NdiAccess::fromRequest($request), $unit, $data['period'] ?? Settings::defaultPeriod()));
    }

    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'nullable|in:open,confirmed,dismissed', 'kind' => 'nullable|in:trend,risk', 'assessment' => 'nullable|in:improving,worsening,elevated,high',
            'level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $query = $this->visible($access, $this->base())->where('x.status', $access->steward || $access->isMember() ? ($data['status'] ?? 'open') : 'confirmed')
            ->select('x.*', 'i.code as indicator_code', 'i.name_en as indicator_name_en', 'i.name_si as indicator_name_si', 'i.name_ta as indicator_name_ta', 'i.unit', 'i.direction', 'g.name_en as area_en', 'g.name_si as area_si', 'g.name_ta as area_ta');
        foreach (['kind', 'assessment'] as $key) if (!empty($data[$key])) $query->where("x.$key", $data[$key]);
        if (!empty($data['level']) && !empty($data['code'])) NdiAccess::insideArea($query, 'x.geo_level', 'x.geo_code', $data['level'], $data['code']);
        $page = $query->orderByDesc('x.confidence')->orderBy('x.id')->paginate(30);
        $reviewable = $this->reviewable($access, $page->getCollection()->pluck('id')->all());
        $page->getCollection()->transform(function ($x) use ($reviewable) {
            $x->evidence = json_decode($x->evidence, true);
            $x->can_review = $x->status === 'open' && isset($reviewable[$x->id]);
            return $x;
        });
        return response()->json($page);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:confirmed,dismissed', 'note' => 'required|string|min:3|max:2000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $insight = DB::table('ndi.insights')->where('id', $id)->lockForUpdate()->first();
            if (!$insight || !$this->visible($access, $this->base())->where('x.id', $id)->exists()) return response()->json(['message' => 'Not found. Newer data may have withdrawn this finding.'], 404);
            if ($this->reviewable($access, [$id]) === []) return response()->json(['message' => 'Only a verifier responsible for this whole area can decide this finding.'], 403);
            if ($insight->status !== 'open') return response()->json(['message' => "This finding is already $insight->status."], 409);
            $change = ['status' => $data['status'], 'review_note' => $data['note'], 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name, 'reviewed_at' => now(), 'updated_at' => now()];
            DB::table('ndi.insights')->where('id', $id)->update($change);
            Audit::log($access, 'insights', $id, 'review', ['status' => 'open', 'assessment' => $insight->assessment], $change, $data['note']);
            return response()->json(['ok' => true]);
        });
    }

    public function scan(Request $request, Insights $insights): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward starts a scan. It also runs every night.'], 403);
        $result = $insights->scan();
        Audit::log($access, 'insights', 'scan', 'scan', null, $result);
        return response()->json($result);
    }

    private function base(): Builder
    {
        return DB::table('ndi.insights as x')->leftJoin('ndi.indicators as i', 'i.id', '=', 'x.indicator_id')->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 'x.geo_level')->on('g.code', '=', 'x.geo_code'));
    }

    /** Confirmed trends of public indicators are for everyone; the rest only inside the caller's own areas. */
    private function visible(NdiAccess $access, Builder $query): Builder
    {
        if ($access->steward) return $query;
        return $query->where(fn ($w) => $w->whereRaw("i.access_level = 'public' AND (x.evidence->>'sample_size')::int >= i.min_public_sample" . ($access->isMember() ? '' : " AND x.status = 'confirmed'"))
            ->orWhere(fn ($q) => $access->constrainArea($q, 'view', 'x.geo_level', 'x.geo_code', 'indicator:i.id', "coalesce(i.access_level, 'internal')")));
    }

    /** @return array<int,int> the ids among $ids the caller may decide */
    private function reviewable(NdiAccess $access, array $ids): array
    {
        if (!$ids) return [];
        return $access->constrainArea($this->base()->whereIn('x.id', $ids), 'verify', 'x.geo_level', 'x.geo_code', 'indicator:i.id', "coalesce(i.access_level, 'internal')")->pluck('x.id', 'x.id')->all();
    }
}
