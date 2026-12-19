<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PostGIS for NDI (UI/UX §7, Database Architecture: spatial layer). Geometry columns are generated from the
 * existing GeoJSON and lat/lng columns, so every writer keeps working unchanged and the two can never disagree.
 * Needs the postgis/postgis image (docker-compose.yml); fails with a clear message on a plain postgres image.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::selectOne("SELECT 1 AS x FROM pg_available_extensions WHERE name = 'postgis'")) {
            throw new RuntimeException('PostGIS is not installed in this PostgreSQL server. Use the postgis/postgis image from docker-compose.yml, then run the migration again.');
        }
        DB::unprepared(<<<'SQL'
            CREATE EXTENSION IF NOT EXISTS postgis;

            -- GN boundaries: one valid MultiPolygon per GN, built from the stored detail GeoJSON.
            ALTER TABLE ndi.gn_shapes ADD COLUMN geom geometry(MultiPolygon, 4326) GENERATED ALWAYS AS (
                CASE WHEN geom_detail IS NULL THEN NULL ELSE
                    ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON('{"type":"MultiPolygon","coordinates":' || geom_detail::text || '}'), 4326)), 3))
                END) STORED;
            CREATE INDEX gn_shapes_geom_gist ON ndi.gn_shapes USING gist (geom);

            ALTER TABLE ndi.resource_assets ADD COLUMN geom geometry(Point, 4326) GENERATED ALWAYS AS (
                CASE WHEN latitude IS NULL OR longitude IS NULL THEN NULL ELSE ST_SetSRID(ST_MakePoint(longitude::float8, latitude::float8), 4326) END) STORED;
            CREATE INDEX resource_assets_geom_gist ON ndi.resource_assets USING gist (geom) WHERE active;

            ALTER TABLE ndi.risk_profiles ADD COLUMN geom geometry(Point, 4326) GENERATED ALWAYS AS (
                CASE WHEN latitude IS NULL OR longitude IS NULL THEN NULL ELSE ST_SetSRID(ST_MakePoint(longitude::float8, latitude::float8), 4326) END) STORED;
            CREATE INDEX risk_profiles_geom_gist ON ndi.risk_profiles USING gist (geom) WHERE active;

            -- The GN that contains a point; when it falls in a gap between boundaries, the nearest GN within 500 m.
            CREATE FUNCTION ndi.gn_at(lat double precision, lng double precision) RETURNS TABLE (gn_code varchar, distance_m double precision)
            LANGUAGE sql STABLE AS $$
                WITH p AS (SELECT ST_SetSRID(ST_MakePoint(lng, lat), 4326) AS g)
                (SELECT s.gn_code, 0::double precision FROM ndi.gn_shapes s, p WHERE ST_Intersects(s.geom, p.g) LIMIT 1)
                UNION ALL
                (SELECT s.gn_code, ST_Distance(s.geom::geography, p.g::geography) FROM ndi.gn_shapes s, p
                  WHERE NOT EXISTS (SELECT 1 FROM ndi.gn_shapes x WHERE ST_Intersects(x.geom, p.g))
                    AND ST_DWithin(s.geom::geography, p.g::geography, 500)
                  ORDER BY s.geom <-> p.g LIMIT 1)
                LIMIT 1
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS ndi.gn_at(double precision, double precision);
            ALTER TABLE ndi.risk_profiles DROP COLUMN IF EXISTS geom;
            ALTER TABLE ndi.resource_assets DROP COLUMN IF EXISTS geom;
            ALTER TABLE ndi.gn_shapes DROP COLUMN IF EXISTS geom;
        SQL);
    }
};
