<?php

namespace App\Http\Controllers;

use App\Models\Administration;
use App\Services\AdministrationCategoryLink;
use App\Services\AdministrationGnSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAdministrationController extends Controller
{
    private const SORTABLE = ['id', 'section', 'category', 'province', 'district', 'ds', 'ccode', 'code', 'name_si', 'name_en', 'name_ta', 'geo_level', 'level', 'parent', 'excel_row', 'ceycode', 'parent_ceycode', 'verification_status'];

    private function authorizeAdmin(Request $request): void
    {
        $admin = $request->attributes->get('current_admin');
        abort_unless($admin instanceof \App\Models\Admin && $admin->is_active && $admin->role === 'super_admin', 403);
    }

    private function rules(): array
    {
        return [
            'section' => 'required|string|max:40',
            'category' => 'nullable|string|max:40',
            'province' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'ds' => 'nullable|string|max:120',
            'ccode' => 'nullable|string|max:64',
            'code' => 'nullable|string|max:64',
            'name_si' => 'nullable|string|max:2000',
            'name_en' => 'nullable|string|max:2000',
            'name_ta' => 'nullable|string|max:2000',
            'geo_level' => 'nullable|string|max:120',
            'level' => 'nullable|string|max:20',
            'parent' => 'nullable|string|max:255',
            'extra_1' => 'nullable|string|max:2000',
            'extra_2' => 'nullable|string|max:64',
            'extra_3' => 'nullable|string|max:64',
            'extra_4' => 'nullable|string|max:64',
            // blank = link automatically from section / level / code
            'category_number' => 'nullable|string|max:64',
            'verification_status' => 'nullable|string|in:' . implode(',', Administration::STATUSES),
        ];
    }

    private function clean(array $data): array
    {
        foreach (Administration::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                $data[$field] = $value === '' ? null : $value;
            }
        }
        abort_if(empty($data['section']), 422, 'Section is required.');
        abort_if(empty($data['name_si']) && empty($data['name_en']) && empty($data['name_ta']), 422, 'Enter at least one name.');
        return $data;
    }

    // Search / filters / sort shared by the table and the Excel export, so both pick the same rows.
    private function listQuery(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:200',
            'section' => 'nullable|string|max:40',
            'level' => 'nullable|string|max:20',
            'category' => 'nullable|string|max:40',
            'status' => 'nullable|string|max:20',
            'category_id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:25,50,100',
            'sort' => 'nullable|string|in:' . implode(',', self::SORTABLE),
            'dir' => 'nullable|string|in:asc,desc',
        ]);

        $query = Administration::query();
        if (!empty($data['section'])) $query->where('section', $data['section']);
        if (!empty($data['level'])) $query->where('level', $data['level']);
        if (!empty($data['category'])) {
            $data['category'] === '(none)' ? $query->whereNull('category') : $query->where('category', $data['category']);
        }
        if (!empty($data['category_id'])) $query->where('category_id', $data['category_id']);
        if (!empty($data['status'])) {
            $data['status'] === '(none)' ? $query->whereNull('verification_status') : $query->where('verification_status', $data['status']);
        }
        if (!empty($data['q'])) {
            $term = trim($data['q']);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function ($w) use ($term, $like) {
                $w->where('ccode', $term)->orWhere('code', $term)->orWhere('ceycode', $term)->orWhere('parent_ceycode', $term)
                  ->orWhere('ccode', 'ilike', $like)->orWhere('code', 'ilike', $like)->orWhere('ceycode', 'ilike', $like)
                  ->orWhere('name_si', 'ilike', $like)->orWhere('name_en', 'ilike', $like)->orWhere('name_ta', 'ilike', $like)
                  ->orWhere('parent', 'ilike', $like)->orWhere('geo_level', 'ilike', $like)->orWhere('extra_1', 'ilike', $like)->orWhere('category', 'ilike', $like)
                  ->orWhere('province', 'ilike', $like)->orWhere('district', 'ilike', $like)->orWhere('ds', 'ilike', $like);
                if (ctype_digit($term)) $w->orWhere('id', (int) $term);
            });
        }

        return $query->orderBy($data['sort'] ?? 'excel_row', $data['dir'] ?? 'asc')->orderBy('id');
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $page = $this->listQuery($request)->with(['linkedCategory:id,number,name_en,name_si', 'verifier:id,name,email'])
            ->paginate((int) $request->input('per_page', 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (Administration $row) => $this->present($row))->all(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ])->header('Cache-Control', 'no-store');
    }

    // Every category (the Location tree) with how many Administration rows link to it.
    public function categories(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'q' => 'nullable|string|max:200',
            'links' => 'nullable|string|in:linked,unlinked',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:25,50,100',
            'sort' => 'nullable|string|in:number,code,name_si,name_en,name_ta,parent_code,linked_count',
            'dir' => 'nullable|string|in:asc,desc',
        ]);

        $counts = DB::table('administrations')->whereNotNull('category_id')
            ->select('category_id', DB::raw('count(*) AS linked_count'))->groupBy('category_id');
        $query = DB::table('categories AS c')
            ->leftJoinSub($counts, 'l', 'l.category_id', '=', 'c.id')
            ->select('c.id', 'c.parent_id', 'c.number', 'c.code', 'c.name_si', 'c.name_en', 'c.name_ta', 'c.parent_code', 'c.slug',
                'c.description_en', 'c.description_si', 'c.description_ta', 'c.image_path', 'c.sort_order',
                DB::raw('coalesce(l.linked_count, 0) AS linked_count'));

        if (($data['links'] ?? null) === 'linked') $query->whereNotNull('l.category_id');
        if (($data['links'] ?? null) === 'unlinked') $query->whereNull('l.category_id');
        if (!empty($data['q'])) {
            $term = trim($data['q']);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function ($w) use ($term, $like) {
                $w->where('c.number', $term)->orWhere('c.number', 'like', $term . '.%')->orWhere('c.code', $term)
                  ->orWhere('c.name_si', 'ilike', $like)->orWhere('c.name_en', 'ilike', $like)->orWhere('c.name_ta', 'ilike', $like)
                  ->orWhere('c.slug', 'ilike', $like);
            });
        }

        $sort = $data['sort'] ?? 'number';
        $dir = $data['dir'] ?? 'asc';
        if ($sort === 'number') {
            // 1.2 before 1.10: compare the parts as numbers; rows without a number go last
            $query->orderByRaw("string_to_array(c.number, '.')::int[] $dir NULLS LAST");
        } else {
            $query->orderBy($sort === 'linked_count' ? 'linked_count' : "c.$sort", $dir);
        }
        $page = $query->orderBy('c.id')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'summary' => [
                'categories' => DB::table('categories')->count(),
                'linked' => DB::table('administrations')->whereNotNull('category_id')->distinct()->count('category_id'),
                'rows_linked' => DB::table('administrations')->whereNotNull('category_id')->count(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    // What deleting a category takes with it. Deleting cascades to every sub-category and to their
    // answers and submissions; questions and Administration links are kept but lose the category.
    public function categoryDeleteImpact(Request $request, string $id)
    {
        $this->authorizeAdmin($request);
        abort_unless(ctype_digit($id), 404);
        abort_unless(DB::table('categories')->where('id', $id)->exists(), 404);

        $tree = 'WITH RECURSIVE t AS (SELECT id FROM categories WHERE id = ? UNION ALL SELECT c.id FROM categories c JOIN t ON c.parent_id = t.id)';
        $count = fn (string $table) => (int) DB::selectOne("$tree SELECT count(*) AS n FROM $table WHERE category_id IN (SELECT id FROM t)", [$id])->n;

        return response()->json([
            'sub_categories' => (int) DB::selectOne("$tree SELECT count(*) - 1 AS n FROM t", [$id])->n,
            'answers' => $count('village_topic_answers'),
            'submissions' => $count('category_submissions'),
            'questions' => $count('questions'),
            'admin_rows' => $count('administrations'),
        ])->header('Cache-Control', 'no-store');
    }

    // Excel (.xlsx) of the rows the table shows: same search, filters and sort, every column.
    public function export(Request $request)
    {
        $this->authorizeAdmin($request);
        @set_time_limit(300);
        $query = $this->listQuery($request);

        $categories = DB::table('categories')->get(['id', 'number', 'name_en', 'name_si'])
            ->mapWithKeys(fn ($c) => [$c->id => [$c->number, $c->name_en ?: $c->name_si]]);
        $admins = DB::table('admins')->get(['id', 'name', 'email'])->mapWithKeys(fn ($a) => [$a->id => $a->name ?: $a->email]);

        // CCODE = letter code (W, WCCAD); Code = dotted number (1.1.1.1.1), as on the page.
        $columns = [
            'Id' => fn ($r) => $r->id, 'Excel row' => fn ($r) => $r->excel_row, 'Section' => 'section', 'Category' => 'category',
            'Linked category number' => fn ($r) => $categories[$r->category_id][0] ?? null,
            'Linked category name' => fn ($r) => $categories[$r->category_id][1] ?? null,
            'CEYCODE' => 'ceycode', 'Parent CEYCODE' => 'parent_ceycode', 'CCODE' => 'ccode', 'Code' => 'code',
            'Name (Sinhala)' => 'name_si', 'Name (English)' => 'name_en', 'Name (Tamil)' => 'name_ta',
            'Province' => 'province', 'District' => 'district', 'DS' => 'ds', 'Level' => 'level', 'Geo level' => 'geo_level', 'Parent' => 'parent',
            'Status' => 'verification_status',
            'Verified by' => fn ($r) => $r->verified_by ? ($admins[$r->verified_by] ?? null) : null,
            'Verified at' => fn ($r) => $r->verified_at?->format('Y-m-d H:i'),
            'CEY level' => fn ($r) => $r->cey_level, 'Namespace' => 'namespace', 'Canonical English' => 'canonical_en',
            'Mnemonic' => 'mnemonic', 'Serial36' => 'serial36', 'Legacy code' => 'legacy_code', 'Source code' => 'source_code',
            'Code status' => 'code_status', 'Validation notes' => 'validation_notes',
            'Extra 1' => 'extra_1', 'Extra 2' => 'extra_2', 'Extra 3' => 'extra_3', 'Extra 4' => 'extra_4',
        ];

        $xlsx = new \App\Support\SimpleXlsxWriter('Administration');
        $xlsx->header(array_keys($columns));
        foreach ($query->lazy(2000) as $row) {
            $xlsx->row(array_map(fn ($get) => is_string($get) ? $row->$get : $get($row), array_values($columns)));
        }
        $path = $xlsx->finish();

        return response()->download($path, 'administration_data_' . now()->format('Y-m-d_Hi') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    public function filters(Request $request)
    {
        $this->authorizeAdmin($request);
        return response()->json([
            'total' => Administration::count(),
            'sections' => DB::table('administrations')->select('section', DB::raw('count(*) as count'))->groupBy('section')->orderBy('section')->get(),
            'levels' => DB::table('administrations')->whereNotNull('level')->distinct()->orderBy('level')->pluck('level'),
            'categories' => DB::table('administrations')->whereNotNull('category')->select('category', DB::raw('count(*) as count'))->groupBy('category')->orderBy('category')->get(),
            'statuses' => DB::table('administrations')->whereNotNull('verification_status')->select('verification_status as status', DB::raw('count(*) as count'))->groupBy('verification_status')->orderBy('verification_status')->get(),
        ])->header('Cache-Control', 'no-store');
    }

    // Category GN rows are mirrored into GN mapping (and the tables that copy GN codes), so the
    // main GN page dropdowns follow every add / edit made here. See AdministrationGnSync.
    private function present(Administration $row): array
    {
        $category = $row->relationLoaded('linkedCategory') ? $row->linkedCategory : $row->linkedCategory()->first();
        $verifier = $row->relationLoaded('verifier') ? $row->verifier : $row->verifier()->first();
        return array_merge($row->withoutRelations()->toArray(), [
            'category_number' => $category?->number,
            'category_name' => $category ? ($category->name_en ?: $category->name_si) : null,
            'verified_by_name' => $verifier ? ($verifier->name ?: $verifier->email) : null,
        ]);
    }

    // Category link: a number typed in the form wins; blank links automatically (AdministrationCategoryLink).
    private function withCategoryLink(array $data): array
    {
        $typed = trim((string) ($data['category_number'] ?? ''));
        unset($data['category_number']);
        $data['category_id'] = $typed !== ''
            ? AdministrationCategoryLink::idForNumber($typed)
            : AdministrationCategoryLink::idFor($data);
        abort_if($typed !== '' && $data['category_id'] === null, 422, "There is no category with number $typed.");
        return $data;
    }

    // Verified records who set it and when; any other status clears that. Re-saving a Verified row keeps
    // the original verifier.
    private function withStatus(?Administration $row, array $data, \App\Models\Admin $admin): array
    {
        if (!array_key_exists('verification_status', $data)) return $data;
        $status = $data['verification_status'] ?: null;
        $data['verification_status'] = $status;
        if ($status === 'Verified') {
            if ($row?->verification_status !== 'Verified') { $data['verified_by'] = $admin->id; $data['verified_at'] = now(); }
        } else {
            $data['verified_by'] = null; $data['verified_at'] = null;
        }
        return $data;
    }

    private function save(?Administration $row, array $data, \App\Models\Admin $admin): array
    {
        $data = $this->withStatus($row, $this->withCategoryLink($data), $admin);
        $sync = new AdministrationGnSync();
        $saved = DB::transaction(function () use ($sync, $row, $data) {
            $data = $sync->beforeSave($row, $data);
            $row ? $row->update($data) : $row = Administration::create($data);
            $sync->refreshAdministrationColumns();
            return $row->fresh();
        });
        $sync->clearCaches();
        return [$saved, $sync->messages()];
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin($request);
        [$row, $messages] = $this->save(null, $this->clean($request->validate($this->rules())), $request->attributes->get('current_admin'));
        return response()->json(['data' => $this->present($row), 'gn_sync' => $messages], 201);
    }

    public function update(Request $request, string $id)
    {
        $this->authorizeAdmin($request);
        abort_unless(ctype_digit($id), 404);
        $row = Administration::findOrFail($id);
        [$row, $messages] = $this->save($row, $this->clean($request->validate($this->rules())), $request->attributes->get('current_admin'));
        return response()->json(['data' => $this->present($row), 'gn_sync' => $messages]);
    }

    public function destroy(Request $request, string $id)
    {
        $this->authorizeAdmin($request);
        abort_unless(ctype_digit($id), 404);
        $row = Administration::findOrFail($id);
        $sync = new AdministrationGnSync();
        $sync->noteDeleted([$row]);
        $row->delete();
        return response()->json(['message' => 'Deleted.', 'gn_sync' => $sync->messages()]);
    }

    public function bulkDelete(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer']);
        $sync = new AdministrationGnSync();
        $sync->noteDeleted(Administration::whereIn('id', $data['ids'])->get());
        $deleted = Administration::whereIn('id', $data['ids'])->delete();
        return response()->json(['deleted' => $deleted, 'gn_sync' => $sync->messages()]);
    }

    // Set the status of the ticked rows. Rows already Verified keep their original verifier.
    public function bulkStatus(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer',
            'status' => 'required|string|in:' . implode(',', Administration::STATUSES),
        ]);
        $admin = $request->attributes->get('current_admin');
        $rows = Administration::whereIn('id', $data['ids']);

        $changed = DB::transaction(function () use ($rows, $data, $admin) {
            if ($data['status'] === 'Verified') {
                return (clone $rows)->where(fn ($q) => $q->whereNull('verification_status')->orWhere('verification_status', '<>', 'Verified'))
                    ->update(['verification_status' => 'Verified', 'verified_by' => $admin->id, 'verified_at' => now(), 'updated_at' => now()]);
            }
            return (clone $rows)->where(fn ($q) => $q->whereNull('verification_status')->orWhere('verification_status', '<>', $data['status']))
                ->update(['verification_status' => $data['status'], 'verified_by' => null, 'verified_at' => null, 'updated_at' => now()]);
        });

        return response()->json(['changed' => $changed, 'already' => count($data['ids']) - $changed]);
    }
}
