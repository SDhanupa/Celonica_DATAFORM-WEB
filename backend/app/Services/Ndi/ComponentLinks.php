<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * The nine Administration components (Proposal §4) and the links between their items: the "component grid".
 *
 * One item, e.g. Goods "seats / chairs", is shown in every component it relates to, each related item with its own
 * hierarchy inside that component (Location: Building/Land › … › 9524 Repair of furniture). Links are factor
 * mappings with target_type 'component'; a pair is stored once and read from both sides. Same-component relations
 * are the master's own hierarchy, so a link must cross components.
 */
class ComponentLinks
{
    public const METHOD = 'keyword-components-v1';

    /** Proposal §4 order. 'section' is the value in public.administrations.section. */
    public const COMPONENTS = [
        ['section' => 'Location', 'subject' => 'Geographic units, land, places and boundaries', 'examples' => 'Village, GN boundary, farmland, water source'],
        ['section' => 'Person', 'subject' => 'People and demographic characteristics', 'examples' => 'Farmer, service recipient, worker'],
        ['section' => 'Organisation', 'subject' => 'Government, community, private and civil society organisations', 'examples' => "CDC, farmers' association, school, business"],
        ['section' => 'Goods', 'subject' => 'Goods, products and resources', 'examples' => 'Tea leaves, rice, agricultural produce'],
        ['section' => 'Services', 'subject' => 'Public and private services', 'examples' => 'Health, education, agricultural advisory services'],
        ['section' => 'Knowledge', 'subject' => 'Subject knowledge, local knowledge and technical knowledge', 'examples' => 'Tea-cultivation knowledge, traditional knowledge'],
        ['section' => 'Process', 'subject' => 'Activities and processes', 'examples' => 'Cultivation, harvesting, processing, distribution'],
        ['section' => 'Time', 'subject' => 'Periods, schedules and reporting periods', 'examples' => 'Growing season, monthly production, annual plan'],
        ['section' => 'Management', 'subject' => 'Governance, responsibilities, resource management and performance management', 'examples' => 'Project governance, budgeting, monitoring'],
    ];

    private const MIN_CONFIDENCE = 0.3;
    private const PER_COMPONENT = 4;
    private const STOP = ['and', 'the', 'for', 'with', 'from', 'that', 'this', 'into', 'other', 'all', 'per', 'their', 'such', 'not', 'nes', 'etc',
        'its', 'are', 'any', 'used', 'use', 'type', 'kind', 'parts', 'part', 'except', 'including', 'related', 'activities', 'activity', 'similar'];

    /** Sections present in the master, with item counts. */
    public static function present(): array
    {
        return collect(DB::select('SELECT section, count(*) AS n FROM public.administrations WHERE ceycode IS NOT NULL GROUP BY section'))
            ->mapWithKeys(fn ($r) => [$r->section => (int) $r->n])->all();
    }

    /** Ancestors of an item, top-down, from the parent links (cycle-safe, at most 12 levels). */
    public static function path(string $ceycode): array
    {
        return DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT a.parent_ceycode AS ceycode, 1 AS depth, ARRAY[a.ceycode]::varchar[] AS seen FROM ndi.factor_links a WHERE a.ceycode = ?
                UNION ALL
                SELECT p.parent_ceycode, up.depth + 1, up.seen || p.ceycode FROM up JOIN ndi.factor_links p ON p.ceycode = up.ceycode
                 WHERE up.depth < 12 AND NOT p.ceycode = ANY(up.seen)
            )
            SELECT a.ceycode, a.parent_ceycode, a.cey_level, a.name_en, a.name_si, a.name_ta, a.level FROM up JOIN public.administrations a ON a.ceycode = up.ceycode ORDER BY up.depth DESC
            SQL, [$ceycode]);
    }

    /**
     * The grid for one item: all nine components, the item itself in its own component, and its linked items in the
     * others. Approved, current links are shown to everyone; pending ones only to people who propose or review.
     */
    public static function grid(string $ceycode, bool $reviewer): ?array
    {
        $factor = DB::selectOne('SELECT ceycode, section, level, code, name_en, name_si, name_ta FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        if (!$factor) return null;

        $links = DB::select(<<<'SQL'
            SELECT m.id AS mapping_id, m.relation_type, m.relevance, m.rationale, m.evidence, m.status, m.review_note, m.suggested, m.confidence,
                   m.suggestion_method, m.proposed_by_name, m.reviewed_by_name,
                   CASE WHEN m.ceycode = :c1 THEN 'out' ELSE 'in' END AS direction,
                   a.ceycode, a.section, a.level, a.code, a.name_en, a.name_si, a.name_ta
            FROM ndi.factor_mappings m
            JOIN public.administrations a ON a.ceycode = CASE WHEN m.ceycode = :c2 THEN m.target_ceycode ELSE m.ceycode END
            WHERE m.target_type = 'component' AND (m.ceycode = :c3 OR m.target_ceycode = :c4)
              AND (m.status = 'approved' OR (m.status = 'pending' AND :reviewer))
              AND (m.valid_to IS NULL OR m.valid_to >= current_date)
            ORDER BY m.status = 'approved' DESC, m.relevance = 'high' DESC, a.name_en
            SQL, ['c1' => $ceycode, 'c2' => $ceycode, 'c3' => $ceycode, 'c4' => $ceycode, 'reviewer' => $reviewer]);

        // Related items the web research names for this one, shown as waiting until a person proposes them as a link.
        if ($reviewer) array_push($links, ...self::researched($ceycode, $links));

        $present = self::present();
        $components = [];
        foreach (self::COMPONENTS as $c) {
            $items = array_values(array_filter($links, fn ($l) => $l->section === $c['section']));
            foreach ($items as $l) $l->path = self::path($l->ceycode);
            $components[] = $c + ['in_master' => isset($present[$c['section']]), 'item_count' => $present[$c['section']] ?? 0,
                'own' => $c['section'] === $factor->section, 'links' => $items];
        }
        $factor->path = self::path($ceycode);
        return ['factor' => $factor, 'components' => $components,
            'linked_components' => count(array_filter($components, fn ($c) => !$c['own'] && array_filter($c['links'], fn ($l) => $l->status === 'approved')))];
    }

    private static function researched(string $ceycode, array $links): array
    {
        $taken = self::taken($ceycode) + array_fill_keys(array_column($links, 'ceycode'), true);
        $rows = DB::select(<<<'SQL'
            SELECT DISTINCT ON (a.ceycode) NULL AS mapping_id, r.id AS kb_record_id, r.attrs->'_target'->>'relation' AS relation_type, r.attrs->'_target'->>'relevance' AS relevance,
                   coalesce(r.attrs->>'Rationale', r.attrs->>'Relation_Rationale', r.body) AS rationale, 'pending' AS status, true AS suggested, r.ai_confidence AS confidence, 'out' AS direction,
                   a.ceycode, a.section, a.level, a.code, a.name_en, a.name_si, a.name_ta
            FROM ndi.kb_records r JOIN public.administrations a ON a.ceycode = r.attrs->'_target'->>'ceycode'
            WHERE r.ceycode = ? AND r.category = 'admin_link' AND r.mapping_id IS NULL AND r.review_status IN ('pending','accepted') AND r.attrs->'_target'->>'ok' = 'true'
            ORDER BY a.ceycode, r.ai_confidence DESC NULLS LAST
            SQL, [$ceycode]);
        return array_values(array_filter($rows, fn ($r) => !isset($taken[$r->ceycode])));
    }

    /** CEYCODEs already linked (pending or approved) to the item, in either direction. */
    public static function taken(string $ceycode): array
    {
        $rows = DB::select("SELECT CASE WHEN ceycode = ? THEN target_ceycode ELSE ceycode END AS other FROM ndi.factor_mappings
                            WHERE target_type = 'component' AND status <> 'rejected' AND (ceycode = ? OR target_ceycode = ?)", [$ceycode, $ceycode, $ceycode]);
        return array_fill_keys(array_map(fn ($r) => $r->other, $rows), true);
    }

    /**
     * Keyword suggestions: words of the item's names (weight 1) and of its ancestors (weight 0.5) matched as whole
     * words against item names in the other components. Nothing is saved; a person proposes, the steward approves.
     *
     * @return list<array{target_type:string, target_ceycode:string, component:string, label:string, path:string, confidence:float, relevance:string, matched:list<string>, method:string}>
     */
    public function suggest(string $ceycode): array
    {
        $factor = DB::selectOne('SELECT ceycode, section, name_en, canonical_en FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        if (!$factor) return [];
        $own = self::tokens($factor->name_en . ' ' . $factor->canonical_en);
        $context = [];
        foreach (self::path($ceycode) as $p) $context = array_merge($context, self::tokens($p->name_en));
        $context = array_values(array_diff(array_unique($context), $own));
        $words = array_slice(array_merge($own, $context), 0, 10);
        if (!$words) return [];

        $taken = self::taken($ceycode);
        $rows = DB::select(
            'SELECT ceycode, section, name_en, level FROM public.administrations
              WHERE ceycode IS NOT NULL AND section <> ? AND ceycode <> ? AND lower(name_en) ~ ?
              ORDER BY length(name_en) LIMIT 3000',
            [$factor->section, $ceycode, '(' . implode('|', array_map(fn ($w) => self::pattern($w), $words)) . ')']);

        $best = [];
        foreach ($rows as $r) {
            if (isset($taken[$r->ceycode])) continue;
            $name = strtolower((string) $r->name_en);
            $hitOwn = array_values(array_filter($own, fn ($w) => preg_match(self::pcre($w), $name)));
            $hitCtx = array_values(array_filter($context, fn ($w) => preg_match(self::pcre($w), $name)));
            $raw = count($hitOwn) + 0.5 * count($hitCtx);
            // A short name that is mostly the matched words is a closer match than a long one that mentions them.
            $raw *= min(1.0, 3 / max(1, count(self::tokens($r->name_en))) + 0.4);
            $confidence = round(min(0.95, 1 - exp(-$raw / 1.5)), 3);
            if ($confidence < self::MIN_CONFIDENCE) continue;
            $best[$r->section][] = ['target_type' => 'component', 'target_ceycode' => $r->ceycode, 'component' => $r->section, 'label' => $r->name_en,
                'level' => $r->level, 'confidence' => $confidence, 'relevance' => $confidence >= 0.75 ? 'high' : ($confidence >= 0.5 ? 'medium' : 'low'),
                'matched' => array_values(array_unique(array_merge($hitOwn, $hitCtx))), 'method' => self::METHOD];
        }
        $out = [];
        foreach ($best as $items) {
            usort($items, fn ($a, $b) => $b['confidence'] <=> $a['confidence']);
            foreach (array_slice($items, 0, self::PER_COMPONENT) as $s) $out[] = $s + ['path' => implode(' › ', array_map(fn ($p) => $p->name_en, self::path($s['target_ceycode'])))];
        }
        usort($out, fn ($a, $b) => $b['confidence'] <=> $a['confidence']);
        return $out;
    }

    /** Items in one component whose English name contains every word of the phrase, closest (shortest) first. */
    public static function resolve(string $section, string $phrase, int $limit = 2): array
    {
        $words = self::tokens($phrase);
        if (!$words) return [];
        $where = implode(' AND ', array_fill(0, count($words), 'lower(name_en) ~ ?'));
        return DB::select("SELECT ceycode, section, name_en, level FROM public.administrations WHERE ceycode IS NOT NULL AND section = ? AND $where
                           ORDER BY length(name_en), ceycode LIMIT $limit", array_merge([$section], array_map(fn ($w) => self::pattern($w), $words)));
    }

    /** Lower-case word stems of 3+ letters, stop words removed. */
    public static function tokens(?string $text): array
    {
        preg_match_all('/[a-z]{3,}/', strtolower((string) $text), $m);
        return array_values(array_unique(array_map(fn ($w) => self::stem($w), array_diff($m[0], self::STOP))));
    }

    /** A whole-word pattern for a stem and its plural ("chair" matches chair/chairs, not chairman). Works in PHP and PostgreSQL. */
    public static function pattern(string $stem): string
    {
        $stem = preg_replace('/[^a-z]/', '', $stem);
        return str_ends_with($stem, 'y') ? '\\m' . substr($stem, 0, -1) . '(y|ies)\\M' : '\\m' . $stem . '(s|es)?\\M';
    }

    /** The same whole-word match for PHP (PCRE has \b where PostgreSQL has \m and \M). */
    private static function pcre(string $stem): string
    {
        return '/' . str_replace(['\\m', '\\M'], '\\b', self::pattern($stem)) . '/u';
    }

    private static function stem(string $w): string
    {
        if (strlen($w) > 5 && str_ends_with($w, 'ies')) return substr($w, 0, -3) . 'y';
        if (strlen($w) > 4 && preg_match('/(ss|sh|ch|x)es$/', $w)) return substr($w, 0, -2);
        if (strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) return substr($w, 0, -1);
        return $w;
    }
}
