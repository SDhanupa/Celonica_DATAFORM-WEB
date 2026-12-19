<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Capitals, Pillars and SDG targets that reach an Administration factor without a reviewed link of its own: those the web
 * research names for it, those of the nearest item above it, and those of the items below it. Read only: none of them
 * counts as a link until a person proposes it and the steward approves it, and each says where it comes from.
 */
class FactorLinks
{
    private const TYPES = ['capital', 'pillar', 'sdg_target'];

    /**
     * @param list<string> $above ceycodes of the items above, nearest first
     * @param list<string> $drafts review statuses of research facts the caller may see
     * @return list<object> one row per target and place (here, above, below)
     */
    public static function of(string $ceycode, array $above, bool $reviewer, array $drafts): array
    {
        $below = array_keys(array_diff_key(FactorTree::codes($ceycode), [$ceycode => 1]));
        $here = array_filter(self::facts([$ceycode], $reviewer, $drafts), fn ($f) => $f->basis === 'research');
        // A target with a link of its own is already listed, or was rejected for this item: the research does not raise it again.
        $decided = array_flip(array_map(fn ($m) => $m->key, DB::select("SELECT target_type || ':' || coalesce(capital_id, pillar_id, sdg_target_id) AS key FROM ndi.factor_mappings WHERE ceycode = ? AND target_type IN ('capital','pillar','sdg_target')", [$ceycode])));
        $rows = self::best(array_filter($here, fn ($f) => !isset($decided[$f->key])), 'here');

        $upper = $above ? self::facts($above, $reviewer, $drafts) : [];
        foreach (self::TYPES as $type) {
            foreach ($above as $code) {
                $facts = array_filter($upper, fn ($f) => $f->ceycode === $code && $f->target_type === $type);
                if (!$facts) continue;
                array_push($rows, ...self::best($facts, 'above'));
                break;
            }
        }
        array_push($rows, ...self::best($below ? self::facts($below, $reviewer, $drafts) : [], 'below'));
        return self::named($rows);
    }

    /** Links and researched facts of these items, the strongest first. */
    private static function facts(array $codes, bool $reviewer, array $drafts): array
    {
        $list = '{' . implode(',', array_map(fn ($c) => '"' . addcslashes($c, '"\\') . '"', $codes)) . '}';
        $marks = implode(',', array_fill(0, count($drafts), '?'));
        return DB::select(<<<SQL
            SELECT *, target_type || ':' || target_id AS key FROM (
                SELECT m.ceycode, m.target_type, coalesce(m.capital_id, m.pillar_id, m.sdg_target_id)::bigint AS target_id, 'link' AS basis, m.status, m.relation_type, m.relevance, m.rationale AS reason,
                       NULL::numeric AS confidence, NULL::bigint AS kb_record_id, NULL::text AS source_name, NULL::text AS source_url, NULL::boolean AS official, NULL::text AS quote
                FROM ndi.factor_mappings m
                WHERE m.ceycode = ANY(?::varchar[]) AND m.target_type IN ('capital','pillar','sdg_target') AND (m.status = 'approved' OR (m.status = 'pending' AND ?)) AND (m.valid_to IS NULL OR m.valid_to >= current_date)
                UNION ALL
                SELECT r.ceycode, r.attrs->'_target'->>'type', (r.attrs->'_target'->>'id')::bigint, 'research', r.review_status, r.attrs->'_target'->>'relation', r.attrs->'_target'->>'relevance', coalesce(r.body, r.attrs->>'Rationale'),
                       r.ai_confidence, r.id, coalesce(s.publisher, s.title), s.url, s.official, CASE WHEN e.access_class = 'Public' OR ? THEN e.quote END
                FROM ndi.kb_records r LEFT JOIN ndi.kb_sources s ON s.source_id = r.source_id LEFT JOIN ndi.kb_evidence e ON e.evidence_id = r.evidence_id
                WHERE r.ceycode = ANY(?::varchar[]) AND r.category IN ('capital_map','pillar_map','sdg_map') AND r.mapping_id IS NULL AND r.review_status IN ($marks) AND r.attrs->'_target'->>'ok' = 'true'
            ) f ORDER BY basis = 'link' DESC, status IN ('approved','accepted') DESC, confidence DESC NULLS LAST, kb_record_id
            SQL, [$list, $reviewer, in_array('pending', $drafts, true), $list, ...$drafts]);
    }

    /** One row per target: its strongest fact, and how many items and approved links stand behind it. */
    private static function best(array $facts, string $place): array
    {
        $out = [];
        foreach ($facts as $f) {
            $row = $out[$f->key] ??= (object) ((array) $f + ['place' => $place, 'codes' => [], 'approved' => 0]);
            $row->codes[$f->ceycode] = true;
            if ($f->basis === 'link' && $f->status === 'approved') $row->approved++;
        }
        foreach ($out as $row) { $row->items = count($row->codes); unset($row->codes, $row->key); }
        usort($out, fn ($a, $b) => [$b->approved, $b->items, $a->target_id] <=> [$a->approved, $a->items, $b->target_id]);
        return $out;
    }

    private static function named(array $rows): array
    {
        $names = [
            'capital' => DB::table('ndi.capitals')->get(['id', 'code', 'name_en', 'name_si', 'name_ta'])->keyBy('id'),
            'pillar' => DB::table('ndi.pillars')->get(['id', 'code', 'name_en', 'name_si', 'name_ta'])->keyBy('id'),
            'sdg_target' => DB::table('ndi.sdg_targets')->get(['id', 'goal_id', 'code', 'description_en as name_en', 'description_si as name_si', 'description_ta as name_ta'])->keyBy('id'),
        ];
        $items = DB::table('public.administrations')->whereIn('ceycode', array_unique(array_map(fn ($r) => $r->ceycode, $rows)))->get(['ceycode', 'name_en', 'name_si', 'name_ta'])->keyBy('ceycode');
        $out = [];
        foreach ($rows as $r) {
            if (!isset($names[$r->target_type][$r->target_id])) continue; // the target was retired since the research was loaded
            $r->target = $names[$r->target_type][$r->target_id];
            $r->item = $items[$r->ceycode] ?? null;
            if ($r->confidence !== null) $r->confidence = (float) $r->confidence;
            $out[] = $r;
        }
        return $out;
    }
}
