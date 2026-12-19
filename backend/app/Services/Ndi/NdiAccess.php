<?php

namespace App\Services\Ndi;

use App\Models\Admin;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who may do what, where, on which subjects, at which data class: the single NDI authorisation rule.
 *
 * A grant is one active membership (role in an organisation) combined with one active scope of that
 * organisation (geography + optional subject + highest data class). A subject is a factor with everything below it
 * (subject_prefix holds its CEYCODE) or an indicator group, a section of the village profile. Every NDI read, write
 * and export goes through can() or constrain(), so the UI never receives data it was not allowed to see.
 * An active super_admin is the national data steward and is not limited by scope.
 */
class NdiAccess
{
    public const ACCESS_RANK = ['public' => 0, 'internal' => 1, 'restricted' => 2, 'confidential' => 3];

    // What each role may do is data (ndi.role_permissions), changed by the steward.
    public const ACTIONS = ['view', 'submit', 'verify', 'approve', 'export', 'propose', 'manage'];

    public const GEO_COLUMN = ['province' => 'province_code', 'district' => 'district_code', 'ds' => 'ds_code', 'gn' => 'gn_code'];
    public const CHILD_LEVEL = ['national' => 'province', 'province' => 'district', 'district' => 'ds', 'ds' => 'gn', 'gn' => null];

    /** @var array<int, object> */
    private array $grants;

    /** @var array<string, ?object> */
    private array $gnCache = [];

    /** @var array<string, list<int>> */
    private array $subjectIndicators = [];

    /** @var array<string, array<string, int>> */
    private array $subjectFactors = [];

    public function __construct(
        public readonly ?string $sub,
        public readonly ?string $name,
        public readonly bool $steward,
        ?array $grants = null,
    ) {
        $this->grants = $grants ?? ($sub ? self::loadGrants($sub) : []);
    }

    public static function fromRequest(Request $request): self
    {
        $admin = $request->attributes->get('current_admin');
        $steward = $admin instanceof Admin && $admin->is_active && $admin->role === 'super_admin';
        $sub = $request->attributes->get('keycloak_sub');
        $name = trim(($request->attributes->get('keycloak_first_name') ?? '') . ' ' . ($request->attributes->get('keycloak_last_name') ?? ''));
        if ($name === '' && $admin instanceof Admin) $name = (string) ($admin->name ?? $admin->email ?? '');

        return new self($sub ?: null, $name ?: null, $steward);
    }

    /** Active memberships × active scopes of active organisations. */
    public static function loadGrants(string $sub): array
    {
        return DB::select(<<<'SQL'
            SELECT m.organization_id, o.org_type, o.name AS organization_name, m.role,
                   s.geo_level, s.geo_code, s.subject_prefix, s.indicator_group, s.max_access_level, LEAST(m.valid_to, s.valid_to) AS valid_to,
                   (SELECT string_agg(p.permission_code, ',') FROM ndi.role_permissions p WHERE p.role_code = m.role) AS actions
            FROM ndi.org_members m
            JOIN ndi.organizations o ON o.id = m.organization_id AND o.active
            JOIN ndi.org_scopes s ON s.organization_id = o.id
            WHERE m.keycloak_sub = ?
              AND m.valid_from <= current_date AND (m.valid_to IS NULL OR m.valid_to >= current_date)
              AND s.valid_from <= current_date AND (s.valid_to IS NULL OR s.valid_to >= current_date)
            SQL, [$sub]);
    }

    public function grants(): array
    {
        return $this->grants;
    }

    private static function allows(object $grant, string $action): bool
    {
        return in_array($action, explode(',', (string) $grant->actions), true);
    }

    /** Whether the caller runs this organisation's workspace. */
    public function manages(int $organizationId): bool
    {
        return $this->mayIn($organizationId, ['manage']);
    }

    /** Whether the caller's role in this organisation holds any of these permissions. */
    public function mayIn(int $organizationId, array $actions): bool
    {
        if ($this->steward) return true;
        foreach ($this->grants as $g) if ((int) $g->organization_id === $organizationId && array_intersect($actions, explode(',', (string) $g->actions))) return true;
        return false;
    }

    public function isMember(): bool
    {
        return $this->grants !== [];
    }

    /** Whether any grant allows this action anywhere (used to show or hide whole screens). */
    public function hasAction(string $action): bool
    {
        if ($this->steward) return true;
        foreach ($this->grants as $g) {
            if (self::allows($g, $action)) return true;
        }
        return false;
    }

    /** The GN's place in the hierarchy, or null when the code is not a known GN. */
    public function gn(string $gnCode): ?object
    {
        if (!array_key_exists($gnCode, $this->gnCache)) {
            $this->gnCache[$gnCode] = DB::selectOne('SELECT gn_code, ds_code, district_code, province_code FROM ndi.gn_units WHERE gn_code = ?', [$gnCode]);
        }
        return $this->gnCache[$gnCode];
    }

    /**
     * The grant that allows $action on a GN-level record, or null. Returns the steward pseudo-grant
     * (organization_id null) for stewards. The returned grant decides the organisation recorded on the write.
     */
    public function grantFor(string $action, string $gnCode, string|int|array|null $subject, string $accessLevel): ?object
    {
        if ($this->steward) return (object) ['organization_id' => null, 'org_type' => 'steward', 'role' => 'steward'];
        $gn = $this->gn($gnCode);
        if (!$gn) return null;

        foreach ($this->grants as $g) {
            if (!self::allows($g, $action)) continue;
            if (self::ACCESS_RANK[$accessLevel] > self::ACCESS_RANK[$g->max_access_level]) continue;
            if (!$this->covers($g, $subject)) continue;
            if ($g->geo_level !== 'national' && ($gn->{self::GEO_COLUMN[$g->geo_level]} ?? null) !== $g->geo_code) continue;
            return $g;
        }
        return null;
    }

    public function can(string $action, string $gnCode, string|int|array|null $subject, string $accessLevel): bool
    {
        return $this->grantFor($action, $gnCode, $subject, $accessLevel) !== null;
    }

    /** The indicators a scope covers, or null when its subjects are not limited. */
    public function indicatorsIn(object $scope): ?array
    {
        [$factor, $group] = [$scope->subject_prefix ?? null, $scope->indicator_group ?? null];
        if ($factor === null && $group === null) return null;
        return $this->subjectIndicators["$factor|$group"] ??= $group !== null
            ? DB::table('ndi.indicators')->where('profile_section', $group)->pluck('id')->map(fn ($id) => (int) $id)->all() : FactorTree::indicators($factor);
    }

    /**
     * Whether a record's subject lies in a scope's. A record names its subject as a CEYCODE (string), an indicator (int), or
     * several of these, of which one must match. A record without a subject is outside every limited scope.
     */
    private function covers(object $scope, string|int|array|null $subject): bool
    {
        $indicators = $this->indicatorsIn($scope);
        if ($indicators === null) return true;
        $factor = $scope->subject_prefix ?? null;
        foreach ((array) $subject as $s) {
            if (is_int($s) ? in_array($s, $indicators, true) : ($s !== null && $factor !== null && isset(($this->subjectFactors[$factor] ??= FactorTree::codes($factor))[$s]))) return true;
        }
        return false;
    }

    /**
     * covers() as SQL. $subject is 'indicator:<id column>', 'project:<id column>', a CEYCODE column, or null for rows without
     * a subject; the columns are trusted expressions.
     */
    public function withinSubject(Builder $query, object $scope, ?string $subject): Builder
    {
        $indicators = $this->indicatorsIn($scope);
        if ($indicators === null) return $query;
        if ($subject === null) return $query->whereRaw('false');
        [$kind, $column] = str_contains($subject, ':') ? explode(':', $subject, 2) : ['factor', $subject];
        $factor = $scope->subject_prefix ?? null;
        return match ($kind) {
            'indicator' => $query->whereIn(DB::raw($column), $indicators),
            'project' => $query->where(fn (Builder $w) => $w
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_indicators as si')->whereRaw("si.project_id = $column")->whereIn('si.indicator_id', $indicators))
                ->when($factor !== null, fn ($f) => $f->orWhereExists(fn ($e) => FactorTree::within($e->selectRaw('1')->from('ndi.project_factors as sf')->whereRaw("sf.project_id = $column"), 'sf.ceycode', $factor)))),
            'factor' => $factor === null ? $query->whereRaw('false') : FactorTree::within($query, $column, $factor),
        };
    }

    /** What a project is about, for can(): the factors and indicators it is linked to. */
    public static function projectSubject(int $projectId): array
    {
        return [...DB::table('ndi.project_factors')->where('project_id', $projectId)->pluck('ceycode'),
            ...DB::table('ndi.project_indicators')->where('project_id', $projectId)->pluck('indicator_id')->map(fn ($id) => (int) $id)];
    }

    /**
     * Whether an aggregate for an area may be shown. Public indicators are visible to everyone
     * (subject to the indicator's minimum sample); anything else needs a 'view' grant whose geography
     * contains the area and whose subject and data class cover the indicator.
     */
    public function canSeeArea(string $level, string $code, object $indicator, int $sampleSize): bool
    {
        if ($this->steward) return true;
        if ($indicator->access_level === 'public' && $sampleSize >= (int) $indicator->min_public_sample) return true;

        $chain = $this->ancestry($level, $code);
        foreach ($this->grants as $g) {
            if (!self::allows($g, 'view')) continue;
            if (self::ACCESS_RANK[$indicator->access_level] > self::ACCESS_RANK[$g->max_access_level]) continue;
            if (!$this->covers($g, (int) $indicator->id)) continue;
            if ($g->geo_level === 'national' || ($chain[$g->geo_level] ?? null) === $g->geo_code) return true;
        }
        return false;
    }

    /** Whether $action is allowed for a record about an area. $subject '*' is for records no subject limits, such as coordination bodies. */
    public function canAtArea(string $action, string $level, string $code, string|int|array|null $subject = '*'): bool
    {
        if ($this->steward) return true;
        $chain = $this->ancestry($level, $code);
        if ($level !== 'national' && $chain === []) return false;
        foreach ($this->grants as $g) {
            if (!self::allows($g, $action) || ($subject !== '*' && !$this->covers($g, $subject))) continue;
            if ($g->geo_level === 'national' || ($chain[$g->geo_level] ?? null) === $g->geo_code) return true;
        }
        return false;
    }

    /** level => code for the area and every ancestor (national is implicit). */
    public function ancestry(string $level, string $code): array
    {
        if ($level === 'national') return [];
        $column = self::GEO_COLUMN[$level] ?? null;
        if (!$column) return [];
        $row = DB::selectOne("SELECT province_code, district_code, ds_code, gn_code FROM ndi.gn_units WHERE $column = ? LIMIT 1", [$code]);
        if (!$row) return [];
        $chain = ['province' => $row->province_code, 'district' => $row->district_code, 'ds' => $row->ds_code, 'gn' => $row->gn_code];
        // Keep only the area itself and its ancestors.
        $order = ['province', 'district', 'ds', 'gn'];
        return array_slice($chain, 0, array_search($level, $order, true) + 1, true);
    }

    /** Resources, risks, organisations and item details: public ones for everyone, others within the caller's view scope. */
    public function visibleRecords(Builder $query, string $alias): Builder
    {
        if ($this->steward) return $query;
        return $query->where(fn (Builder $w) => $w->where(fn (Builder $q) => $q->where("$alias.access_level", 'public')->where("$alias.status", '<>', 'rejected'))
            ->orWhere(fn (Builder $q) => $this->constrain($q, 'view', "$alias.gn_code", "$alias.ceycode", "$alias.access_level")));
    }

    /** Projects (alias p) that are public, or that lie in one of the caller's areas and within their data class. */
    public function visibleProjects(Builder $query): Builder
    {
        if ($this->steward) return $query;
        return $query->where(fn (Builder $w) => $w->where('p.access_level', 'public')
            ->orWhereExists(fn ($e) => $this->constrain($e->selectRaw('1')->from('ndi.project_locations as vl')->whereColumn('vl.project_id', 'p.id'), 'view', 'vl.gn_code', 'project:p.id', 'p.access_level')));
    }

    /** Plans that are public and approved, or that lie in one of the caller's areas and within their data class. */
    public function visiblePlans(Builder $query, string $plan): Builder
    {
        if ($this->steward) return $query;
        return $query->where(fn (Builder $w) => $w->where(fn (Builder $q) => $q->where("$plan.access_level", 'public')->whereIn("$plan.status", ['approved', 'active', 'closed']))
            ->orWhere(fn (Builder $q) => $this->constrain($q, 'view', "$plan.gn_code", null, "$plan.access_level")));
    }

    /** Keeps rows about areas inside (or equal to) one area. $levelColumn and $codeColumn are trusted expressions. */
    public static function insideArea(Builder $query, string $levelColumn, string $codeColumn, string $level, string $code): Builder
    {
        if ($level === 'national') return $query;
        $levels = array_keys(self::GEO_COLUMN);
        return $query->where(function (Builder $any) use ($levels, $levelColumn, $codeColumn, $level, $code) {
            foreach (array_slice($levels, (int) array_search($level, $levels, true)) as $inner) {
                $any->orWhere(fn (Builder $q) => $q->whereRaw("$levelColumn = ?", [$inner])->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.gn_units as inner_gn')
                    ->whereRaw('inner_gn.' . self::GEO_COLUMN[$inner] . " = $codeColumn")->where('inner_gn.' . self::GEO_COLUMN[$level], $code)));
            }
        });
    }

    /** constrain() for rows about an area instead of one GN: the whole area must lie inside one of the caller's scopes. */
    public function constrainArea(Builder $query, string $action, string $levelColumn, string $codeColumn, string $subject, string $accessColumn): Builder
    {
        if ($this->steward) return $query;
        return $query->where(function (Builder $outer) use ($action, $levelColumn, $codeColumn, $subject, $accessColumn) {
            $outer->whereRaw('false');
            foreach ($this->grants as $g) {
                if (!self::allows($g, $action)) continue;
                $outer->orWhere(function (Builder $q) use ($g, $levelColumn, $codeColumn, $subject, $accessColumn) {
                    $q->whereIn(DB::raw($accessColumn), array_keys(array_filter(self::ACCESS_RANK, fn ($rank) => $rank <= self::ACCESS_RANK[$g->max_access_level])));
                    $this->withinSubject($q, $g, $subject);
                    self::insideArea($q, $levelColumn, $codeColumn, $g->geo_level, (string) $g->geo_code);
                });
            }
        });
    }

    /**
     * Restrict a query over GN-level rows to what $action allows. $gnColumn, $subject (see withinSubject) and
     * $accessColumn are trusted column expressions from the calling code, never user input.
     */
    public function constrain(Builder $query, string $action, string $gnColumn, ?string $subject, string $accessColumn): Builder
    {
        if ($this->steward) return $query;

        $grants = array_values(array_filter($this->grants, fn ($g) => self::allows($g, $action)));
        if ($grants === []) return $query->whereRaw('false');

        return $query->where(function (Builder $outer) use ($grants, $gnColumn, $subject, $accessColumn) {
            foreach ($grants as $g) {
                $outer->orWhere(function (Builder $q) use ($g, $gnColumn, $subject, $accessColumn) {
                    $allowed = array_keys(array_filter(self::ACCESS_RANK, fn ($rank) => $rank <= self::ACCESS_RANK[$g->max_access_level]));
                    $q->whereIn(DB::raw($accessColumn), $allowed);
                    $this->withinSubject($q, $g, $subject);
                    if ($g->geo_level !== 'national') {
                        $column = self::GEO_COLUMN[$g->geo_level];
                        $q->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.gn_units as scope_gn')
                            ->whereRaw("scope_gn.gn_code = $gnColumn")
                            ->where("scope_gn.$column", $g->geo_code));
                    }
                });
            }
        });
    }
}
