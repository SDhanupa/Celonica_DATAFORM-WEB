<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Governance masters, community organisations, project reports, then evidence as a many-to-many record.
 *
 * Database Architecture §6 asks for many-to-many evidence ("preserve evidence metadata and checksum"), so one scanned
 * register can support several answers without being stored twice. The file row keeps its own metadata, GN and data
 * class; ndi.evidence_links says what it supports. Verification history now also covers assets, risks and community
 * organisations, and one observation, asset or organisation can cover several GN divisions (observation_geo).
 *
 * Governance records come from scanned documents, so everything starts as 'proposed' (Proposal §6.2, §6.3). Only the
 * two documents the proposal names are added; their provisions and the official CDC positions were never supplied.
 */
return new class extends Migration
{
    private const STEWARD = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";

    public function up(): void
    {
        $scope = self::STEWARD . " OR access_level = 'public' OR ndi.rls_in_scope(gn_code, access_level)";
        DB::unprepared(<<<SQL
            -- ── Governance master (Proposal §6.2) ──
            CREATE TABLE ndi.governance_documents (
                id bigserial PRIMARY KEY,
                code varchar(60) NOT NULL UNIQUE CHECK (length(btrim(code)) > 0),
                title text NOT NULL CHECK (length(btrim(title)) > 0),
                doc_type varchar(12) NOT NULL CHECK (doc_type IN ('circular','guideline','act','gazette','policy','agreement','other')),
                issued_by text,
                issued_on date,
                effective_from date,
                effective_to date,
                amends_id bigint REFERENCES ndi.governance_documents(id),
                summary text,
                uri text CHECK (uri IS NULL OR uri ~* '^https?://'),
                status varchar(12) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','verified','superseded')),
                created_by_sub varchar(64), created_by_name text,
                verified_by_sub varchar(64), verified_by_name text, verified_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from),
                CHECK (amends_id IS NULL OR amends_id <> id),
                CHECK (status <> 'verified' OR verified_at IS NOT NULL)
            );
            CREATE TABLE ndi.governance_provisions (
                id bigserial PRIMARY KEY,
                document_id bigint NOT NULL REFERENCES ndi.governance_documents(id),
                provision_no varchar(40) NOT NULL CHECK (length(btrim(provision_no)) > 0),
                body text NOT NULL CHECK (length(btrim(body)) > 0),
                geo_level varchar(10) CHECK (geo_level IN ('national','province','district','ds','gn')),
                responsible text,
                status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','verified')),
                amended_by_id bigint REFERENCES ndi.governance_provisions(id),
                created_by_sub varchar(64) NOT NULL,
                verified_by_sub varchar(64), verified_by_name text, verified_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (document_id, provision_no),
                CHECK (amended_by_id IS NULL OR amended_by_id <> id),
                CHECK (status <> 'verified' OR verified_at IS NOT NULL)
            );
            INSERT INTO ndi.governance_documents (code, title, doc_type, issued_by, issued_on, summary) VALUES
             ('PS/DASA/Circular/7/2025', 'Circular relating to the Praja Shakthi programme', 'circular', 'Presidential Secretariat', NULL,
              'Coordination of national and divisional stakeholders, community participation and poverty-eradication programmes. Provisions, amendments and effective dates must be entered from the official copy.'),
             ('PS/DAD/PSS/01/25/G', 'Community Development Council Guidelines', 'guideline', 'Presidential Secretariat', '2025-09-10',
              'Establishment, composition, membership, functions, meetings and coordination of Community Development Councils. Provisions and positions must be checked against the latest official copy.');

            -- ── CDC roles and responsibilities (Proposal §6.3: role code, responsibility, term of office) ──
            CREATE TABLE ndi.cdc_roles (
                id bigserial PRIMARY KEY,
                code varchar(24) NOT NULL UNIQUE CHECK (code ~ '^[A-Z0-9_]+$'),
                name_en text NOT NULL CHECK (length(btrim(name_en)) > 0), name_si text, name_ta text,
                responsibility text NOT NULL CHECK (length(btrim(responsibility)) > 0),
                term_months smallint CHECK (term_months IS NULL OR term_months BETWEEN 1 AND 120),
                max_holders smallint CHECK (max_holders IS NULL OR max_holders > 0),
                source_document_id bigint REFERENCES ndi.governance_documents(id),
                source_provision text,
                status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','verified')),
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            -- person_ref is the person's number in the CDC's own register. A national identity number is refused: the
            -- system must not collect it (data minimisation, A4.5).
            ALTER TABLE ndi.cdc_members
                ADD COLUMN role_id bigint REFERENCES ndi.cdc_roles(id),
                ADD COLUMN person_ref varchar(40) CHECK (person_ref IS NULL OR person_ref !~* '^([0-9]{9}[vx]|[0-9]{12})$'),
                ADD COLUMN updated_at timestamptz NOT NULL DEFAULT now();
            CREATE UNIQUE INDEX cdc_members_person ON ndi.cdc_members (cdc_id, person_ref, role) WHERE person_ref IS NOT NULL AND ended_on IS NULL;

            -- ── Community organisations (A4.6 Community_Organization) ──
            CREATE TABLE ndi.community_organizations (
                id bigserial PRIMARY KEY,
                gn_code varchar(20) NOT NULL,
                org_type varchar(24) NOT NULL CHECK (org_type IN ('funeral_aid','farmer','water_user','women','youth','elders','producer','cooperative','savings_credit','village_development','disaster_response','volunteer','religious','disability','dispute_resolution','other')),
                name text NOT NULL CHECK (length(btrim(name)) > 0),
                description text,
                registration_no varchar(60), registered_with text,
                established_on date CHECK (established_on IS NULL OR established_on <= current_date),
                members_total integer CHECK (members_total IS NULL OR members_total >= 0),
                members_female integer CHECK (members_female IS NULL OR members_female >= 0),
                members_youth integer CHECK (members_youth IS NULL OR members_youth >= 0),
                activity_status varchar(16) NOT NULL DEFAULT 'unknown' CHECK (activity_status IN ('active','partly_active','inactive','unknown')),
                last_meeting_on date,
                services text,
                cdc_id bigint REFERENCES ndi.cdcs(id),
                linkage text,
                ceycode varchar(6),
                status varchar(24) NOT NULL DEFAULT 'unverified' CHECK (status IN ('unverified','community_verified','officially_verified','expert_verified','rejected')),
                access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential')),
                source_id bigint REFERENCES ndi.data_sources(id), source_note text,
                organization_id bigint REFERENCES ndi.organizations(id),
                collected_by_sub varchar(64) NOT NULL, collected_by_name text, collected_on date,
                verified_by_sub varchar(64), verified_by_name text, verified_at timestamptz,
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (members_female IS NULL OR members_total IS NULL OR members_female <= members_total),
                CHECK (members_youth IS NULL OR members_total IS NULL OR members_youth <= members_total)
            );
            CREATE INDEX community_organizations_gn ON ndi.community_organizations (gn_code) WHERE active;
            CREATE INDEX community_organizations_ceycode ON ndi.community_organizations (ceycode) WHERE active;
            CREATE UNIQUE INDEX community_organizations_dedupe ON ndi.community_organizations (gn_code, org_type, lower(btrim(name))) WHERE active;
            -- Who holds which role: names are shown only to people with restricted access for the GN, like CDC members.
            CREATE TABLE ndi.community_organization_roles (
                id bigserial PRIMARY KEY,
                community_organization_id bigint NOT NULL REFERENCES ndi.community_organizations(id),
                role text NOT NULL CHECK (length(btrim(role)) > 0),
                holder_name text NOT NULL CHECK (length(btrim(holder_name)) > 0),
                started_on date, ended_on date,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (ended_on IS NULL OR started_on IS NULL OR ended_on >= started_on)
            );
            CREATE INDEX community_organization_roles_org ON ndi.community_organization_roles (community_organization_id);
            ALTER TABLE ndi.community_organizations ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.community_organizations TO ndi_web USING ($scope) WITH CHECK ($scope);

            -- ── Project progress reports (Proposal §6.2) ──
            CREATE TABLE ndi.project_reports (
                id bigserial PRIMARY KEY,
                project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
                period_from date NOT NULL, period_to date NOT NULL,
                physical_progress_pct smallint NOT NULL CHECK (physical_progress_pct BETWEEN 0 AND 100),
                spent_to_date numeric(18,2) NOT NULL DEFAULT 0 CHECK (spent_to_date >= 0),
                achievements text NOT NULL CHECK (length(btrim(achievements)) > 0),
                issues text, next_steps text,
                status varchar(10) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','accepted','returned')),
                submitted_by_sub varchar(64) NOT NULL, submitted_by_name text,
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (period_to >= period_from),
                CHECK (status <> 'returned' OR length(btrim(coalesce(review_note, ''))) > 0)
            );
            CREATE UNIQUE INDEX project_reports_period ON ndi.project_reports (project_id, period_from, period_to) WHERE status <> 'returned';

            -- ── A plan issue keeps the resource-profile record it came from (A4.8) ──
            ALTER TABLE ndi.plan_issues
                ADD COLUMN source_kind varchar(16) CHECK (source_kind IN ('observation','asset','risk','organization','feedback','capital_gap')),
                ADD COLUMN source_id bigint,
                ADD CONSTRAINT plan_issues_source CHECK ((source_kind IS NULL) = (source_id IS NULL));
            CREATE UNIQUE INDEX plan_issues_source_once ON ndi.plan_issues (plan_id, source_kind, source_id) WHERE source_kind IS NOT NULL;

            ALTER TABLE ndi.risk_profiles ADD COLUMN location_verified boolean NOT NULL DEFAULT false;
            ALTER TABLE ndi.community_feedback DROP CONSTRAINT community_feedback_target_type_check;
            ALTER TABLE ndi.community_feedback ADD CONSTRAINT community_feedback_target_type_check
                CHECK (target_type IN ('observation','item_fact','asset','risk','organization','profile','plan','project'));

            -- ── SDG observations: a value for each period, not only the latest (Proposal §10 sdg_observations) ──
            CREATE TABLE ndi.sdg_observations (
                id bigserial PRIMARY KEY,
                monitoring_id bigint NOT NULL REFERENCES ndi.sdg_monitoring(id) ON DELETE CASCADE,
                period varchar(7) NOT NULL CHECK (period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
                value numeric NOT NULL,
                source text NOT NULL CHECK (length(btrim(source)) > 0),
                recorded_by_sub varchar(64) NOT NULL, recorded_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (monitoring_id, period)
            );
            INSERT INTO ndi.sdg_observations (monitoring_id, period, value, source, recorded_by_sub)
                SELECT id, current_period, current_value, current_source, created_by_sub FROM ndi.sdg_monitoring
                WHERE current_value IS NOT NULL AND current_period IS NOT NULL AND current_source IS NOT NULL;

            -- ── Evidence: file metadata here, what it supports in evidence_links ──
            ALTER TABLE ndi.evidence
                ADD COLUMN gn_code varchar(20),
                ADD COLUMN title text,
                ADD COLUMN evidence_type varchar(12) NOT NULL DEFAULT 'document' CHECK (evidence_type IN ('photo','document','survey_form','certificate','minutes','map','dataset','other')),
                ADD COLUMN source_id bigint REFERENCES ndi.data_sources(id),
                ADD COLUMN document_date date,
                ADD COLUMN uploaded_by_name text,
                ADD COLUMN verified_by_sub varchar(64), ADD COLUMN verified_by_name text, ADD COLUMN verified_at timestamptz;
            UPDATE ndi.evidence e SET gn_code = coalesce(
                (SELECT o.gn_code FROM ndi.observations o WHERE o.id = e.observation_id), (SELECT f.gn_code FROM ndi.item_facts f WHERE f.id = e.item_fact_id));
            CREATE TABLE ndi.evidence_links (
                id bigserial PRIMARY KEY,
                evidence_id bigint NOT NULL REFERENCES ndi.evidence(id),
                observation_id bigint REFERENCES ndi.observations(id),
                item_fact_id bigint REFERENCES ndi.item_facts(id),
                asset_id bigint REFERENCES ndi.resource_assets(id),
                risk_id bigint REFERENCES ndi.risk_profiles(id),
                community_organization_id bigint REFERENCES ndi.community_organizations(id),
                project_id bigint REFERENCES ndi.projects(id) ON DELETE CASCADE,
                project_report_id bigint REFERENCES ndi.project_reports(id) ON DELETE CASCADE,
                social_audit_id bigint REFERENCES ndi.social_audits(id) ON DELETE CASCADE,
                governance_document_id bigint REFERENCES ndi.governance_documents(id),
                relation_type varchar(12) NOT NULL DEFAULT 'supports' CHECK (relation_type IN ('supports','contradicts','context')),
                linked_by_sub varchar(64) NOT NULL, linked_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT evidence_links_one_owner CHECK (num_nonnulls(observation_id, item_fact_id, asset_id, risk_id, community_organization_id, project_id, project_report_id, social_audit_id, governance_document_id) = 1)
            );
            INSERT INTO ndi.evidence_links (evidence_id, observation_id, item_fact_id, linked_by_sub, created_at)
                SELECT id, observation_id, item_fact_id, uploaded_by_sub, created_at FROM ndi.evidence;
            CREATE INDEX evidence_links_evidence ON ndi.evidence_links (evidence_id);
            CREATE UNIQUE INDEX evidence_links_observation ON ndi.evidence_links (observation_id, evidence_id) WHERE observation_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_item_fact ON ndi.evidence_links (item_fact_id, evidence_id) WHERE item_fact_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_asset ON ndi.evidence_links (asset_id, evidence_id) WHERE asset_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_risk ON ndi.evidence_links (risk_id, evidence_id) WHERE risk_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_organization ON ndi.evidence_links (community_organization_id, evidence_id) WHERE community_organization_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_project ON ndi.evidence_links (project_id, evidence_id) WHERE project_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_report ON ndi.evidence_links (project_report_id, evidence_id) WHERE project_report_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_audit ON ndi.evidence_links (social_audit_id, evidence_id) WHERE social_audit_id IS NOT NULL;
            CREATE UNIQUE INDEX evidence_links_governance ON ndi.evidence_links (governance_document_id, evidence_id) WHERE governance_document_id IS NOT NULL;

            DROP POLICY ndi_scope ON ndi.evidence;
            ALTER TABLE ndi.evidence DROP CONSTRAINT evidence_one_owner, DROP COLUMN observation_id, DROP COLUMN item_fact_id;
            CREATE INDEX evidence_gn ON ndi.evidence (gn_code);
            CREATE INDEX evidence_sha256 ON ndi.evidence (sha256);
            -- gn_code is NULL for evidence that belongs to no single GN (a national circular): then only a national grant sees non-public files.
            CREATE POLICY ndi_scope ON ndi.evidence TO ndi_web USING ($scope) WITH CHECK ($scope);
            ALTER TABLE ndi.evidence_links ENABLE ROW LEVEL SECURITY;
            -- Everyone may know that a file exists, or a value with a scan would look unsupported; the file itself stays scoped.
            CREATE POLICY ndi_read ON ndi.evidence_links FOR SELECT TO ndi_web USING (true);
            CREATE POLICY ndi_scope ON ndi.evidence_links TO ndi_web
                USING (EXISTS (SELECT 1 FROM ndi.evidence e WHERE e.id = evidence_id)) WITH CHECK (EXISTS (SELECT 1 FROM ndi.evidence e WHERE e.id = evidence_id));

            -- ── Verification history for register records too ──
            ALTER TABLE ndi.verification_log
                ADD COLUMN asset_id bigint REFERENCES ndi.resource_assets(id),
                ADD COLUMN risk_id bigint REFERENCES ndi.risk_profiles(id),
                ADD COLUMN community_organization_id bigint REFERENCES ndi.community_organizations(id),
                DROP CONSTRAINT verification_log_one_owner,
                ADD CONSTRAINT verification_log_one_owner CHECK (num_nonnulls(observation_id, item_fact_id, asset_id, risk_id, community_organization_id) = 1);
            CREATE INDEX verification_log_asset ON ndi.verification_log (asset_id) WHERE asset_id IS NOT NULL;
            CREATE INDEX verification_log_risk ON ndi.verification_log (risk_id) WHERE risk_id IS NOT NULL;
            CREATE INDEX verification_log_organization ON ndi.verification_log (community_organization_id) WHERE community_organization_id IS NOT NULL;

            -- ── Other GN divisions a record covers (Architecture observation_geo); it is still counted once, at its own GN ──
            CREATE TABLE ndi.coverage_areas (
                id bigserial PRIMARY KEY,
                observation_id bigint REFERENCES ndi.observations(id),
                asset_id bigint REFERENCES ndi.resource_assets(id),
                community_organization_id bigint REFERENCES ndi.community_organizations(id),
                gn_code varchar(20) NOT NULL,
                note text,
                created_by_sub varchar(64) NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (num_nonnulls(observation_id, asset_id, community_organization_id) = 1)
            );
            CREATE INDEX coverage_areas_gn ON ndi.coverage_areas (gn_code);
            CREATE UNIQUE INDEX coverage_areas_observation ON ndi.coverage_areas (observation_id, gn_code) WHERE observation_id IS NOT NULL;
            CREATE UNIQUE INDEX coverage_areas_asset ON ndi.coverage_areas (asset_id, gn_code) WHERE asset_id IS NOT NULL;
            CREATE UNIQUE INDEX coverage_areas_organization ON ndi.coverage_areas (community_organization_id, gn_code) WHERE community_organization_id IS NOT NULL;
            ALTER TABLE ndi.coverage_areas ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.coverage_areas TO ndi_web
                USING (EXISTS (SELECT 1 FROM ndi.resource_assets a WHERE a.id = asset_id) OR EXISTS (SELECT 1 FROM ndi.observations o WHERE o.id = observation_id) OR EXISTS (SELECT 1 FROM ndi.community_organizations c WHERE c.id = community_organization_id))
                WITH CHECK (EXISTS (SELECT 1 FROM ndi.resource_assets a WHERE a.id = asset_id) OR EXISTS (SELECT 1 FROM ndi.observations o WHERE o.id = observation_id) OR EXISTS (SELECT 1 FROM ndi.community_organizations c WHERE c.id = community_organization_id));
            SQL);
    }

    /** Puts back one owner per file. A file that now supports several records keeps its first link only. */
    public function down(): void
    {
        $coalesce = 'coalesce((SELECT o.gn_code FROM ndi.observations o WHERE o.id = observation_id), (SELECT f.gn_code FROM ndi.item_facts f WHERE f.id = item_fact_id))';
        $scope = self::STEWARD . " OR access_level = 'public' OR ndi.rls_in_scope($coalesce, access_level)";
        DB::unprepared(<<<SQL
            DROP TABLE ndi.coverage_areas;
            ALTER TABLE ndi.verification_log DISABLE TRIGGER verification_log_append_only;
            DELETE FROM ndi.verification_log WHERE num_nonnulls(observation_id, item_fact_id) = 0;
            ALTER TABLE ndi.verification_log ENABLE TRIGGER verification_log_append_only;
            ALTER TABLE ndi.verification_log DROP CONSTRAINT verification_log_one_owner, DROP COLUMN asset_id, DROP COLUMN risk_id, DROP COLUMN community_organization_id;
            ALTER TABLE ndi.verification_log ADD CONSTRAINT verification_log_one_owner CHECK (num_nonnulls(observation_id, item_fact_id) = 1);

            DROP POLICY ndi_scope ON ndi.evidence;
            ALTER TABLE ndi.evidence ADD COLUMN observation_id bigint REFERENCES ndi.observations(id), ADD COLUMN item_fact_id bigint REFERENCES ndi.item_facts(id);
            UPDATE ndi.evidence e SET observation_id = l.observation_id, item_fact_id = l.item_fact_id
                FROM (SELECT DISTINCT ON (evidence_id) evidence_id, observation_id, item_fact_id FROM ndi.evidence_links WHERE num_nonnulls(observation_id, item_fact_id) = 1 ORDER BY evidence_id, id) l WHERE l.evidence_id = e.id;
            DROP TABLE ndi.evidence_links;
            DELETE FROM ndi.evidence WHERE num_nonnulls(observation_id, item_fact_id) = 0;
            ALTER TABLE ndi.evidence ADD CONSTRAINT evidence_one_owner CHECK (num_nonnulls(observation_id, item_fact_id) = 1);
            CREATE INDEX evidence_obs ON ndi.evidence (observation_id);
            CREATE INDEX evidence_item_fact ON ndi.evidence (item_fact_id) WHERE item_fact_id IS NOT NULL;
            ALTER TABLE ndi.evidence DROP COLUMN gn_code, DROP COLUMN title, DROP COLUMN evidence_type, DROP COLUMN source_id, DROP COLUMN document_date, DROP COLUMN uploaded_by_name,
                DROP COLUMN verified_by_sub, DROP COLUMN verified_by_name, DROP COLUMN verified_at;
            DROP INDEX ndi.evidence_sha256;
            CREATE POLICY ndi_scope ON ndi.evidence TO ndi_web USING ($scope) WITH CHECK ($scope);

            DROP TABLE ndi.sdg_observations;
            DELETE FROM ndi.community_feedback WHERE target_type IN ('item_fact','organization');
            ALTER TABLE ndi.community_feedback DROP CONSTRAINT community_feedback_target_type_check;
            ALTER TABLE ndi.community_feedback ADD CONSTRAINT community_feedback_target_type_check CHECK (target_type IN ('observation','asset','risk','profile','plan','project'));
            ALTER TABLE ndi.risk_profiles DROP COLUMN location_verified;
            DROP INDEX ndi.plan_issues_source_once;
            ALTER TABLE ndi.plan_issues DROP CONSTRAINT plan_issues_source, DROP COLUMN source_kind, DROP COLUMN source_id;
            DROP TABLE ndi.project_reports;
            DROP TABLE ndi.community_organization_roles;
            DROP TABLE ndi.community_organizations;
            DROP INDEX ndi.cdc_members_person;
            ALTER TABLE ndi.cdc_members DROP COLUMN role_id, DROP COLUMN person_ref, DROP COLUMN updated_at;
            DROP TABLE ndi.cdc_roles;
            DROP TABLE ndi.governance_provisions;
            DROP TABLE ndi.governance_documents;
            SQL);
    }
};
