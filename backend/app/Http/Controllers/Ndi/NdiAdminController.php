<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Aggregator;
use App\Services\Ndi\Audit;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Indicator registry, framework masters, organisations and access, audit log. */
class NdiAdminController extends Controller
{
    private function steward(Request $request): NdiAccess
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward can do this.');
        return $access;
    }

    // ── Indicators ───────────────────────────────────────────────────────────
    private function indicatorRules(?int $id): array
    {
        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_.-]+$/', Rule::unique('pgsql.ndi.indicators', 'code')->ignore($id)],
            'name_en' => 'required|string|max:300', 'name_si' => 'nullable|string|max:300', 'name_ta' => 'nullable|string|max:300',
            'definition' => 'nullable|string|max:4000', 'unit' => 'nullable|string|max:40',
            'value_type' => 'required|in:number,percent,boolean,category,text',
            'direction' => 'required|in:higher_better,lower_better,neutral',
            'aggregation' => 'required|in:sum,count_true,mean,median,weighted_mean,ratio,distribution,none',
            'numerator_id' => 'nullable|integer|required_if:aggregation,ratio', 'denominator_id' => 'nullable|integer|required_if:aggregation,ratio',
            'weight_id' => 'nullable|integer|required_if:aggregation,weighted_mean',
            'profile_section' => 'nullable|in:identification,natural,physical,human,financial,social,institutional,cultural,food_security,risk',
            'ceycode' => 'nullable|string|max:6', 'capital_id' => 'nullable|integer', 'pillar_id' => 'nullable|integer', 'sdg_indicator_id' => 'nullable|integer',
            'access_level' => 'required|in:public,internal,restricted,confidential', 'min_public_sample' => 'nullable|integer|min:1|max:1000',
            'frequency' => 'required|in:annual,monthly,once', 'active' => 'nullable|boolean',
            // Questionnaire data dictionary (Appendix 4.5)
            'question_en' => 'nullable|string|max:1000', 'question_si' => 'nullable|string|max:1000', 'question_ta' => 'nullable|string|max:1000',
            'required' => 'nullable|boolean', 'sort_order' => 'nullable|integer|min:0|max:100000',
            'options' => 'nullable|array|max:60', 'options.*.value' => 'required|string|max:120|distinct', 'options.*.label_en' => 'required|string|max:200',
            'options.*.label_si' => 'nullable|string|max:200', 'options.*.label_ta' => 'nullable|string|max:200',
            'show_if' => 'nullable|array', 'show_if.indicator_code' => 'required_with:show_if|string|max:40', 'show_if.equals' => 'nullable|string|max:120', 'show_if.above' => 'nullable|numeric',
            'category_id' => 'nullable|integer', 'min_value' => 'nullable|numeric', 'max_value' => 'nullable|numeric', 'evidence_required' => 'nullable|boolean',
            'calculation_method' => 'nullable|string|max:2000', 'denominator_note' => 'nullable|string|max:1000', 'disaggregation' => 'nullable|string|max:500',
            'data_owner' => 'nullable|string|max:300', 'verifying_authority' => 'nullable|string|max:300',
        ];
    }

    /** Rules the database also enforces, checked first so the form gets a readable message. */
    private function checkIndicator(array $data, ?int $id): ?JsonResponse
    {
        $error = fn (string $field, string $message) => response()->json(['errors' => [$field => [$message]]], 422);
        $type = $data['value_type'];
        $agg = $data['aggregation'];
        if (in_array($type, ['category', 'text'], true) && !in_array($agg, ['distribution', 'none'], true)) return $error('aggregation', 'Text and category values can only be counted per category (distribution) or not aggregated.');
        if ($type === 'boolean' && !in_array($agg, ['count_true', 'none'], true)) return $error('aggregation', 'Yes/no values are aggregated by counting the yes answers.');
        if ($type === 'percent' && in_array($agg, ['sum', 'mean'], true)) return $error('aggregation', 'Percentages must not be summed or simply averaged; use a ratio of two counts or a weighted mean.');
        foreach (['numerator_id', 'denominator_id', 'weight_id'] as $ref) {
            if (empty($data[$ref])) continue;
            $other = DB::selectOne('SELECT id, value_type, aggregation FROM ndi.indicators WHERE id = ?', [$data[$ref]]);
            if (!$other || $other->id === $id) return $error($ref, 'Choose another existing indicator.');
            if (!in_array($other->value_type, ['number'], true) || $other->aggregation !== 'sum') return $error($ref, 'Numerators, denominators and weights must be numeric indicators that are summed.');
        }
        if ($agg === 'ratio' && $data['numerator_id'] === $data['denominator_id']) return $error('denominator_id', 'The denominator must differ from the numerator.');
        if ($type === 'category' && empty($data['options'])) return $error('options', 'A category question needs its list of answer options.');
        if (isset($data['min_value'], $data['max_value']) && $data['max_value'] < $data['min_value']) return $error('max_value', 'The highest allowed value is below the lowest one.');
        if ((isset($data['min_value']) || isset($data['max_value'])) && !in_array($type, ['number', 'percent'], true)) return $error('min_value', 'Only numbers have a lowest and a highest allowed value.');
        if (!empty($data['category_id'])) {
            $section = DB::table('ndi.resource_categories')->where('id', $data['category_id'])->value('section');
            if (!$section) return $error('category_id', 'Unknown category.');
            if ($section !== ($data['profile_section'] ?? null)) return $error('category_id', 'This category belongs to another section.');
        }
        if (!empty($data['show_if'])) {
            if (isset($data['show_if']['equals']) === isset($data['show_if']['above'])) return $error('show_if', 'Give either the answer it must equal or the amount it must be above.');
            $parent = DB::selectOne('SELECT id, profile_section FROM ndi.indicators WHERE code = ?', [$data['show_if']['indicator_code']]);
            if (!$parent || $parent->id === $id) return $error('show_if', 'The condition must refer to another existing indicator code.');
            if ($parent->profile_section !== ($data['profile_section'] ?? null)) return $error('show_if', 'A conditional question must depend on a question in the same section.');
        }
        if (!empty($data['ceycode']) && !DB::table('public.administrations')->where('ceycode', $data['ceycode'])->exists()) return $error('ceycode', 'No Administration factor has this CEYCODE.');
        if (!empty($data['capital_id']) && !DB::table('ndi.capitals')->where('id', $data['capital_id'])->exists()) return $error('capital_id', 'Unknown capital.');
        if (!empty($data['pillar_id']) && !DB::table('ndi.pillars')->where('id', $data['pillar_id'])->exists()) return $error('pillar_id', 'Unknown pillar.');
        if (!empty($data['sdg_indicator_id']) && !DB::table('ndi.sdg_indicators')->where('id', $data['sdg_indicator_id'])->exists()) return $error('sdg_indicator_id', 'Unknown SDG indicator.');
        return null;
    }

    private function indicatorFields(array $data): array
    {
        $fields = array_intersect_key($data, $this->indicatorRules(null));
        foreach (['numerator_id', 'denominator_id', 'weight_id'] as $ref) {
            if (($ref === 'weight_id' && $data['aggregation'] !== 'weighted_mean') || ($ref !== 'weight_id' && $data['aggregation'] !== 'ratio')) $fields[$ref] = null;
        }
        $fields['min_public_sample'] = $data['min_public_sample'] ?? 1;
        $fields['active'] = $data['active'] ?? true;
        $fields['required'] = $data['required'] ?? false;
        $fields['sort_order'] = $data['sort_order'] ?? 0;
        $fields['evidence_required'] = $data['evidence_required'] ?? false;
        unset($fields['show_if.above'], $fields['options.*.value'], $fields['options.*.label_en'], $fields['options.*.label_si'], $fields['options.*.label_ta'], $fields['show_if.indicator_code'], $fields['show_if.equals']);
        $fields['options'] = !empty($data['options']) ? json_encode(array_values($data['options']), JSON_UNESCAPED_UNICODE) : null;
        $fields['show_if'] = !empty($data['show_if']) ? json_encode(array_filter(array_intersect_key($data['show_if'], ['indicator_code' => 1, 'equals' => 1, 'above' => 1]), fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE) : null;
        return $fields;
    }

    /** A heading the questionnaire left blank counts as defined once the steward gives it a question. */
    private function defineCategory(NdiAccess $access, ?int $categoryId): void
    {
        if ($categoryId && DB::table('ndi.resource_categories')->where(['id' => $categoryId, 'status' => 'awaiting_definition'])->update(['status' => 'defined', 'updated_at' => now()])) {
            Audit::log($access, 'resource_categories', $categoryId, 'define', ['status' => 'awaiting_definition'], ['status' => 'defined']);
        }
    }

    public function categories(): JsonResponse
    {
        return response()->json(DB::select('SELECT c.*, (SELECT count(*) FROM ndi.indicators i WHERE i.category_id = c.id AND i.active) AS questions FROM ndi.resource_categories c ORDER BY c.sort_order, c.id'));
    }

    public function storeIndicator(Request $request): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate($this->indicatorRules(null));
        if ($bad = $this->checkIndicator($data, null)) return $bad;
        $fields = $this->indicatorFields($data);
        $id = DB::table('ndi.indicators')->insertGetId($fields);
        Audit::log($access, 'indicators', $id, 'create', null, $fields);
        $this->defineCategory($access, $data['category_id'] ?? null);
        return response()->json(DB::table('ndi.indicators')->find($id), 201);
    }

    public function updateIndicator(Request $request, Aggregator $aggregator, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $old = DB::table('ndi.indicators')->find($id);
        if (!$old) return response()->json(['message' => 'Not found.'], 404);
        $data = $request->validate($this->indicatorRules($id));
        if ($bad = $this->checkIndicator($data, $id)) return $bad;
        $hasData = DB::table('ndi.observations')->where('indicator_id', $id)->exists();
        if ($hasData && $data['value_type'] !== $old->value_type) {
            return response()->json(['errors' => ['value_type' => ['This indicator already has observations; its value type cannot change. Create a new indicator instead.']]], 422);
        }
        $fields = $this->indicatorFields($data) + ['updated_at' => now()];
        DB::table('ndi.indicators')->where('id', $id)->update($fields);
        Audit::log($access, 'indicators', $id, 'update', (array) $old, $fields);
        $this->defineCategory($access, $data['category_id'] ?? null);
        // A changed rule gets a new version in the database (trigger indicator_rule_version); every published value is made again under it.
        if ((int) DB::table('ndi.indicators')->where('id', $id)->value('rule_version') !== (int) $old->rule_version) {
            DB::delete('DELETE FROM ndi.indicator_results WHERE indicator_id = ?', [$id]);
            $aggregator->rebuild($id);
        }
        return response()->json(DB::table('ndi.indicators')->find($id));
    }

    // ── Framework masters (names and translations; codes stay fixed) ─────────
    public function updateFramework(Request $request, string $type, int $id): JsonResponse
    {
        $access = $this->steward($request);
        abort_unless(in_array($type, ['capitals', 'pillars'], true), 404);
        $data = $request->validate(['name_en' => 'required|string|max:200', 'name_si' => 'nullable|string|max:200', 'name_ta' => 'nullable|string|max:200',
            'description' => 'nullable|string|max:2000', 'framework_version' => 'required|string|max:40', 'active' => 'required|boolean']);
        $old = DB::table("ndi.$type")->find($id);
        if (!$old) return response()->json(['message' => 'Not found.'], 404);
        DB::table("ndi.$type")->where('id', $id)->update($data + ['updated_at' => now()]);
        Audit::log($access, $type, $id, 'update', (array) $old, $data);
        return response()->json(DB::table("ndi.$type")->find($id));
    }

    // ── Organisations, members, scopes ──────────────────────────────────────
    public function organizations(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $managed = array_values(array_unique(array_map(fn ($g) => $g->organization_id, array_filter($access->grants(), fn ($g) => $access->manages($g->organization_id)))));
        if (!$access->steward && !$managed) return response()->json(['message' => 'You do not manage any organisation.'], 403);

        $orgs = DB::table('ndi.organizations')->when(!$access->steward, fn ($q) => $q->whereIn('id', $managed))->orderBy('name')->get();
        $ids = $orgs->pluck('id')->all() ?: [0];
        return response()->json([
            'organizations' => $orgs,
            'members' => DB::table('ndi.org_members')->whereIn('organization_id', $ids)->orderBy('display_name')->get(),
            'scopes' => DB::table('ndi.org_scopes as s')->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 's.geo_level')->on('g.code', '=', 's.geo_code'))->leftJoin('public.administrations as a', 'a.ceycode', '=', 's.subject_prefix')
                ->whereIn('s.organization_id', $ids)->select('s.*', 'g.name_en as geo_name', 'a.name_en as subject_en', 'a.name_si as subject_si', 'a.name_ta as subject_ta')->orderBy('s.id')->get(),
            'can_manage_scopes' => $access->steward,
        ]);
    }

    public function storeOrganization(Request $request): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['code' => 'required|string|max:40|regex:/^[A-Z0-9_-]+$/|unique:pgsql.ndi.organizations,code', 'name' => 'required|string|max:300',
            'org_type' => 'required|in:national_agency,provincial_council,district_secretariat,divisional_secretariat,gn_office,government_institution,cdc,expert_panel,ngo,other']);
        $id = DB::table('ndi.organizations')->insertGetId($data);
        Audit::log($access, 'organizations', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.organizations')->find($id), 201);
    }

    public function updateOrganization(Request $request, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['name' => 'required|string|max:300', 'active' => 'required|boolean']);
        $old = DB::table('ndi.organizations')->find($id);
        if (!$old) return response()->json(['message' => 'Not found.'], 404);
        DB::table('ndi.organizations')->where('id', $id)->update($data + ['updated_at' => now()]);
        Audit::log($access, 'organizations', $id, 'update', (array) $old, $data);
        return response()->json(DB::table('ndi.organizations')->find($id));
    }

    private function canManage(string $role): bool
    {
        return DB::table('ndi.role_permissions')->where(['role_code' => $role, 'permission_code' => 'manage'])->exists();
    }

    public function storeMember(Request $request, int $orgId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->manages($orgId)) return response()->json(['message' => 'You cannot manage this organisation.'], 403);
        // Not keycloak_sub: the sign-in guard merges the caller's own sub into the input under that name.
        $data = $request->validate(['email' => 'required|email', 'display_name' => 'nullable|string|max:200',
            'role' => ['required', 'string', Rule::exists('pgsql.ndi.roles', 'code')], 'valid_from' => 'nullable|date', 'valid_to' => 'nullable|date|after_or_equal:valid_from']);
        if (!$access->steward && $this->canManage($data['role'])) return response()->json(['message' => 'Only the steward appoints organisation administrators.'], 403);
        if (!DB::table('ndi.organizations')->where('id', $orgId)->exists()) return response()->json(['message' => 'Not found.'], 404);

        // Members are existing CEYSTEM accounts (Keycloak); no parallel account system.
        $person = DB::table('public.users')->whereRaw('lower(email) = ?', [strtolower($data['email'])])->whereNotNull('keycloak_sub')->first(['keycloak_sub', 'name'])
            ?? DB::table('public.admins')->whereRaw('lower(email) = ?', [strtolower($data['email'])])->whereNotNull('keycloak_sub')->first(['keycloak_sub', 'name']);
        if (!$person) return response()->json(['errors' => ['email' => ['No signed-up CEYSTEM account uses this email. Ask the person to sign in once first.']]], 422);
        $sub = $person->keycloak_sub;
        $name = ($data['display_name'] ?? null) ?: $person->name;
        $fields = ['organization_id' => $orgId, 'keycloak_sub' => $sub, 'display_name' => $name, 'role' => $data['role'],
            'valid_from' => $data['valid_from'] ?? now()->toDateString(), 'valid_to' => $data['valid_to'] ?? null, 'created_by_sub' => $access->sub];
        if (DB::table('ndi.org_members')->where(['organization_id' => $orgId, 'keycloak_sub' => $sub, 'role' => $data['role']])->exists()) {
            return response()->json(['message' => 'This person already has this role here; change its dates instead.'], 409);
        }
        $id = DB::table('ndi.org_members')->insertGetId($fields);
        Audit::log($access, 'org_members', $id, 'create', null, $fields);
        return response()->json(DB::table('ndi.org_members')->find($id), 201);
    }

    /** Ends (or re-dates) a membership; memberships are never deleted so history stays readable. */
    public function updateMember(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $member = DB::table('ndi.org_members')->find($id);
        if (!$member) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->steward && (!$access->manages($member->organization_id) || $this->canManage($member->role))) return response()->json(['message' => 'You cannot change this membership.'], 403);
        $data = $request->validate(['valid_from' => 'required|date', 'valid_to' => 'nullable|date|after_or_equal:valid_from']);
        DB::table('ndi.org_members')->where('id', $id)->update($data + ['updated_at' => now()]);
        Audit::log($access, 'org_members', $id, 'update', (array) $member, $data);
        return response()->json(DB::table('ndi.org_members')->find($id));
    }

    public function storeScope(Request $request, int $orgId): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['geo_level' => 'required|in:national,province,district,ds,gn', 'geo_code' => 'nullable|string|max:20',
            'subject_prefix' => 'nullable|string|max:6|exists:pgsql.public.administrations,ceycode', 'indicator_group' => 'nullable|prohibits:subject_prefix|in:identification,natural,physical,human,financial,social,institutional,cultural,food_security,risk', 'max_access_level' => 'required|in:public,internal,restricted,confidential',
            'valid_from' => 'nullable|date', 'valid_to' => 'nullable|date|after_or_equal:valid_from']);
        $data['geo_code'] = $data['geo_level'] === 'national' ? 'LK' : ($data['geo_code'] ?? '');
        if (!DB::table('ndi.geo_units')->where(['level' => $data['geo_level'], 'code' => $data['geo_code']])->exists()) {
            return response()->json(['errors' => ['geo_code' => ['Unknown area for this level.']]], 422);
        }
        if (!DB::table('ndi.organizations')->where('id', $orgId)->exists()) return response()->json(['message' => 'Not found.'], 404);
        $fields = ['organization_id' => $orgId, 'valid_from' => $data['valid_from'] ?? now()->toDateString()] + $data;
        $id = DB::table('ndi.org_scopes')->insertGetId($fields);
        Audit::log($access, 'org_scopes', $id, 'create', null, $fields);
        return response()->json(DB::table('ndi.org_scopes')->find($id), 201);
    }

    public function endScope(Request $request, int $id): JsonResponse
    {
        $access = $this->steward($request);
        $scope = DB::table('ndi.org_scopes')->find($id);
        if (!$scope) return response()->json(['message' => 'Not found.'], 404);
        // Ends immediately: a scope is active while valid_to >= today, so it must end yesterday.
        $end = now()->subDay()->toDateString();
        $change = ['valid_to' => $end, 'valid_from' => min($scope->valid_from, $end)];
        DB::table('ndi.org_scopes')->where('id', $id)->update($change);
        Audit::log($access, 'org_scopes', $id, 'end', (array) $scope, $change);
        return response()->json(DB::table('ndi.org_scopes')->find($id));
    }

    public function audit(Request $request): JsonResponse
    {
        $this->steward($request);
        $data = $request->validate(['table' => 'nullable|string|max:64', 'record' => 'nullable|string|max:64', 'page' => 'nullable|integer|min:1']);
        return response()->json(DB::table('ndi.audit_log')
            ->when(!empty($data['table']), fn ($q) => $q->where('table_name', $data['table']))
            ->when(!empty($data['record']), fn ($q) => $q->where('record_id', $data['record']))
            ->orderByDesc('id')->paginate(40));
    }

    /** Steward action: reconcile the Administration reference bridge now (same as php artisan ndi:sync-admin-refs). */
    public function syncAdminRefs(Request $request): JsonResponse
    {
        $access = $this->steward($request);
        $data = $request->validate(['source_version' => 'nullable|string|max:200']);
        @set_time_limit(300);
        return response()->json((new \App\Services\Ndi\AdminRefSync())->run($access->sub, $access->name, $data['source_version'] ?? null));
    }
}
