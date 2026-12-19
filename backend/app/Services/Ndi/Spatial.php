<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** PostGIS lookups shared by the NDI controllers. Boundaries come from ndi.gn_shapes.geom (EPSG:4326). */
class Spatial
{
    /** A point may sit this far outside its GN boundary: the boundaries are generalised and GPS readings drift. */
    public const GN_TOLERANCE_M = 1000;

    /** The GN at a point, with its hierarchy, or null when the point is not in or near any GN. */
    public static function gnAt(float $lat, float $lng): ?object
    {
        return DB::selectOne(<<<'SQL'
            SELECT a.gn_code, round(a.distance_m::numeric) AS distance_m, u.name_en, u.name_si, u.name_ta, u.ds_code, u.district_code, u.province_code
            FROM ndi.gn_at(?, ?) a JOIN ndi.gn_units u ON u.gn_code = a.gn_code
            SQL, [$lat, $lng]);
    }

    /**
     * Validation message when a point is too far from the GN it is recorded against, else null.
     * A GN without a boundary cannot be checked, so it passes.
     */
    public static function locationProblem(string $gnCode, float $lat, float $lng): ?string
    {
        $d = DB::selectOne('SELECT ST_Distance(geom::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) AS m FROM ndi.gn_shapes WHERE gn_code = ? AND geom IS NOT NULL', [$lng, $lat, $gnCode]);
        if (!$d || $d->m <= self::GN_TOLERANCE_M) return null;
        $actual = self::gnAt($lat, $lng);
        $km = number_format($d->m / 1000, 1);
        return $actual
            ? "This point is {$km} km outside the GN division and falls in {$actual->name_en} ({$actual->gn_code}). Check the coordinates or the GN."
            : "This point is {$km} km outside the GN division. Check the coordinates.";
    }
}
