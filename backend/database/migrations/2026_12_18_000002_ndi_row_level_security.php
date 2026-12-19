<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security for NDI records: a second, database-level check under NdiAccess (Database Architecture: security).
 *
 * NDI web requests run as the role ndi_web (App\Http\Middleware\NdiDatabaseScope sets it with the caller's grants).
 * Its policies let a row through only for the steward, public rows, or a grant whose area contains the row's GN and
 * whose data class covers the row. They deliberately ignore action and subject prefix: the app applies those, and the
 * database must never refuse what the app allows. Console commands (imports, aggregation) run as the owner and are
 * not affected.
 */
return new class extends Migration
{
    private const TABLES = ['observations', 'resource_assets', 'risk_profiles', 'evidence'];

    public function up(): void
    {
        $owner = DB::scalar('SELECT current_user');
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ndi_web') THEN
                    CREATE ROLE ndi_web NOLOGIN NOBYPASSRLS;
                END IF;
            END \$\$;
            GRANT ndi_web TO "{$owner}";
            GRANT USAGE ON SCHEMA ndi, public TO ndi_web;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA ndi TO ndi_web;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA ndi TO ndi_web;
            GRANT SELECT ON ALL TABLES IN SCHEMA public TO ndi_web;
            ALTER DEFAULT PRIVILEGES FOR ROLE "{$owner}" IN SCHEMA ndi GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ndi_web;
            ALTER DEFAULT PRIVILEGES FOR ROLE "{$owner}" IN SCHEMA ndi GRANT USAGE, SELECT ON SEQUENCES TO ndi_web;
            ALTER DEFAULT PRIVILEGES FOR ROLE "{$owner}" IN SCHEMA public GRANT SELECT ON TABLES TO ndi_web;

            -- ndi.scope: [{"level":"province|district|ds|gn|national","code":"...","rank":0..3}], one per active grant.
            -- Only rows that are neither public nor seen by the steward reach this function.
            CREATE FUNCTION ndi.rls_in_scope(row_gn varchar, row_access varchar) RETURNS boolean LANGUAGE sql STABLE AS \$\$
                SELECT EXISTS (
                    SELECT 1
                    FROM jsonb_array_elements(coalesce(nullif(current_setting('ndi.scope', true), ''), '[]')::jsonb) g
                    LEFT JOIN ndi.gn_units u ON u.gn_code = row_gn
                    WHERE (g->>'rank')::int >= CASE row_access WHEN 'internal' THEN 1 WHEN 'restricted' THEN 2 WHEN 'confidential' THEN 3 ELSE 99 END
                      AND CASE g->>'level'
                            WHEN 'national' THEN true
                            WHEN 'province' THEN u.province_code = g->>'code'
                            WHEN 'district' THEN u.district_code = g->>'code'
                            WHEN 'ds' THEN u.ds_code = g->>'code'
                            WHEN 'gn' THEN row_gn = g->>'code'
                            ELSE false END)
            \$\$;

            ALTER TABLE ndi.observations ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.observations TO ndi_web USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level)) WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level));
            ALTER TABLE ndi.resource_assets ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.resource_assets TO ndi_web USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level)) WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level));
            ALTER TABLE ndi.risk_profiles ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.risk_profiles TO ndi_web USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level)) WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level));
            ALTER TABLE ndi.evidence ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.evidence TO ndi_web
                USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope((SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), access_level))
                WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope((SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), access_level));
        SQL);
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) DB::unprepared("DROP POLICY IF EXISTS ndi_scope ON ndi.$t; ALTER TABLE ndi.$t DISABLE ROW LEVEL SECURITY;");
        DB::unprepared('DROP FUNCTION IF EXISTS ndi.rls_in_scope(varchar, varchar);');
        // The role is kept: dropping it would need every grant revoked in every database that uses it.
    }
};
