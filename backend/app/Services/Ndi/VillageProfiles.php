<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Village Resource Profile of one GN for one period (Appendix 4, UI/UX §9).
 *
 * draft → submitted → community_validated → verified, with needs_correction (and a note) as the way back.
 * Submitting publishes every draft answer of that GN and period in one transaction, after checking that
 * every required question that applies (conditional questions included) has an answer or a reason.
 */
class VillageProfiles
{
    public const FLOW = [
        'draft' => ['submitted'],
        'submitted' => ['community_validated', 'verified', 'needs_correction'],
        'community_validated' => ['verified', 'needs_correction'],
        'needs_correction' => ['submitted'],
        'verified' => ['needs_correction'],
    ];

    public function __construct(private Aggregator $aggregator, private QualityScanner $scanner) {}

    /** The profile row, created as a draft on first use. */
    public function open(NdiAccess $access, string $gnCode, string $period, ?string $lifeCode = null): object
    {
        if (!$access->gn($gnCode)) throw ValidationException::withMessages(['gn_code' => 'Unknown GN division code.']);
        $grant = $access->grantFor('submit', $gnCode, null, 'public');
        if (!$grant) throw new HttpException(403, 'You cannot enter data for this GN division.');

        $profile = DB::selectOne('SELECT * FROM ndi.village_profiles WHERE gn_code = ? AND period = ?', [$gnCode, $period]);
        if (!$profile) {
            DB::table('ndi.village_profiles')->insertOrIgnore(['gn_code' => $gnCode, 'period' => $period, 'life_code' => $lifeCode,
                'organization_id' => $grant->organization_id, 'created_by_sub' => $access->sub ?? 'unknown']);
            $profile = DB::selectOne('SELECT * FROM ndi.village_profiles WHERE gn_code = ? AND period = ?', [$gnCode, $period]);
            Audit::log($access, 'village_profiles', $profile->id, 'create', null, (array) $profile);
        } elseif ($lifeCode !== null && $lifeCode !== $profile->life_code) {
            DB::table('ndi.village_profiles')->where('id', $profile->id)->update(['life_code' => $lifeCode, 'updated_at' => now()]);
            Audit::log($access, 'village_profiles', $profile->id, 'update', ['life_code' => $profile->life_code], ['life_code' => $lifeCode]);
            $profile->life_code = $lifeCode;
        }
        return $profile;
    }

    /** Required questions that apply but have neither a value nor a reason. */
    public function missingRequired(string $gnCode, string $period): array
    {
        $questions = DB::select('SELECT id, code, name_en, show_if FROM ndi.indicators WHERE active AND required AND profile_section IS NOT NULL ORDER BY profile_section, sort_order, code');
        $answers = collect(DB::select(<<<'SQL'
            SELECT i.code, o.value_numeric, o.value_text, o.missing_reason
            FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id
            WHERE o.gn_code = ? AND o.period = ? AND o.is_current AND o.status <> 'rejected'
            SQL, [$gnCode, $period]))->keyBy('code');

        $missing = [];
        foreach ($questions as $q) {
            if ($q->show_if && !$this->conditionMet(json_decode($q->show_if, true), $answers)) continue;
            if (!$answers->has($q->code)) $missing[] = ['code' => $q->code, 'name_en' => $q->name_en];
        }
        return $missing;
    }

    /** A conditional question applies when the answer it depends on equals the expected value, or is above the given amount. */
    public static function conditionMet(array $condition, $answers): bool
    {
        $answer = $answers[$condition['indicator_code']] ?? null;
        if (!$answer || $answer->missing_reason) return false;
        if (isset($condition['above'])) return (float) $answer->value_numeric > (float) $condition['above'];
        $value = $answer->value_text ?? (string) (float) $answer->value_numeric;
        $expected = (string) $condition['equals'];
        if (in_array(strtolower($expected), ['yes', 'true'], true)) $expected = '1';
        if (in_array(strtolower($expected), ['no', 'false'], true)) $expected = '0';
        return $value === $expected || (is_numeric($expected) && is_numeric($value) && (float) $value === (float) $expected);
    }

    public function submit(NdiAccess $access, int $profileId): object
    {
        $affected = [];
        $profile = DB::transaction(function () use ($access, $profileId, &$affected) {
            $profile = DB::selectOne('SELECT * FROM ndi.village_profiles WHERE id = ? FOR UPDATE', [$profileId]);
            if (!$profile) throw new HttpException(404, 'Profile not found.');
            $grant = $access->grantFor('submit', $profile->gn_code, null, 'public');
            if (!$grant) throw new HttpException(403, 'You cannot submit this profile.');
            if (!in_array('submitted', self::FLOW[$profile->status] ?? [], true)) throw new HttpException(409, "A profile that is '$profile->status' cannot be submitted.");

            $missing = $this->missingRequired($profile->gn_code, $profile->period);
            // Drafts count as answered here: they are published below in the same transaction.
            if ($missing) throw ValidationException::withMessages(['profile' => 'Answer these required questions, or say why there is no answer: ' . implode(', ', array_column(array_slice($missing, 0, 12), 'name_en')) . (count($missing) > 12 ? ' …' : '')]);

            $drafts = DB::select("SELECT * FROM ndi.observations WHERE gn_code = ? AND period = ? AND is_current AND status = 'draft' FOR UPDATE", [$profile->gn_code, $profile->period]);
            foreach ($drafts as $d) {
                DB::update("UPDATE ndi.observations SET status = 'unverified', updated_at = now() WHERE id = ?", [$d->id]);
                DB::table('ndi.verification_log')->insert(['observation_id' => $d->id, 'from_status' => 'draft', 'to_status' => 'unverified',
                    'actor_sub' => $access->sub ?? 'unknown', 'actor_name' => $access->name, 'organization_id' => $grant->organization_id, 'comment' => 'Submitted with village profile #' . $profile->id]);
                $affected[$d->indicator_id] = true;
            }
            DB::table('ndi.village_profiles')->where('id', $profile->id)->update(['status' => 'submitted', 'submitted_by_sub' => $access->sub,
                'submitted_by_name' => $access->name, 'submitted_at' => now(), 'updated_at' => now()]);
            Audit::log($access, 'village_profiles', $profile->id, 'submit', ['status' => $profile->status], ['status' => 'submitted', 'published_answers' => count($drafts)]);
            return DB::selectOne('SELECT * FROM ndi.village_profiles WHERE id = ?', [$profile->id]);
        });

        foreach (array_keys($affected) as $indicatorId) $this->aggregator->run((int) $indicatorId, $profile->period);
        $this->scanner->scanGn($profile->gn_code, $profile->period);
        return $profile;
    }

    /** Review: community validation by a CDC, verification by an official/expert body, or a request for correction. */
    public function review(NdiAccess $access, int $profileId, string $to, ?string $note): object
    {
        return DB::transaction(function () use ($access, $profileId, $to, $note) {
            $profile = DB::selectOne('SELECT * FROM ndi.village_profiles WHERE id = ? FOR UPDATE', [$profileId]);
            if (!$profile) throw new HttpException(404, 'Profile not found.');
            $grant = $access->grantFor('verify', $profile->gn_code, null, 'public');
            if (!$grant) throw new HttpException(403, 'You cannot review profiles for this GN division.');
            if (!in_array($to, self::FLOW[$profile->status] ?? [], true) || $to === 'submitted') throw new HttpException(409, "A profile that is '$profile->status' cannot become '$to'.");

            $tier = $grant->role === 'steward' ? 'any' : (Verification::TIER_BY_ORG_TYPE[$grant->org_type] ?? null);
            if ($to === 'community_validated' && !in_array($tier, ['any', 'community_verified'], true)) throw new HttpException(403, 'Community validation is done by the CDC.');
            if ($to === 'verified' && !in_array($tier, ['any', 'officially_verified', 'expert_verified'], true)) throw new HttpException(403, 'Verification is done by an official or expert body.');
            if ($profile->submitted_by_sub === $access->sub && !$access->steward) throw new HttpException(403, 'You cannot review a profile you submitted.');
            $note = trim((string) $note);
            if ($to === 'needs_correction' && $note === '') throw ValidationException::withMessages(['note' => 'Say what needs correcting.']);

            DB::table('ndi.village_profiles')->where('id', $profile->id)->update(['status' => $to, 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name,
                'reviewed_at' => now(), 'review_note' => $note ?: null, 'updated_at' => now()]);
            Audit::log($access, 'village_profiles', $profile->id, 'review', ['status' => $profile->status], ['status' => $to], $note ?: null);
            return DB::selectOne('SELECT * FROM ndi.village_profiles WHERE id = ?', [$profile->id]);
        });
    }
}
