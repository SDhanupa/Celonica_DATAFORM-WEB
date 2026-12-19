<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The helpdesk (Proposal §19). Anyone signed in can ask; the steward and the managers of the sender's organisation answer.
 * Who sees a request is decided here and again by row-level security on ndi.support_requests.
 */
class NdiSupportController extends Controller
{
    private const KINDS = 'question,problem,access,training,suggestion';

    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['box' => 'nullable|in:mine,desk', 'status' => 'nullable|in:open,answered,closed', 'kind' => 'nullable|in:' . self::KINDS, 'page' => 'nullable|integer|min:1']);
        $days = (int) Settings::get('support_days');
        $desk = ($data['box'] ?? 'mine') === 'desk';
        $query = DB::table('ndi.support_requests as r')->leftJoin('ndi.organizations as o', 'o.id', '=', 'r.organization_id')
            ->select('r.id', 'r.reference', 'r.kind', 'r.subject', 'r.status', 'r.submitted_by_name', 'r.created_at', 'r.updated_at', 'o.name as organization_name')
            ->selectRaw("(SELECT count(*) FROM ndi.support_replies p WHERE p.request_id = r.id) AS replies, (r.status = 'open' AND r.updated_at < now() - make_interval(days => ?)) AS overdue", [$days]);
        if (!$desk) $query->where('r.submitted_by_sub', $access->sub ?? '');
        elseif (!$access->steward) $query->whereIn('r.organization_id', $this->managed($access));
        foreach (['status', 'kind'] as $key) if (!empty($data[$key])) $query->where("r.$key", $data[$key]);
        // The desk works from the longest waiting; a sender looks for the newest.
        if ($desk) $query->orderByRaw("r.status = 'open' DESC")->orderBy('r.updated_at');
        return response()->json($query->orderByDesc('r.id')->paginate(25)->toArray() + ['answer_days' => $days]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = $this->seen($access, $id);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        $mine = $row->submitted_by_sub === $access->sub;
        unset($row->submitted_by_sub);
        return response()->json(['request' => $row, 'mine' => $mine, 'replies' => DB::select('SELECT id, body, from_desk, author_name, created_at FROM ndi.support_replies WHERE request_id = ? ORDER BY id', [$id])]);
    }

    public function store(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->sub) return response()->json(['message' => 'Sign in to ask for help.'], 403);
        $data = $request->validate(['kind' => 'required|in:' . self::KINDS, 'subject' => 'required|string|min:5|max:200', 'body' => 'required|string|min:10|max:5000', 'page' => ['nullable', 'string', 'max:300', 'regex:#^/ndi#']]);
        $row = ['reference' => 'H-' . Str::upper(Str::random(8)), 'organization_id' => ($access->grants()[0] ?? null)?->organization_id, 'submitted_by_sub' => $access->sub, 'submitted_by_name' => $access->name] + $data;
        $id = DB::table('ndi.support_requests')->insertGetId($row);
        Audit::log($access, 'support_requests', $id, 'create', null, ['reference' => $row['reference'], 'kind' => $row['kind']]);
        return response()->json(['id' => $id, 'reference' => $row['reference'], 'answer_days' => (int) Settings::get('support_days')], 201);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['body' => 'required|string|min:2|max:5000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = $this->seen($access, $id, true);
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if ($row->status === 'closed') return response()->json(['message' => 'This request is closed. Send a new one.'], 409);
            $desk = $row->submitted_by_sub !== $access->sub;
            $status = $desk ? 'answered' : 'open';
            DB::table('ndi.support_replies')->insert(['request_id' => $id, 'body' => trim($data['body']), 'from_desk' => $desk, 'author_sub' => $access->sub ?? 'unknown', 'author_name' => $access->name]);
            DB::table('ndi.support_requests')->where('id', $id)->update(['status' => $status, 'updated_at' => now()] + ($desk && !$row->first_answer_at ? ['first_answer_at' => now()] : []));
            Audit::log($access, 'support_requests', $id, 'update', ['status' => $row->status], ['status' => $status]);
            return response()->json(['ok' => true], 201);
        });
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = $this->seen($access, $id);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if ($row->status !== 'closed') {
            DB::table('ndi.support_requests')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
            Audit::log($access, 'support_requests', $id, 'update', ['status' => $row->status], ['status' => 'closed']);
        }
        return response()->json(['ok' => true]);
    }

    private function seen(NdiAccess $access, int $id, bool $lock = false): ?object
    {
        $row = DB::table('ndi.support_requests')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        return $row && ($access->steward || $row->submitted_by_sub === $access->sub || in_array((int) $row->organization_id, $this->managed($access), true)) ? $row : null;
    }

    private function managed(NdiAccess $access): array
    {
        return array_values(array_unique(array_map(fn ($g) => (int) $g->organization_id, array_filter($access->grants(), fn ($g) => $access->manages((int) $g->organization_id)))));
    }
}
