<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Running the system: configuration, system-performance measures, imports, master-data proposals and analytics.
 *
 *  - settings: UI/UX §2 System Configuration and §13 (dates, number formats, currency and units configurable).
 *  - request_metrics, job_runs: Proposal §20 System Performance (response time, availability, backup/restore success).
 *  - import_batches: one row per uploaded observation file, with the problems found in it.
 *  - classification_proposals: items missing from the Administration master (Proposal §4 note: Process, Time and
 *    Management). NDI never writes the master; approved proposals are exported in the master's own Excel layout.
 *  - insights: trends and risk concentrations with confidence and evidence, decided by a person (Proposal §16).
 *  - indicator_results.na_units: GN divisions where the indicator does not apply, so coverage is measured against the
 *    divisions where it does; numerator and denominator are the sums behind a ratio, shown with the figure.
 */
return new class extends Migration
{
    public function up(): void
    {
        $steward = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";
        DB::unprepared(<<<SQL
            CREATE TABLE ndi.settings (
                key varchar(40) PRIMARY KEY CHECK (key ~ '^[a-z_]+$'),
                value jsonb NOT NULL,
                updated_by_sub varchar(64), updated_by_name text,
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            ALTER TABLE ndi.settings ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.settings FOR SELECT TO ndi_web USING (true);
            CREATE POLICY ndi_steward ON ndi.settings TO ndi_web USING ($steward) WITH CHECK ($steward);

            -- One row per hour. buckets counts responses that took up to 50, 100, 200, 500, 1000, 2000, 5000 ms, and longer.
            CREATE TABLE ndi.request_metrics (
                hour timestamptz PRIMARY KEY,
                requests integer NOT NULL DEFAULT 0,
                errors integer NOT NULL DEFAULT 0,
                total_ms bigint NOT NULL DEFAULT 0,
                buckets integer[] NOT NULL DEFAULT '{0,0,0,0,0,0,0,0}' CHECK (cardinality(buckets) = 8)
            );
            CREATE TABLE ndi.job_runs (
                id bigserial PRIMARY KEY,
                job varchar(24) NOT NULL CHECK (job ~ '^[a-z_]+$'),
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                status varchar(8) NOT NULL DEFAULT 'running' CHECK (status IN ('running','ok','failed')),
                detail jsonb NOT NULL DEFAULT '{}'
            );
            CREATE INDEX job_runs_job ON ndi.job_runs (job, started_at DESC);
            REVOKE INSERT, UPDATE, DELETE ON ndi.request_metrics, ndi.job_runs FROM ndi_web;

            CREATE TABLE ndi.import_batches (
                id bigserial PRIMARY KEY,
                file_name text NOT NULL,
                sha256 char(64) NOT NULL,
                source_id bigint NOT NULL REFERENCES ndi.data_sources(id),
                rows_total integer NOT NULL CHECK (rows_total >= 0),
                rows_saved integer NOT NULL CHECK (rows_saved >= 0),
                rows_unchanged integer NOT NULL CHECK (rows_unchanged >= 0),
                created_by_sub varchar(64) NOT NULL, created_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (rows_saved + rows_unchanged = rows_total)
            );

            CREATE TABLE ndi.classification_proposals (
                id bigserial PRIMARY KEY,
                section varchar(20) NOT NULL CHECK (section IN ('Location','Person','Organisation','Goods','Services','Knowledge','Process','Time','Management')),
                parent_ceycode varchar(6),
                parent_proposal_id bigint REFERENCES ndi.classification_proposals(id),
                cey_level smallint NOT NULL CHECK (cey_level BETWEEN 1 AND 8),
                name_en text NOT NULL CHECK (length(btrim(name_en)) BETWEEN 2 AND 300), name_si text, name_ta text,
                definition text,
                rationale text NOT NULL CHECK (length(btrim(rationale)) >= 10),
                evidence text,
                kb_record_id bigint REFERENCES ndi.kb_records(id),
                status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','added')),
                proposed_by_sub varchar(64) NOT NULL, proposed_by_name text,
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
                exported_at timestamptz,
                added_ceycode varchar(6),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (num_nonnulls(parent_ceycode, parent_proposal_id) <= 1),
                CHECK ((cey_level = 1) = (parent_ceycode IS NULL AND parent_proposal_id IS NULL)),
                CHECK (parent_proposal_id IS NULL OR parent_proposal_id <> id),
                CHECK (status <> 'rejected' OR length(btrim(coalesce(review_note, ''))) > 0),
                CHECK ((status = 'added') = (added_ceycode IS NOT NULL))
            );
            CREATE UNIQUE INDEX classification_proposals_open ON ndi.classification_proposals
                (section, coalesce(parent_ceycode, ''), coalesce(parent_proposal_id, 0), lower(btrim(name_en))) WHERE status <> 'rejected';

            CREATE TABLE ndi.insights (
                id bigserial PRIMARY KEY,
                kind varchar(8) NOT NULL CHECK (kind IN ('trend','risk')),
                indicator_id bigint REFERENCES ndi.indicators(id),
                hazard_type varchar(32),
                geo_level varchar(10) NOT NULL CHECK (geo_level IN ('national','province','district','ds','gn')),
                geo_code varchar(20) NOT NULL,
                period varchar(7) NOT NULL,
                assessment varchar(12) NOT NULL CHECK (assessment IN ('improving','worsening','stable','elevated','high')),
                confidence numeric(4,3) NOT NULL CHECK (confidence BETWEEN 0 AND 1),
                method varchar(40) NOT NULL,
                evidence jsonb NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','confirmed','dismissed')),
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((kind = 'trend') = (indicator_id IS NOT NULL)),
                CHECK ((kind = 'risk') = (hazard_type IS NOT NULL)),
                CHECK (status = 'open' OR length(btrim(coalesce(review_note, ''))) > 0)
            );
            CREATE UNIQUE INDEX insights_once ON ndi.insights (kind, coalesce(indicator_id, 0), coalesce(hazard_type, ''), geo_level, geo_code, period);
            CREATE INDEX insights_area ON ndi.insights (geo_level, geo_code, status);

            -- Pairs of GN boundaries that cover the same ground (Proposal §11, §19), refreshed by ndi:check-boundaries.
            CREATE TABLE ndi.boundary_overlaps (
                gn_a varchar(20) NOT NULL, gn_b varchar(20) NOT NULL,
                share numeric(5,4) NOT NULL CHECK (share > 0 AND share <= 1),
                checked_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (gn_a, gn_b)
            );
            REVOKE INSERT, UPDATE, DELETE ON ndi.boundary_overlaps FROM ndi_web;

            ALTER TABLE ndi.indicator_results ADD COLUMN na_units integer NOT NULL DEFAULT 0 CHECK (na_units >= 0), ADD COLUMN numerator numeric, ADD COLUMN denominator numeric;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE ndi.indicator_results DROP COLUMN na_units, DROP COLUMN numerator, DROP COLUMN denominator;
            DROP TABLE ndi.boundary_overlaps;
            DROP TABLE ndi.insights;
            DROP TABLE ndi.classification_proposals;
            DROP TABLE ndi.import_batches;
            DROP TABLE ndi.job_runs;
            DROP TABLE ndi.request_metrics;
            DROP TABLE ndi.settings;
            SQL);
    }
};
