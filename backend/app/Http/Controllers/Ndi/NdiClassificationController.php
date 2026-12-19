<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\ComponentLinks;
use App\Services\Ndi\NdiAccess;
use App\Support\SimpleXlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Items the Administration master does not have yet, above all the Process, Time and Management components (Proposal §4).
 *
 * NDI never writes the master and never makes up a code. A proposal is reviewed here, exported in the master's own Excel
 * layout, added by whoever maintains the master, and then closed with the CEYCODE it received.
 */
class NdiClassificationController extends Controller
{
    private const MAX_LEVEL = 8;

    public function index(Request $request): JsonResponse
    {
        $access = $this->proposer($request);
        $data = $request->validate(['status' => 'nullable|in:pending,approved,rejected,added', 'section' => 'nullable|string|max:20']);
        $page = DB::table('ndi.classification_proposals as p')
            ->leftJoin('public.administrations as a', 'a.ceycode', '=', 'p.parent_ceycode')->leftJoin('ndi.classification_proposals as pp', 'pp.id', '=', 'p.parent_proposal_id')
            ->select('p.*', DB::raw('coalesce(a.name_en, pp.name_en) AS parent_en'), DB::raw('coalesce(a.name_si, pp.name_si) AS parent_si'), DB::raw('coalesce(a.name_ta, pp.name_ta) AS parent_ta'), 'pp.status as parent_status')
            // The master may already have the item, added by its own maintainers.
            ->selectRaw("(SELECT m.ceycode FROM public.administrations m WHERE m.section = p.section AND m.cey_level = p.cey_level AND m.ceycode IS NOT NULL AND lower(btrim(m.name_en)) = lower(btrim(p.name_en)) ORDER BY m.excel_row LIMIT 1) AS master_match")
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('p.status', $v))->when($data['section'] ?? null, fn ($q, $v) => $q->where('p.section', $v))
            ->orderBy('p.section')->orderBy('p.cey_level')->orderBy('p.id')->paginate(50);
        $counts = DB::select('SELECT section, status, count(*) AS n FROM ndi.classification_proposals GROUP BY 1, 2');
        return response()->json(['page' => $page, 'counts' => $counts, 'in_master' => ComponentLinks::present(), 'can_review' => $access->steward, 'sub' => $access->sub]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $access = $this->proposer($request);
        $data = $request->validate(['section' => 'required|in:' . implode(',', array_column(ComponentLinks::COMPONENTS, 'section')), 'parent_ceycode' => 'nullable|string|max:6|prohibits:parent_proposal_id', 'parent_proposal_id' => 'nullable|integer',
            'name_en' => 'required|string|min:2|max:300', 'name_si' => 'nullable|string|max:300', 'name_ta' => 'nullable|string|max:300', 'definition' => 'nullable|string|max:4000',
            'rationale' => 'required|string|min:10|max:2000', 'evidence' => 'nullable|string|max:2000', 'kb_record_id' => 'nullable|integer|exists:pgsql.ndi.kb_records,id']);
        return DB::transaction(function () use ($access, $data, $id) {
            $old = $id ? DB::table('ndi.classification_proposals')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
            if ($old && $old->status !== 'pending') return response()->json(['message' => "This proposal is already $old->status."], 409);
            if ($old && $old->proposed_by_sub !== $access->sub && !$access->steward) return response()->json(['message' => 'Only the person who proposed it, or the steward, can change it.'], 403);

            $parent = null;
            if (!empty($data['parent_ceycode'])) $parent = DB::table('public.administrations')->where('ceycode', $data['parent_ceycode'])->first(['section', 'cey_level']);
            elseif (!empty($data['parent_proposal_id'])) $parent = DB::table('ndi.classification_proposals')->where('id', $data['parent_proposal_id'])->where('status', '<>', 'rejected')->where('id', '<>', $id ?? 0)->first(['section', 'cey_level']);
            $hasParent = !empty($data['parent_ceycode']) || !empty($data['parent_proposal_id']);
            if ($hasParent && (!$parent || $parent->section !== $data['section'])) return response()->json(['errors' => ['parent_ceycode' => ["Choose a parent in the {$data['section']} component."]]], 422);
            $level = $parent ? (int) $parent->cey_level + 1 : 1;
            if ($level > self::MAX_LEVEL) return response()->json(['errors' => ['parent_ceycode' => ['The classification has eight levels; this parent is already at the last one.']]], 422);
            if ($old && $old->cey_level !== $level && DB::table('ndi.classification_proposals')->where('parent_proposal_id', $id)->exists()) return response()->json(['message' => 'It has sub-items. Move or remove them before changing its level.'], 409);

            $name = mb_strtolower(trim($data['name_en']));
            $existing = DB::table('public.administrations')->where('section', $data['section'])->where('parent_ceycode', $data['parent_ceycode'] ?? null)->whereRaw('lower(btrim(name_en)) = ?', [$name])->where('cey_level', $level)->value('ceycode');
            if ($existing && empty($data['parent_proposal_id'])) return response()->json(['message' => "The master already has this item: $existing."], 409);
            $twin = DB::table('ndi.classification_proposals')->where(['section' => $data['section'], 'parent_ceycode' => $data['parent_ceycode'] ?? null, 'parent_proposal_id' => $data['parent_proposal_id'] ?? null])
                ->whereRaw('lower(btrim(name_en)) = ?', [$name])->where('status', '<>', 'rejected')->where('id', '<>', $id ?? 0)->first();
            if ($twin) return response()->json(['message' => "This item is already proposed (#$twin->id, $twin->status)."], 409);

            $fields = $data + ['parent_ceycode' => null, 'parent_proposal_id' => null] + ['cey_level' => $level, 'updated_at' => now()];
            if ($old) DB::table('ndi.classification_proposals')->where('id', $id)->update($fields);
            else $id = DB::table('ndi.classification_proposals')->insertGetId($fields + ['proposed_by_sub' => $access->sub ?? 'unknown', 'proposed_by_name' => $access->name]);
            Audit::log($access, 'classification_proposals', $id, $old ? 'update' : 'propose', $old ? (array) $old : null, $fields);
            return response()->json(DB::table('ndi.classification_proposals')->find($id), $old ? 200 : 201);
        });
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['status' => 'required|in:approved,rejected', 'note' => 'nullable|required_if:status,rejected|string|max:2000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::table('ndi.classification_proposals')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if ($row->status !== 'pending') return response()->json(['message' => "This proposal is already $row->status."], 409);
            if ($data['status'] === 'approved' && $row->parent_proposal_id && !in_array(DB::table('ndi.classification_proposals')->where('id', $row->parent_proposal_id)->value('status'), ['approved', 'added'], true)) return response()->json(['message' => 'Approve its parent item first.'], 409);
            if ($data['status'] === 'rejected' && DB::table('ndi.classification_proposals')->where('parent_proposal_id', $id)->where('status', '<>', 'rejected')->exists()) return response()->json(['message' => 'It has sub-items. Decide those first.'], 409);
            $change = ['status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name, 'reviewed_at' => now(), 'updated_at' => now()];
            DB::table('ndi.classification_proposals')->where('id', $id)->update($change);
            Audit::log($access, 'classification_proposals', $id, 'review', ['status' => 'pending'], $change, $data['note'] ?? null);
            return response()->json(DB::table('ndi.classification_proposals')->find($id));
        });
    }

    /** The approved items in the layout of the Administration workbook. Codes stay blank: the master's maintainers allocate them. */
    public function export(Request $request)
    {
        $access = $this->steward($request);
        $rows = DB::select("SELECT p.*, pp.name_en AS parent_name, pp.added_ceycode AS parent_added FROM ndi.classification_proposals p LEFT JOIN ndi.classification_proposals pp ON pp.id = p.parent_proposal_id WHERE p.status = 'approved' ORDER BY p.section, p.cey_level, p.id");
        if (!$rows) return response()->json(['message' => 'No approved items are waiting to be added.'], 404);
        $columns = ['Id', 'Excel row', 'Section', 'Category', 'Linked category number', 'Linked category name', 'CEYCODE', 'Parent CEYCODE', 'CCODE', 'Code', 'Name (Sinhala)', 'Name (English)', 'Name (Tamil)', 'Province', 'District', 'DS', 'Level', 'Geo level', 'Parent',
            'Status', 'Verified by', 'Verified at', 'CEY level', 'Namespace', 'Canonical English', 'Mnemonic', 'Serial36', 'Legacy code', 'Source code', 'Code status', 'Validation notes', 'Extra 1', 'Extra 2', 'Extra 3', 'Extra 4'];
        $xlsx = new SimpleXlsxWriter('Administration');
        $xlsx->header($columns);
        foreach ($rows as $r) {
            $parent = $r->parent_ceycode ?? $r->parent_added;
            $note = trim($r->rationale . ($r->definition ? " Definition: $r->definition" : '') . ($r->parent_proposal_id && !$parent ? " Parent: NDI proposal #$r->parent_proposal_id \"$r->parent_name\"." : ''));
            $cells = ['Section' => $r->section, 'Parent CEYCODE' => $parent, 'Name (Sinhala)' => $r->name_si, 'Name (English)' => $r->name_en, 'Name (Tamil)' => $r->name_ta, 'Level' => "Level $r->cey_level",
                'Status' => 'Pending', 'CEY level' => $r->cey_level, 'Canonical English' => $r->name_en, 'Validation notes' => $note, 'Extra 1' => "NDI proposal #$r->id"];
            $xlsx->row(array_map(fn ($title) => $cells[$title] ?? null, $columns));
        }
        DB::table('ndi.classification_proposals')->whereIn('id', array_map(fn ($r) => $r->id, $rows))->update(['exported_at' => now()]);
        Audit::log($access, 'classification_proposals', 'export', 'export', null, ['items' => count($rows)]);
        return response()->download($xlsx->finish(), 'administration_additions_' . now()->format('Y-m-d_Hi') . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }

    /** The master has the item now: the proposal is closed with the code it received there. */
    public function added(Request $request, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $ceycode = strtoupper(trim($request->validate(['ceycode' => 'required|string|max:6'])['ceycode']));
        return DB::transaction(function () use ($access, $id, $ceycode) {
            $row = DB::table('ndi.classification_proposals')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if ($row->status !== 'approved') return response()->json(['message' => 'Only an approved proposal can be closed as added.'], 409);
            $item = DB::table('public.administrations')->where('ceycode', $ceycode)->first(['section', 'name_en']);
            if (!$item || $item->section !== $row->section) return response()->json(['errors' => ['ceycode' => ["The master has no $row->section item with this CEYCODE."]]], 422);
            if (DB::table('ndi.classification_proposals')->where('added_ceycode', $ceycode)->exists()) return response()->json(['errors' => ['ceycode' => ['Another proposal was already closed with this CEYCODE.']]], 422);
            DB::table('ndi.classification_proposals')->where('id', $id)->update(['status' => 'added', 'added_ceycode' => $ceycode, 'updated_at' => now()]);
            Audit::log($access, 'classification_proposals', $id, 'added', ['status' => 'approved'], ['status' => 'added', 'added_ceycode' => $ceycode]);
            return response()->json(['ok' => true, 'name_in_master' => $item->name_en]);
        });
    }

    private function proposer(Request $request): NdiAccess
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->hasAction('propose'), 403, 'You cannot propose classification items.');
        return $access;
    }

    private function steward(Request $request): NdiAccess
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward decides classification proposals.');
        return $access;
    }
}
