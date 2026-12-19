<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reference knowledge collected by the CEYSTEM AI data scraper (App\Services\Ndi\ScraperImport).
 *
 * Kept apart from verified NDI data on purpose: every record is an AI draft tied to an Administration item, a web
 * source and a quoted extract. The steward accepts or rejects records; Capital, Pillar, SDG and component links found
 * by the scraper become real mappings only when a person proposes them through the normal mapping review
 * (ndi.factor_mappings, credited to the scraper), never by import.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ndi.kb_batches (
                id bigserial PRIMARY KEY,
                file_name text NOT NULL,
                sha256 char(64) NOT NULL UNIQUE,
                imported_by text NOT NULL,
                counts jsonb NOT NULL DEFAULT '{}',
                imported_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE TABLE ndi.kb_runs (
                run_id varchar(20) PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                topic_id varchar(20),
                ran_at text, model text, prompt_version text, search_query text, domains text,
                records integer, gaps text, status text
            );
            CREATE TABLE ndi.kb_sources (
                source_id varchar(20) PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                source_type text, title text, publisher text, published text, accessed_on date,
                official boolean NOT NULL DEFAULT false,
                url text CHECK (url IS NULL OR url ~* '^https?://'),
                language text, jurisdiction text, licence text, reliability text, scrape_method text, run_id varchar(20), notes text
            );
            CREATE TABLE ndi.kb_evidence (
                evidence_id varchar(20) PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                source_id varchar(20) REFERENCES ndi.kb_sources(source_id),
                evidence_type text, title text, locator text, quote text, summary text, supports text, captured_on date, access_class text
            );
            CREATE TABLE ndi.kb_topics (
                topic_id varchar(20) PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                ceycode varchar(6),
                admin_id bigint, admin_code text,
                name_en text, name_si text, topic_type text, component text, geo_level text, scrape_status text, notes text
            );
            CREATE INDEX kb_topics_ceycode ON ndi.kb_topics (ceycode);
            CREATE TABLE ndi.kb_records (
                id bigserial PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                record_key varchar(48) NOT NULL UNIQUE,
                topic_id varchar(20) NOT NULL REFERENCES ndi.kb_topics(topic_id),
                ceycode varchar(6),
                category varchar(24) NOT NULL CHECK (category IN ('subject', 'technical', 'economic', 'location', 'person', 'organisation', 'goods', 'services',
                    'knowledge', 'process', 'time', 'management', 'legal', 'legal_provision', 'cross_cutting', 'capital_map', 'pillar_map', 'sdg_map', 'admin_link')),
                title text,
                body text,
                attrs jsonb NOT NULL DEFAULT '{}',
                source_id varchar(20) REFERENCES ndi.kb_sources(source_id),
                evidence_id varchar(20) REFERENCES ndi.kb_evidence(evidence_id),
                ai_confidence numeric(4,3) CHECK (ai_confidence BETWEEN 0 AND 1),
                scraper_status varchar(24),
                review_status varchar(10) NOT NULL DEFAULT 'pending' CHECK (review_status IN ('pending', 'accepted', 'rejected')),
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
                mapping_id bigint REFERENCES ndi.factor_mappings(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (review_status <> 'rejected' OR length(btrim(coalesce(review_note, ''))) > 0)
            );
            CREATE INDEX kb_records_item ON ndi.kb_records (ceycode, category);
            CREATE INDEX kb_records_review ON ndi.kb_records (review_status);
            CREATE INDEX kb_records_topic ON ndi.kb_records (topic_id);
            GRANT SELECT, INSERT, UPDATE, DELETE ON ndi.kb_batches, ndi.kb_runs, ndi.kb_sources, ndi.kb_evidence, ndi.kb_topics, ndi.kb_records TO ndi_web;
            GRANT USAGE, SELECT ON SEQUENCE ndi.kb_batches_id_seq, ndi.kb_records_id_seq TO ndi_web;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE ndi.kb_records, ndi.kb_topics, ndi.kb_evidence, ndi.kb_sources, ndi.kb_runs, ndi.kb_batches;');
    }
};
