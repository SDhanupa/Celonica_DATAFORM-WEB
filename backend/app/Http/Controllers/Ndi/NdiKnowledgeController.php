<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\ComponentLinks;
use App\Services\Ndi\FactorTree;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\ScraperImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The scraper knowledge base: AI-drafted facts about an Administration item, each tied to a web
 * source and a quoted piece of evidence. Nothing here is official until the steward accepts it,
 * and a mapping row only becomes a mapping when a person proposes it (NdiMappingController::store).
 */
class NdiKnowledgeController extends Controller
{
    public function factor(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!DB::table('public.administrations')->where('ceycode', $ceycode)->exists()) return response()->json(['message' => 'Not found.'], 404);
        // The public sees accepted facts; members also see drafts awaiting review; only the steward sees rejected ones.
        $visible = $access->steward ? ['pending', 'accepted', 'rejected'] : ($access->isMember() ? ['pending', 'accepted'] : ['accepted']);

        $records = DB::table('ndi.kb_records as r')
            ->leftJoin('ndi.kb_sources as s', 's.source_id', '=', 'r.source_id')
            ->leftJoin('ndi.kb_evidence as e', 'e.evidence_id', '=', 'r.evidence_id')
            ->leftJoin('ndi.factor_mappings as m', 'm.id', '=', 'r.mapping_id')
            ->where('r.ceycode', $ceycode)->whereIn('r.review_status', $visible)
            ->orderBy('r.category')->orderByDesc('r.ai_confidence')->orderBy('r.id')
            ->get(['r.id', 'r.record_key', 'r.category', 'r.title', 'r.body', 'r.attrs', 'r.ai_confidence', 'r.scraper_status', 'r.review_status',
                'r.review_note', 'r.reviewed_by_name', 'r.reviewed_at', 'r.mapping_id', 'm.status as mapping_status',
                's.source_id', 's.title as source_title', 's.publisher', 's.url', 's.official', 's.reliability', 's.source_type', 's.accessed_on',
                'e.evidence_id', 'e.quote', 'e.locator', 'e.supports', 'e.access_class']);

        $labels = $this->targetLabels($records);
        $out = $records->map(function ($r) use ($access, $labels) {
            $attrs = json_decode($r->attrs, true) ?: [];
            $target = $attrs['_target'] ?? null;
            unset($attrs['_target']);
            if ($target && ($target['ok'] ?? false)) $target['label'] = $labels[$target['type']][$target['id'] ?? $target['ceycode']] ?? null;
            $quote = $r->access_class === 'Public' || $access->isMember() || $access->steward ? $r->quote : null;
            return [
                'id' => $r->id, 'key' => $r->record_key, 'category' => $r->category, 'title' => $r->title, 'body' => $r->body, 'attrs' => $attrs,
                'confidence' => $r->ai_confidence !== null ? (float) $r->ai_confidence : null, 'scraper_status' => $r->scraper_status,
                'review' => ['status' => $r->review_status, 'note' => $r->review_note, 'by' => $r->reviewed_by_name, 'at' => $r->reviewed_at],
                'target' => $target, 'mapping' => $r->mapping_id ? ['id' => $r->mapping_id, 'status' => $r->mapping_status] : null,
                'source' => $r->source_id ? ['id' => $r->source_id, 'title' => $r->source_title, 'publisher' => $r->publisher, 'url' => $r->url,
                    'official' => (bool) $r->official, 'reliability' => $r->reliability, 'type' => $r->source_type, 'accessed_on' => $r->accessed_on] : null,
                'evidence' => $r->evidence_id ? ['id' => $r->evidence_id, 'quote' => $quote, 'locator' => $r->locator, 'supports' => $r->supports] : null,
            ];
        });

        $topics = DB::table('ndi.kb_topics as t')->leftJoin('ndi.kb_runs as u', 'u.topic_id', '=', 't.topic_id')->where('t.ceycode', $ceycode)
            ->orderBy('t.topic_id')->get(['t.topic_id', 't.name_en', 't.name_si', 't.geo_level', 't.scrape_status', 'u.ran_at', 'u.model']);

        // The scraper covers few items, so an item without facts leads to the nearest ones that have some.
        $near = [];
        if ($out->isEmpty()) {
            $researched = fn (array $codes) => $codes ? DB::table('ndi.kb_records as r')->join('public.administrations as a', 'a.ceycode', '=', 'r.ceycode')->whereRaw('r.ceycode = ANY(?::varchar[])', ['{' . implode(',', $codes) . '}'])
                ->whereIn('r.review_status', $visible)->groupBy('a.ceycode', 'a.name_en', 'a.name_si', 'a.name_ta')->orderByRaw('count(*) DESC')->limit(12)->get(['a.ceycode', 'a.name_en', 'a.name_si', 'a.name_ta', DB::raw('count(*) AS facts')])->all() : [];
            $above = array_reverse(array_column(ComponentLinks::path($ceycode), 'ceycode'));
            $up = collect($researched($above))->sortBy(fn ($r) => array_search($r->ceycode, $above, true))->take(1)->all();
            $near = [...$up, ...$researched(array_keys(array_diff_key(FactorTree::codes($ceycode), [$ceycode => 1])))];
        }

        return response()->json([
            'topics' => $topics, 'records' => $out, 'near' => $near,
            'counts' => DB::table('ndi.kb_records')->where('ceycode', $ceycode)->whereIn('review_status', $visible)->selectRaw('review_status, count(*) n')->groupBy('review_status')->pluck('n', 'review_status'),
            'can_review' => $access->steward, 'can_propose' => $access->steward || $access->hasAction('propose'),
            'method' => ScraperImport::METHOD,
        ]);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward reviews scraped facts.'], 403);
        $data = $request->validate(['status' => 'required|in:accepted,rejected', 'note' => 'nullable|string|max:2000']);
        if ($data['status'] === 'rejected' && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json(['errors' => ['note' => ['Say why the fact is rejected.']]], 422);
        }

        return DB::transaction(function () use ($access, $data, $id) {
            $record = DB::table('ndi.kb_records')->where('id', $id)->lockForUpdate()->first();
            if (!$record) return response()->json(['message' => 'Not found.'], 404);
            if ($record->review_status !== 'pending') return response()->json(['message' => "Only facts awaiting review can be reviewed; this one is $record->review_status."], 409);
            $change = ['review_status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub,
                'reviewed_by_name' => $access->name, 'reviewed_at' => now()];
            DB::table('ndi.kb_records')->where('id', $id)->update($change);
            Audit::log($access, 'kb_records', $id, 'review', ['review_status' => 'pending'], $change, $data['note'] ?? null);
            return response()->json(['id' => $id] + $change);
        });
    }

    /** The item's scraped profile: a short description and licensed photos. Same visibility as scraped facts. */
    public function profile(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!DB::table('public.administrations')->where('ceycode', $ceycode)->exists()) return response()->json(['message' => 'Not found.'], 404);
        $visible = $access->steward ? ['pending', 'accepted', 'rejected'] : ($access->isMember() ? ['pending', 'accepted'] : ['accepted']);
        $p = DB::table('ndi.item_profiles')->where('ceycode', $ceycode)->whereIn('review_status', $visible)->orderBy('admin_id')->first();
        return response()->json(['profile' => $p ? $this->shapeProfile($p) : null, 'can_review' => $access->steward]);
    }

    /**
     * The village home page (/gnpage) is public: every visitor sees the village's profile, the accepted one if there is one,
     * else, for a village, the draft awaiting review (the page marks it "Draft"). A rejected profile is never shown.
     */
    public function publicProfile(string $ceycode): JsonResponse
    {
        if (!preg_match('/^[A-Za-z0-9]{1,6}$/', $ceycode)) return response()->json(['message' => 'Not found.'], 404);
        // Drafts only for villages (GN divisions); any other item still waits for the steward.
        $village = DB::table('public.administrations')->where('ceycode', $ceycode)->where('category', 'GN')->exists();
        $p = DB::table('ndi.item_profiles')->where('ceycode', $ceycode)->whereIn('review_status', $village ? ['accepted', 'pending'] : ['accepted'])
            ->orderByRaw("review_status = 'accepted' DESC")->orderBy('admin_id')->first();
        return response()->json(['profile' => $p ? $this->shapeProfile($p) : null, 'can_review' => false])->header('Cache-Control', 'public, max-age=300');
    }

    private function shapeProfile(object $p): array
    {
        $flags = json_decode($p->flags, true) ?: [];
        return [
            'id' => $p->id, 'description' => $p->description, 'key_facts' => json_decode($p->key_facts, true) ?: [],
            'images' => json_decode($p->images, true) ?: [],
            'source' => ['title' => $p->source_title, 'url' => $p->source_url, 'name' => $p->source_name, 'retrieved_on' => $p->retrieved_on],
            'confidence' => $p->ai_confidence !== null ? (float) $p->ai_confidence : null,
            'shared_source' => $flags['shared_source'] ?? null,
            'review' => ['status' => $p->review_status, 'note' => $p->review_note, 'by' => $p->reviewed_by_name, 'at' => $p->reviewed_at],
        ];
    }

    public function reviewProfile(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward reviews scraped profiles.'], 403);
        $data = $request->validate(['status' => 'required|in:accepted,rejected', 'note' => 'nullable|string|max:2000']);
        if ($data['status'] === 'rejected' && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json(['errors' => ['note' => ['Say why the profile is rejected.']]], 422);
        }
        return DB::transaction(function () use ($access, $data, $id) {
            $p = DB::table('ndi.item_profiles')->where('id', $id)->lockForUpdate()->first();
            if (!$p) return response()->json(['message' => 'Not found.'], 404);
            if ($p->review_status !== 'pending') return response()->json(['message' => "Only profiles awaiting review can be reviewed; this one is $p->review_status."], 409);
            $change = ['review_status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub,
                'reviewed_by_name' => $access->name, 'reviewed_at' => now()];
            DB::table('ndi.item_profiles')->where('id', $id)->update($change);
            Audit::log($access, 'item_profiles', $id, 'review', ['review_status' => 'pending'], $change, $data['note'] ?? null);
            return response()->json(['id' => $id] + $change);
        });
    }

    /** Readable names for resolved mapping targets, looked up once per response. */
    private function targetLabels($records): array
    {
        $ids = ['capital' => [], 'pillar' => [], 'sdg_target' => [], 'component' => []];
        foreach ($records as $r) {
            $t = json_decode($r->attrs, true)['_target'] ?? null;
            if ($t && ($t['ok'] ?? false)) $ids[$t['type']][] = $t['id'] ?? $t['ceycode'];
        }
        return [
            'capital' => DB::table('ndi.capitals')->whereIn('id', $ids['capital'])->pluck('name_en', 'id')->all(),
            'pillar' => DB::table('ndi.pillars')->whereIn('id', $ids['pillar'])->pluck('name_en', 'id')->all(),
            'sdg_target' => DB::table('ndi.sdg_targets')->whereIn('id', $ids['sdg_target'])->selectRaw("id, code || ' ' || left(description_en, 120) as label")->pluck('label', 'id')->all(),
            'component' => DB::table('public.administrations')->whereIn('ceycode', $ids['component'])->selectRaw("ceycode, section || ' · ' || code || ' ' || name_en as label")->pluck('label', 'ceycode')->all(),
        ];
    }
}
