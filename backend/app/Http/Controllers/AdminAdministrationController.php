<?php

namespace App\Http\Controllers;

use App\Models\Administration;
use App\Services\AdministrationGnSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAdministrationController extends Controller
{
    private const SORTABLE = ['id', 'section', 'category', 'province', 'district', 'ds', 'ccode', 'code', 'name_si', 'name_en', 'name_ta', 'geo_level', 'level', 'parent', 'excel_row'];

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

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'q' => 'nullable|string|max:200',
            'section' => 'nullable|string|max:40',
            'level' => 'nullable|string|max:20',
            'category' => 'nullable|string|max:40',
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
        if (!empty($data['q'])) {
            $term = trim($data['q']);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function ($w) use ($term, $like) {
                $w->where('ccode', $term)->orWhere('code', $term)
                  ->orWhere('ccode', 'ilike', $like)->orWhere('code', 'ilike', $like)
                  ->orWhere('name_si', 'ilike', $like)->orWhere('name_en', 'ilike', $like)->orWhere('name_ta', 'ilike', $like)
                  ->orWhere('parent', 'ilike', $like)->orWhere('geo_level', 'ilike', $like)->orWhere('extra_1', 'ilike', $like)->orWhere('category', 'ilike', $like)
                  ->orWhere('province', 'ilike', $like)->orWhere('district', 'ilike', $like)->orWhere('ds', 'ilike', $like);
                if (ctype_digit($term)) $w->orWhere('id', (int) $term);
            });
        }

        $sort = $data['sort'] ?? 'excel_row';
        $page = $query->orderBy($sort, $data['dir'] ?? 'asc')->orderBy('id')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ])->header('Cache-Control', 'no-store');
    }

    public function filters(Request $request)
    {
        $this->authorizeAdmin($request);
        return response()->json([
            'total' => Administration::count(),
            'sections' => DB::table('administrations')->select('section', DB::raw('count(*) as count'))->groupBy('section')->orderBy('section')->get(),
            'levels' => DB::table('administrations')->whereNotNull('level')->distinct()->orderBy('level')->pluck('level'),
            'categories' => DB::table('administrations')->whereNotNull('category')->select('category', DB::raw('count(*) as count'))->groupBy('category')->orderBy('category')->get(),
        ])->header('Cache-Control', 'no-store');
    }

    // Category GN rows are mirrored into GN mapping (and the tables that copy GN codes), so the
    // main GN page dropdowns follow every add / edit made here. See AdministrationGnSync.
    private function save(?Administration $row, array $data): array
    {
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
        [$row, $messages] = $this->save(null, $this->clean($request->validate($this->rules())));
        return response()->json(['data' => $row, 'gn_sync' => $messages], 201);
    }

    public function update(Request $request, string $id)
    {
        $this->authorizeAdmin($request);
        abort_unless(ctype_digit($id), 404);
        $row = Administration::findOrFail($id);
        [$row, $messages] = $this->save($row, $this->clean($request->validate($this->rules())));
        return response()->json(['data' => $row, 'gn_sync' => $messages]);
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
}
