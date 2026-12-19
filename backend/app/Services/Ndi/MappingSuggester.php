<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Suggests Capital, Pillar and SDG-target mappings for an Administration factor (Proposal §16, later-phase analytics).
 * It only proposes: every suggestion carries its confidence and the words that matched, and becomes a mapping only when
 * a person proposes it and the steward approves it. It never writes anything itself.
 *
 * Method keyword-v1: the factor's own names (weight 1) and its ancestors' names (weight 0.5) are matched against the
 * scope words the proposal gives each Capital (§7) and Pillar (§8), and against the words of each SDG target text.
 */
class MappingSuggester
{
    public const METHOD = 'keyword-v1';
    private const MIN_CONFIDENCE = 0.3;

    // Scope words from the Sinhala proposal's Capital table (§7) and Pillar table (§8), plus their common inflections.
    private const CAPITAL_WORDS = [
        'HUMAN' => ['education', 'school', 'health', 'skill', 'labour', 'labor', 'leadership', 'literacy', 'nutrition', 'teacher', 'student', 'hospital', 'training', 'doctor', 'nurse'],
        'SOCIAL' => ['trust', 'cooperation', 'network', 'society', 'association', 'community', 'organisation', 'organization', 'club', 'volunteer', 'religious', 'funeral'],
        'NATURAL' => ['land', 'water', 'forest', 'biodiversity', 'ecosystem', 'river', 'tank', 'wetland', 'soil', 'mineral', 'coastal', 'wildlife', 'lagoon', 'stream', 'reservoir'],
        'PHYSICAL' => ['road', 'building', 'irrigation', 'electricity', 'storage', 'bridge', 'infrastructure', 'transport', 'facility', 'warehouse', 'canal', 'culvert'],
        'ECONOMIC' => ['income', 'savings', 'business', 'production', 'market', 'trade', 'enterprise', 'bank', 'credit', 'industry', 'shop', 'commerce', 'finance'],
        'INSTITUTIONAL' => ['institution', 'law', 'policy', 'coordination', 'government', 'office', 'council', 'committee', 'authority', 'ministry', 'department', 'regulation'],
        'CULTURAL' => ['heritage', 'tradition', 'traditional', 'identity', 'indigenous', 'temple', 'festival', 'ritual', 'craft', 'archaeological', 'folk', 'cultural'],
        'TECHNOLOGICAL' => ['technology', 'digital', 'internet', 'innovation', 'equipment', 'computer', 'software', 'telecommunication', 'machine', 'machinery'],
    ];
    private const PILLAR_WORDS = [
        'PRODUCTION' => ['agriculture', 'agricultural', 'industry', 'industrial', 'service', 'enterprise', 'productivity', 'production', 'manufacturing', 'farm', 'farming', 'cultivation', 'crop'],
        'FOOD_SECURITY' => ['food', 'nutrition', 'rice', 'paddy', 'grain', 'cereal', 'vegetable', 'fruit', 'meal', 'fish', 'milk', 'dairy', 'pulses'],
        'SUPPLY_CHAIN' => ['supply', 'storage', 'transport', 'market', 'distribution', 'logistics', 'warehouse', 'road', 'trade'],
        'SOCIAL_ENV' => ['participation', 'social', 'community', 'wellbeing', 'relationship', 'society', 'association'],
        'HRD' => ['education', 'training', 'skill', 'employment', 'vocational', 'school', 'job', 'teacher', 'university'],
        'CARE' => ['vulnerable', 'elderly', 'disability', 'disabled', 'child', 'children', 'care', 'protection', 'welfare', 'women', 'allowance', 'orphan'],
    ];
    private const STOP = ['and', 'the', 'for', 'with', 'from', 'that', 'this', 'into', 'other', 'all', 'per', 'their', 'including', 'such', 'by', 'of', 'in', 'on', 'to', 'or', 'at', 'as', 'an', 'its', 'are', 'be', 'is', 'not',
        'including', 'ensure', 'increase', 'achieve', 'promote', 'support', 'strengthen', 'improve', 'ensuring', 'countries', 'developing', 'least', 'particular', 'especially', 'national', 'level', 'levels', 'access', 'all', 'both', 'related'];

    /** @return list<array{target_type:string, target_id:int, label:string, confidence:float, relevance:string, matched:list<string>, method:string}> */
    public function suggest(string $ceycode, int $limit = 12): array
    {
        $factor = DB::selectOne('SELECT ceycode, parent_ceycode, name_en, canonical_en FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        if (!$factor) return [];
        $own = $this->tokens($factor->name_en . ' ' . $factor->canonical_en);
        $context = [];
        for ($p = $factor->parent_ceycode, $i = 0; $p && $i < 10; $i++) {
            $row = DB::selectOne('SELECT parent_ceycode, name_en, canonical_en FROM public.administrations WHERE ceycode = ?', [$p]);
            if (!$row) break;
            $context = array_merge($context, $this->tokens($row->name_en . ' ' . $row->canonical_en));
            $p = $row->parent_ceycode;
        }
        $context = array_values(array_diff(array_unique($context), $own));
        if (!$own && !$context) return [];

        // Targets already proposed or approved for this factor are not suggested again.
        $taken = collect(DB::select("SELECT target_type, coalesce(capital_id, pillar_id, sdg_target_id) AS id FROM ndi.factor_mappings WHERE ceycode = ? AND status <> 'rejected'", [$ceycode]))
            ->map(fn ($r) => $r->target_type . ':' . $r->id)->all();

        $out = [];
        $score = function (array $words) use ($own, $context): array {
            $words = array_map(fn ($w) => $this->stem($w), $words);
            $hitOwn = array_values(array_intersect($own, $words));
            $hitCtx = array_values(array_intersect($context, $words));
            return [count($hitOwn) + 0.5 * count($hitCtx), array_values(array_unique(array_merge($hitOwn, $hitCtx)))];
        };
        $add = function (string $type, int $id, string $label, float $raw, array $matched, ?int $goal = null) use (&$out, $taken) {
            if ($raw <= 0 || in_array("$type:$id", $taken, true)) return;
            $confidence = round(min(0.95, 1 - exp(-$raw / 1.5)), 3);   // 1 own match ≈ 0.49, 2 ≈ 0.74, 3 ≈ 0.86
            if ($confidence < self::MIN_CONFIDENCE) return;
            $out[] = ['target_type' => $type, 'target_id' => $id, 'label' => $label, 'confidence' => $confidence,
                'relevance' => $confidence >= 0.75 ? 'high' : ($confidence >= 0.5 ? 'medium' : 'low'), 'matched' => $matched, 'method' => self::METHOD, 'goal_id' => $goal];
        };

        foreach (DB::table('ndi.capitals')->where('active', true)->get(['id', 'code', 'name_en']) as $c) {
            [$raw, $m] = $score(self::CAPITAL_WORDS[$c->code] ?? []);
            $add('capital', $c->id, $c->name_en, $raw, $m);
        }
        foreach (DB::table('ndi.pillars')->where('active', true)->get(['id', 'code', 'name_en']) as $p) {
            [$raw, $m] = $score(self::PILLAR_WORDS[$p->code] ?? []);
            $add('pillar', $p->id, $p->name_en, $raw, $m);
        }
        // SDG targets: a target sentence is long, so one shared word is weak evidence; two or more are needed.
        foreach (DB::table('ndi.sdg_targets')->get(['id', 'goal_id', 'code', 'description_en']) as $t) {
            [$raw, $m] = $score($this->tokens((string) $t->description_en));
            if (count($m) >= 2) $add('sdg_target', $t->id, 'Target ' . $t->code, $raw * 0.8, $m, (int) $t->goal_id);
        }

        usort($out, fn ($a, $b) => $b['confidence'] <=> $a['confidence']);
        return array_slice($out, 0, $limit);
    }

    /** Lower-case word stems of 3+ letters, stop words removed. */
    private function tokens(?string $text): array
    {
        preg_match_all('/[a-z]{3,}/', strtolower((string) $text), $m);
        return array_values(array_unique(array_map(fn ($w) => $this->stem($w), array_diff($m[0], self::STOP))));
    }

    /** Crude English stem so "crops"/"crop", "schools"/"school", "fisheries"/"fishery" meet. */
    private function stem(string $w): string
    {
        $w = strtolower($w);
        if (strlen($w) > 5 && str_ends_with($w, 'ies')) return substr($w, 0, -3) . 'y';
        if (strlen($w) > 4 && str_ends_with($w, 'es') && preg_match('/(ss|sh|ch|x)es$/', $w)) return substr($w, 0, -2);
        if (strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) return substr($w, 0, -1);
        return $w;
    }
}
