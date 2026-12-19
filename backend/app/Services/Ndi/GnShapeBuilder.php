<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Builds ndi.gn_shapes from the official GN boundaries in public.gn_divisions (read-only source).
 *
 * Each GN gets two simplified MultiPolygons (Douglas–Peucker): a coarse one for national/provincial maps
 * (~220 m tolerance) and a detailed one for district/DS/GN maps (~22 m), plus an area-weighted centroid
 * and bounding box. Boundary rows are matched to GN units by their official P-code
 * (LK + province + district + DSD + GND), never by name.
 */
class GnShapeBuilder
{
    public const COARSE = 0.002;
    public const DETAIL = 0.0002;

    /** Below this share of its own ground a division has no shape left, so the pair needs corrected source data instead. */
    private const SMALLEST_REST = 0.02;

    /**
     * @param list<string>|null $only rebuild just these divisions
     * @return array{built:int, unmatched:int, skipped:int}
     */
    public function build(?callable $progress = null, ?array $only = null): array
    {
        $known = array_flip(DB::table('ndi.gn_units')->pluck('gn_code')->all());
        // Per GN: simplified polygons, bbox and the centroid of its largest ring. Raw rings are dropped
        // as soon as they are simplified, so memory stays small although the source is ~270 MB.
        $shapes = [];
        $unmatched = 0;
        $skipped = 0;
        $n = 0;

        $source = DB::table('public.gn_divisions')->select('id', 'polygons', 'details')->orderBy('id');
        if ($only !== null) $source->whereIn(DB::raw("'LK' || (details->>'PROVINCE_C') || (details->>'DISTRICT_C') || (details->>'DSD_C') || (details->>'GND_C')"), $only);
        foreach ($source->lazy(100) as $row) {
            $details = json_decode((string) $row->details, true) ?: [];
            if (!isset($details['PROVINCE_C'], $details['DISTRICT_C'], $details['DSD_C'], $details['GND_C'])) { $skipped++; continue; }
            $code = 'LK' . $details['PROVINCE_C'] . $details['DISTRICT_C'] . $details['DSD_C'] . $details['GND_C'];
            if (!isset($known[$code])) { $unmatched++; continue; }
            $polygons = json_decode((string) $row->polygons, true);
            if (!is_array($polygons)) { $skipped++; continue; }
            $shape = $shapes[$code] ?? ['coarse' => [], 'detail' => [], 'box' => [INF, INF, -INF, -INF], 'area' => -1, 'centroid' => null];
            foreach ($polygons as $polygon) {
                // Stored as a ring or as a list of rings (outer first).
                $rings = isset($polygon[0][0]) && is_array($polygon[0][0]) ? $polygon : [$polygon];
                $rings = array_values(array_filter($rings, fn ($r) => is_array($r) && count($r) >= 4));
                if (!$rings) continue;
                foreach ($rings[0] as $p) $shape['box'] = [min($shape['box'][0], $p[0]), min($shape['box'][1], $p[1]), max($shape['box'][2], $p[0]), max($shape['box'][3], $p[1])];
                [$area, $centroid] = $this->ringCentroid($rings[0]);
                if ($area > $shape['area']) { $shape['area'] = $area; $shape['centroid'] = $centroid; }
                if ($c = $this->simplifyPolygon($rings, self::COARSE, 4)) $shape['coarse'][] = $c;
                if ($d = $this->simplifyPolygon($rings, self::DETAIL, 5)) $shape['detail'][] = $d;
            }
            if ($shape['box'][0] !== INF) $shapes[$code] = $shape;
            unset($polygons, $row);
            if ($progress && ++$n % 1000 === 0) $progress($n);
        }

        DB::transaction(function () use ($shapes, $only) {
            DB::table('ndi.gn_shapes')->when($only !== null, fn ($q) => $q->whereIn('gn_code', $only))->delete();
            $batch = [];
            foreach ($shapes as $code => $shape) {
                $box = array_map(fn ($v) => round((float) $v, 6), $shape['box']);
                $centroid = $shape['centroid'] ?? [($box[1] + $box[3]) / 2, ($box[0] + $box[2]) / 2];
                $batch[] = [
                    'gn_code' => $code,
                    'geom_coarse' => json_encode($shape['coarse'] ?: $this->boxPolygon($box, 4)),
                    'geom_detail' => json_encode($shape['detail'] ?: $this->boxPolygon($box, 5)),
                    'centroid_lat' => round($centroid[0], 6), 'centroid_lng' => round($centroid[1], 6),
                    'min_lat' => $box[1], 'max_lat' => $box[3], 'min_lng' => $box[0], 'max_lng' => $box[2],
                ];
                if (count($batch) === 300) { DB::table('ndi.gn_shapes')->insert($batch); $batch = []; }
            }
            if ($batch) DB::table('ndi.gn_shapes')->insert($batch);
            $this->applyDecisions($only);
        });
        return ['built' => count($shapes), 'unmatched' => $unmatched, 'skipped' => $skipped];
    }

    /**
     * The steward's word on ground that two divisions both claim: the other one gives it up, on NDI's own map shapes only.
     *
     * @param list<string>|null $only just the divisions that were rebuilt
     */
    private function applyDecisions(?array $only): void
    {
        foreach (DB::table('ndi.boundary_decisions')->orderBy('decided_at')->get() as $d) {
            $gives = $d->keeps === $d->gn_a ? $d->gn_b : $d->gn_a;
            if ($only !== null && !in_array($gives, $only, true)) continue;
            $coarse = "ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(jsonb_build_object('type', 'MultiPolygon', 'coordinates', %s.geom_coarse)::text), 4326))";
            DB::update('WITH rest AS (
                    SELECT ST_Multi(ST_CollectionExtract(ST_Difference(g.geom, k.geom), 3)) AS detail,
                           ST_Multi(ST_CollectionExtract(ST_Difference(' . sprintf($coarse, 'g') . ', ' . sprintf($coarse, 'k') . "), 3)) AS coarse
                    FROM ndi.gn_shapes g, ndi.gn_shapes k WHERE g.gn_code = ? AND k.gn_code = ?)
                UPDATE ndi.gn_shapes s SET
                    geom_detail = ST_AsGeoJSON(r.detail, 5)::jsonb->'coordinates',
                    geom_coarse = CASE WHEN ST_IsEmpty(r.coarse) THEN ST_AsGeoJSON(r.detail, 5) ELSE ST_AsGeoJSON(r.coarse, 4) END::jsonb->'coordinates',
                    centroid_lat = ST_Y(ST_PointOnSurface(r.detail)), centroid_lng = ST_X(ST_PointOnSurface(r.detail)),
                    min_lat = ST_YMin(r.detail), max_lat = ST_YMax(r.detail), min_lng = ST_XMin(r.detail), max_lng = ST_XMax(r.detail)
                FROM rest r WHERE s.gn_code = ? AND NOT ST_IsEmpty(r.detail)", [$gives, $d->keeps, $gives]);
        }
    }

    /** Whether the division would keep a usable shape after giving the shared ground to the other. */
    public function survives(string $gives, string $keeps): bool
    {
        return (float) DB::scalar('SELECT ST_Area(ST_Difference(g.geom, k.geom)) / nullif(ST_Area(g.geom), 0) FROM ndi.gn_shapes g, ndi.gn_shapes k WHERE g.gn_code = ? AND k.gn_code = ?', [$gives, $keeps]) >= self::SMALLEST_REST;
    }

    /** After a decision was made or taken back: both shapes from the source again, then every decision that still stands. */
    public function redo(array $pair): void
    {
        $this->build(null, $pair);
        $this->findOverlaps($pair);
        \Illuminate\Support\Facades\Cache::forget('ndi:shapes:version');
    }

    /** Records the pairs whose mapped areas share 5% or more of the smaller one. @param list<string>|null $only pairs with one of these */
    public function findOverlaps(?array $only = null): int
    {
        return DB::transaction(function () use ($only) {
            $codes = '{' . implode(',', $only ?? []) . '}';
            DB::delete('DELETE FROM ndi.boundary_overlaps' . ($only === null ? '' : ' WHERE gn_a = ANY(?::text[]) OR gn_b = ANY(?::text[])'), $only === null ? [] : [$codes, $codes]);
            return DB::affectingStatement('
                INSERT INTO ndi.boundary_overlaps (gn_a, gn_b, share)
                SELECT a, b, least(1, round(share::numeric, 4)) FROM (
                    SELECT a.gn_code AS a, b.gn_code AS b, ST_Area(ST_Intersection(a.geom, b.geom)) / nullif(least(ST_Area(a.geom), ST_Area(b.geom)), 0) AS share
                    FROM ndi.gn_shapes a JOIN ndi.gn_shapes b ON a.gn_code < b.gn_code AND ST_Intersects(a.geom, b.geom)'
                . ($only === null ? '' : ' WHERE a.gn_code = ANY(?::text[]) OR b.gn_code = ANY(?::text[])') . ') p WHERE share >= 0.05', $only === null ? [] : [$codes, $codes]);
        });
    }

    /** One polygon's rings simplified; null when the outer ring collapses (a collapsed hole is dropped). */
    private function simplifyPolygon(array $rings, float $tolerance, int $decimals): ?array
    {
        $kept = [];
        foreach ($rings as $i => $ring) {
            $simple = $this->douglasPeucker($ring, $tolerance);
            if (count($simple) < 4) {
                if ($i === 0) return null;
                continue;
            }
            $kept[] = array_map(fn ($p) => [round((float) $p[0], $decimals), round((float) $p[1], $decimals)], $simple);
        }
        return $kept ?: null;
    }

    /** A GN whose rings all collapse keeps its bounding box so it stays visible on the map. */
    private function boxPolygon(array $box, int $decimals): array
    {
        [$x1, $y1, $x2, $y2] = array_map(fn ($v) => round($v, $decimals), $box);
        return [[[[$x1, $y1], [$x2, $y1], [$x2, $y2], [$x1, $y2], [$x1, $y1]]]];
    }

    /** Iterative Douglas–Peucker on a closed ring; keeps the ring closed. */
    private function douglasPeucker(array $points, float $epsilon): array
    {
        $count = count($points);
        if ($count < 4) return $points;
        $keep = array_fill(0, $count, false);
        $keep[0] = $keep[$count - 1] = true;
        // A closed ring's endpoints coincide; seed with the farthest point so the first split is meaningful.
        $far = 0; $best = -1;
        for ($i = 1; $i < $count - 1; $i++) {
            $d = ($points[$i][0] - $points[0][0]) ** 2 + ($points[$i][1] - $points[0][1]) ** 2;
            if ($d > $best) { $best = $d; $far = $i; }
        }
        $keep[$far] = true;
        $stack = [[0, $far], [$far, $count - 1]];
        while ($stack) {
            [$a, $b] = array_pop($stack);
            $max = 0; $index = -1;
            for ($i = $a + 1; $i < $b; $i++) {
                $d = $this->segmentDistance($points[$i], $points[$a], $points[$b]);
                if ($d > $max) { $max = $d; $index = $i; }
            }
            if ($index >= 0 && $max > $epsilon) {
                $keep[$index] = true;
                $stack[] = [$a, $index];
                $stack[] = [$index, $b];
            }
        }
        $out = [];
        foreach ($points as $i => $p) if ($keep[$i]) $out[] = $p;
        if ($out[0] !== $out[count($out) - 1]) $out[] = $out[0];
        return $out;
    }

    private function segmentDistance(array $p, array $a, array $b): float
    {
        $dx = $b[0] - $a[0]; $dy = $b[1] - $a[1];
        if ($dx == 0 && $dy == 0) return sqrt(($p[0] - $a[0]) ** 2 + ($p[1] - $a[1]) ** 2);
        $t = max(0, min(1, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / ($dx * $dx + $dy * $dy)));
        return sqrt(($p[0] - $a[0] - $t * $dx) ** 2 + ($p[1] - $a[1] - $t * $dy) ** 2);
    }

    /** [|area|, [lat, lng]] of a ring (shoelace, area-weighted centroid). */
    private function ringCentroid(array $ring): array
    {
        $a = 0; $cx = 0; $cy = 0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $cross = $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
            $a += $cross; $cx += ($ring[$i][0] + $ring[$i + 1][0]) * $cross; $cy += ($ring[$i][1] + $ring[$i + 1][1]) * $cross;
        }
        if (abs($a) < 1e-14) return [0.0, [(float) $ring[0][1], (float) $ring[0][0]]];
        return [abs($a), [$cy / (3 * $a), $cx / (3 * $a)]];
    }
}
