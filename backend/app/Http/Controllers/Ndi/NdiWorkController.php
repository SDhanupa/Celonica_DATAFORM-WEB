<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\Labels;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Sorting;
use App\Services\Ndi\WorkTasks;
use App\Support\SimpleXlsxWriter;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The work breakdown of councils and village plans, and the tasks given to people for it. Tasks are never deleted, only cancelled. */
class NdiWorkController extends Controller
{
    public function items(): JsonResponse
    {
        return response()->json(DB::select('SELECT * FROM ndi.work_items ORDER BY sort_order'));
    }

    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $query = $this->filtered($request, $access);
        $counts = (clone $query)->select(DB::raw('count(*) AS total'))->selectRaw("count(*) FILTER (WHERE k.status IN ('not_started','in_progress','on_hold')) AS open")
            ->selectRaw("count(*) FILTER (WHERE k.status IN ('not_started','in_progress','on_hold') AND k.due_date < current_date) AS overdue")->first();
        $page = $this->sorted($query, $request)->paginate(25);
        $page->getCollection()->transform(fn ($k) => WorkTasks::present($access, $k));
        return response()->json($page->toArray() + ['counts' => array_map('intval', (array) $counts)]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $task = WorkTasks::query($access)->where('k.id', $id)->first();
        if (!$task) return response()->json(['message' => 'Not found.'], 404);
        return response()->json(['task' => WorkTasks::present($access, $task), 'evidence' => Evidence::of($access, 'task', [$id])]);
    }

    /** Whom a task in this division can be given to. Names of colleagues are shown only to people who give out work there. */
    public function people(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20']);
        if (!$access->can('submit', $data['gn_code'], null, 'internal')) return response()->json(['message' => 'You cannot give out tasks in this GN division.'], 403);
        return response()->json(array_map(function ($p) { unset($p->keycloak_sub); return $p; }, WorkTasks::people($data['gn_code'])));
    }

    public function store(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20'] + $this->rules());
        if (!$access->gn($data['gn_code'])) return response()->json(['errors' => ['gn_code' => ['Unknown GN division.']]], 422);
        if (!$access->can('submit', $data['gn_code'], null, 'internal')) return response()->json(['message' => 'You cannot give out tasks in this GN division.'], 403);
        $fields = $this->fields($data, $data['gn_code'], null);
        if ($fields instanceof JsonResponse) return $fields;
        $id = DB::table('ndi.work_tasks')->insertGetId($fields + ['gn_code' => $data['gn_code'], 'created_by_sub' => $access->sub, 'created_by_name' => $access->name]);
        Audit::log($access, 'work_tasks', $id, 'create', null, $fields);
        return response()->json(['id' => $id], 201);
    }

    /** Everything except the GN division, which would change who may read the task, and the status, which has its own step. */
    public function update(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate($this->rules());
        return DB::transaction(function () use ($access, $id, $data) {
            $task = WorkTasks::query($access)->where('k.id', $id)->lock('for update of k')->first();
            if (!$task) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->can('submit', $task->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot change tasks in this GN division.'], 403);
            $fields = $this->fields($data, $task->gn_code, $task);
            if ($fields instanceof JsonResponse) return $fields;
            DB::table('ndi.work_tasks')->where('id', $id)->update($fields + ['updated_at' => now()]);
            Audit::log($access, 'work_tasks', $id, 'update', array_intersect_key((array) $task, $fields), $fields);
            return response()->json(['id' => $id]);
        });
    }

    /** How far the task is, from the person it was given to or from somebody who gives out work in the division. */
    public function progress(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:' . implode(',', WorkTasks::STATUSES), 'completed_on' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'note' => 'nullable|required_if:status,on_hold,cancelled|string|max:3000', 'output' => 'nullable|string|max:2000', 'evidence_url' => 'nullable|url:http,https|max:1000'],
            ['note.required_if' => 'Say why the work stopped.', 'completed_on.before_or_equal' => 'The day it was finished cannot be in the future.']);
        return DB::transaction(function () use ($access, $id, $data) {
            $task = WorkTasks::query($access)->where('k.id', $id)->lock('for update of k')->first();
            if (!$task) return response()->json(['message' => 'Not found.'], 404);
            if (!WorkTasks::present($access, clone $task)->can_update) return response()->json(['message' => 'Only the person who has this task, or somebody who gives out work here, can update it.'], 403);
            $fields = ['status' => $data['status'], 'completed_on' => $data['status'] === 'completed' ? $data['completed_on'] ?? date('Y-m-d') : null]
                + array_filter(array_intersect_key($data, array_flip(['note', 'output', 'evidence_url'])), fn ($v) => $v !== null);
            DB::table('ndi.work_tasks')->where('id', $id)->update($fields + ['updated_at' => now()]);
            Audit::log($access, 'work_tasks', $id, 'status', array_intersect_key((array) $task, $fields), $fields);
            return response()->json(['ok' => true]);
        });
    }

    /** The register as an Excel file, in the columns of the workbook's Task_Register sheet. */
    public function export(Request $request)
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->hasAction('export'), 403, 'Exports need the export permission of an analyst or organisation administrator.');
        $language = $request->query('lang') === 'si' ? 'si' : ($request->query('lang') === 'ta' ? 'ta' : 'en');
        $query = $this->sorted($this->filtered($request, $access), $request);
        $access->constrain($query, 'export', 'k.gn_code', null, "'internal'");
        $xlsx = new SimpleXlsxWriter('Task_Register');
        $xlsx->header(['Task_ID', 'Parent_Work_ID', 'Parent_Work_Name', 'Task_Name', 'Responsible_Organisation', 'Responsible_Person', 'Start_Date', 'Due_Date', 'Status', 'Completed_On', 'Budget_LKR', 'Location_ID', 'Location_Name', 'Beneficiary_Group', 'Output', 'Evidence_or_Link', 'Notes']);
        $rows = 0;
        foreach ($query->lazy(1000) as $k) {
            $name = $language === 'en' ? $k->work_en : ($k->{"work_$language"} ?: $k->work_en);
            $xlsx->row([$k->id, $k->work_id, $name, $k->title, $k->organization, $k->responsible_name, $k->start_date, $k->due_date, Labels::of($k->status, $language, 'task'), $k->completed_on, $k->budget_lkr, $k->gn_code, $k->gn_name_en, $k->beneficiaries, $k->output, $k->evidence_url, $k->note]);
            $rows++;
        }
        Audit::log($access, 'exports', 'work_tasks', 'export', null, $request->query() + ['rows' => $rows]);
        return response()->download($xlsx->finish(), 'ndi_tasks_' . now()->format('Y-m-d_Hi') . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }

    // ── helpers ──────────────────────────────────────────────────────────────
    private function filtered(Request $request, NdiAccess $access): Builder
    {
        $data = $request->validate(['level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20', 'status' => 'nullable|in:open,overdue,' . implode(',', WorkTasks::STATUSES),
            'work_id' => 'nullable|string|max:10', 'plan_id' => 'nullable|integer', 'project_id' => 'nullable|integer', 'organization_id' => 'nullable|integer', 'mine' => 'nullable|boolean', 'q' => 'nullable|string|max:80']);
        $query = WorkTasks::query($access);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        match ($data['status'] ?? null) {
            null => null,
            'open' => $query->whereIn('k.status', WorkTasks::OPEN),
            'overdue' => WorkTasks::late($query),
            default => $query->where('k.status', $data['status']),
        };
        // A step stands for everything below it.
        if (!empty($data['work_id'])) $query->whereRaw('k.work_id IN (WITH RECURSIVE t AS (SELECT work_id FROM ndi.work_items WHERE work_id = ? UNION ALL SELECT i.work_id FROM ndi.work_items i JOIN t ON i.parent_id = t.work_id) SELECT work_id FROM t)', [$data['work_id']]);
        foreach (['plan_id', 'project_id'] as $key) if (!empty($data[$key])) $query->where("k.$key", $data[$key]);
        if (!empty($data['organization_id'])) $query->where('k.responsible_organization_id', $data['organization_id']);
        if (!empty($data['mine'])) $query->where('k.responsible_sub', $access->sub ?? '');
        if (!empty($data['q'])) $query->where(fn ($w) => $w->where('k.title', 'ilike', '%' . $data['q'] . '%')->orWhere('k.responsible_name', 'ilike', '%' . $data['q'] . '%'));
        return $query;
    }

    private function sorted(Builder $query, Request $request): Builder
    {
        Sorting::by($query, $request, ['title' => 'lower(k.title)', 'gn' => 'u.name_en', 'due' => 'k.due_date', 'status' => Sorting::scale('k.status', ...WorkTasks::STATUSES), 'budget' => 'k.budget_lkr']);
        return $query->orderByRaw("k.status IN ('completed','cancelled')")->orderBy('k.due_date')->orderBy('k.id');
    }

    private function rules(): array
    {
        return ['work_id' => 'required|string|max:10', 'title' => 'required|string|max:300', 'plan_id' => 'nullable|integer', 'project_id' => 'nullable|integer',
            'responsible_organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id', 'responsible_member_id' => 'nullable|integer', 'responsible_name' => 'nullable|string|max:200',
            'start_date' => 'nullable|date_format:Y-m-d', 'due_date' => 'required|date_format:Y-m-d|after_or_equal:start_date', 'budget_lkr' => 'nullable|numeric|min:0|max:1000000000000',
            'beneficiaries' => 'nullable|string|max:1000', 'output' => 'nullable|string|max:2000', 'note' => 'nullable|string|max:3000', 'evidence_url' => 'nullable|url:http,https|max:1000'];
    }

    /** The checked fields to store, or the answer that says what is wrong. */
    private function fields(array $data, string $gnCode, ?object $old): array|JsonResponse
    {
        $wrong = fn (string $field, string $why) => response()->json(['errors' => [$field => [$why]]], 422);
        $type = DB::table('ndi.work_items')->where('work_id', $data['work_id'])->value('work_type');
        if (!in_array($type, WorkTasks::LEVELS, true)) return $wrong('work_id', 'Choose the activity, action or task of the work breakdown this belongs to.');
        $plan = empty($data['plan_id']) ? null : DB::table('ndi.development_plans')->where(['id' => $data['plan_id'], 'gn_code' => $gnCode])->first();
        if (!empty($data['plan_id']) && !$plan) return $wrong('plan_id', 'This plan belongs to another GN division.');
        if ($plan?->status === 'closed' && $plan->id !== $old?->plan_id) return $wrong('plan_id', 'This plan is closed.');
        if (!empty($data['project_id'])) {
            $project = DB::table('ndi.projects as p')->where('p.id', $data['project_id'])->whereExists(fn ($q) => $q->selectRaw('1')->from('ndi.project_locations as l')->whereColumn('l.project_id', 'p.id')->where('l.gn_code', $gnCode))->first(['p.plan_id']);
            if (!$project) return $wrong('project_id', 'This project does not work in this GN division.');
            if ($plan && $project->plan_id !== null && $project->plan_id !== $plan->id) return $wrong('project_id', 'This project carries out another plan.');
        }

        // A task is work somebody answers for (Type_Definitions): an account, a person named by hand, or an organisation.
        $person = ['responsible_sub' => null, 'responsible_name' => trim((string) ($data['responsible_name'] ?? '')) ?: null];
        $organization = $data['responsible_organization_id'] ?? null;
        if (!empty($data['responsible_member_id'])) {
            $member = WorkTasks::people($gnCode, (int) $data['responsible_member_id'])[0] ?? null;
            if (!$member) return $wrong('responsible_member_id', 'Choose somebody whose organisation works in this GN division.');
            if ($organization !== null && (int) $organization !== (int) $member->organization_id) return $wrong('responsible_member_id', 'This person belongs to another organisation.');
            $person = ['responsible_sub' => $member->keycloak_sub, 'responsible_name' => $member->name];
            $organization = $member->organization_id;
        } elseif ($old?->responsible_sub && $person['responsible_name'] === $old->responsible_name && $organization == $old->responsible_organization_id) {
            $person['responsible_sub'] = $old->responsible_sub;
        }
        if ($person['responsible_name'] === null && $organization === null) return $wrong('responsible_name', 'Say which organisation or person does the work.');
        $optional = ['plan_id', 'project_id', 'start_date', 'budget_lkr', 'beneficiaries', 'output', 'note', 'evidence_url'];
        return ['work_id' => $data['work_id'], 'title' => trim($data['title']), 'due_date' => $data['due_date'], 'responsible_organization_id' => $organization]
            + $person + array_merge(array_fill_keys($optional, null), array_intersect_key($data, array_flip($optional)));
    }
}
