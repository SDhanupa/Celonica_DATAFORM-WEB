<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\Labels;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Settings;
use App\Services\Ndi\SystemHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** System configuration and the roles that decide who may do what (UI/UX §2, Architecture §5). */
class NdiSystemController extends Controller
{
    /** What every screen needs to format values and to put stored codes into words, in one language. */
    public function config(Request $request): JsonResponse
    {
        $language = $request->validate(['lang' => 'nullable|in:en,si,ta'])['lang'] ?? 'en';
        return response()->json(Settings::all() + ['roles' => DB::select('SELECT code, name, description FROM ndi.roles ORDER BY sort_order, code'), 'labels' => Labels::in($language) + Labels::areas($language),
            'periods' => DB::table('ndi.observations')->where('is_current', true)->whereNotIn('status', ['draft', 'rejected'])->distinct()->orderByDesc('period')->pluck('period'), 'period' => Settings::defaultPeriod()]);
    }

    /** For uptime monitors and the scheduler: can a request be answered right now? Says nothing about the data. */
    public function health(): JsonResponse
    {
        $checks = ['database' => fn () => DB::scalar('SELECT 1') === 1, 'cache' => fn () => Cache::put('ndi:health', 1, 60) && Cache::get('ndi:health') == 1, 'storage' => fn () => is_writable(storage_path('app'))];
        // New code on an older database answers every page with an error, so that counts as not working.
        $checks['updates'] = fn () => array_diff(
            array_map(fn ($file) => basename($file, '.php'), glob(database_path('migrations/*_ndi_*.php'))),
            DB::table('migrations')->pluck('migration')->all(),
        ) === [];
        $result = [];
        foreach ($checks as $name => $check) {
            try { $result[$name] = (bool) $check(); } catch (\Throwable) { $result[$name] = false; }
        }
        $ok = !in_array(false, $result, true);
        return response()->json(['ok' => $ok] + $result, $ok ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    /** Background jobs and response times, for whoever keeps the system running (Proposal §20 System Performance). */
    public function system(Request $request): JsonResponse
    {
        abort_unless(NdiAccess::fromRequest($request)->steward, 403, 'Only the national data steward can do this.');
        return response()->json(SystemHealth::summary() + [
            'by_day' => DB::select("SELECT (hour AT TIME ZONE 'Asia/Colombo')::date AS day, sum(requests) AS requests, sum(errors) AS errors, round(sum(total_ms)::numeric / nullif(sum(requests), 0)) AS avg_ms FROM ndi.request_metrics WHERE hour >= now() - interval '30 days' GROUP BY 1 ORDER BY 1"),
            'recent' => array_map(function ($r) { $r->detail = json_decode($r->detail); return $r; }, DB::select("SELECT id, job, started_at, finished_at, status, detail FROM ndi.job_runs WHERE job <> 'health' ORDER BY id DESC LIMIT 30")),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward can change the system settings.');
        Settings::put($access, $request->validate(Settings::rules()));
        return $this->config($request);
    }

    public function roles(Request $request): JsonResponse
    {
        abort_unless(NdiAccess::fromRequest($request)->steward, 403, 'Only the national data steward can do this.');
        return response()->json([
            'permissions' => DB::select('SELECT code, description FROM ndi.permissions ORDER BY sort_order'),
            'roles' => array_map([$this, 'decode'], DB::select(self::ROLE_SQL . ' ORDER BY r.sort_order, r.code')),
        ]);
    }

    public function saveRole(Request $request, ?string $code = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward can do this.');
        $old = $code === null ? null : DB::selectOne(self::ROLE_SQL . ' WHERE r.code = ?', [$code]);
        if ($code !== null && !$old) return response()->json(['message' => 'Not found.'], 404);

        $data = $request->validate([
            'code' => $code === null ? ['required', 'string', 'max:16', 'regex:/^[a-z][a-z_]+$/', Rule::unique('pgsql.ndi.roles', 'code')] : 'prohibited',
            'name' => 'required|string|max:80', 'description' => 'required|string|max:300',
            'actions' => 'required|array', 'actions.*' => ['string', 'distinct', Rule::in(NdiAccess::ACTIONS)],
        ]);
        if (!in_array('view', $data['actions'], true)) return response()->json(['errors' => ['actions' => ['Every role needs "view"; without it none of the other permissions can be used.']]], 422);

        $code ??= $data['code'];
        DB::transaction(function () use ($access, $code, $data, $old) {
            DB::table('ndi.roles')->updateOrInsert(['code' => $code], ['name' => $data['name'], 'description' => $data['description'], 'updated_at' => now()]);
            DB::table('ndi.role_permissions')->where('role_code', $code)->delete();
            DB::table('ndi.role_permissions')->insert(array_map(fn ($a) => ['role_code' => $code, 'permission_code' => $a], $data['actions']));
            Audit::log($access, 'roles', $code, $old ? 'update' : 'create', $old ? (array) $this->decode($old) : null, $data);
        });
        return response()->json($this->decode(DB::selectOne(self::ROLE_SQL . ' WHERE r.code = ?', [$code])), $old ? 200 : 201);
    }

    private const ROLE_SQL = "SELECT r.code, r.name, r.description,
        (SELECT json_agg(p.permission_code) FROM ndi.role_permissions p WHERE p.role_code = r.code) AS actions,
        (SELECT count(*) FROM ndi.org_members m WHERE m.role = r.code AND (m.valid_to IS NULL OR m.valid_to >= current_date)) AS members
        FROM ndi.roles r";

    private function decode(object $role): object
    {
        if (is_string($role->actions)) $role->actions = json_decode($role->actions, true);
        return $role;
    }
}
