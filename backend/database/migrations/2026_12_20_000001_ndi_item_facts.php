<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Item facts: what is known about one Administration item in one GN division (the "Data Item Detail" view).
 *
 * One row per fact version, keyed by CEYCODE + GN + profile field (App\Services\Ndi\ItemProfile). Facts follow the
 * observation lifecycle: a new value never overwrites (the old row stays as history), verification tiers come from
 * App\Services\Ndi\Verification, and status changes go to the same append-only verification log. Evidence files and
 * log entries now belong to either an observation or an item fact, never both.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ndi.item_facts (
                id bigserial PRIMARY KEY,
                ceycode varchar(6) NOT NULL,
                gn_code varchar(20) NOT NULL,
                field_key varchar(40) NOT NULL CHECK (field_key ~ '^[a-z_]+\.[a-z_]+$'),
                value_text text CHECK (value_text IS NULL OR length(btrim(value_text)) BETWEEN 1 AND 1000),
                value_numeric numeric CHECK (value_numeric IS NULL OR value_numeric >= 0),
                latitude numeric(9,6) CHECK (latitude IS NULL OR latitude BETWEEN 5.8 AND 10.0),
                longitude numeric(9,6) CHECK (longitude IS NULL OR longitude BETWEEN 79.4 AND 82.0),
                unit varchar(40),
                missing_reason varchar(16) CHECK (missing_reason IN ('not_applicable', 'no_data', 'not_collected')),
                source_id bigint REFERENCES ndi.data_sources(id),
                source_note text,
                method varchar(24) NOT NULL DEFAULT 'survey' CHECK (method IN ('survey', 'field_visit', 'administrative_record', 'census', 'community_meeting', 'import')),
                status varchar(24) NOT NULL DEFAULT 'unverified' CHECK (status IN ('unverified', 'community_verified', 'officially_verified', 'expert_verified', 'rejected')),
                access_level varchar(12) NOT NULL CHECK (access_level IN ('public', 'internal', 'restricted', 'confidential')),
                organization_id bigint REFERENCES ndi.organizations(id),
                collected_by_sub varchar(64) NOT NULL,
                collected_by_name text,
                collected_on date,
                notes text,
                is_current boolean NOT NULL DEFAULT true,
                supersedes_id bigint REFERENCES ndi.item_facts(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((latitude IS NULL) = (longitude IS NULL)),
                -- Exactly one form of answer: a text, a number, a point, or the reason there is none.
                CHECK (num_nonnulls(value_text, value_numeric, latitude, missing_reason) = 1)
            );
            CREATE UNIQUE INDEX item_facts_one_current ON ndi.item_facts (ceycode, gn_code, field_key) WHERE is_current;
            CREATE INDEX item_facts_gn ON ndi.item_facts (gn_code) WHERE is_current;
            CREATE INDEX item_facts_status ON ndi.item_facts (status) WHERE is_current;
            CREATE INDEX item_facts_history ON ndi.item_facts (ceycode, gn_code, field_key, created_at DESC);

            ALTER TABLE ndi.evidence ALTER COLUMN observation_id DROP NOT NULL;
            ALTER TABLE ndi.evidence ADD COLUMN item_fact_id bigint REFERENCES ndi.item_facts(id);
            ALTER TABLE ndi.evidence ADD CONSTRAINT evidence_one_owner CHECK (num_nonnulls(observation_id, item_fact_id) = 1);
            CREATE INDEX evidence_item_fact ON ndi.evidence (item_fact_id) WHERE item_fact_id IS NOT NULL;

            ALTER TABLE ndi.verification_log ALTER COLUMN observation_id DROP NOT NULL;
            ALTER TABLE ndi.verification_log ADD COLUMN item_fact_id bigint REFERENCES ndi.item_facts(id);
            ALTER TABLE ndi.verification_log ADD CONSTRAINT verification_log_one_owner CHECK (num_nonnulls(observation_id, item_fact_id) = 1);
            CREATE INDEX verification_log_item_fact ON ndi.verification_log (item_fact_id) WHERE item_fact_id IS NOT NULL;

            GRANT SELECT, INSERT, UPDATE, DELETE ON ndi.item_facts TO ndi_web;
            GRANT USAGE, SELECT ON SEQUENCE ndi.item_facts_id_seq TO ndi_web;
            ALTER TABLE ndi.item_facts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.item_facts TO ndi_web
                USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level))
                WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level));

            DROP POLICY ndi_scope ON ndi.evidence;
            CREATE POLICY ndi_scope ON ndi.evidence TO ndi_web
                USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(coalesce(
                    (SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), (SELECT f.gn_code FROM ndi.item_facts f WHERE f.id = item_fact_id)), access_level))
                WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope(coalesce(
                    (SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), (SELECT f.gn_code FROM ndi.item_facts f WHERE f.id = item_fact_id)), access_level));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY ndi_scope ON ndi.evidence;
            CREATE POLICY ndi_scope ON ndi.evidence TO ndi_web
                USING ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope((SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), access_level))
                WITH CHECK ((SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR access_level = 'public' OR ndi.rls_in_scope((SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), access_level));
            DROP INDEX ndi.verification_log_item_fact;
            ALTER TABLE ndi.verification_log DROP CONSTRAINT verification_log_one_owner;
            ALTER TABLE ndi.verification_log DROP COLUMN item_fact_id;
            ALTER TABLE ndi.verification_log ALTER COLUMN observation_id SET NOT NULL;
            DROP INDEX ndi.evidence_item_fact;
            ALTER TABLE ndi.evidence DROP CONSTRAINT evidence_one_owner;
            ALTER TABLE ndi.evidence DROP COLUMN item_fact_id;
            ALTER TABLE ndi.evidence ALTER COLUMN observation_id SET NOT NULL;
            DROP TABLE ndi.item_facts;
            SQL);
    }
};
