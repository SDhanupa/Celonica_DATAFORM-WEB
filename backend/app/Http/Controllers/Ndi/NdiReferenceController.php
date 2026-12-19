<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\FactorArea;
use App\Services\Ndi\ComponentLinks;
use App\Services\Ndi\FactorParents;
use App\Services\Ndi\FactorLinks;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Identity, frameworks, geography and the Administration Explorer (read only). */
class NdiReferenceController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        return response()->json([
            'signed_in' => $access->sub !== null,
            'name' => $access->name,
            'steward' => $access->steward,
            'actions' => array_values(array_filter(NdiAccess::ACTIONS, fn ($a) => $access->hasAction($a))),
            'grants' => array_map(fn ($g) => [
                'organization_id' => $g->organization_id, 'organization' => $g->organization_name, 'org_type' => $g->org_type,
                'role' => $g->role, 'geo_level' => $g->geo_level, 'geo_code' => $g->geo_code,
                'subject_prefix' => $g->subject_prefix, 'indicator_group' => $g->indicator_group, 'max_access_level' => $g->max_access_level,
            ], $access->grants()),
        ]);
    }

    public function frameworks(): JsonResponse
    {
        return response()->json([
            'capitals' => DB::select('SELECT * FROM ndi.capitals ORDER BY sort_order, id'),
            'pillars' => DB::select('SELECT * FROM ndi.pillars ORDER BY sort_order, id'),
            'sdg_goals' => DB::select('SELECT g.*, (SELECT count(*) FROM ndi.sdg_targets t WHERE t.goal_id = g.id) AS target_count FROM ndi.sdg_goals g ORDER BY g.id'),
        ]);
    }

    public function sdgTargets(int $goal): JsonResponse
    {
        $rows = DB::select(<<<'SQL'
            SELECT t.*, (SELECT json_agg(json_build_object('id', i.id, 'code', i.code, 'description_en', i.description_en, 'unit', i.unit) ORDER BY i.code)
                         FROM ndi.sdg_indicators i WHERE i.target_id = t.id) AS indicators
            FROM ndi.sdg_targets t WHERE t.goal_id = ?
            ORDER BY regexp_replace(regexp_replace(t.code, '(\d+)', '00\1', 'g'), '0*(\d{3})', '\1', 'g') COLLATE "C"
            SQL, [$goal]);
        // json_agg arrives as text; decode it so the client gets a list.
        foreach ($rows as $t) $t->indicators = json_decode($t->indicators ?? '[]');
        return response()->json($rows);
    }

    /** One area, its ancestors (breadcrumb) and its children. */
    public function geo(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : ($data['code'] ?? '');

        $unit = DB::selectOne('SELECT * FROM ndi.geo_units WHERE level = ? AND code = ?', [$level, $code]);
        if (!$unit) return response()->json(['message' => 'Unknown area.'], 404);
        // The main site's own code for the village, for the way back to its page.
        if ($level === 'gn') $unit->ccode = DB::table('ndi.gn_units')->where('gn_code', $code)->value('ccode');

        $breadcrumb = [];
        $cursor = $unit;
        while ($cursor && $cursor->parent_code) {
            $parentLevel = ['gn' => 'ds', 'ds' => 'district', 'district' => 'province', 'province' => 'national'][$cursor->level];
            $cursor = DB::selectOne('SELECT * FROM ndi.geo_units WHERE level = ? AND code = ?', [$parentLevel, $cursor->parent_code]);
            if ($cursor) array_unshift($breadcrumb, $cursor);
        }
        $childLevel = ['national' => 'province', 'province' => 'district', 'district' => 'ds', 'ds' => 'gn', 'gn' => null][$level];
        $children = $childLevel ? DB::select('SELECT * FROM ndi.geo_units WHERE level = ? AND parent_code = ? ORDER BY name_en', [$childLevel, $code]) : [];

        return response()->json(['unit' => $unit, 'breadcrumb' => $breadcrumb, 'child_level' => $childLevel, 'children' => $children]);
    }

    /** GN / DS / district search by name (any language), P-code or CCODE. */
    public function geoSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => 'required|string|min:2|max:60'])['q']);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        return response()->json(DB::select(<<<'SQL'
            SELECT g.level, g.code, g.name_en, g.name_si, g.name_ta, p.name_en AS parent_name, u.ccode
            FROM ndi.geo_units g
            LEFT JOIN ndi.geo_units p ON p.code = g.parent_code AND p.level = CASE g.level WHEN 'gn' THEN 'ds' WHEN 'ds' THEN 'district' WHEN 'district' THEN 'province' ELSE 'national' END
            LEFT JOIN ndi.gn_units u ON g.level = 'gn' AND u.gn_code = g.code
            WHERE g.level <> 'national'
              AND (g.name_en ILIKE ? OR g.name_si ILIKE ? OR g.name_ta ILIKE ? OR g.code ILIKE ? OR u.ccode = ?)
            ORDER BY CASE g.level WHEN 'province' THEN 1 WHEN 'district' THEN 2 WHEN 'ds' THEN 3 ELSE 4 END, g.name_en
            LIMIT 30
            SQL, [$like, $like, $like, $like, $q]));
    }

    // The master begins living things (forest trees, medicinal plants) at level 2: such a group opens at the top of the tree.
    private const TOP = "(a.section = 'Location' AND a.parent_ceycode IS NULL AND NOT EXISTS (SELECT 1 FROM ndi.factor_parents fp WHERE fp.ceycode = a.ceycode) AND EXISTS (SELECT 1 FROM public.administrations k WHERE k.parent_ceycode = a.ceycode))";

    /**
     * Search, or browse the classification tree (UI/UX §5): top level = rows without a parent at level 1; children by
     * parent, from the master or, where it has none, from the item's own code (FactorParents). What has neither is listed apart ("unlinked").
     */
    public function factors(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:80', 'parent' => 'nullable|string|max:6', 'section' => 'nullable|string|max:40',
            'unlinked' => 'nullable|boolean', 'offset' => 'nullable|integer|min:0|max:200000']);
        $query = DB::table('public.administrations as a')
            ->whereNotNull('a.ceycode')
            ->select('a.ceycode', 'a.parent_ceycode', 'a.cey_level', 'a.section', 'a.name_en', 'a.name_si', 'a.name_ta', 'a.canonical_en', 'a.code', 'a.level', 'a.verification_status')
            ->selectRaw('(SELECT count(*) FROM ndi.factor_links c WHERE c.parent_ceycode = a.ceycode) AS child_count')
            ->selectRaw("(SELECT count(*) FROM ndi.factor_mappings m WHERE m.ceycode = a.ceycode AND m.status = 'approved' AND m.target_type IN ('capital','pillar','sdg_target') AND (m.valid_to IS NULL OR m.valid_to >= current_date)) AS mapping_count");

        if (!empty($data['section'])) $query->where('a.section', $data['section']);
        if (!empty($data['q'])) {
            // A code (current, letter, legacy or source), or every word somewhere in the item's names or in one of its other names.
            $q = trim($data['q']);
            $escape = fn (string $s) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
            $words = array_slice(preg_split('/\s+/u', $q), 0, 6);
            $query->where(function ($w) use ($q, $words, $escape) {
                foreach (['ceycode', 'code', 'ccode', 'legacy_code', 'source_code'] as $column) $w->orWhere("a.$column", 'ilike', $escape($q) . '%');
                $w->orWhere(function ($all) use ($words, $escape) {
                    foreach ($words as $word) $all->whereRaw("concat_ws(' ', a.name_en, a.canonical_en, a.name_si, a.name_ta) ILIKE ?", ['%' . $escape($word) . '%']);
                });
                $w->orWhereIn('a.ceycode', function ($s) use ($words, $escape) {
                    $s->from('ndi.factor_aliases')->select('ceycode');
                    foreach ($words as $word) $s->where('alias', 'ilike', '%' . $escape($word) . '%');
                });
            });
        } elseif (!empty($data['parent'])) {
            $query->whereIn('a.ceycode', fn ($w) => $w->select('ceycode')->from('ndi.factor_links')->where('parent_ceycode', $data['parent']));
        } elseif (!empty($data['unlinked'])) {
            $query->whereNull('a.parent_ceycode')->where('a.cey_level', '>', 1)->whereRaw('NOT ' . self::TOP)->whereNotExists(fn ($w) => $w->selectRaw('1')->from('ndi.factor_parents as f')->whereColumn('f.ceycode', 'a.ceycode'));
        } else {
            $query->whereNull('a.parent_ceycode')->where(fn ($w) => $w->whereNull('a.cey_level')->orWhere('a.cey_level', '<=', 1)->orWhereRaw(self::TOP));
        }

        $count = (clone $query)->count();
        $top = self::TOP;
        // Search puts an exact code first, then names that start with the words, then shallower items; the tree keeps the master's own order (its Excel row order).
        if (!empty($data['q'])) $query->orderByRaw("CASE WHEN a.ceycode ILIKE ? OR a.code ILIKE ? THEN 0 WHEN concat_ws('|', a.name_en, a.name_si, a.name_ta) ILIKE ? THEN 1 ELSE 2 END", [$escape($q), $escape($q), $escape($q) . '%'])->orderByRaw('a.cey_level NULLS LAST');
        $rows = $query->orderByRaw('a.excel_row NULLS LAST')->orderBy('a.ceycode')
            ->offset($data['offset'] ?? 0)->limit(200)->get();
        if (!empty($data['q'])) {
            // Where each result sits in the classification, top level first, so equal names can be told apart.
            $paths = $this->paths($rows->pluck('ceycode')->all());
            $other = DB::table('ndi.factor_aliases')->whereIn('ceycode', $rows->pluck('ceycode'))->get(['ceycode', 'alias'])->groupBy('ceycode');
            foreach ($rows as $row) { $row->path = $paths[$row->ceycode] ?? []; $row->aliases = isset($other[$row->ceycode]) ? $other[$row->ceycode]->pluck('alias') : []; }
        }

        return response()->json([
            'sections' => DB::select(<<<SQL
                SELECT section, count(*) AS count,
                       count(*) FILTER (WHERE a.parent_ceycode IS NULL AND cey_level > 1 AND f.ceycode IS NULL AND NOT {$top}) AS unlinked
                FROM public.administrations a LEFT JOIN ndi.factor_parents f ON f.ceycode = a.ceycode GROUP BY section ORDER BY section
                SQL),
            'total' => DB::table('public.administrations')->count(),
            'count' => $count,
            'offset' => (int) ($data['offset'] ?? 0),
            'data' => $rows,
        ]);
    }

    /** @return array<string, list<object>> the ancestors of each item, top level first (cycle-safe, at most 12 levels) */
    private function paths(array $ceycodes): array
    {
        if (!$ceycodes) return [];
        $rows = DB::select('WITH RECURSIVE up AS (
                SELECT a.ceycode AS item, a.parent_ceycode AS cursor, 1 AS depth FROM ndi.factor_links a WHERE a.ceycode IN (' . implode(',', array_fill(0, count($ceycodes), '?')) . ')
                UNION SELECT up.item, p.parent_ceycode, up.depth + 1 FROM up JOIN ndi.factor_links p ON p.ceycode = up.cursor WHERE up.depth < 12)
            SELECT up.item, p.ceycode, p.name_en, p.name_si, p.name_ta FROM up JOIN public.administrations p ON p.ceycode = up.cursor ORDER BY up.item, up.depth DESC', $ceycodes);
        $paths = [];
        foreach ($rows as $r) $paths[$r->item][] = (object) ['ceycode' => $r->ceycode, 'name_en' => $r->name_en, 'name_si' => $r->name_si, 'name_ta' => $r->name_ta];
        return $paths;
    }

    /** Another name or keyword people search this item by. Kept in NDI; the master is not changed. */
    public function addAlias(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->hasAction('propose')) return response()->json(['message' => 'You cannot add other names.'], 403);
        $data = $request->validate(['alias' => 'required|string|min:2|max:120', 'language' => 'required|in:en,si,ta']);
        $data['alias'] = trim($data['alias']);
        if (!DB::table('public.administrations')->where('ceycode', $ceycode)->exists()) return response()->json(['message' => 'No Administration factor has this CEYCODE.'], 404);
        if (DB::table('ndi.factor_aliases')->where('ceycode', $ceycode)->whereRaw('lower(btrim(alias)) = lower(?)', [$data['alias']])->exists()) return response()->json(['message' => 'This name is already listed.'], 409);
        $id = DB::table('ndi.factor_aliases')->insertGetId($data + ['ceycode' => $ceycode, 'created_by_sub' => $access->sub ?? 'unknown', 'created_by_name' => $access->name]);
        Audit::log($access, 'factor_aliases', $id, 'create', null, $data + ['ceycode' => $ceycode]);
        return response()->json(DB::table('ndi.factor_aliases')->find($id), 201);
    }

    public function removeAlias(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = DB::table('ndi.factor_aliases')->find($id);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->steward && ($access->sub === null || $row->created_by_sub !== $access->sub)) return response()->json(['message' => 'Only the person who added this name, or the steward, can remove it.'], 403);
        DB::table('ndi.factor_aliases')->where('id', $id)->delete();
        Audit::log($access, 'factor_aliases', $id, 'delete', (array) $row, null);
        return response()->json(['ok' => true]);
    }

    /** Factor profile: identity and path exactly as stored, children, mappings and indicators. */
    public function factor(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $factor = DB::selectOne('SELECT * FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        if (!$factor) {
            // A CEYCODE that changed or was removed stays traceable through the reference history (code versioning).
            $last = DB::selectOne('SELECT admin_id, change_type, valid_from FROM ndi.admin_item_refs WHERE ceycode = ? ORDER BY valid_from DESC, version DESC LIMIT 1', [$ceycode]);
            $now = $last ? DB::selectOne('SELECT ceycode, name_en FROM public.administrations WHERE id = ?', [$last->admin_id]) : null;
            return response()->json([
                'message' => $now ? "This CEYCODE was changed to {$now->ceycode}." : ($last ? 'This CEYCODE was removed from the Administration master.' : 'No Administration factor has this CEYCODE.'),
                'moved_to' => $now?->ceycode,
            ], $last ? 410 : 404);
        }

        $path = ComponentLinks::path($ceycode);
        $factor->parent_by_code = $factor->parent_ceycode ? null : FactorParents::of($ceycode)?->parent_ceycode;

        // Pending and rejected mappings are shown only to people who review or propose them.
        $reviewer = $access->steward || $access->hasAction('propose');
        $mappings = DB::select(<<<'SQL'
            SELECT m.*, c.name_en AS capital_name, p.name_en AS pillar_name, t.code AS sdg_target_code, t.description_en AS sdg_target_description, t.goal_id AS sdg_goal,
                   coalesce(c.name_en, p.name_en, t.description_en) AS name_en, coalesce(c.name_si, p.name_si, t.description_si) AS name_si, coalesce(c.name_ta, p.name_ta, t.description_ta) AS name_ta
            FROM ndi.factor_mappings m
            LEFT JOIN ndi.capitals c ON c.id = m.capital_id
            LEFT JOIN ndi.pillars p ON p.id = m.pillar_id
            LEFT JOIN ndi.sdg_targets t ON t.id = m.sdg_target_id
            WHERE m.ceycode = ? AND m.target_type IN ('capital','pillar','sdg_target') AND (m.status = 'approved' OR ?)
              AND (m.valid_to IS NULL OR m.valid_to >= current_date)
            ORDER BY m.target_type, m.status, m.id
            SQL, [$ceycode, $reviewer]);

        return response()->json([
            'factor' => $factor,
            'path' => $path,
            'children' => DB::select('SELECT ceycode, name_en, name_si, name_ta, cey_level, (SELECT count(*) FROM ndi.factor_links c WHERE c.parent_ceycode = a.ceycode) AS child_count FROM public.administrations a WHERE ceycode IN (SELECT ceycode FROM ndi.factor_links WHERE parent_ceycode = ?) ORDER BY excel_row NULLS LAST, ceycode LIMIT 500', [$ceycode]),
            'history' => DB::select('SELECT version, ceycode, parent_ceycode, code, name_en, name_si, name_ta, change_type, changed_fields, valid_from, valid_to FROM ndi.admin_item_refs WHERE admin_id = ? ORDER BY version DESC', [$factor->id]),
            'mappings' => $mappings,
            // What reaches the item from the web research and from the items above and below it, and the place it stands for.
            'related' => FactorLinks::of($ceycode, array_reverse(array_column($path, 'ceycode')), $reviewer, $access->steward || $access->isMember() ? ['pending', 'accepted'] : ['accepted']),
            'area' => FactorArea::of($factor),
            'aliases' => DB::select('SELECT id, alias, language, created_by_sub = ? AS mine FROM ndi.factor_aliases WHERE ceycode = ? ORDER BY alias', [$access->sub ?? '', $ceycode]),
            // Indicators whose main factor this is, and those linked to it by a reviewed mapping (A4.1 factor → indicator).
            'indicators' => DB::select(<<<'SQL'
                SELECT * FROM (
                    SELECT DISTINCT ON (i.id) i.id, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.value_type, i.aggregation, i.access_level, i.frequency,
                           m.id AS mapping_id, coalesce(m.relation_type, 'direct') AS relation_type, m.rationale, coalesce(m.status, 'approved') AS link_status
                    FROM ndi.indicators i
                    LEFT JOIN ndi.factor_mappings m ON m.indicator_id = i.id AND m.ceycode = ? AND (m.valid_to IS NULL OR m.valid_to >= current_date) AND (m.status = 'approved' OR (m.status = 'pending' AND ?))
                    WHERE i.active AND (i.ceycode = ? OR m.id IS NOT NULL)
                    ORDER BY i.id, m.status, m.relation_type = 'direct' DESC
                ) x ORDER BY link_status, code
                SQL, [$ceycode, $reviewer, $ceycode]),
        ]);
    }

    /**
     * Evidence & Data Quality tab (UI/UX §6): for the indicators that measure this factor, how much is observed, how much
     * is verified, open quality flags, sources and evidence. Counts only; no record content, so scope rules are unaffected.
     */
    public function factorQuality(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $factor = DB::selectOne('SELECT id, ceycode, verification_status, validation_notes, code_status FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        if (!$factor) return response()->json(['message' => 'No Administration factor has this CEYCODE.'], 404);
        $gnTotal = (int) DB::scalar("SELECT gn_count FROM ndi.geo_units WHERE level = 'national'");
        $indicators = DB::select(<<<'SQL'
            SELECT i.id, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.access_level,
                   lp.period AS latest_period,
                   (SELECT count(*) FROM ndi.observations o WHERE o.indicator_id = i.id AND o.is_current AND o.period = lp.period AND o.status NOT IN ('draft','rejected')) AS observations,
                   (SELECT count(DISTINCT o.gn_code) FROM ndi.observations o WHERE o.indicator_id = i.id AND o.is_current AND o.period = lp.period AND o.status NOT IN ('draft','rejected')) AS gn_with_data,
                   (SELECT jsonb_object_agg(status, n) FROM (SELECT o.status, count(*) AS n FROM ndi.observations o WHERE o.indicator_id = i.id AND o.is_current AND o.period = lp.period GROUP BY 1) s) AS by_status,
                   (SELECT count(*) FROM ndi.quality_flags q JOIN ndi.observations o ON o.id = q.observation_id WHERE o.indicator_id = i.id AND q.status = 'open') AS open_flags,
                   (SELECT count(*) FROM ndi.evidence_links e JOIN ndi.observations o ON o.id = e.observation_id WHERE o.indicator_id = i.id AND o.is_current) AS evidence_files,
                   (SELECT jsonb_agg(DISTINCT coalesce(ds.name, o.source)) FROM ndi.observations o LEFT JOIN ndi.data_sources ds ON ds.id = o.source_id
                     WHERE o.indicator_id = i.id AND o.is_current AND o.period = lp.period) AS sources,
                   (SELECT max(o.updated_at) FROM ndi.observations o WHERE o.indicator_id = i.id AND o.is_current) AS last_updated
            FROM ndi.indicators i
            LEFT JOIN LATERAL (SELECT max(period) AS period FROM ndi.observations o WHERE o.indicator_id = i.id AND o.is_current) lp ON true
            WHERE i.active AND (i.ceycode = ? OR EXISTS (SELECT 1 FROM ndi.factor_mappings m WHERE m.indicator_id = i.id AND m.ceycode = ? AND m.status = 'approved' AND (m.valid_to IS NULL OR m.valid_to >= current_date)))
            ORDER BY i.code
            SQL, [$ceycode, $ceycode]);
        foreach ($indicators as $row) {
            $row->by_status = $row->by_status ? json_decode($row->by_status, true) : [];
            $row->sources = array_values(array_filter(json_decode($row->sources ?? '[]', true) ?? []));
            $row->coverage_pct = $gnTotal ? round(100 * $row->gn_with_data / $gnTotal, 1) : null;
        }
        return response()->json([
            'master' => ['verification_status' => $factor->verification_status, 'code_status' => $factor->code_status, 'validation_notes' => $factor->validation_notes],
            'gn_total' => $gnTotal,
            'indicators' => $indicators,
            'mappings' => DB::selectOne("SELECT count(*) FILTER (WHERE status = 'approved') AS approved, count(*) FILTER (WHERE status = 'pending') AS pending, count(*) FILTER (WHERE status = 'rejected') AS rejected FROM ndi.factor_mappings WHERE ceycode = ? AND target_type IN ('capital','pillar','sdg_target')", [$ceycode]),
            // Researched facts about the item that this reader may see, and how many rest on an official source.
            'research' => DB::table('ndi.kb_records as r')->leftJoin('ndi.kb_sources as s', 's.source_id', '=', 'r.source_id')->where('r.ceycode', $ceycode)
                ->whereIn('r.review_status', $access->steward || $access->isMember() ? ['pending', 'accepted'] : ['accepted'])
                ->selectRaw("count(*) AS facts, count(*) FILTER (WHERE r.review_status = 'accepted') AS accepted, count(DISTINCT r.source_id) AS sources, count(DISTINCT r.source_id) FILTER (WHERE s.official) AS official_sources, count(r.evidence_id) AS with_quote")->first(),
            'reference_versions' => (int) DB::scalar('SELECT count(*) FROM ndi.admin_item_refs WHERE admin_id = ?', [$factor->id]),
        ]);
    }
}
