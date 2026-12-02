<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Read-only Province -> District -> DS -> GN mapping, from grama_niladharis,
// grouped by the letter codes (PCCODE/DCCODE/DSCCODE) that follow the Administration data.
class AdminGnMappingController extends Controller
{
    private const MANAGERS = ['super_admin', 'admin', 'moderator'];

    private function authorizeManager(Request $request): void
    {
        $admin = $request->attributes->get('current_admin');
        abort_unless($admin instanceof \App\Models\Admin && $admin->is_active && in_array($admin->role, self::MANAGERS, true), 403);
    }

    private function filtered(array $data)
    {
        $query = DB::table('grama_niladharis');
        if (!empty($data['province'])) $query->where('PCCODE', $data['province']);
        if (!empty($data['district'])) $query->where('DCCODE', $data['district']);
        if (!empty($data['ds'])) $query->where('DSCCODE', $data['ds']);
        if (!empty($data['q'])) {
            $term = trim($data['q']);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function ($w) use ($like) {
                foreach (['name_en', 'name_si', 'name_ta', 'code', 'CCODE', 'ds_en', 'ds_si', 'ds_ta', 'dis_en', 'pro_en'] as $column) {
                    $w->orWhere($column, 'ilike', $like);
                }
            });
        }
        return $query;
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'province' => 'nullable|string|max:20',
            'district' => 'nullable|string|max:20',
            'ds' => 'nullable|string|max:20',
            'q' => 'nullable|string|max:200',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:25,50,100',
        ]);
    }

    // Dropdown options for each level, narrowed by the levels above it, with GN counts.
    public function options(Request $request)
    {
        $this->authorizeManager($request);
        $data = $this->validated($request);
        $level = fn (string $code, string $en, string $si, string $ta, array $scope) => DB::table('grama_niladharis')
            ->when(isset($scope['province']), fn ($q) => $q->where('PCCODE', $scope['province']))
            ->when(isset($scope['district']), fn ($q) => $q->where('DCCODE', $scope['district']))
            ->whereNotNull($code)->where($code, '!=', '')
            ->select(DB::raw("\"$code\" as code"), DB::raw("max(\"$en\") as name_en"), DB::raw("max(\"$si\") as name_si"), DB::raw("max(\"$ta\") as name_ta"), DB::raw('count(*) as gn_count'))
            ->groupBy($code)->orderBy('name_en')->get();

        $province = $data['province'] ?? null;
        $district = $data['district'] ?? null;

        return response()->json([
            'provinces' => $level('PCCODE', 'pro_en', 'pro_si', 'pro_ta', []),
            'districts' => $level('DCCODE', 'dis_en', 'dis_si', 'dis_ta', array_filter(['province' => $province])),
            'ds' => $district || $province
                ? $level('DSCCODE', 'ds_en', 'ds_si', 'ds_ta', array_filter(['province' => $province, 'district' => $district]))
                : [],
            'totals' => DB::table('grama_niladharis')->selectRaw('count(distinct "PCCODE") as provinces, count(distinct "DCCODE") as districts, count(distinct "DSCCODE") as ds, count(*) as gns')->first(),
        ])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request)
    {
        $this->authorizeManager($request);
        $data = $this->validated($request);
        $page = $this->filtered($data)
            ->select('id', 'province_code', 'PCCODE', 'pro_en', 'pro_si', 'pro_ta', 'district_code', 'DCCODE', 'dis_en', 'dis_si', 'dis_ta',
                'divisional_secretariat_code', 'DSCCODE', 'ds_en', 'ds_si', 'ds_ta', 'code', 'CCODE', 'name_en', 'name_si', 'name_ta')
            ->orderBy('pro_en')->orderBy('dis_en')->orderBy('ds_en')->orderBy('name_en')->orderBy('id')
            ->paginate($data['per_page'] ?? 50);

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ])->header('Cache-Control', 'no-store');
    }
}
