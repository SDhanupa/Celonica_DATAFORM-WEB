<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * The province, district, DS or GN division an Administration Location item stands for, so the item can show what is known
 * about that place. The master marks these items with category "GN" and gives them the CCODE that GN mapping uses.
 *
 * About 300 GN codes in GN mapping belong to another village and some DS codes are shared, so the name is checked as well.
 * When it cannot be settled the answer is null: no area is better than the wrong one.
 */
class FactorArea
{
    private const LEVELS = [
        'Level 1' => ['province', 'PCCODE', 'province_code'], 'Level 2' => ['district', 'DCCODE', 'district_code'],
        'Level 3' => ['ds', 'DSCCODE', 'ds_code'], 'Level 4' => ['gn', 'CCODE', 'gn_code'],
    ];

    /** @param object $factor a public.administrations row */
    public static function of(object $factor): ?object
    {
        if (($factor->section ?? null) !== 'Location' || ($factor->category ?? null) !== 'GN' || !isset(self::LEVELS[$factor->level ?? ''])) return null;
        [$level, $source, $column] = self::LEVELS[$factor->level];
        $byCode = DB::select(<<<SQL
            SELECT * FROM ndi.geo_units WHERE level = ? AND code IN (
                SELECT u.$column FROM public.grama_niladharis g JOIN ndi.gn_units u ON u.gn_code = g.code WHERE btrim(g."$source") = ?)
            SQL, [$level, trim((string) $factor->ccode)]);
        // Above the GN level a code that leads to one area is right even where GN mapping has two DS names exchanged (Welioya, Pachchilaipalli).
        if ($level !== 'gn' && count($byCode) === 1) return $byCode[0];
        if ($found = self::named($factor, $byCode)) return $found;
        if (trim((string) $factor->name_en) !== '') {
            // Many villages share a name, so a GN division is looked up by name only inside the DS division the item sits under.
            $parent = $level === 'gn' ? DB::selectOne('SELECT * FROM public.administrations WHERE ceycode = ?', [$factor->parent_ceycode]) : null;
            $ds = $parent ? self::of($parent) : null;
            $byName = $level !== 'gn' ? DB::select('SELECT * FROM ndi.geo_units WHERE level = ? AND lower(btrim(name_en)) = lower(btrim(?))', [$level, $factor->name_en])
                : ($ds?->level === 'ds' ? DB::select("SELECT * FROM ndi.geo_units WHERE level = 'gn' AND parent_code = ? AND lower(btrim(name_en)) = lower(btrim(?))", [$ds->code, $factor->name_en]) : []);
            if ($found = self::named($factor, $byName)) return $found;
        }
        // A spelling difference is accepted only with the same code, and not when another item has that very name ("X East" is not "X West").
        $near = self::alike($factor, $byCode);
        return $near && !DB::selectOne("SELECT 1 FROM public.administrations WHERE section = 'Location' AND category = 'GN' AND level = ? AND parent_ceycode IS NOT DISTINCT FROM ? AND ceycode <> ? AND lower(btrim(name_en)) = lower(btrim(?))",
            [$factor->level, $factor->parent_ceycode, $factor->ceycode, (string) $near->name_en]) ? $near : null;
    }

    /** The one candidate with the item's own name; null when there is none or more than one. */
    public static function named(object $factor, array $candidates): ?object
    {
        return self::only($candidates, fn ($u) => self::same($factor->name_en ?? null, $u->name_en) || self::same($factor->name_si ?? null, $u->name_si));
    }

    /** The one candidate whose name is spelt nearly the same (Wellawatta / Wellawatte). */
    public static function alike(object $factor, array $candidates): ?object
    {
        return self::only($candidates, function ($u) use ($factor) {
            similar_text(self::plain($factor->name_en ?? null), self::plain($u->name_en), $percent);
            return $percent >= 85;
        });
    }

    private static function only(array $candidates, callable $agrees): ?object
    {
        $agreeing = array_values(array_filter($candidates, $agrees));
        return count($agreeing) === 1 ? $agreeing[0] : null;
    }

    private static function same(?string $a, ?string $b): bool
    {
        return self::plain($a) !== '' && self::plain($a) === self::plain($b);
    }

    private static function plain(?string $s): string
    {
        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower((string) $s));
    }
}
