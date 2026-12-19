<?php

namespace App\Http\Controllers;

use App\Services\Ndi\DataCards;
use App\Services\Ndi\NdiAccess;
use App\Services\RapidFire\RapidFireScoring;
use App\Services\RapidFire\TopicCatalog;
use App\Services\RapidFire\VillageAnswers;
use App\Support\GnRecordScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Rapid fire: timed yes / no / not-sure rounds that ask whether each topic
 * exists in the player's village. The server issues the cards, accepts an
 * answer only for a card it issued, and is the sole authority on score.
 */
class RapidFireController extends Controller
{
    private const ANSWERS = ['yes', 'no', 'unsure', 'skip'];

    public function __construct(private TopicCatalog $catalog)
    {
    }

    /** GET /api/rapid-fire/decks?ccode= — decks with what is left for me in this village. */
    public function decks(Request $request): JsonResponse
    {
        $sub = $this->sub($request);
        $ccode = $this->validatedVillage($request->query('ccode'));

        $answered = DB::table('village_topic_answers')
            ->where('ccode', $ccode)
            ->where('contributor_sub', $sub)
            ->pluck('category_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $decks = $this->catalog->decks()->map(function ($deck) use ($answered) {
            $leaves = $this->catalog->leafIdsUnder($deck->id);
            $done = count(array_filter($leaves, fn ($id) => isset($answered[$id])));
            return [
                'slug' => $deck->slug,
                'name_en' => $deck->name_en,
                'name_si' => $deck->name_si,
                'name_ta' => $deck->name_ta,
                'total' => count($leaves),
                'answered' => $done,
                'remaining' => count($leaves) - $done,
            ];
        })->filter(fn ($d) => $d['total'] > 0)->values();

        return response()->json([
            'success' => true,
            'data' => [
                'decks' => $decks,
                'total' => $decks->sum('total'),
                'answered' => $decks->sum('answered'),
                'remaining' => $decks->sum('remaining'),
                'rules' => $this->rules(),
            ],
        ]);
    }

    /** POST /api/rapid-fire/sessions — deal a new round. */
    public function start(Request $request): JsonResponse
    {
        $sub = $this->sub($request);
        $data = $request->validate([
            'ccode' => ['required', 'string', 'max:32'],
            'deck' => ['required', 'string', 'max:120'],
        ]);
        $ccode = $this->validatedVillage($data['ccode']);

        if ($data['deck'] === 'mix') {
            $pool = $this->catalog->allPlayableLeafIds();
        } else {
            $deck = $this->catalog->deckBySlug($data['deck']);
            if (!$deck) {
                return $this->fail('Unknown deck.', 422);
            }
            $pool = $this->catalog->leafIdsUnder($deck->id);
        }

        $answered = DB::table('village_topic_answers')
            ->where('ccode', $ccode)
            ->where('contributor_sub', $sub)
            ->whereIn('category_id', $pool)
            ->pluck('category_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $remaining = array_values(array_filter($pool, fn ($id) => !isset($answered[$id])));
        if (!$remaining) {
            return $this->fail('You have answered every question in this deck for this village.', 409);
        }

        // Spread effort: topics the village has answered least come first, so
        // players together cover the whole list instead of repeating the same cards.
        $communityCounts = DB::table('village_topic_answers')
            ->where('ccode', $ccode)
            ->where('is_hasty', false)
            ->whereIn('category_id', $remaining)
            ->selectRaw('category_id, count(*) as answer_count')
            ->groupBy('category_id')
            ->pluck('answer_count', 'category_id')
            ->mapWithKeys(fn ($count, $id) => [(int) $id => (int) $count]);

        shuffle($remaining);
        usort($remaining, fn ($a, $b) => ($communityCounts[$a] ?? 0) <=> ($communityCounts[$b] ?? 0));
        $topicIds = array_slice($remaining, 0, max(1, (int) config('rapid_fire.session_size')));

        $cards = array_values(array_filter(array_map(fn ($id) => $this->catalog->cardFor($id), $topicIds)));
        $images = DataCards::mainImages(new NdiAccess(null, null, false), array_filter(array_column($cards, 'ceycode')));
        foreach ($cards as &$card) $card['image'] = $images[$card['ceycode']] ?? null;
        unset($card);
        $now = CarbonImmutable::now();
        $id = (string) Str::uuid();

        DB::table('rapid_fire_sessions')->insert([
            'id' => $id,
            'contributor_sub' => $sub,
            'ccode' => $ccode,
            'deck' => $data['deck'],
            'topic_ids' => json_encode(array_column($cards, 'id')),
            'resolved_ids' => json_encode([]),
            'expires_at' => $now->addMinutes((int) config('rapid_fire.session_ttl_minutes')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'session' => [
                    'id' => $id,
                    'deck' => $data['deck'],
                    'ccode' => $ccode,
                    'size' => count($cards),
                    'expires_at' => $now->addMinutes((int) config('rapid_fire.session_ttl_minutes'))->toIso8601String(),
                ],
                'rules' => $this->rules(),
                'cards' => $cards,
            ],
        ], 201);

    }

    /** POST /api/rapid-fire/sessions/{id}/answers — play one card. */
    public function answer(Request $request, string $id): JsonResponse
    {
        \Log::info('[RapidFire] answer hit', [
            'session_id' => $id,
            'body'       => $request->all(),
            'sub_attr'   => $request->attributes->get('keycloak_sub'),
        ]);

        try {
            $sub = $this->sub($request);
        } catch (\Exception $e) {
            \Log::error('[RapidFire] sub() threw', ['msg' => $e->getMessage()]);
            throw $e;
        }

        try {
            $data = $request->validate([
                'category_id' => ['required', 'integer'],
                'answer' => ['required', 'string', 'in:' . implode(',', self::ANSWERS)],
                'response_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            ]);
        } catch (\Exception $e) {
            \Log::error('[RapidFire] validation failed', ['msg' => $e->getMessage(), 'input' => $request->all()]);
            throw $e;
        }

        if (!Str::isUuid($id)) {
            \Log::warning('[RapidFire] invalid uuid', ['id' => $id]);
            return $this->fail('Round not found.', 404);
        }

        // Capture ccode before the transaction so we can bust the cache AFTER
        // the transaction commits.  Putting Cache::forget() inside the transaction
        // previously caused a Redis ConnectionException to roll back every answer.
        $ccode = DB::table('rapid_fire_sessions')->where('id', $id)->value('ccode');

        $response = DB::transaction(function () use ($id, $sub, $data) {
            // Row lock: two quick taps must not both score, or both claim a card.
            $session = DB::table('rapid_fire_sessions')->where('id', $id)->lockForUpdate()->first();

            if (!$session) {
                return $this->fail('Round not found.', 404);
            }
            if ($session->contributor_sub !== $sub) {
                return $this->fail('This round belongs to someone else.', 403);
            }
            // Return 410 (not 409) so the frontend treats this identically to an
            // expired session and shows the "round expired" notice instead of
            // silently treating every answer as "confirmed" with 0 server score.
            if ($session->completed_at !== null) {
                return $this->fail('This round is already finished.', 410);
            }
            if (CarbonImmutable::parse($session->expires_at)->isPast()) {
                return $this->fail('This round has expired. Start a new one.', 410);
            }

            $topicId = (int) $data['category_id'];
            $issued = array_map('intval', json_decode($session->topic_ids, true) ?: []);
            $resolved = array_map('intval', json_decode($session->resolved_ids, true) ?: []);

            if (!in_array($topicId, $issued, true)) {
                return $this->fail('That question is not part of this round.', 422);
            }
            if (in_array($topicId, $resolved, true)) {
                return $this->fail('That question was already answered.', 409);
            }

            $now = CarbonImmutable::now();
            $responseMs = $data['response_ms'] ?? null;
            $serverGapMs = $session->last_answer_at
                ? (int) CarbonImmutable::parse($session->last_answer_at)->diffInMilliseconds($now, true)
                : PHP_INT_MAX;
            $hasty = $data['answer'] !== 'skip' && (
                ($responseMs !== null && $responseMs < (int) config('rapid_fire.hasty_threshold_ms'))
                || $serverGapMs < (int) config('rapid_fire.min_server_gap_ms')
            );

            $result = RapidFireScoring::score($data['answer'], $responseMs, $hasty, (int) $session->current_streak);

            if ($data['answer'] !== 'skip') {
                $result['points'] = VillageAnswers::save($session->ccode, $topicId, $sub, $data['answer'], $result['points'], ['response_ms' => $responseMs, 'is_hasty' => $hasty, 'session_id' => $session->id], $now);
            }

            $resolved[] = $topicId;
            $score = (int) $session->score + $result['points'];
            $best = max((int) $session->best_streak, $result['streak']);

            DB::table('rapid_fire_sessions')->where('id', $id)->update([
                'resolved_ids' => json_encode($resolved),
                'score' => $score,
                'current_streak' => $result['streak'],
                'best_streak' => $best,
                // Explicit milliseconds: the default grammar writes whole seconds,
                // which would make the minimum-gap check flag honest answers.
                'last_answer_at' => $now->format('Y-m-d H:i:s.v'),
                'updated_at' => $now,
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'points' => $result['points'],
                    'streak' => $result['streak'],
                    'best_streak' => $best,
                    'score' => $score,
                    'hasty' => $hasty,
                    'resolved' => count($resolved),
                    'remaining' => count($issued) - count($resolved),
                ],
            ]);
        });

        // Bust cache AFTER the transaction commits — never inside it, because a
        // cache driver failure (e.g. Redis unavailable) must not roll back saved answers.
        if ($response->getStatusCode() === 200 && $ccode) {
            try {
                ContributionController::forgetVillageCache($ccode);
                ContributionController::forgetMineCache($sub);
            } catch (\Exception $e) {
                // Non-fatal: stale cache will expire on its own.
            }
        }

        return $response;
    }


    /**
     * POST /api/rapid-fire/items/{ceycode}/answer — the same question answered on a Data Card: no timer, no points.
     * Every Location item with a category takes answers (the client's request); Rapid Fire deals the end-of-branch ones of them.
     */
    public function answerItem(Request $request, string $ceycode): JsonResponse
    {
        $sub = $this->sub($request);
        $data = $request->validate(['ccode' => ['required', 'string', 'max:32'], 'answer' => ['required', 'string', 'in:yes,no,unsure']]);
        $ccode = $this->validatedVillage($data['ccode']);
        $topicId = $this->catalog->answerableOf($ceycode);
        if ($topicId === null) {
            return $this->fail('This item is not something a village can be asked about.', 422);
        }

        VillageAnswers::save($ccode, $topicId, $sub, $data['answer']);
        try {
            ContributionController::forgetVillageCache($ccode);
            ContributionController::forgetMineCache($sub);
        } catch (\Exception $e) {
            // Non-fatal: stale cache will expire on its own.
        }

        return response()->json(['success' => true, 'data' => VillageAnswers::mine($ccode, $topicId, $sub)]);
    }

    /** POST /api/rapid-fire/sessions/{id}/complete — close the round (idempotent). */
    public function complete(Request $request, string $id): JsonResponse
    {
        $sub = $this->sub($request);
        if (!Str::isUuid($id)) {
            return $this->fail('Round not found.', 404);
        }

        $session = DB::table('rapid_fire_sessions')->where('id', $id)->first();
        if (!$session) {
            return $this->fail('Round not found.', 404);
        }
        if ($session->contributor_sub !== $sub) {
            return $this->fail('This round belongs to someone else.', 403);
        }

        if ($session->completed_at === null) {
            DB::table('rapid_fire_sessions')->where('id', $id)->whereNull('completed_at')->update(['completed_at' => now(), 'updated_at' => now()]);
        }

        $answers = DB::table('village_topic_answers')->where('session_id', $id)->get(['category_id', 'answer', 'is_hasty']);
        $issued = json_decode($session->topic_ids, true) ?: [];
        $resolved = json_decode($session->resolved_ids, true) ?: [];

        $yesTopics = $answers->where('answer', 'yes')->where('is_hasty', false)
            ->map(fn ($a) => $this->catalog->cardFor((int) $a->category_id))
            ->filter()
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'score' => (int) $session->score,
                'best_streak' => (int) $session->best_streak,
                'issued' => count($issued),
                'answered' => $answers->count(),
                'skipped' => count($resolved) - $answers->count(),
                'unplayed' => count($issued) - count($resolved),
                'yes' => $answers->where('answer', 'yes')->count(),
                'no' => $answers->where('answer', 'no')->count(),
                'unsure' => $answers->where('answer', 'unsure')->count(),
                'hasty' => $answers->where('is_hasty', true)->count(),
                // Opens the Data Card of a topic in this very village.
                'gn_code' => DB::table('ndi.gn_units')->where('ccode', $session->ccode)->value('gn_code'),
                'yes_topics' => $yesTopics,
            ],
        ]);
    }

    /** POST /api/rapid-fire/sessions/{id}/counts — how many of each "yes" topic exist; untimed, no points. */
    public function counts(Request $request, string $id): JsonResponse
    {
        $sub = $this->sub($request);
        if (!Schema::hasColumn('village_topic_answers', 'quantity')) {
            return $this->fail('Count surveys are not available yet.', 503);
        }
        if (!Str::isUuid($id)) {
            return $this->fail('Round not found.', 404);
        }

        $session = DB::table('rapid_fire_sessions')->where('id', $id)->first();
        if (!$session) {
            return $this->fail('Round not found.', 404);
        }
        if ($session->contributor_sub !== $sub) {
            return $this->fail('This round belongs to someone else.', 403);
        }

        $data = $request->validate([
            'counts' => ['required', 'array', 'max:100'],
            'counts.*.category_id' => ['required', 'integer'],
            'counts.*.count' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);

        $saved = 0;
        foreach ($data['counts'] as $row) {
            // Only this person's own "yes" from this round can carry a count.
            $saved += DB::table('village_topic_answers')
                ->where('session_id', $id)
                ->where('contributor_sub', $sub)
                ->where('category_id', (int) $row['category_id'])
                ->where('answer', 'yes')
                ->update(['quantity' => (int) $row['count'], 'updated_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['saved' => $saved]]);
    }

    private function rules(): array
    {
        return [
            'counts_enabled' => Schema::hasColumn('village_topic_answers', 'quantity'),
            'session_size' => (int) config('rapid_fire.session_size'),
            'seconds_per_question' => (int) config('rapid_fire.seconds_per_question'),
            'hasty_threshold_ms' => (int) config('rapid_fire.hasty_threshold_ms'),
            'points' => [
                'definite' => RapidFireScoring::DEFINITE_POINTS,
                'unsure' => RapidFireScoring::UNSURE_POINTS,
                'fast_bonus' => RapidFireScoring::FAST_BONUS,
                'fast_ms' => RapidFireScoring::FAST_MS,
                'quick_bonus' => RapidFireScoring::QUICK_BONUS,
                'quick_ms' => RapidFireScoring::QUICK_MS,
                'streak_step' => RapidFireScoring::STREAK_STEP,
                'streak_cap' => RapidFireScoring::STREAK_CAP,
            ],
        ];
    }

    private function sub(Request $request): string
    {
        $sub = $request->attributes->get('keycloak_sub');
        if (!is_string($sub) || $sub === '') {
            abort(response()->json(['success' => false, 'message' => 'Sign in to play.'], 401));
        }
        return $sub;
    }

    private function validatedVillage(mixed $ccode): string
    {
        if (!is_string($ccode) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $ccode) || !GnRecordScope::resolveGn($ccode)) {
            abort(response()->json(['success' => false, 'message' => 'Choose a valid village first.'], 422));
        }
        return \App\Support\GnCode::canonical($ccode); // case-sensitive: VKcAA and VKCAA are different villages
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
