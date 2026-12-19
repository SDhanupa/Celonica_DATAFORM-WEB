<?php

namespace App\Services\Ndi;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The reports of UI/UX §11, all in one shape: a heading and sections of plain rows, already in the reader's language.
 * The screen shows it, the browser prints it and the Excel export writes it, so all three always agree. Every row is
 * read through NdiAccess: a report can never hold something the same person could not see on screen.
 */
class Reports
{
    private const RIGHT = ['value', 'previous', 'change', 'coverage', 'verified', 'quantity', 'members', 'women', 'households', 'budget', 'spent', 'share', 'count', 'answered', 'questions', 'divisions',
        'served', 'working', 'confidence', 'baseline', 'current', 'target_value', 'progress', 'amount', 'score', 'records', 'projects', 'year', 'priority', 'share_pct', 'area_ha', 'verified_ha', 'overlap_ha', 'not_drawn'];
    private const MAX_ROWS = 3000;

    private ?array $areas = null;

    public function __construct(private NdiAccess $access, private string $language = 'en') {}

    // ── 1. Village Resource Profile ──────────────────────────────────────────
    /** @param array{section?:?string, category_id?:?int, status?:?string} $filters */
    public function village(object $gn, string $period, array $filters = []): array
    {
        $data = VillageReport::of($this->access, $gn, $period);
        $checked = fn ($status) => empty($filters['status']) || ($filters['status'] === 'verified' ? in_array($status, Verification::VERIFIED, true) : $status === $filters['status']);
        $inSection = fn ($section) => empty($filters['section']) || $section === $filters['section'];
        $answers = array_filter($data['answers'], fn ($a) => $checked($a->status) && $inSection($a->profile_section) && (empty($filters['category_id']) || (int) $a->category_id === (int) $filters['category_id']));
        $profile = $data['profile'];
        return $this->report('village', $this->name($gn), $period, ['gn', $gn->gn_code], [
            $this->section('summary', ['item', 'detail'], [
                [$this->label('gn'), $this->name($gn) . " ($gn->gn_code)"], [$this->label('ds'), $this->area($gn->ds_en)], [$this->label('district'), $this->area($gn->dis_en)], [$this->label('province'), $this->area($gn->pro_en)],
                [$this->label('col.status'), $profile ? $this->label($profile->status) : $this->label('not_collected')],
                [$this->label('col.answered'), array_sum(array_map(fn ($s) => $s->answered, $data['sections'])) . ' / ' . array_sum(array_map(fn ($s) => $s->questions, $data['sections']))],
            ]),
            $this->section('answers', ['section', 'category', 'question', 'value', 'unit', 'previous', 'status', 'source', 'collected_on'], array_map(fn ($a) => [
                $this->label($a->profile_section ?? 'unassigned'), $a->category_name ? $this->pick($a->category_name, $a->category_si, $a->category_ta) : '', $this->name($a), $this->answer($a), $a->unit,
                $a->previous_period ? $this->answer((object) (['value_numeric' => $a->previous_numeric, 'value_text' => $a->previous_text, 'missing_reason' => null] + (array) $a)) . " ($a->previous_period)" : null,
                $this->label($a->status), $a->source_name ?? $a->source, $a->collected_on], $answers)),
            $this->section('resources', ['section', 'type', 'name', 'quantity', 'unit', 'condition', 'operating', 'ownership', 'status', 'location_verified'], $data['assets']->filter(fn ($a) => $checked($a->status) && $inSection($a->section))->map(fn ($a) => [
                $this->label($a->section), $this->label($a->asset_type, 'type'), $a->name, $this->number($a->quantity), $a->unit, $this->label($a->condition), $this->label($a->operating_status), $this->label($a->ownership), $this->label($a->status), $this->label($a->location_verified ? 'yes' : 'no')])),
            $this->land('resource_assets', 'gn', $gn->gn_code, null, fn ($q) => $this->narrowed($q, $filters)),
            ...($inSection('social') ? [$this->section('organizations', ['type', 'name', 'members', 'women', 'activity', 'status'], $data['organizations']->filter(fn ($o) => $checked($o->status))->map(fn ($o) => [
                $this->label($o->org_type, 'org'), $o->name, $o->members_total, $o->members_female, $this->label($o->activity_status), $this->label($o->status)]))] : []),
            ...($inSection('risk') ? [$this->section('risks', ['hazard', 'place', 'severity', 'likelihood', 'households', 'mitigation', 'action', 'status'], $data['risks']->filter(fn ($r) => $checked($r->status))->map(fn ($r) => [
                $this->label($r->hazard_type), $r->micro_location, $this->label($r->severity), $this->label($r->likelihood), $r->households_exposed, $r->mitigation_infrastructure, $this->label($r->action_status, 'action'), $this->label($r->status)]))] : []),
            ...($inSection('risk') ? [$this->land('risk_profiles', 'gn', $gn->gn_code, $period, fn ($q) => $this->narrowed($q, $filters, false))] : []),
            $this->section('plans', ['title', 'period', 'status'], array_map(fn ($p) => [$p->title, "{$p->period_start}–{$p->period_end}", $this->label($p->status)], $data['plans'])),
            $this->section('projects', ['code', 'title', 'status', 'budget'], array_map(fn ($p) => [$p->code, $p->title, $this->label($p->status), $this->number($p->budget_share)], $data['projects'])),
            $this->section('gaps', ['section', 'answered', 'questions'], array_map(fn ($s) => [$this->label($s->section), (int) $s->answered, (int) $s->questions], $data['sections'])),
            $this->section('sources', ['source', 'records', 'first', 'last'], array_map(fn ($s) => [$s->source, (int) $s->records, $s->first_collected, $s->last_collected], $data['appendix']['sources'])),
            $this->section('verification', ['status', 'records'], array_map(fn ($status, $n) => [$this->label($status), $n], array_keys($data['appendix']['status_counts']), $data['appendix']['status_counts'])),
        ]);
    }

    /** Measured ground by kind, or under each hazard: the union of the drawn areas, each piece counted once. */
    private function land(string $table, string $level, string $code, ?string $period, callable $filter): array
    {
        $risk = $table === 'risk_profiles';
        return $this->section($risk ? 'hazard_land' : 'land', [$risk ? 'hazard' : 'type', 'records', 'area_ha', 'verified_ha', 'overlap_ha', 'not_drawn'], array_map(fn ($r) => [
            $risk ? $this->label($r->kind) : $this->label($r->kind, 'type'), $r->records, $r->ha, $r->verified_ha, $r->overlap_ha, $r->not_drawn], DrawnAreas::totals($this->access, $table, $level, $code, $period, $filter)));
    }

    private function narrowed(Builder $q, array $filters, bool $bySection = true): Builder
    {
        if (!empty($filters['status'])) $filters['status'] === 'verified' ? $q->whereIn('a.status', Verification::VERIFIED) : $q->where('a.status', $filters['status']);
        if ($bySection && !empty($filters['section'])) $q->where('a.section', $filters['section']);
        return $q;
    }

    // ── 2. Administration factor ─────────────────────────────────────────────
    public function factor(object $factor, array $path, string $level, string $code, string $period): array
    {
        $indicators = DB::table('ndi.indicators as i')->where('i.active', true)->whereIn('i.id', FactorTree::indicators($factor->ceycode))->orderBy('i.code')->get('i.*');
        $mappings = $this->current(DB::table('ndi.factor_mappings as m')->leftJoin('ndi.capitals as c', 'c.id', '=', 'm.capital_id')->leftJoin('ndi.pillars as p', 'p.id', '=', 'm.pillar_id')->leftJoin('ndi.sdg_targets as t', 't.id', '=', 'm.sdg_target_id')
            ->where('m.ceycode', $factor->ceycode)->whereIn('m.target_type', ['capital', 'pillar', 'sdg_target']))->orderBy('m.target_type')->get(['m.*', 'c.code as capital_code', 'p.code as pillar_code', 't.code as target_code', 't.description_en as target_text']);
        $name = $this->name($factor);
        $main = $indicators->first(fn ($i) => $i->ceycode === $factor->ceycode) ?? $indicators->first();
        return $this->report('factor', "$name ($factor->ceycode)", $period, [$level, $code], [
            $this->section('identity', ['item', 'detail'], [[$this->label('col.ceycode'), $factor->ceycode], [$this->label('col.code'), $factor->code], [$this->label('col.name'), $name], [$this->label('component'), $this->label(strtolower((string) $factor->section))],
                [$this->label('col.level'), (string) $factor->cey_level], [$this->label('col.path'), implode(' › ', array_map(fn ($p) => $this->name($p), $path))]]),
            $this->section('mappings', ['framework', 'linked_to', 'relation', 'relevance', 'rationale', 'evidence', 'assessed_on'], $mappings->map(fn ($m) => [$this->label($m->target_type),
                $m->capital_code ? $this->label($m->capital_code, 'capital') : ($m->pillar_code ? $this->label($m->pillar_code, 'pillar') : "$m->target_code $m->target_text"), $this->label($m->relation_type), $this->label($m->relevance), $m->rationale, $m->evidence, $m->assessed_on])),
            $this->indicatorSection($indicators, $level, $code, $period),
            ...($main ? [$this->distribution($main, $level, $code, $period)] : []),
            $this->resources($level, $code, fn ($q) => FactorTree::within($q, 'a.ceycode', $factor->ceycode)),
            $this->projectSection($level, $code, fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_factors as f')->whereColumn('f.project_id', 'p.id')->tap(fn ($f) => FactorTree::within($f, 'f.ceycode', $factor->ceycode)))),
            $this->risks($level, $code, $period, fn ($q) => FactorTree::within($q, 'a.ceycode', $factor->ceycode)),
        ]);
    }

    // ── 3 and 5. Capital and Pillar ──────────────────────────────────────────
    public function capital(object $capital, string $level, string $code, string $period): array
    {
        $indicators = DB::table('ndi.indicators')->where(['active' => true, 'capital_id' => $capital->id])->orderBy('profile_section')->orderBy('sort_order')->orderBy('code')->get();
        $sections = array_keys(PlanBaseline::SECTION_CAPITAL, $capital->code, true);
        $figures = AreaFigures::of($this->access, $indicators, $level, $code, $period);
        return $this->report('capital', $this->framework($capital, 'capital'), $period, [$level, $code], [
            $this->indicatorSection($indicators->filter(fn ($i) => $figures[$i->id]['state'] === 'value'), $level, $code, $period, $figures),
            $this->coverageByArea($indicators, $level, $code, $period),
            $this->resources($level, $code, fn ($q) => $q->where(fn ($w) => $w->whereIn('a.section', $sections ?: [''])->orWhereExists(fn ($e) => $this->current($e->selectRaw('1')->from('ndi.factor_mappings as m')->whereColumn('m.ceycode', 'a.ceycode')->where('m.capital_id', $capital->id))))),
            $this->land('resource_assets', $level, $code, null, fn ($q) => $q->where(fn ($w) => $w->whereIn('a.section', $sections ?: [''])->orWhereExists(fn ($e) => $this->current($e->selectRaw('1')->from('ndi.factor_mappings as m')->whereColumn('m.ceycode', 'a.ceycode')->where('m.capital_id', $capital->id))))),
            $this->section('gaps', ['code', 'indicator', 'reason'], $indicators->filter(fn ($i) => in_array($figures[$i->id]['state'], ['no_data', 'not_applicable'], true))->map(fn ($i) => [$i->code, $this->name($i), $this->label($figures[$i->id]['reason'] ?? 'no_data')])),
            $this->factors('capital_id', [$capital->id]),
            $this->projectSection($level, $code, fn ($q) => $this->linked($q, 'capital_id', [$capital->id])),
        ]);
    }

    public function pillar(object $pillar, string $level, string $code, string $period): array
    {
        $plans = DB::table('ndi.plan_objectives as o')->join('ndi.development_plans as d', 'd.id', '=', 'o.plan_id')->join('ndi.gn_units as u', 'u.gn_code', '=', 'd.gn_code')->leftJoin('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')
            ->leftJoin('ndi.organizations as org', 'org.id', '=', 'o.responsible_organization_id')->where('o.pillar_id', $pillar->id)
            ->select('u.name_en', 'u.name_si', 'u.name_ta', 'd.title', 'o.strategic_objective', 'o.expected_outcome', 'i.name_en as indicator', 'o.target_value', 'o.target_year', 'org.name as responsible', 'o.responsible_text', 'd.status');
        $this->access->visiblePlans($plans, 'd');
        $this->inArea($plans, 'u', $level, $code);
        $indicators = DB::table('ndi.indicators')->where(['active' => true, 'pillar_id' => $pillar->id])->orderBy('code')->get();
        return $this->report('pillar', $this->framework($pillar, 'pillar'), $period, [$level, $code], [
            $this->section('outcomes', ['area', 'plan', 'objective', 'outcome', 'indicator', 'target', 'year', 'responsible', 'status'], $plans->orderBy('u.name_en')->limit(self::MAX_ROWS)->get()
                ->map(fn ($o) => [$this->name($o), $o->title, $o->strategic_objective, $o->expected_outcome, $o->indicator, $this->number($o->target_value), $o->target_year, $o->responsible ?? $o->responsible_text, $this->label($o->status)])),
            $this->projectSection($level, $code, fn ($q) => $this->linked($q, 'pillar_id', [$pillar->id])),
            $this->projectsByArea($level, $code, 'pillar_id', [$pillar->id]),
            $this->indicatorSection($indicators, $level, $code, $period),
            $this->factors('pillar_id', [$pillar->id]),
        ]);
    }

    // ── 4. SDG alignment ─────────────────────────────────────────────────────
    public function sdg(object $goal, string $level, string $code, string $period): array
    {
        $targets = DB::table('ndi.sdg_targets')->where('goal_id', $goal->id)->pluck('id')->all();
        $indicators = DB::table('ndi.indicators as i')->join('ndi.sdg_indicators as si', 'si.id', '=', 'i.sdg_indicator_id')->whereIn('si.target_id', $targets)->where('i.active', true)->orderBy('i.code')->get('i.*');
        $order = "regexp_replace(regexp_replace(%s, '(\\d+)', '00\\1', 'g'), '0*(\\d{3})', '\\1', 'g') COLLATE \"C\"";
        $official = DB::table('ndi.sdg_indicators as si')->join('ndi.sdg_targets as t', 't.id', '=', 'si.target_id')->whereIn('t.id', $targets)->orderByRaw(sprintf($order, 'si.code'))
            ->get(['t.code as target', 't.description_en as target_text', 'si.code', 'si.description_en', 'si.unit', 'si.direction']);
        $monitoring = DB::table('ndi.sdg_monitoring as m')->join('ndi.sdg_indicators as si', 'si.id', '=', 'm.sdg_indicator_id')->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 'm.geo_level')->on('g.code', '=', 'm.geo_code'))
            ->whereIn('si.target_id', $targets)->select('m.*', 'si.code', 'si.description_en', 'si.direction', 'g.name_en', 'g.name_si', 'g.name_ta');
        NdiAccess::insideArea($monitoring, 'm.geo_level', 'm.geo_code', $level, $code);
        $progress = app(SdgProgress::class);
        return $this->report('sdg', "$goal->id. " . $this->pick($goal->title_en, $goal->title_si, $goal->title_ta), $period, [$level, $code], [
            $this->factors('sdg_target_id', $targets),
            $this->section('monitoring', ['area', 'code', 'indicator', 'baseline', 'current', 'target_value', 'year', 'progress', 'status', 'evidence'], $monitoring->orderByRaw(sprintf($order, 'si.code'))->get()->map(function ($m) use ($progress) {
                $e = $progress->evaluate($m);
                return [$this->name($m), $m->code, $m->description_en, $this->number($m->baseline_value), $this->number($e['current']), $this->number($m->target_value), $m->target_year, $e['progress_pct'], $this->label($e['status']), $e['current_source']];
            })),
            $this->indicatorSection($indicators, $level, $code, $period),
            $this->projectSection($level, $code, fn ($q) => $this->linked($q, 'sdg_target_id', $targets)),
            $this->section('targets', ['target', 'description', 'code', 'indicator', 'unit'], $official->map(fn ($r) => [$r->target, $r->target_text, $r->code, $r->description_en, $r->unit])),
        ]);
    }

    // ── 6. Government organisation ───────────────────────────────────────────
    /** @param list<object> $scopes the organisation's active scopes; nothing outside them is counted */
    public function organization(object $organization, array $scopes, string $period): array
    {
        $inScope = function (Builder $q, string $gn, string $subject) use ($scopes) {
            return $q->where(function ($any) use ($scopes, $gn, $subject) {
                $any->whereRaw('false');
                foreach ($scopes as $s) {
                    $any->orWhere(function ($w) use ($s, $gn, $subject) {
                        if ($s->geo_level !== 'national') $w->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.gn_units as su')->whereRaw("su.gn_code = $gn")->where('su.' . NdiAccess::GEO_COLUMN[$s->geo_level], $s->geo_code));
                        $this->access->withinSubject($w->whereRaw('true'), $s, $subject);
                    });
                }
            });
        };
        $records = $inScope(DB::table('ndi.observations as o')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')->where('o.is_current', true)->where('o.period', $period)->where('o.status', '<>', 'draft'), 'o.gn_code', 'indicator:i.id');
        $this->access->constrain($records, 'view', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $projects = $this->projects('national', 'LK', fn ($q) => $q->where(fn ($w) => $w->where('p.lead_organization_id', $organization->id)->orWhereExists(fn ($e) => $inScope($e->selectRaw('1')->from('ndi.project_locations as sl')->whereColumn('sl.project_id', 'p.id'), 'sl.gn_code', 'project:p.id'))));
        $requests = DB::table('ndi.data_requests as r')->join('ndi.organizations as f', 'f.id', '=', 'r.from_organization_id')->leftJoin('ndi.organizations as t', 't.id', '=', 'r.to_organization_id')
            ->where(fn ($w) => $w->where('r.from_organization_id', $organization->id)->orWhere('r.to_organization_id', $organization->id))->orderByDesc('r.id')->limit(200)->get(['r.*', 'f.name as from_name', 't.name as to_name']);
        return $this->report('organization', $organization->name, $period, null, [
            $this->section('scope', ['level', 'area', 'subject', 'access'], array_map(fn ($s) => [$this->label($s->geo_level), $this->area($s->area_en) ?? $s->geo_code, $s->subject_prefix ? trim("$s->subject_prefix $s->subject_en") : $this->label($s->indicator_group ?? 'all'), $this->label($s->max_access_level)], $scopes)),
            $this->section('work', ['section', 'indicator', 'records', 'verified', 'divisions'], $records->groupBy('i.id', 'i.code', 'i.name_en', 'i.name_si', 'i.name_ta', 'i.profile_section')->orderBy('i.profile_section')->orderBy('i.code')
                ->selectRaw("i.profile_section, i.name_en, i.name_si, i.name_ta, count(*) AS records, round(100.0 * count(*) FILTER (WHERE o.status IN ($verified)) / count(*), 1) AS verified, count(DISTINCT o.gn_code) AS divisions")->limit(self::MAX_ROWS)->get()
                ->map(fn ($r) => [$this->label($r->profile_section ?? 'unassigned'), $this->name($r), (int) $r->records, (float) $r->verified, (int) $r->divisions])),
            $this->projectTable($projects),
            $this->section('requests', ['type', 'title', 'from', 'to', 'due', 'status'], $requests->map(fn ($r) => [$this->label($r->kind, 'request'), $r->title, $r->from_name, $r->to_name ?? $this->label('steward'), $r->due_date, $this->label($r->status)])),
        ]);
    }

    // ── 7. Data quality ──────────────────────────────────────────────────────
    /** @param object $quality the payload of GET /reports/quality, $coverage of GET /reports/coverage */
    public function quality(object $quality, object $coverage, string $level, string $code, string $period): array
    {
        return $this->report('quality', $this->areaName($level, $code), $period, [$level, $code], [
            $this->section('summary', ['item', 'detail'], [[$this->label('col.records'), $quality->totals->published_observations], [$this->label('col.source') . ' %', $quality->totals->source_completeness_pct], [$this->label('section.flags'), $quality->totals->flagged_observations]]),
            $this->section('completeness', ['section', 'questions', 'coverage', 'verified'], array_map(fn ($s) => [$this->label($s->section), (int) $s->indicators, $this->number($s->avg_coverage_pct), $this->number($s->avg_verified_share)], $coverage->sections)),
            $this->section('distribution', ['area', 'divisions', 'count', 'coverage', 'verified'], array_map(fn ($r) => [$this->name($r), (int) $r->gn_count, (int) $r->indicators_with_data, $this->number($r->avg_coverage_pct), $this->number($r->avg_verified_share)], $coverage->rows)),
            $this->section('verification', ['status', 'records'], array_map(fn ($r) => [$this->label($r->status), (int) $r->n], $quality->status)),
            $this->section('missing', ['reason', 'records'], array_map(fn ($r) => [$r->reason === 'has_value' ? $this->label('col.value') : $this->label($r->reason), (int) $r->n], $quality->missing)),
            $this->section('stale', ['code', 'indicator', 'latest', 'divisions'], array_map(fn ($r) => [$r->code, $r->name_en, $r->latest_period, (int) $r->gns], $quality->stale)),
            $this->section('boundaries', ['area', 'linked_to', 'share_pct'], array_map(fn ($r) => ["$r->name_a ($r->gn_a, $r->ds_a)", "$r->name_b ($r->gn_b, $r->ds_b)", round(100 * (float) $r->share, 1)], $quality->geography->overlap_list)),
            $this->section('flags', ['type', 'status', 'records', 'confidence'], array_map(fn ($r) => [$this->label($r->flag_type), $this->label($r->status), (int) $r->n, $this->number($r->avg_confidence)], $quality->flags)),
        ]);
    }

    // ── Village Development Plan, as a document ──────────────────────────────
    /** @param object $plan the payload of GET /plans/{id} */
    public function plan(object $plan): array
    {
        $p = $plan->plan;
        $issues = array_column(array_map(fn ($i) => [$i->id, $i->title], $plan->issues), 1, 0);
        $capitals = array_column(array_map(fn ($c) => [$c->id, $this->framework($c, 'capital')], $plan->capitals), 1, 0);
        $text = fn (array $fields) => array_values(array_filter(array_map(fn ($label, $value) => trim((string) $value) === '' ? null : [$label, $value], array_keys($fields), $fields)));
        $years = array_column(array_map(fn ($y) => [(int) $y->year, $this->number($y->amount)], $plan->investment), 1, 0);
        return $this->report('plan', $p->title, "{$p->period_start}–{$p->period_end}", ['gn', $p->gn_code], [
            $this->section('summary', ['item', 'detail'], $text([$this->label('gn') => $this->pick($p->gn_name_en, $p->gn_name_si, $p->gn_name_ta) . " ($p->gn_code)", $this->label('ds') => $this->area($p->ds_en), $this->label('cdc') => $p->cdc_name, $this->label('col.status') => $this->label($p->status),
                $this->label('approved') => $p->approved_by_name ? "$p->approved_by_name, " . substr((string) $p->approved_at, 0, 10) : null, $this->label('plan.vision') => $p->vision])),
            $this->section('context', ['item', 'detail'], $text([$this->label('plan.baseline') => $p->baseline_summary, $this->label('plan.history') => $p->context_history, $this->label('plan.participation') => $p->participation_process, $this->label('plan.risks') => $p->risk_sustainability ?? null])),
            $this->section('capitals', ['capital', 'score', 'strengths', 'gaps', 'needs', 'evidence'], array_map(fn ($c) => [$capitals[$c->id], $c->score, $c->strengths, $c->gaps, $c->needs, $c->evidence], $plan->capitals)),
            $this->section('issues', ['priority', 'type', 'title', 'description', 'root_causes', 'affected_groups', 'capital', 'poverty', 'affected', 'evidence'], array_map(fn ($i) => [(int) $i->priority, $this->label($i->kind === 'risk' ? 'issue.risk' : $i->kind), $i->title, $i->description, $i->root_causes ?? null, $i->affected_groups ?? null, $capitals[$i->capital_id ?? 0] ?? null, $this->label($i->poverty_dimension), $i->affected_households, $i->evidence], $plan->issues)),
            $this->section('outcomes', ['pillar', 'approach', 'item', 'baseline', 'objective', 'outcome', 'capital', 'indicator', 'baseline_value', 'yearly_targets', 'target', 'year', 'responsible'], array_map(fn ($o) => [$o->pillar_name, $this->label($o->approach), $issues[$o->issue_id ?? 0] ?? null, $o->baseline, $o->strategic_objective, $o->expected_outcome,
                implode(', ', array_map(fn ($c) => $capitals[$c] ?? '', $o->capital_ids)), $o->indicator_name,
                ($o->baseline_value ?? null) === null ? null : $this->number($o->baseline_value) . " ($o->baseline_year)", implode(', ', array_map(fn ($y) => ((array) $y)['year'] . ': ' . $this->number(((array) $y)['target_value']), $o->yearly_targets ?? [])),
                $this->number($o->target_value), $o->target_year, $o->responsible_organization ?? $o->responsible_text], $plan->objectives)),
            $this->section('projects', ['priority', 'code', 'title', 'status', 'budget', 'start', 'end'], array_map(fn ($x) => [$x->plan_priority ?? null, $x->code, $x->title, $this->label($x->status), $this->number($x->budget), $x->start_date, $x->end_date], $plan->projects)),
            $this->section('design', ['title', 'outputs', 'outcomes', 'capital_formation', 'lead', 'partners', 'reporting'], array_map(fn ($x) => [$x->title, $x->outputs ?? null, $x->outcomes ?? null, $x->capital_formation ?? null, $x->lead_organization ?? null, $x->partners ?? null, empty($x->reporting_frequency) ? null : $this->label($x->reporting_frequency)], $plan->projects)),
            $this->section('investment', ['year', 'amount'], array_map(fn ($y, $a) => [$y, $a], array_keys($years), $years)),
            $this->section('funding', ['source', 'status', 'amount'], array_map(fn ($f) => [$this->label($f->source_type), $this->label($f->status), $this->number($f->amount)], $plan->funding)),
            $this->section('implementation', ['item', 'detail'], $text([$this->label('plan.resources') => $p->resource_mobilisation, $this->label('plan.implementation') => $p->implementation_arrangements, $this->label('plan.mel') => $p->mel_framework])),
            $this->section('reports', ['type', 'period', 'budget', 'spent', 'achievements', 'missed_targets', 'lessons', 'problems', 'next_steps'], array_map(fn ($r) => [$this->label($r->kind), "$r->period_from – $r->period_to", $this->number($r->figures->budget), $this->number($r->figures->spent_total), $r->achievements, $r->missed_targets ?? null, $r->lessons ?? null, $r->issues, $r->next_steps], $plan->reports)),
        ]);
    }

    // ── shared sections ──────────────────────────────────────────────────────
    private function indicatorSection(Collection $indicators, string $level, string $code, string $period, ?array $figures = null): array
    {
        $figures ??= AreaFigures::of($this->access, $indicators, $level, $code, $period);
        return $this->section('indicators', ['code', 'indicator', 'value', 'unit', 'period', 'previous', 'change', 'coverage', 'verified', 'status'], $indicators->map(function ($i) use ($figures) {
            $f = $figures[$i->id];
            $value = $f['state'] === 'value' ? ($f['value'] ?? $this->shares($f['distribution'], $i)) : null;
            $change = isset($f['previous']) && $f['value'] !== null ? round($f['value'] - $f['previous']['value'], 2) : null;
            return [$i->code, $this->name($i), $value, $i->unit, $f['period'] ?? null, $f['previous']['value'] ?? null, $change, $f['coverage_pct'] ?? null, $f['verified_share'] ?? null,
                $f['state'] === 'value' ? (($f['verified_share'] ?? 0) > 0 ? $this->label('verified') : $this->label('unverified')) : $this->label($f['state'] === 'no_data' ? ($f['reason'] ?? 'no_data') : $f['state'])];
        }));
    }

    /** One indicator across the areas directly below. */
    private function distribution(object $indicator, string $level, string $code, string $period): array
    {
        $child = NdiAccess::CHILD_LEVEL[$level];
        $rows = $child ? DB::select("SELECT g.code, g.name_en, g.name_si, g.name_ta, g.gn_count, r.* FROM ndi.geo_units g LEFT JOIN ndi.indicator_results r ON r.geo_level = g.level AND r.geo_code = g.code AND r.indicator_id = ? AND r.period = ? AND r.basis = 'all' WHERE g.level = ? AND g.parent_code = ? ORDER BY g.name_en", [$indicator->id, $period, $child, $code]) : [];
        return $this->section('distribution', ['area', 'value', 'unit', 'coverage', 'verified', 'status'], array_map(function ($r) use ($indicator, $child) {
            $f = AreaFigures::present($this->access, $indicator, $r, $child, $r->code, 'no_data');
            return [$this->name($r), $f['state'] === 'value' ? ($f['value'] ?? $this->shares($f['distribution'], $indicator)) : null, $indicator->unit, $f['coverage_pct'] ?? null, $f['verified_share'] ?? null, $f['state'] === 'value' ? '' : $this->label($f['state'])];
        }, $rows), $this->name($indicator));
    }

    private function coverageByArea(Collection $indicators, string $level, string $code, string $period): array
    {
        $child = NdiAccess::CHILD_LEVEL[$level];
        $public = $indicators->filter(fn ($i) => $this->access->canSeeArea($level, $code, $i, PHP_INT_MAX))->pluck('id')->all();
        $rows = $child && $public ? DB::table('ndi.geo_units as g')->leftJoin('ndi.indicator_results as r', fn ($j) => $j->on('r.geo_level', '=', 'g.level')->on('r.geo_code', '=', 'g.code')->where('r.period', $period)->where('r.basis', 'all')->whereIn('r.indicator_id', $public))
            ->where(['g.level' => $child, 'g.parent_code' => $code])->groupBy('g.code', 'g.name_en', 'g.name_si', 'g.name_ta', 'g.gn_count')->orderBy('g.name_en')
            ->selectRaw('g.name_en, g.name_si, g.name_ta, g.gn_count, count(r.indicator_id) AS n, round(avg(r.coverage_pct), 1) AS coverage, round(avg(r.verified_share), 1) AS verified')->get() : collect();
        return $this->section('distribution', ['area', 'divisions', 'count', 'coverage', 'verified'], $rows->map(fn ($r) => [$this->name($r), (int) $r->gn_count, (int) $r->n, $this->number($r->coverage), $this->number($r->verified)]));
    }

    private function resources(string $level, string $code, callable $filter): array
    {
        return $this->section('resources', ['section', 'type', 'count', 'working', 'divisions', 'served'], array_map(fn ($r) => [$this->label($r->section), $this->label($r->asset_type, 'type'), (int) $r->assets, (int) $r->working, (int) $r->divisions, (int) $r->served], self::services($this->access, $level, $code, $filter)));
    }

    /**
     * Registered resources by type: how many, how many work, in how many GN divisions they are, and how many they serve
     * (their own division and every division named in their service area).
     */
    public static function services(NdiAccess $access, string $level, string $code, ?callable $filter = null): array
    {
        $visible = function () use ($access, $filter) {
            $q = DB::table('ndi.resource_assets as a')->where('a.active', true)->where('a.status', '<>', 'rejected')->select('a.id', 'a.gn_code', 'a.section', 'a.asset_type', 'a.operating_status');
            if (!$access->steward) $q->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($x) => $access->constrain($x, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level')));
            return $filter ? $filter($q) : $q;
        };
        $area = fn (Builder $q) => $level === 'national' ? $q : $q->where('u.' . NdiAccess::GEO_COLUMN[$level], $code);
        $here = $area(DB::query()->fromSub($visible(), 'v')->join('ndi.gn_units as u', 'u.gn_code', '=', 'v.gn_code'))->groupBy('v.section', 'v.asset_type')
            ->selectRaw("v.section, v.asset_type, count(*) AS assets, count(*) FILTER (WHERE v.operating_status = 'operational') AS working, count(DISTINCT v.gn_code) AS divisions")->get()->keyBy(fn ($r) => "$r->section|$r->asset_type");
        $reach = DB::query()->fromSub($visible(), 'v')->selectRaw('v.section, v.asset_type, v.gn_code')->union(DB::query()->fromSub($visible(), 'v')->join('ndi.coverage_areas as c', 'c.asset_id', '=', 'v.id')->selectRaw('v.section, v.asset_type, c.gn_code'));
        $rows = $area(DB::query()->fromSub($reach, 'r')->join('ndi.gn_units as u', 'u.gn_code', '=', 'r.gn_code'))->groupBy('r.section', 'r.asset_type')->selectRaw('r.section, r.asset_type, count(DISTINCT r.gn_code) AS served')->orderBy('r.section')->orderByDesc('served')->get();
        return $rows->map(fn ($r) => (object) ['section' => $r->section, 'asset_type' => $r->asset_type, 'served' => (int) $r->served, 'assets' => (int) ($here["$r->section|$r->asset_type"]->assets ?? 0),
            'working' => (int) ($here["$r->section|$r->asset_type"]->working ?? 0), 'divisions' => (int) ($here["$r->section|$r->asset_type"]->divisions ?? 0)])->all();
    }

    private function risks(string $level, string $code, string $period, callable $filter): array
    {
        $q = DB::table('ndi.risk_profiles as a')->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->where('a.active', true)->where('a.status', '<>', 'rejected')->where('a.period', $period);
        if (!$this->access->steward) $q->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($x) => $this->access->constrain($x, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level')));
        $this->inArea($filter($q), 'u', $level, $code);
        return $this->section('risks', ['area', 'hazard', 'severity', 'likelihood', 'households', 'action', 'status'], $q->orderBy('u.name_en')->limit(self::MAX_ROWS)->get(['a.*', 'u.name_en', 'u.name_si', 'u.name_ta'])
            ->map(fn ($r) => [$this->name($r), $this->label($r->hazard_type), $this->label($r->severity), $this->label($r->likelihood), $r->households_exposed, $this->label($r->action_status, 'action'), $this->label($r->status)]));
    }

    private function factors(string $column, array $ids): array
    {
        $rows = $this->current(DB::table('ndi.factor_mappings as m')->leftJoin('public.administrations as a', 'a.ceycode', '=', 'm.ceycode')->leftJoin('ndi.sdg_targets as t', 't.id', '=', 'm.sdg_target_id')->whereIn("m.$column", $ids ?: [0]))
            ->orderBy('t.code')->orderBy('m.ceycode')->limit(self::MAX_ROWS)->get(['m.*', 'a.name_en', 'a.name_si', 'a.name_ta', 't.code as target', 't.description_en as target_text']);
        $sdg = $column === 'sdg_target_id';
        return $this->section('factors', [...($sdg ? ['target', 'description'] : []), 'ceycode', 'factor', 'relation', 'relevance', 'rationale', 'evidence', 'assessed_on'],
            $rows->map(fn ($m) => [...($sdg ? [$m->target, $m->target_text] : []), $m->ceycode, $this->name($m), $this->label($m->relation_type), $this->label($m->relevance), $m->rationale, $m->evidence, $m->assessed_on]));
    }

    private function projects(string $level, string $code, callable $filter): Collection
    {
        $column = $level === 'national' ? null : NdiAccess::GEO_COLUMN[$level];
        $q = DB::table('ndi.projects as p')->leftJoin('ndi.organizations as o', 'o.id', '=', 'p.lead_organization_id')->where('p.status', '<>', 'cancelled')
            ->select('p.id', 'p.code', 'p.title', 'p.status', 'p.budget', 'p.start_date', 'p.end_date', 'o.name as lead')
            ->selectRaw('(SELECT coalesce(sum(e.amount), 0) FROM ndi.project_expenditures e WHERE e.project_id = p.id) AS spent');
        if ($column) {
            // Only this area's part of a budget, so the reports of two areas can be added up.
            $q->selectRaw("(SELECT coalesce(sum(l.coverage_share), 0) FROM ndi.project_locations l JOIN ndi.gn_units u ON u.gn_code = l.gn_code WHERE l.project_id = p.id AND u.$column = ?) AS share", [$code])
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_locations as fl')->join('ndi.gn_units as fu', 'fu.gn_code', '=', 'fl.gn_code')->whereColumn('fl.project_id', 'p.id')->where("fu.$column", $code));
        } else {
            $q->selectRaw('1.0 AS share');
        }
        $this->access->visibleProjects($q);
        return $filter($q)->orderBy('p.code')->limit(self::MAX_ROWS)->get();
    }

    private function projectSection(string $level, string $code, callable $filter): array
    {
        return $this->projectTable($this->projects($level, $code, $filter));
    }

    private function projectTable(Collection $projects): array
    {
        return $this->section('projects', ['code', 'title', 'lead', 'status', 'budget', 'spent', 'start', 'end'], $projects->map(fn ($p) => [$p->code, $p->title, $p->lead, $this->label($p->status),
            $p->budget === null ? null : round((float) $p->budget * (float) $p->share, 2), round((float) $p->spent * (float) $p->share, 2), $p->start_date, $p->end_date]));
    }

    private function projectsByArea(string $level, string $code, string $link, array $ids): array
    {
        $child = NdiAccess::CHILD_LEVEL[$level];
        if (!$child) return $this->section('distribution', ['area', 'projects', 'budget'], []);
        $column = NdiAccess::GEO_COLUMN[$child];
        $q = DB::table('ndi.projects as p')->join('ndi.project_locations as l', 'l.project_id', '=', 'p.id')->join('ndi.gn_units as u', 'u.gn_code', '=', 'l.gn_code')->join('ndi.geo_units as g', fn ($j) => $j->on('g.code', '=', "u.$column")->where('g.level', $child))
            ->where('p.status', '<>', 'cancelled')->where('g.parent_code', $code)->groupBy('g.code', 'g.name_en', 'g.name_si', 'g.name_ta')->orderBy('g.name_en')
            ->selectRaw('g.name_en, g.name_si, g.name_ta, count(DISTINCT p.id) AS projects, round(sum(p.budget * l.coverage_share), 2) AS budget');
        $this->access->visibleProjects($q);
        return $this->section('distribution', ['area', 'projects', 'budget'], $this->linked($q, $link, $ids)->get()->map(fn ($r) => [$this->name($r), (int) $r->projects, $this->number($r->budget)]));
    }

    // ── helpers ──────────────────────────────────────────────────────────────
    private function linked(Builder $projects, string $column, array $ids): Builder
    {
        return $projects->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_links as k')->whereColumn('k.project_id', 'p.id')->whereIn("k.$column", $ids ?: [0]));
    }

    /** Approved and not retired. */
    private function current(Builder $mappings): Builder
    {
        return $mappings->where('m.status', 'approved')->whereRaw('(m.valid_to IS NULL OR m.valid_to >= current_date)');
    }

    private function inArea(Builder $q, string $unit, string $level, string $code): Builder
    {
        return $level === 'national' ? $q : $q->where("$unit." . NdiAccess::GEO_COLUMN[$level], $code);
    }

    private function report(string $kind, string $subject, string $period, ?array $area, array $sections): array
    {
        return ['kind' => $kind, 'title' => $this->label("report.$kind"), 'subject' => $subject, 'period' => $period,
            'area' => $area ? ['level' => $area[0], 'code' => $area[1], 'level_label' => $this->label($area[0]), 'name' => $this->areaName($area[0], $area[1])] : null,
            'generated_at' => now()->toIso8601String(), 'language' => $this->language, 'sections' => array_values(array_filter($sections))];
    }

    private function section(string $key, array $columns, iterable $rows, ?string $note = null): array
    {
        $unit = array_search('unit', $columns, true);
        if ($unit !== false) {
            $words = Settings::all()['units'];
            $rows = collect($rows)->map(fn ($r) => array_replace($r, [$unit => $words[$r[$unit]][['en' => 0, 'si' => 1, 'ta' => 2][$this->language]] ?? $r[$unit]]));
        }
        return ['key' => $key, 'title' => $this->label("section.$key"), 'note' => $note, 'rows' => array_values(is_array($rows) ? $rows : collect($rows)->all()),
            'columns' => array_map(fn ($c) => ['key' => $c, 'label' => $this->label('col.' . ($c === 'target_value' ? 'target' : $c)), 'align' => in_array($c, self::RIGHT, true) ? 'right' : 'left'], $columns)];
    }

    private function label(?string $code, ?string $group = null): string
    {
        return Labels::of($code, $this->language, $group);
    }

    private function area(?string $en): ?string
    {
        $this->areas ??= Labels::areas($this->language);
        return $this->areas["area.$en"] ?? $en;
    }

    private function pick(?string $en, ?string $si, ?string $ta): string
    {
        return (string) (['si' => $si, 'ta' => $ta][$this->language] ?? null ?: $en ?: $si);
    }

    private function name(object $row): string
    {
        return $this->pick($row->name_en ?? null, $row->name_si ?? null, $row->name_ta ?? null);
    }

    private function framework(object $row, string $group): string
    {
        return ($this->language === 'si' ? $row->name_si : ($this->language === 'ta' ? $row->name_ta : null)) ?: $this->label($row->code, $group);
    }

    private function areaName(string $level, string $code): string
    {
        $unit = $level === 'national' ? null : DB::selectOne('SELECT name_en, name_si, name_ta FROM ndi.geo_units WHERE level = ? AND code = ?', [$level, $code]);
        return $unit ? $this->name($unit) : $this->label('national');
    }

    private function number(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /** One answer as a person would write it: the option's own words, yes or no, or the number. */
    private function answer(object $a): mixed
    {
        if ($a->missing_reason) return $this->label($a->missing_reason);
        if ($a->value_type === 'boolean') return $this->label((float) $a->value_numeric ? 'yes' : 'no');
        if ($a->value_text !== null) return $this->option($a->options, $a->value_text);
        return $this->number($a->value_numeric);
    }

    private function option(mixed $options, string $value): string
    {
        foreach (is_string($options) ? json_decode($options) ?? [] : ($options ?? []) as $o) if ($o->value === $value) return ($o->{"label_$this->language"} ?? null) ?: ($o->label_en ?? $value);
        return $value;
    }

    /** A distribution in one cell: "Good 12 · Poor 3". */
    private function shares(?array $distribution, object $indicator): ?string
    {
        if (!$distribution) return null;
        arsort($distribution);
        return implode(' · ', array_map(fn ($value, $n) => $this->option($indicator->options, (string) $value) . " $n", array_keys($distribution), $distribution));
    }
}
