<?php

namespace App\Services\RapidFire;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One person's current answer (yes / no / unsure) to "is this in this village?". Rapid Fire and the Data Card both write here,
 * so a topic answered on one is answered on the other, and both wait for the same approval.
 */
class VillageAnswers
{
    /**
     * Stores the answer and returns the points it earns: only the first answer of a person to a topic in a village earns any,
     * so replays cannot farm points. A changed answer has not been seen by a moderator, so it waits for approval again.
     *
     * @param array{response_ms?: ?int, is_hasty?: bool, session_id?: ?string} $play how it was given in a Rapid Fire round
     */
    public static function save(string $ccode, int $topicId, string $sub, string $answer, int $points = 0, array $play = [], ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $key = ['ccode' => $ccode, 'category_id' => $topicId, 'contributor_sub' => $sub];
        $values = $play + ['answer' => $answer, 'is_hasty' => false, 'updated_at' => $now];

        return DB::transaction(function () use ($key, $answer, $points, $values, $now) {
            if (DB::table('village_topic_answers')->insertOrIgnore($key + $values + ['points' => $points, 'created_at' => $now])) return $points;
            $old = DB::table('village_topic_answers')->where($key)->lockForUpdate()->first();
            $changed = $old->answer !== $answer ? ['status' => 'pending', 'quantity' => null] : [];
            DB::table('village_topic_answers')->where('id', $old->id)->update($values + $changed);
            return 0;
        });
    }

    /** @return array{answer: string, status: string, answered_at: string}|null this person's answer, never anybody else's */
    public static function mine(string $ccode, int $topicId, string $sub): ?array
    {
        $row = DB::table('public.village_topic_answers')->where(['ccode' => $ccode, 'category_id' => $topicId, 'contributor_sub' => $sub])->first(['answer', 'status', 'updated_at']);
        return $row ? ['answer' => $row->answer, 'status' => $row->status, 'answered_at' => $row->updated_at] : null;
    }
}
