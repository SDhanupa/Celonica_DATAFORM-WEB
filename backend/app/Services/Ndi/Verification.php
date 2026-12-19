<?php

namespace App\Services\Ndi;

/**
 * Verification states (Proposal §14) and who may move a record between them.
 *
 * Status only rises (unverified → community → official → expert); any non-rejected record can be
 * rejected; a rejected record is final and is corrected by submitting a new version. The tier a
 * verifier can grant comes from the type of their organisation: a CDC verifies at community level,
 * government bodies officially, an expert panel as experts.
 */
class Verification
{
    public const STATUSES = ['unverified', 'community_verified', 'officially_verified', 'expert_verified', 'rejected'];
    public const VERIFIED = ['community_verified', 'officially_verified', 'expert_verified'];
    private const RANK = ['unverified' => 0, 'community_verified' => 1, 'officially_verified' => 2, 'expert_verified' => 3];

    public const TIER_BY_ORG_TYPE = [
        'cdc' => 'community_verified',
        'gn_office' => 'officially_verified',
        'divisional_secretariat' => 'officially_verified',
        'district_secretariat' => 'officially_verified',
        'provincial_council' => 'officially_verified',
        'national_agency' => 'officially_verified',
        'government_institution' => 'officially_verified',
        'expert_panel' => 'expert_verified',
    ];

    public static function transitionAllowed(string $from, string $to): bool
    {
        if ($from === 'rejected' || !in_array($to, self::STATUSES, true)) return false;
        if ($to === 'rejected') return true;
        return self::RANK[$to] > self::RANK[$from];
    }

    /** The statuses a grant may set; a steward may set any verified status. */
    public static function settableBy(object $grant): array
    {
        if (($grant->role ?? null) === 'steward') return [...self::VERIFIED, 'rejected'];
        $tier = self::TIER_BY_ORG_TYPE[$grant->org_type] ?? null;
        return $tier ? [$tier, 'rejected'] : [];
    }
}
