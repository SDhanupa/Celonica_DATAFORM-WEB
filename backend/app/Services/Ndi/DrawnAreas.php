<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Outlines drawn for a resource or a hazard, such as farmland or a flood zone (Proposal §11, §12, Appendix 4.5).
 *
 * The size is always measured from the outline by PostGIS, never typed. Totals for an area are the spatial union of the outlines,
 * cut at the GN boundaries: ground claimed by two records counts once, and a field that crosses a boundary is shared between
 * the divisions, so DS, district and national figures add up.
 */
class DrawnAreas
{
    public const MAX_POINTS = 5000;
    private const MIN_M2 = 10;
    private const LNG = [79.4, 82.0];
    private const LAT = [5.8, 10.0];
    /** Records of one kind that share more than this part of the smaller one are named as overlapping. */
    private const OVERLAP = 0.01;

    /**
     * A GeoJSON Polygon or MultiPolygon, checked against the GN division and the others the record serves.
     * @return array{geom:string, latitude:float, longitude:float} the geometry for the database, and a point that surely lies on it
     */
    public static function read(array $geojson, string $gnCode, ?array $alsoServes = null): array
    {
        $rings = match ($geojson['type'] ?? null) { 'Polygon' => [$geojson['coordinates'] ?? null], 'MultiPolygon' => $geojson['coordinates'] ?? null, default => null };
        if (!is_array($rings) || !$rings || !array_is_list($rings)) self::refuse('Draw the area as one or more closed outlines.');
        $json = json_encode(['type' => 'MultiPolygon', 'coordinates' => self::outlines($rings)]);

        $area = DB::selectOne('SELECT g.geom, ST_IsValid(g.geom) AS ok FROM (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) AS geom) g', [$json]);
        if (!$area->ok) self::refuse('The outline crosses itself. Draw it again so that no line crosses another.');
        $canAdd = $alsoServes !== null;
        $alsoServes = array_values($alsoServes ?? []);
        $marks = implode(',', array_fill(0, count($alsoServes) + 1, '?'));
        $m = DB::selectOne(<<<SQL
            WITH a AS (SELECT ?::geometry AS geom),
                 home AS (SELECT geom FROM ndi.gn_shapes WHERE gn_code = ? AND geom IS NOT NULL),
                 allowed AS (SELECT ST_Buffer(ST_Union(geom)::geography, ?)::geometry AS geom FROM ndi.gn_shapes WHERE gn_code IN ($marks) AND geom IS NOT NULL),
                 inside AS (SELECT ST_CollectionExtract(ST_Intersection(a.geom, home.geom), 3) AS geom FROM a, home WHERE ST_Intersects(a.geom, home.geom))
            SELECT ST_Area(a.geom::geography) AS m2, (SELECT ST_Covers(allowed.geom, a.geom) FROM allowed WHERE allowed.geom IS NOT NULL) AS covered,
                   ST_AsText(ST_PointOnSurface(coalesce((SELECT geom FROM inside WHERE NOT ST_IsEmpty(geom)), a.geom)), 8) AS point
            FROM a
            SQL, [$area->geom, $gnCode, Spatial::GN_TOLERANCE_M, $gnCode, ...$alsoServes]);
        if ($m->m2 < self::MIN_M2) self::refuse('This area is too small. Mark a single place with its position instead.');
        if ($m->covered === false) self::refuse($canAdd ? 'Part of this area lies more than 1 km outside the GN division. Correct the outline, or add the other divisions it serves.' : 'Part of this area lies more than 1 km outside the GN division. Draw only the part inside it, and record the rest in the neighbouring division.');
        [$lng, $lat] = sscanf($m->point, 'POINT(%f %f)');
        if ($problem = Spatial::locationProblem($gnCode, $lat, $lng)) self::refuse($problem);
        return ['geom' => $area->geom, 'latitude' => round($lat, 6), 'longitude' => round($lng, 6)];
    }

    /** Positions as numbers inside Sri Lanka, every outline closed. Pure, so it is tested without a database. */
    public static function outlines(array $polygons): array
    {
        $points = 0;
        return array_map(function ($polygon) use (&$points) {
            if (!is_array($polygon) || !$polygon || !array_is_list($polygon)) self::refuse('Draw the area as one or more closed outlines.');
            return array_map(function ($ring) use (&$points) {
                if (!is_array($ring) || !array_is_list($ring)) self::refuse('Draw the area as one or more closed outlines.');
                $clean = [];
                foreach ($ring as $p) {
                    if (++$points > self::MAX_POINTS) self::refuse('This outline has too many points. Simplify it first.');
                    if (!is_array($p) || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) self::refuse('Draw the area as one or more closed outlines.');
                    [$lng, $lat] = [round((float) $p[0], 7), round((float) $p[1], 7)];
                    if ($lng < self::LNG[0] || $lng > self::LNG[1] || $lat < self::LAT[0] || $lat > self::LAT[1]) self::refuse('The area lies outside Sri Lanka. GeoJSON gives the longitude first, then the latitude.');
                    if (!$clean || end($clean) !== [$lng, $lat]) $clean[] = [$lng, $lat];
                }
                if ($clean && $clean[0] !== end($clean)) $clean[] = $clean[0];
                if (count($clean) < 4) self::refuse('An outline needs at least three different corners.');
                return $clean;
            }, $polygon);
        }, $polygons);
    }

    /** The outline as GeoJSON. Outside the reader's scope it is rounded to about 100 m like a position; one too small for that is left out. */
    public static function shape(string $column, float $simplify = 0.0): string
    {
        $exact = $simplify > 0 ? "ST_SimplifyPreserveTopology($column, $simplify)" : $column;
        return "ST_AsGeoJSON($exact, 6) AS area, ST_AsGeoJSON(ST_CollectionExtract(ST_MakeValid(ST_SnapToGrid($column, 0.001)), 3), 3) AS area_rounded";
    }

    /** Keeps the version of the outline this reader may see, decoded. */
    public static function choose(object $row, bool $exact): void
    {
        $json = $exact ? $row->area : $row->area_rounded;
        $row->area = $json ? json_decode($json) : null;
        if ($row->area && !$row->area->coordinates) $row->area = null;
        unset($row->area_rounded);
    }

    /** Other current records of the same kind on the same ground, as far as the reader may see them. */
    public static function overlaps(NdiAccess $access, string $table, int $id): array
    {
        [$same, $label] = $table === 'resource_assets' ? ['o.asset_type = a.asset_type', 'o.name'] : ['o.hazard_type = a.hazard_type AND o.period = a.period', "coalesce(nullif(o.micro_location, ''), o.hazard_type)"];
        $q = DB::table("ndi.$table as a")->join("ndi.$table as o", fn ($j) => $j->on('o.id', '<>', 'a.id')->whereRaw("$same AND o.area_geom && a.area_geom AND ST_Intersects(o.area_geom, a.area_geom)"))
            ->where('a.id', $id)->where('o.active', true)->where('o.status', '<>', 'rejected')
            ->selectRaw("o.id, $label AS name, o.gn_code, round((ST_Area(ST_Intersection(o.area_geom, a.area_geom)::geography) / 10000)::numeric, 4) AS shared_ha, least(o.area_ha, a.area_ha) AS smaller_ha");
        if (!$access->steward) $q->where(fn ($w) => $w->where('o.access_level', 'public')->orWhere(fn ($x) => $access->constrain($x, 'view', 'o.gn_code', 'o.ceycode', 'o.access_level')));
        return DB::query()->fromSub($q, 'x')->whereRaw('shared_ha > 0 AND shared_ha >= ? * smaller_ha', [self::OVERLAP])->orderByDesc('shared_ha')->limit(20)->get(['id', 'name', 'gn_code', 'shared_ha'])->all();
    }

    /**
     * Hectares of each kind of land, or under each hazard, inside an area. ha is the ground covered once; overlap_ha is what
     * several records claim together; not_drawn counts the records of that kind that have no outline yet.
     */
    public static function totals(NdiAccess $access, string $table, string $level, string $code, ?string $period = null, ?callable $filter = null): array
    {
        $kind = $table === 'resource_assets' ? 'asset_type' : 'hazard_type';
        $seen = function (callable $place) use ($access, $table, $level, $code, $period, $filter) {
            $q = $place(DB::table("ndi.$table as a"))->where('a.active', true)->where('a.status', '<>', 'rejected');
            if (!$access->steward) $q->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($x) => $access->constrain($x, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level')));
            if ($level !== 'national') $q->where('u.' . NdiAccess::GEO_COLUMN[$level], $code);
            if ($period !== null) $q->where('a.period', $period);
            return $filter ? $filter($q) : $q;
        };
        // The record may lie in another division than the one it is registered in, so the ground decides, not the record's own GN.
        $pieces = $seen(fn ($q) => $q->join('ndi.gn_shapes as s', fn ($j) => $j->whereRaw('a.area_geom && s.geom AND ST_Intersects(a.area_geom, s.geom)'))->join('ndi.gn_units as u', 'u.gn_code', '=', 's.gn_code'))
            ->groupBy('a.id', "a.$kind", 'a.status')->selectRaw("a.$kind AS kind, a.status, ST_Union(ST_CollectionExtract(ST_Intersection(a.area_geom, s.geom), 3)) AS geom");
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $rows = DB::query()->fromSub($pieces, 'p')->whereRaw('NOT ST_IsEmpty(geom)')->groupBy('kind')
            ->selectRaw("kind, count(*) AS records, sum(ST_Area(geom::geography)) / 10000 AS gross, ST_Area(ST_Union(geom)::geography) / 10000 AS net, coalesce(ST_Area((ST_Union(geom) FILTER (WHERE status IN ($verified)))::geography), 0) / 10000 AS checked")->get()->keyBy('kind');
        $missing = $seen(fn ($q) => $q->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code'))->whereNull('a.area_geom')->groupBy("a.$kind")->selectRaw("a.$kind AS kind, count(*) AS n")->pluck('n', 'kind');
        return $rows->map(fn ($r) => (object) ['kind' => $r->kind, 'records' => (int) $r->records, 'ha' => round((float) $r->net, 2), 'verified_ha' => round((float) $r->checked, 2),
            'overlap_ha' => max(0.0, round((float) $r->gross - (float) $r->net, 2)), 'not_drawn' => (int) ($missing[$r->kind] ?? 0)])->sortByDesc('ha')->values()->all();
    }

    private static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['area' => $message]);
    }
}
