<?php

namespace App\Http\Controllers;

use App\Services\RapidFire\VillageAnswers;
use App\Support\GnCode;
use App\Support\GnRecordScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The cards of a village category page (/gnpage/{village}/{ccode}/{category}): one card per kind of place under the
 * category, with its photo and description, and "is this in this village?" answered Yes, No or Not sure.
 *
 * The answers are the same ones Rapid Fire and the NDI Data Card keep (public.village_topic_answers, per category):
 * a new or changed answer waits for a moderator, and only approved answers decide what the village says.
 * The photo and text come from the item profile of the matching master item (administrations.code = categories.number),
 * shown to the public only once the data steward has accepted it.
 */
class VillageTopicController extends Controller
{
    private const MAX_CARDS = 120;

    /** GET /api/public/village-topics/{ccode}/{slug}: photos and texts the steward accepted. */
    public function index(string $ccode, string $slug): JsonResponse
    {
        return $this->cards($ccode, $slug, false);
    }

    /** GET /api/rapid-fire/topics/cards/{ccode}/{slug}: NDI members and the steward also see draft photos and texts, marked as drafts. */
    public function cardsSignedIn(Request $request, string $ccode, string $slug): JsonResponse
    {
        $this->sub($request);
        $access = \App\Services\Ndi\NdiAccess::fromRequest($request);
        return $this->cards($ccode, $slug, $access->steward || $access->isMember());
    }

    private function cards(string $ccode, string $slug, bool $drafts): JsonResponse
    {
        $ccode = $this->village($ccode);
        $category = $this->category($slug);
        $children = DB::table('public.categories')->where('parent_id', $category->id)->orderBy('sort_order')->orderBy('id')->limit(self::MAX_CARDS + 1)->get();
        $more = $children->count() > self::MAX_CARDS;
        $cards = ($children->isEmpty() ? collect([$category]) : $children->take(self::MAX_CARDS))->values();
        $ids = $cards->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idList = '{' . implode(',', $ids) . '}';

        $kids = DB::table('public.categories')->whereRaw('parent_id = ANY(?::bigint[])', [$idList])->groupBy('parent_id')->selectRaw('parent_id, count(*) n')->pluck('n', 'parent_id');
        $answers = DB::table('public.village_topic_answers')->where('ccode', $ccode)->whereRaw('category_id = ANY(?::int[])', [$idList])->groupBy('category_id')
            ->selectRaw("category_id, count(*) FILTER (WHERE status = 'approved' AND answer = 'yes') yes, count(*) FILTER (WHERE status = 'approved' AND answer = 'no') no,
                count(*) FILTER (WHERE status = 'approved' AND answer = 'unsure') unsure, count(*) FILTER (WHERE status = 'pending') pending")->get()->keyBy('category_id');
        $numbers = $cards->pluck('number')->filter()->values()->all();
        $profiles = $numbers ? DB::table('public.administrations as a')->join('ndi.item_profiles as p', 'p.admin_id', '=', 'a.id')
            ->where('a.section', 'Location')->whereRaw('a.code = ANY(?::text[])', ['{' . implode(',', array_map(fn ($n) => '"' . str_replace('"', '', $n) . '"', $numbers)) . '}'])
            ->whereIn('p.review_status', $drafts ? ['accepted', 'pending'] : ['accepted'])->get(['a.code', 'p.description', 'p.images', 'p.source_url', 'p.source_title', 'p.review_status'])->keyBy('code') : collect();

        $out = $cards->map(function ($c) use ($kids, $answers, $profiles) {
            $a = $answers->get($c->id);
            $yes = (int) ($a->yes ?? 0); $no = (int) ($a->no ?? 0); $unsure = (int) ($a->unsure ?? 0);
            $p = $c->number ? $profiles->get($c->number) : null;
            $photo = $p ? (json_decode($p->images, true) ?: [])[0] ?? null : null;
            return [
                'id' => (int) $c->id, 'slug' => $c->slug, 'number' => $c->number, 'children' => (int) ($kids[$c->id] ?? 0),
                'name' => ['en' => $c->name_en, 'si' => $c->name_si, 'ta' => $c->name_ta],
                'description' => ['en' => $c->description_en ?: ($p->description ?? null), 'si' => $c->description_si, 'ta' => $c->description_ta],
                'image' => $c->image_path ? ['url' => $c->image_path, 'credit' => null, 'page' => null] : ($photo ? ['url' => $photo['url'], 'credit' => $photo['attribution'] . ' · ' . $photo['licence'], 'page' => $photo['page'] ?? null] : null),
                'source' => $p && !$c->description_en ? ['url' => $p->source_url, 'title' => $p->source_title] : null,
                'draft' => $p !== null && $p->review_status !== 'accepted',
                // More checked yes than no is Yes, more no than yes is No, a tie is Not sure, and no checked answer is Not recorded.
                'village' => ['verdict' => $yes + $no + $unsure === 0 ? null : ($yes > $no ? 'yes' : ($no > $yes ? 'no' : 'unsure')),
                    'yes' => $yes, 'no' => $no, 'unsure' => $unsure, 'pending' => (int) ($a->pending ?? 0)],
            ];
        });
        // The village's own names, so the page can name it in the reader's language (the web address carries only one).
        $v = DB::table('public.administrations')->where('ccode', $ccode)->where('category', 'GN')->orderBy('id')->first(['name_en', 'name_si', 'name_ta']);
        $village = $v ? ['en' => $v->name_en, 'si' => $v->name_si, 'ta' => $v->name_ta] : null;
        return response()->json(['success' => true, 'data' => ['category' => ['id' => (int) $category->id, 'slug' => $category->slug], 'village' => $village, 'cards' => $out, 'more' => $more]])
            ->header('Cache-Control', 'no-store');
    }

    /** GET /api/public/village-names/{ccode}: a village's name in English, Sinhala and Tamil. */
    public function names(string $ccode): JsonResponse
    {
        $ccode = $this->village($ccode);
        $v = DB::table('public.administrations')->where('ccode', $ccode)->where('category', 'GN')->orderBy('id')->first(['name_en', 'name_si', 'name_ta']);
        return response()->json(['success' => true, 'data' => $v ? ['en' => $v->name_en, 'si' => $v->name_si, 'ta' => $v->name_ta] : null])->header('Cache-Control', 'public, max-age=3600');
    }

    /** GET /api/rapid-fire/topics/mine?ccode=&ids=1,2,3 — the signed-in person's own answers, never anybody else's. */
    public function mine(Request $request): JsonResponse
    {
        $sub = $this->sub($request);
        $ccode = $this->village((string) $request->query('ccode'));
        $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids'))))), 0, self::MAX_CARDS);
        $rows = $ids ? DB::table('public.village_topic_answers')->where(['ccode' => $ccode, 'contributor_sub' => $sub])->whereRaw('category_id = ANY(?::int[])', ['{' . implode(',', $ids) . '}'])
            ->get(['category_id', 'answer', 'status'])->mapWithKeys(fn ($r) => [$r->category_id => ['answer' => $r->answer, 'status' => $r->status]]) : collect();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** POST /api/rapid-fire/topics/{id}/answer {ccode, answer} */
    public function answer(Request $request, int $id): JsonResponse
    {
        $sub = $this->sub($request);
        $data = $request->validate(['ccode' => ['required', 'string', 'max:32'], 'answer' => ['required', 'string', 'in:yes,no,unsure']]);
        $ccode = $this->village($data['ccode']);
        $category = DB::table('public.categories')->where('id', $id)->first();
        if (!$category || !str_starts_with((string) $category->slug, 'location-')) {
            return response()->json(['success' => false, 'message' => 'A village can only be asked about places and facilities.'], 422);
        }
        VillageAnswers::save($ccode, $id, $sub, $data['answer']);
        try {
            ContributionController::forgetVillageCache($ccode);
            ContributionController::forgetMineCache($sub);
        } catch (\Exception $e) {
            // Non-fatal: a stale cache expires on its own.
        }
        return response()->json(['success' => true, 'data' => VillageAnswers::mine($ccode, $id, $sub)]);
    }

    private function village(string $ccode): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $ccode) || !GnRecordScope::resolveGn($ccode)) {
            abort(response()->json(['success' => false, 'message' => 'Choose a valid village first.'], 422));
        }
        return GnCode::canonical($ccode);
    }

    private function category(string $slug): object
    {
        $c = preg_match('/^location-[0-9-]{1,40}$/', $slug) ? DB::table('public.categories')->where('slug', $slug)->first() : null;
        if (!$c) abort(response()->json(['success' => false, 'message' => 'No such category.'], 404));
        return $c;
    }

    private function sub(Request $request): string
    {
        $sub = $request->attributes->get('keycloak_sub');
        if (!is_string($sub) || $sub === '') abort(response()->json(['success' => false, 'message' => 'Sign in to answer.'], 401));
        return $sub;
    }
}
