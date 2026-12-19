<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\AiComponentSuggester;
use App\Services\Ndi\Audit;
use App\Services\Ndi\ComponentLinks;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Administration factor ↔ Capital / Pillar / SDG target mappings (Proposal §7–9, DB spec §6), factor ↔ indicator links (A4.1),
 * factor ↔ official document links (the laws of an item) and factor ↔ factor links across the nine components (the component grid).
 * A mapping is proposed with a relation type and rationale, and counts only once a steward approves it;
 * nothing is auto-approved. Approved mappings are retired with valid_to, never deleted.
 */
class NdiMappingController extends Controller
{
    private const TARGET_TABLE = ['capital' => ['ndi.capitals', 'capital_id'], 'pillar' => ['ndi.pillars', 'pillar_id'], 'sdg_target' => ['ndi.sdg_targets', 'sdg_target_id'], 'indicator' => ['ndi.indicators', 'indicator_id'], 'document' => ['ndi.governance_documents', 'governance_document_id']];

    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'nullable|in:pending,approved,rejected', 'target_type' => 'nullable|in:capital,pillar,sdg_target,component,indicator,document', 'ceycode' => 'nullable|string|max:6', 'page' => 'nullable|integer|min:1']);
        $status = $data['status'] ?? 'approved';
        if ($status !== 'approved' && !$access->steward && !$access->hasAction('propose')) {
            return response()->json(['message' => 'Only reviewers and analysts can see unapproved mappings.'], 403);
        }

        $query = DB::table('ndi.factor_mappings as m')
            ->leftJoin('public.administrations as a', 'a.ceycode', '=', 'm.ceycode')
            ->leftJoin('ndi.capitals as c', 'c.id', '=', 'm.capital_id')
            ->leftJoin('ndi.pillars as p', 'p.id', '=', 'm.pillar_id')
            ->leftJoin('ndi.sdg_targets as t', 't.id', '=', 'm.sdg_target_id')
            ->leftJoin('public.administrations as ta', 'ta.ceycode', '=', 'm.target_ceycode')
            ->leftJoin('ndi.indicators as i', 'i.id', '=', 'm.indicator_id')
            ->leftJoin('ndi.governance_documents as gd', 'gd.id', '=', 'm.governance_document_id')
            ->where('m.status', $status)
            ->select('m.*', 'a.name_en as factor_name_en', 'a.name_si as factor_name_si', 'a.name_ta as factor_name_ta', 'a.section as factor_section',
                'c.name_en as capital_name', 'p.name_en as pillar_name', 't.code as sdg_target_code', 't.description_en as sdg_target_description',
                'i.code as indicator_code', 'i.name_en as indicator_name_en', 'i.name_si as indicator_name_si', 'i.name_ta as indicator_name_ta', 'i.unit as indicator_unit', 'gd.code as document_code', 'gd.title as document_title', 'gd.summary as document_summary',
                'ta.name_en as target_name_en', 'ta.name_si as target_name_si', 'ta.name_ta as target_name_ta', 'ta.section as target_section');
        if (!empty($data['target_type'])) $query->where('m.target_type', $data['target_type']);
        if (!empty($data['ceycode'])) $query->where(fn ($q) => $q->where('m.ceycode', $data['ceycode'])->orWhere('m.target_ceycode', $data['ceycode']));
        return response()->json($query->orderByDesc('m.updated_at')->paginate(30));
    }

    /** Machine suggestions for one factor, with confidence and matched words. Nothing is saved (Proposal §16). */
    public function suggest(Request $request, \App\Services\Ndi\MappingSuggester $suggester): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->hasAction('propose')) return response()->json(['message' => 'You cannot propose mappings.'], 403);
        $data = $request->validate(['ceycode' => 'required|string|max:6']);
        return response()->json(['method' => \App\Services\Ndi\MappingSuggester::METHOD, 'suggestions' => $suggester->suggest($data['ceycode'])]);
    }

    /** Claude-based suggestions: a paid call, so it runs only on request, is rate limited and logged. */
    public function suggestAi(Request $request, \App\Services\Ndi\AiMappingSuggester $ai): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->hasAction('propose')) return response()->json(['message' => 'You cannot propose mappings.'], 403);
        $data = $request->validate(['ceycode' => 'required|string|max:6', 'refresh' => 'nullable|boolean']);
        try {
            $result = $ai->suggest($data['ceycode'], $access->sub, $access->name, (bool) ($data['refresh'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => ['ceycode' => [$e->getMessage()]]], 422);
        }
        return response()->json($result, in_array($result['status'], ['ok', 'disabled', 'refused'], true) ? 200 : 502);
    }

    /** The component grid for one item: all nine components with the item and its linked items, each with its hierarchy. */
    public function components(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $grid = ComponentLinks::grid($ceycode, $access->steward || $access->hasAction('propose'));
        return $grid ? response()->json($grid) : response()->json(['message' => 'No Administration factor has this CEYCODE.'], 404);
    }

    /** Keyword suggestions of related items in the other components. Nothing is saved. */
    public function suggestComponents(Request $request, ComponentLinks $links): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->hasAction('propose')) return response()->json(['message' => 'You cannot propose mappings.'], 403);
        $data = $request->validate(['ceycode' => 'required|string|max:6']);
        return response()->json(['method' => ComponentLinks::METHOD, 'suggestions' => $links->suggest($data['ceycode'])]);
    }

    /** Claude suggestions of related items in the other components, resolved to real items. Rate limited and logged. */
    public function suggestComponentsAi(Request $request, AiComponentSuggester $ai): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->hasAction('propose')) return response()->json(['message' => 'You cannot propose mappings.'], 403);
        $data = $request->validate(['ceycode' => 'required|string|max:6', 'refresh' => 'nullable|boolean']);
        try {
            $result = $ai->suggest($data['ceycode'], $access->sub, $access->name, (bool) ($data['refresh'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => ['ceycode' => [$e->getMessage()]]], 422);
        }
        return response()->json($result, in_array($result['status'], ['ok', 'disabled', 'refused'], true) ? 200 : 502);
    }

    public function store(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward && !$access->hasAction('propose')) return response()->json(['message' => 'You cannot propose mappings.'], 403);
        $data = $request->validate([
            'ceycode' => 'required|string|max:6', 'target_type' => 'required|in:capital,pillar,sdg_target,component,indicator,document',
            'target_id' => 'required_unless:target_type,component|nullable|integer', 'target_ceycode' => 'required_if:target_type,component|nullable|string|max:6',
            'relation_type' => 'required|in:direct,indirect,enabling', 'relevance' => 'nullable|in:high,medium,low',
            'rationale' => 'required|string|min:10|max:2000', 'evidence' => 'nullable|string|max:2000', 'assessed_on' => 'nullable|date|before_or_equal:today',
            // Set when a person proposes a machine suggestion: kept so reviewers see where the idea came from.
            'suggestion_confidence' => 'nullable|numeric|between:0,1', 'suggestion_method' => 'nullable|required_with:suggestion_confidence|in:' . \App\Services\Ndi\MappingSuggester::METHOD . ',' . ComponentLinks::METHOD,
            // An AI suggestion is credited from the logged run, never from numbers the browser sends.
            'suggestion_run_id' => 'nullable|integer|prohibits:suggestion_confidence',
            // A scraper fact proposed as a mapping: the target and confidence come from the stored record.
            'kb_record_id' => 'nullable|integer|prohibits:suggestion_confidence,suggestion_run_id',
        ]);
        $kb = null;
        if (!empty($data['kb_record_id'])) {
            $kb = DB::table('ndi.kb_records')->where('id', $data['kb_record_id'])->first();
            $t = $kb ? json_decode($kb->attrs, true)['_target'] ?? null : null;
            $matches = $t && ($t['ok'] ?? false) && $kb->ceycode === $data['ceycode'] && $t['type'] === $data['target_type'] && $t['relation'] === $data['relation_type']
                && ($t['type'] === 'component' ? $t['ceycode'] === ($data['target_ceycode'] ?? null) : (int) $t['id'] === (int) ($data['target_id'] ?? 0));
            if (!$matches) return response()->json(['errors' => ['kb_record_id' => ['That scraped fact does not name this factor and target.']]], 422);
            if ($kb->review_status === 'rejected') return response()->json(['errors' => ['kb_record_id' => ['That scraped fact was rejected.']]], 422);
            if ($kb->mapping_id) return response()->json(['message' => 'That scraped fact has already been proposed as a mapping.'], 409);
        }
        $aiSuggestion = null;
        if (!empty($data['suggestion_run_id'])) {
            $run = DB::selectOne("SELECT id, method, suggestions FROM ndi.ai_suggestion_runs WHERE id = ? AND ceycode = ? AND status = 'ok'", [$data['suggestion_run_id'], $data['ceycode']]);
            foreach ($run ? json_decode($run->suggestions, true) : [] as $s) {
                $same = $data['target_type'] === 'component'
                    ? ($s['target_ceycode'] ?? null) === ($data['target_ceycode'] ?? null)
                    : ($s['target_id'] ?? null) !== null && (int) $s['target_id'] === (int) ($data['target_id'] ?? 0);
                if ($s['target_type'] === $data['target_type'] && $same) $aiSuggestion = $s + ['run_id' => $run->id, 'run_method' => $run->method];
            }
            if (!$aiSuggestion) return response()->json(['errors' => ['suggestion_run_id' => ['That AI suggestion does not match this factor and target.']]], 422);
        }
        if (!DB::table('public.administrations')->where('ceycode', $data['ceycode'])->exists()) {
            return response()->json(['errors' => ['ceycode' => ['No Administration factor has this CEYCODE.']]], 422);
        }
        $fields = ['ceycode' => $data['ceycode'], 'target_type' => $data['target_type'], 'capital_id' => null, 'pillar_id' => null, 'sdg_target_id' => null, 'indicator_id' => null, 'governance_document_id' => null,
            'target_ceycode' => null, 'relation_type' => $data['relation_type']];
        if ($data['target_type'] === 'component') {
            // A link crosses components: relations inside one component are the master's own hierarchy.
            $sections = DB::table('public.administrations')->whereIn('ceycode', [$data['ceycode'], $data['target_ceycode']])->pluck('section', 'ceycode');
            if (!isset($sections[$data['target_ceycode']])) return response()->json(['errors' => ['target_ceycode' => ['No Administration item has this CEYCODE.']]], 422);
            if ($data['target_ceycode'] === $data['ceycode'] || $sections[$data['target_ceycode']] === $sections[$data['ceycode']]) {
                return response()->json(['errors' => ['target_ceycode' => ['Link an item in a different component.']]], 422);
            }
            $fields['target_ceycode'] = $data['target_ceycode'];
        } else {
            [$table, $column] = self::TARGET_TABLE[$data['target_type']];
            if (!DB::table($table)->where('id', $data['target_id'])->exists()) {
                return response()->json(['errors' => ['target_id' => ['Unknown ' . str_replace('_', ' ', $data['target_type']) . '.']]], 422);
            }
            $fields[$column] = $data['target_id'];
        }
        $proposal = ['relevance' => $data['relevance'] ?? 'medium', 'rationale' => trim($data['rationale']), 'evidence' => $data['evidence'] ?? null, 'assessed_on' => $data['assessed_on'] ?? now()->toDateString(),
            'status' => 'pending', 'proposed_by_sub' => $access->sub ?? 'unknown', 'proposed_by_name' => $access->name,
            'reviewed_by_sub' => null, 'reviewed_by_name' => null, 'reviewed_at' => null, 'review_note' => null, 'updated_at' => now(),
            'suggested' => isset($data['suggestion_confidence']) || $aiSuggestion !== null || $kb !== null,
            'confidence' => $kb ? (float) $kb->ai_confidence : ($aiSuggestion['confidence'] ?? $data['suggestion_confidence'] ?? null),
            'suggestion_method' => $kb ? \App\Services\Ndi\ScraperImport::METHOD : ($aiSuggestion['run_method'] ?? $data['suggestion_method'] ?? null),
            'suggestion_run_id' => $aiSuggestion['run_id'] ?? null];

        // The fact is linked to whichever mapping holds the claim, so it is never proposed twice.
        $link = fn (int $mappingId) => $kb && DB::table('ndi.kb_records')->where('id', $kb->id)->whereNull('mapping_id')->update(['mapping_id' => $mappingId]);

        return DB::transaction(function () use ($access, $fields, $proposal, $link) {
            $query = DB::table('ndi.factor_mappings')->where('target_type', $fields['target_type'])->where('relation_type', $fields['relation_type']);
            if ($fields['target_type'] === 'component') {
                // One fact whichever side proposes it: A→B and B→A are the same link.
                $a = $fields['ceycode']; $b = $fields['target_ceycode'];
                $query->where(fn ($q) => $q->where(fn ($q) => $q->where('ceycode', $a)->where('target_ceycode', $b))->orWhere(fn ($q) => $q->where('ceycode', $b)->where('target_ceycode', $a)));
            } else {
                $column = self::TARGET_TABLE[$fields['target_type']][1];
                $query->where('ceycode', $fields['ceycode'])->where($column, $fields[$column]);
            }
            $existing = $query->lockForUpdate()->first();
            if ($existing && $existing->status !== 'rejected') {
                $link($existing->id);
                return response()->json(['message' => "This mapping already exists ($existing->status)."], 409);
            }
            if ($existing) {
                // A rejected mapping may be proposed again with a new rationale; the old decision stays in the audit log.
                DB::table('ndi.factor_mappings')->where('id', $existing->id)->update($proposal);
                Audit::log($access, 'factor_mappings', $existing->id, 'repropose', (array) $existing, $proposal);
                $link($existing->id);
                return response()->json(DB::table('ndi.factor_mappings')->find($existing->id), 201);
            }
            $id = DB::table('ndi.factor_mappings')->insertGetId($fields + $proposal);
            Audit::log($access, 'factor_mappings', $id, 'propose', null, $fields + $proposal);
            $link($id);
            return response()->json(DB::table('ndi.factor_mappings')->find($id), 201);
        });
    }

    /** Decides on one waiting link or on several at once. */
    public function review(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward reviews mappings.'], 403);
        $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'integer|distinct', 'status' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:2000']);
        if ($data['status'] === 'rejected' && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json(['errors' => ['note' => ['Say why the mapping is rejected.']]], 422);
        }

        return DB::transaction(function () use ($access, $data) {
            $mappings = DB::table('ndi.factor_mappings')->whereIn('id', $data['ids'])->where('status', 'pending')->orderBy('id')->lockForUpdate()->get();
            if ($mappings->isEmpty()) return response()->json(['message' => 'These links have already been decided.'], 409);
            $change = ['status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub,
                'reviewed_by_name' => $access->name, 'reviewed_at' => now(), 'updated_at' => now()];
            foreach ($mappings as $mapping) {
                DB::table('ndi.factor_mappings')->where('id', $mapping->id)->update($change);
                Audit::log($access, 'factor_mappings', $mapping->id, 'review', ['status' => $mapping->status], $change, $data['note'] ?? null);
                // The first approved direct link also becomes the indicator's main factor, which decides who may work on it.
                if ($data['status'] === 'approved' && $mapping->target_type === 'indicator' && $mapping->relation_type === 'direct'
                    && DB::table('ndi.indicators')->where('id', $mapping->indicator_id)->whereNull('ceycode')->update(['ceycode' => $mapping->ceycode])) {
                    Audit::log($access, 'indicators', $mapping->indicator_id, 'update', ['ceycode' => null], ['ceycode' => $mapping->ceycode], "Approved mapping $mapping->id");
                }
            }
            return response()->json(['decided' => $mappings->count()]);
        });
    }

    public function retire(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward retires mappings.'], 403);
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:5|max:2000'])['reason']);
        $mapping = DB::table('ndi.factor_mappings')->find($id);
        if (!$mapping || $mapping->status !== 'approved' || $mapping->valid_to !== null) return response()->json(['message' => 'Only an active approved mapping can be retired.'], 409);
        DB::table('ndi.factor_mappings')->where('id', $id)->update(['valid_to' => now()->toDateString(), 'updated_at' => now()]);
        Audit::log($access, 'factor_mappings', $id, 'retire', ['valid_to' => null], ['valid_to' => now()->toDateString()], $reason);
        return response()->json(DB::table('ndi.factor_mappings')->find($id));
    }
}
