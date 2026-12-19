<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\ItemFacts;
use App\Services\Ndi\ItemProfile;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Data Item Detail: one Administration item in one GN division (ItemProfile, ItemFacts). */
class NdiItemController extends Controller
{
    public function __construct(private ItemFacts $facts) {}

    public function show(Request $request, string $ceycode, string $gn): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $dossier = ItemProfile::dossier($access, $ceycode, $gn);
        if (!$dossier) return response()->json(['message' => 'No such item or GN division.'], 404);
        Audit::restricted($access, 'item_facts', collect($dossier['sections'])->flatMap(fn ($s) => $s['fields'])->pluck('fact')->filter()->map(fn ($f) => (object) $f), "$ceycode:$gn");
        return response()->json($dossier);
    }

    /** Every version of one field, newest first, with its verification log and evidence files. */
    public function history(Request $request, string $ceycode, string $gn, string $field): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $def = ItemProfile::field($field);
        if (!$def) return response()->json(['message' => 'Unknown profile field.'], 404);
        if ($def['access'] !== 'public' && !$access->can('view', $gn, $ceycode, $def['access'])) return response()->json(['message' => 'This field is outside your access scope.'], 403);

        $versions = DB::select(<<<'SQL'
            SELECT f.*, s.code AS source_code, s.name AS source_name, (SELECT count(*) FROM ndi.evidence_links l WHERE l.item_fact_id = f.id) AS evidence_count
            FROM ndi.item_facts f LEFT JOIN ndi.data_sources s ON s.id = f.source_id
            WHERE f.ceycode = ? AND f.gn_code = ? AND f.field_key = ? ORDER BY f.created_at DESC, f.id DESC LIMIT 50
            SQL, [$ceycode, $gn, $field]);
        $ids = array_column($versions, 'id');
        $log = $evidence = [];
        if ($ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $log = DB::select("SELECT l.item_fact_id, l.from_status, l.to_status, l.actor_name, l.comment, l.created_at, org.name AS organization_name
                FROM ndi.verification_log l LEFT JOIN ndi.organizations org ON org.id = l.organization_id WHERE l.item_fact_id IN ($marks) ORDER BY l.created_at DESC, l.id DESC", $ids);
            $evidence = Evidence::of($access, 'item_fact', $ids, $ceycode);
        }
        return response()->json([
            'field' => ['key' => $field] + $def,
            'versions' => array_map(function ($v) use ($access, $log, $evidence) {
                return ItemProfile::present($v) + ['state' => ItemProfile::state($v, true, (int) $v->evidence_count),
                    'settable' => ItemProfile::settable($access, $v, (int) $v->evidence_count),
                    'log' => array_values(array_filter($log, fn ($l) => $l->item_fact_id === $v->id)),
                    'evidence' => array_values(array_filter($evidence, fn ($e) => $e->owner_id === $v->id))];
            }, $versions),
        ]);
    }

    public function store(Request $request, string $ceycode, string $gn): JsonResponse
    {
        $data = $request->validate([
            'field_key' => 'required|string|max:40',
            'value' => 'nullable',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'missing_reason' => 'nullable|string|in:' . implode(',', ItemProfile::MISSING),
            'source_id' => 'nullable|integer',
            'source_note' => 'nullable|string|max:500',
            'method' => 'nullable|string|in:survey,field_visit,administrative_record,census,community_meeting,import',
            'collected_on' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:1000',
        ]);
        if (is_array($data['value'] ?? null)) return response()->json(['message' => 'Enter a single value.', 'errors' => ['value' => ['Enter a single value.']]], 422);
        $row = $this->facts->submit(NdiAccess::fromRequest($request), $ceycode, $gn, $data['field_key'], $data);
        return response()->json(ItemProfile::present($row), 201);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|string', 'comment' => 'nullable|string|max:1000']);
        return response()->json(ItemProfile::present($this->facts->verify(NdiAccess::fromRequest($request), $id, $data['status'], $data['comment'] ?? null)));
    }

    /** Current facts waiting for the caller to review: inside their verify scope, not their own, with something to check against. */
    public function queue(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->hasAction('verify')) return response()->json(['data' => [], 'total' => 0]);
        $query = DB::table('ndi.item_facts as f')
            ->join('public.administrations as a', 'a.ceycode', '=', 'f.ceycode')
            ->join('ndi.gn_units as g', 'g.gn_code', '=', 'f.gn_code')
            ->where('f.is_current', true)->where('f.status', 'unverified')
            ->where('f.collected_by_sub', '<>', $access->sub ?? '')
            ->where(fn ($q) => $q->whereNotNull('f.missing_reason')->orWhereNotNull('f.source_id')
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('ndi.evidence_links as e')->whereColumn('e.item_fact_id', 'f.id')));
        if (!$access->steward) $access->constrain($query, 'verify', 'f.gn_code', 'f.ceycode', 'f.access_level');
        $total = (clone $query)->count();
        $rows = $query->orderBy('f.created_at')->limit(200)
            ->get(['f.id', 'f.ceycode', 'f.gn_code', 'f.field_key', 'f.value_text', 'f.value_numeric', 'f.latitude', 'f.longitude', 'f.unit', 'f.missing_reason',
                'f.collected_by_name', 'f.created_at', 'a.name_en AS item_name_en', 'a.name_si AS item_name_si', 'a.name_ta AS item_name_ta', 'a.section',
                'g.name_en AS gn_name_en', 'g.name_si AS gn_name_si', 'g.name_ta AS gn_name_ta']);
        foreach ($rows as $r) $r->field_label = ItemProfile::field($r->field_key)['label_en'] ?? $r->field_key;
        return response()->json(['data' => $rows, 'total' => $total]);
    }
}
