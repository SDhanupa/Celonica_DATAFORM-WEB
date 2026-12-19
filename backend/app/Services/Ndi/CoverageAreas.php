<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The other GN divisions a record covers (Architecture observation_geo): a clinic or an organisation that serves its
 * neighbours. The record is still counted once, in its own GN.
 */
class CoverageAreas
{
    public const RULE = 'nullable|array|max:200';

    /** Replaces the list; null leaves it as it is. $column is observation_id, asset_id or community_organization_id. */
    public static function sync(NdiAccess $access, string $column, int $id, ?array $gns, string $homeGn): void
    {
        if ($gns === null) return;
        $gns = array_values(array_diff(array_unique($gns), [$homeGn]));
        foreach ($gns as $gn) if (!$access->gn($gn)) throw ValidationException::withMessages(['covers' => "Unknown GN division $gn."]);
        DB::table('ndi.coverage_areas')->where($column, $id)->whereNotIn('gn_code', $gns ?: [''])->delete();
        foreach ($gns as $gn) DB::table('ndi.coverage_areas')->insertOrIgnore([$column => $id, 'gn_code' => $gn, 'created_by_sub' => $access->sub ?? 'unknown']);
    }

    /** record id => list of the other GN divisions it covers */
    public static function of(string $column, array $ids): array
    {
        if (!$ids) return [];
        return DB::table('ndi.coverage_areas as c')->join('ndi.gn_units as u', 'u.gn_code', '=', 'c.gn_code')->whereIn("c.$column", $ids)->orderBy('u.name_en')
            ->get(["c.$column as owner_id", 'u.gn_code', 'u.name_en', 'u.name_si', 'u.name_ta', 'u.ds_en'])->groupBy('owner_id')->map->all()->all();
    }
}
