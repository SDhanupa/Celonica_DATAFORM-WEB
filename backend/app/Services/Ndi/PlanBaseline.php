<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * What the Village Resource Profile already says about a plan's GN (A4.8 "Resource Profile → VDP").
 *
 * Nothing here writes to the plan: each suggestion names the record it comes from, and a person decides whether it
 * becomes one of the plan's problems or opportunities. Only records the caller may see are read.
 */
class PlanBaseline
{
    /** Answers that describe a need, whatever the question. */
    private const POOR_ANSWERS = ['poor', 'insecure', 'not_working', 'none', 'dumped'];
    /** The Capital each register section belongs to. */
    public const SECTION_CAPITAL = ['natural' => 'NATURAL', 'physical' => 'PHYSICAL', 'human' => 'HUMAN', 'financial' => 'ECONOMIC', 'social' => 'SOCIAL', 'institutional' => 'INSTITUTIONAL', 'cultural' => 'CULTURAL'];
    private const BEHIND_POINTS = 10; // a share this many points worse than the DS division's is worth discussing

    public static function of(NdiAccess $access, object $plan): array
    {
        $gn = $plan->gn_code;
        $visible = fn (object $r) => $r->access_level === 'public' || $access->can('view', $gn, $r->indicator_id ?? $r->ceycode ?? null, $r->access_level);
        $published = fn () => DB::table('ndi.observations')->where(['gn_code' => $gn, 'is_current' => true])->whereNotIn('status', ['draft', 'rejected']);
        $period = $published()->where('method', '<>', 'census')->max('period') ?? $published()->max('period');

        $answers = array_values(array_filter(DB::select(<<<'SQL'
            SELECT o.id, o.period, o.value_numeric, o.value_text, o.missing_reason, o.status, o.access_level, o.indicator_id, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.value_type, i.direction, i.options, i.capital_id, i.profile_section AS section
            FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id
            WHERE o.gn_code = ? AND o.is_current AND o.status NOT IN ('draft','rejected') AND i.active AND o.period = ?
            ORDER BY i.profile_section, i.sort_order, i.code
            SQL, [$gn, $period]), $visible));
        $capitals = DB::table('ndi.capitals')->where('active', true)->orderBy('sort_order')->get(['id', 'code', 'name_en', 'name_si', 'name_ta'])->keyBy('code');
        $used = DB::table('ndi.plan_issues')->where('plan_id', $plan->id)->whereNotNull('source_kind')->get(['source_kind', 'source_id'])->map(fn ($i) => "$i->source_kind:$i->source_id")->flip();

        $out = [];
        $add = function (string $source, int $id, string $kind, string $reason, object $names, ?int $capital, int $priority, array $evidence) use (&$out, $used) {
            $out["$source:$id"] ??= ['source_kind' => $source, 'source_id' => $id, 'kind' => $kind, 'reason' => $reason, 'name_en' => $names->name_en, 'name_si' => $names->name_si ?? null, 'name_ta' => $names->name_ta ?? null,
                'capital_id' => $capital, 'priority' => $priority, 'evidence' => $evidence, 'used' => isset($used["$source:$id"])];
        };

        foreach ($answers as $a) {
            if ($a->missing_reason) continue;
            $evidence = ['period' => $a->period, 'status' => $a->status];
            if ($a->value_text !== null && in_array($a->value_text, self::POOR_ANSWERS, true)) $add('observation', $a->id, 'problem', 'poor_answer', $a, $a->capital_id, 20, $evidence + ['value' => $a->value_text, 'options' => json_decode($a->options ?? 'null')]);
            elseif ($a->value_type === 'boolean' && $a->direction === 'higher_better' && (float) $a->value_numeric === 0.0) $add('observation', $a->id, 'problem', 'missing_service', $a, $a->capital_id, 30, $evidence);
            elseif ($a->value_type === 'boolean' && $a->direction === 'lower_better' && (float) $a->value_numeric === 1.0) $add('observation', $a->id, 'problem', 'present_hazard', $a, $a->capital_id, 15, $evidence);
        }

        // Shares that are clearly worse here than in the DS division as a whole.
        $ds = (string) DB::table('ndi.gn_units')->where('gn_code', $gn)->value('ds_code');
        foreach (DB::select(<<<'SQL'
            SELECT i.id, i.name_en, i.name_si, i.name_ta, i.capital_id, i.direction, i.access_level, i.ceycode, i.min_public_sample, g.value_numeric AS here, d.value_numeric AS ds, d.sample_size, o.id AS observation_id
            FROM ndi.indicators i
            JOIN ndi.indicator_results g ON g.indicator_id = i.id AND g.period = ? AND g.basis = 'all' AND g.geo_level = 'gn' AND g.geo_code = ?
            JOIN ndi.indicator_results d ON d.indicator_id = i.id AND d.period = g.period AND d.basis = 'all' AND d.geo_level = 'ds' AND d.geo_code = ?
            JOIN ndi.observations o ON o.indicator_id = i.numerator_id AND o.gn_code = g.geo_code AND o.period = g.period AND o.is_current
            WHERE i.active AND i.aggregation = 'ratio' AND i.direction <> 'neutral' AND d.sample_size >= 3
            SQL, [$period, $gn, $ds]) as $r) {
            $behind = $r->direction === 'higher_better' ? $r->ds - $r->here : $r->here - $r->ds;
            if ($behind < self::BEHIND_POINTS || !$access->canSeeArea('gn', $gn, $r, 1) || !$access->canSeeArea('ds', $ds, $r, (int) $r->sample_size)) continue;
            $add('observation', (int) $r->observation_id, 'problem', 'behind_ds', $r, $r->capital_id, 25, ['here' => round((float) $r->here, 1), 'ds' => round((float) $r->ds, 1), 'period' => $period]);
        }

        foreach (DB::select("SELECT * FROM ndi.risk_profiles WHERE gn_code = ? AND active AND status <> 'rejected' AND severity IN ('high','critical') ORDER BY severity, id", [$gn]) as $r) {
            if ($visible($r)) $add('risk', $r->id, 'problem', 'risk', (object) ['name_en' => $r->hazard_type], null, $r->severity === 'critical' ? 5 : 10,
                ['hazard_type' => $r->hazard_type, 'severity' => $r->severity, 'likelihood' => $r->likelihood, 'households' => $r->households_exposed, 'action_status' => $r->action_status, 'period' => $r->period, 'status' => $r->status]);
        }
        foreach (DB::select("SELECT * FROM ndi.resource_assets WHERE gn_code = ? AND active AND status <> 'rejected' ORDER BY section, name", [$gn]) as $r) {
            if (!$visible($r)) continue;
            $capital = $capitals[self::SECTION_CAPITAL[$r->section] ?? '']->id ?? null;
            $facts = ['condition' => $r->condition, 'operating_status' => $r->operating_status, 'status' => $r->status];
            if (in_array($r->condition, ['poor', 'unusable'], true) || in_array($r->operating_status, ['partly_operational', 'not_operational'], true)) $add('asset', $r->id, 'problem', 'asset_condition', (object) ['name_en' => $r->name], $capital, 20, $facts);
            elseif ($r->operating_status === 'unused') $add('asset', $r->id, 'opportunity', 'asset_unused', (object) ['name_en' => $r->name], $capital, 40, $facts);
        }
        foreach (DB::select("SELECT * FROM ndi.community_organizations WHERE gn_code = ? AND active AND status <> 'rejected' ORDER BY name", [$gn]) as $r) {
            if (!$visible($r) || $r->activity_status === 'unknown') continue;
            $active = $r->activity_status === 'active';
            $add('organization', $r->id, $active ? 'opportunity' : 'problem', $active ? 'organization_active' : 'organization_inactive', (object) ['name_en' => $r->name], $capitals['SOCIAL']->id ?? null, $active ? 50 : 35,
                ['org_type' => $r->org_type, 'activity_status' => $r->activity_status, 'members' => $r->members_total, 'status' => $r->status]);
        }
        foreach (DB::select("SELECT id, body, kind, status, participant_role, created_at FROM ndi.community_feedback WHERE gn_code = ? AND status IN ('open','accepted') AND kind IN ('comment','dispute') ORDER BY created_at DESC LIMIT 30", [$gn]) as $r) {
            $add('feedback', $r->id, 'problem', 'feedback', (object) ['name_en' => mb_strimwidth($r->body, 0, 200, '…')], null, 45, ['participant_role' => $r->participant_role, 'status' => $r->status, 'date' => substr($r->created_at, 0, 10)]);
        }

        // Capitals the profile says little about: the plan's baseline there would rest on guesses.
        $asked = DB::table('ndi.indicators')->where('active', true)->whereNotNull('capital_id')->whereNotNull('profile_section')->where('aggregation', '<>', 'ratio')->selectRaw('capital_id, count(*) AS n')->groupBy('capital_id')->pluck('n', 'capital_id');
        $answered = collect($answers)->groupBy('capital_id')->map->count();
        $coverage = [];
        foreach ($capitals as $c) {
            $total = (int) ($asked[$c->id] ?? 0);
            $have = (int) ($answered[$c->id] ?? 0);
            $coverage[] = ['capital_id' => $c->id, 'code' => $c->code, 'name_en' => $c->name_en, 'name_si' => $c->name_si, 'name_ta' => $c->name_ta, 'answered' => $have, 'questions' => $total];
            if ($total > 0 && $have < $total / 2) $add('capital_gap', $c->id, 'problem', 'capital_gap', $c, $c->id, 60, ['answered' => $have, 'questions' => $total]);
        }
        $out = array_values($out);
        usort($out, fn ($x, $y) => [$x['used'], $x['priority'], $x['name_en']] <=> [$y['used'], $y['priority'], $y['name_en']]);

        return [
            'gn_code' => $gn, 'period' => $period, 'profile' => $period ? DB::selectOne('SELECT status, submitted_at, reviewed_at FROM ndi.village_profiles WHERE gn_code = ? AND period = ?', [$gn, $period]) : null,
            'suggestions' => $out, 'capitals' => $coverage,
            'figures' => array_map(fn ($a) => ['options' => json_decode($a->options ?? 'null')] + array_diff_key((array) $a, ['ceycode' => 1, 'options' => 1]),
                array_values(array_filter($answers, fn ($a) => !$a->missing_reason && $a->value_type !== 'boolean'))),
        ];
    }

    /** True when the record named as an issue's source belongs to this GN (or is a capital). */
    public static function ownsSource(string $gn, string $kind, int $id): bool
    {
        if ($kind === 'capital_gap') return DB::table('ndi.capitals')->where('id', $id)->exists();
        $table = ['observation' => 'observations', 'asset' => 'resource_assets', 'risk' => 'risk_profiles', 'organization' => 'community_organizations', 'feedback' => 'community_feedback'][$kind];
        return DB::table("ndi.$table")->where(['id' => $id, 'gn_code' => $gn])->exists();
    }
}
