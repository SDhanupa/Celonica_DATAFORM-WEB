<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * NDI extension, part 2: the rest of the CEYSTEM proposal on top of 2026_12_14_000001.
 *
 * Adds source lineage, the questionnaire data dictionary and drafts, village profiles (with the LIFe code),
 * the resource register and risk profile (Appendix 4), community validation, VDP plans (§6.1), project
 * finance/activities/audits, CDC subcommittees/decisions/proposals (§6.3), coordination bodies (§6.2),
 * SDG monitoring (§6.4, §9), government data requests, analytic quality flags (§16) and simplified GN
 * shapes for the map. Additive only: no existing CEYSTEM table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- ── Source lineage (Architecture §5 integration_source, Proposal App.2 Data_Source_ID) ──
CREATE TABLE ndi.data_sources (
    id bigserial PRIMARY KEY,
    code varchar(40) NOT NULL UNIQUE CHECK (code ~ '^[A-Z0-9_.-]+$'),
    name text NOT NULL,
    source_type varchar(24) NOT NULL CHECK (source_type IN ('census','survey','administrative','document','partner_system','community','field_collection','other')),
    owner text, uri text, licence text,
    source_version varchar(40),
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO ndi.data_sources (code, name, source_type, owner, source_version) VALUES
 ('CENSUS-2024', 'Census of Population and Housing (GN-level tables in CEYSTEM)', 'census', 'Department of Census and Statistics', '2024'),
 ('CEYSTEM-FIELD', 'CEYSTEM village resource profile field collection', 'field_collection', 'CEYSTEM', NULL),
 ('CEYSTEM-ADMIN', 'CEYSTEM Administration master classification', 'administrative', 'CEYSTEM', NULL);

ALTER TABLE ndi.observations ADD COLUMN source_id bigint REFERENCES ndi.data_sources(id);
UPDATE ndi.observations SET source_id = (SELECT id FROM ndi.data_sources WHERE code = 'CENSUS-' || period) WHERE method = 'census' OR source_table = 'p_gns';

-- Draft answers belong to an unsubmitted questionnaire: never aggregated, never verified.
ALTER TABLE ndi.observations DROP CONSTRAINT observations_status_check;
ALTER TABLE ndi.observations ADD CONSTRAINT observations_status_check CHECK (status IN ('draft','unverified','community_verified','officially_verified','expert_verified','rejected'));
CREATE INDEX observations_drafts ON ndi.observations (gn_code, period) WHERE is_current AND status = 'draft';

-- ── Questionnaire data dictionary (Appendix 4.5) and versioned aggregation rule (Architecture §5) ──
ALTER TABLE ndi.indicators
  ADD COLUMN question_en text, ADD COLUMN question_si text, ADD COLUMN question_ta text,
  ADD COLUMN required boolean NOT NULL DEFAULT false,
  ADD COLUMN options jsonb CHECK (options IS NULL OR jsonb_typeof(options) = 'array'),
  ADD COLUMN show_if jsonb CHECK (show_if IS NULL OR (jsonb_typeof(show_if) = 'object' AND show_if ? 'indicator_code')),
  ADD COLUMN sort_order integer NOT NULL DEFAULT 0,
  ADD COLUMN calculation_method text,
  ADD COLUMN denominator_note text,
  ADD COLUMN disaggregation text,
  ADD COLUMN data_owner text,
  ADD COLUMN verifying_authority text,
  ADD COLUMN rule_version integer NOT NULL DEFAULT 1;
ALTER TABLE ndi.indicator_results ADD COLUMN rule_version integer NOT NULL DEFAULT 1;

-- ── Village profile: one per GN and period (Appendix A4.6 Village_Profile) ──
CREATE TABLE ndi.village_profiles (
    id bigserial PRIMARY KEY,
    gn_code varchar(20) NOT NULL,
    period varchar(7) NOT NULL CHECK (period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
    -- LIFe code meaning is unconfirmed (A4.9): stored as given, never generated.
    life_code varchar(40),
    status varchar(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','submitted','community_validated','verified','needs_correction')),
    organization_id bigint REFERENCES ndi.organizations(id),
    created_by_sub varchar(64) NOT NULL,
    submitted_by_sub varchar(64), submitted_by_name text, submitted_at timestamptz,
    reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz,
    review_note text,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (gn_code, period),
    CHECK (status <> 'needs_correction' OR length(trim(coalesce(review_note, ''))) > 0)
);

-- ── Resource register (A4.6 Resource_Asset; Architecture resource_asset + attributes) ──
CREATE TABLE ndi.resource_assets (
    id bigserial PRIMARY KEY,
    gn_code varchar(20) NOT NULL,
    ceycode varchar(6),
    section varchar(24) NOT NULL CHECK (section IN ('natural','physical','human','financial','social','institutional','cultural','food_security','risk')),
    asset_type varchar(40) NOT NULL,
    name text NOT NULL CHECK (length(trim(name)) > 0),
    description text,
    quantity numeric CHECK (quantity IS NULL OR quantity >= 0),
    unit varchar(40),
    condition varchar(12) NOT NULL DEFAULT 'unknown' CHECK (condition IN ('good','fair','poor','unusable','unknown')),
    ownership varchar(16) NOT NULL DEFAULT 'unknown' CHECK (ownership IN ('public','community','private','religious','state_enterprise','cooperative','unknown')),
    capacity text,
    operating_status varchar(20) NOT NULL DEFAULT 'unknown' CHECK (operating_status IN ('operational','partly_operational','not_operational','under_construction','unused','unknown')),
    latitude numeric(9,6) CHECK (latitude IS NULL OR latitude BETWEEN 5.8 AND 10.0),
    longitude numeric(9,6) CHECK (longitude IS NULL OR longitude BETWEEN 79.4 AND 82.0),
    location_name text,
    location_verified boolean NOT NULL DEFAULT false,
    status varchar(24) NOT NULL DEFAULT 'unverified' CHECK (status IN ('unverified','community_verified','officially_verified','expert_verified','rejected')),
    access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential')),
    source_id bigint REFERENCES ndi.data_sources(id),
    source_note text,
    organization_id bigint REFERENCES ndi.organizations(id),
    collected_by_sub varchar(64) NOT NULL, collected_by_name text, collected_on date,
    verified_by_sub varchar(64), verified_by_name text, verified_at timestamptz,
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((latitude IS NULL) = (longitude IS NULL))
);
CREATE INDEX resource_assets_gn ON ndi.resource_assets (gn_code) WHERE active;
CREATE INDEX resource_assets_ceycode ON ndi.resource_assets (ceycode) WHERE active;
-- The same named asset is registered once per GN (deduplication, Proposal §19).
CREATE UNIQUE INDEX resource_assets_dedupe ON ndi.resource_assets (gn_code, asset_type, lower(trim(name))) WHERE active;
CREATE TABLE ndi.resource_asset_attributes (
    asset_id bigint NOT NULL REFERENCES ndi.resource_assets(id) ON DELETE CASCADE,
    code varchar(40) NOT NULL CHECK (code ~ '^[a-z0-9_]+$'),
    value text NOT NULL,
    unit varchar(40),
    PRIMARY KEY (asset_id, code)
);

-- ── Risk profile (A4.2 §9, A4.6 Risk_Profile) ──
CREATE TABLE ndi.risk_profiles (
    id bigserial PRIMARY KEY,
    gn_code varchar(20) NOT NULL,
    period varchar(7) NOT NULL CHECK (period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
    hazard_type varchar(32) NOT NULL CHECK (hazard_type IN ('drought','flood','landslide','cyclone','coastal_erosion','human_elephant_conflict','other_wildlife_conflict','price_fluctuation','input_shortage','disease_outbreak','fire','other')),
    hazard_detail text,
    micro_location text,
    latitude numeric(9,6) CHECK (latitude IS NULL OR latitude BETWEEN 5.8 AND 10.0),
    longitude numeric(9,6) CHECK (longitude IS NULL OR longitude BETWEEN 79.4 AND 82.0),
    exposed_sectors text[] NOT NULL DEFAULT '{}',
    severity varchar(10) NOT NULL CHECK (severity IN ('low','medium','high','critical')),
    likelihood varchar(16) NOT NULL CHECK (likelihood IN ('rare','possible','likely','almost_certain')),
    households_exposed integer CHECK (households_exposed IS NULL OR households_exposed >= 0),
    mitigation_infrastructure text,
    response_capacity text,
    action_status varchar(12) NOT NULL DEFAULT 'none' CHECK (action_status IN ('none','planned','in_progress','in_place')),
    ceycode varchar(6),
    status varchar(24) NOT NULL DEFAULT 'unverified' CHECK (status IN ('unverified','community_verified','officially_verified','expert_verified','rejected')),
    access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential')),
    source_id bigint REFERENCES ndi.data_sources(id),
    organization_id bigint REFERENCES ndi.organizations(id),
    collected_by_sub varchar(64) NOT NULL, collected_by_name text,
    verified_by_sub varchar(64), verified_by_name text, verified_at timestamptz,
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((latitude IS NULL) = (longitude IS NULL))
);
CREATE INDEX risk_profiles_gn ON ndi.risk_profiles (gn_code) WHERE active;

-- ── Community validation (UI/UX §9: comment, confirm, dispute, propose correction) ──
CREATE TABLE ndi.community_feedback (
    id bigserial PRIMARY KEY,
    target_type varchar(12) NOT NULL CHECK (target_type IN ('observation','asset','risk','profile','plan','project')),
    target_id bigint NOT NULL,
    gn_code varchar(20) NOT NULL,
    kind varchar(12) NOT NULL CHECK (kind IN ('comment','confirm','dispute','correction')),
    body text NOT NULL CHECK (length(trim(body)) >= 3),
    proposed_value text,
    participant_role varchar(16) NOT NULL CHECK (participant_role IN ('resident','cdc_member','gn_officer','officer','other')),
    author_sub varchar(64) NOT NULL, author_name text,
    status varchar(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','accepted','rejected','resolved')),
    resolution_note text, resolved_by_sub varchar(64), resolved_by_name text, resolved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (kind <> 'correction' OR proposed_value IS NOT NULL),
    CHECK (status = 'open' OR length(trim(coalesce(resolution_note, ''))) > 0)
);
CREATE INDEX community_feedback_target ON ndi.community_feedback (target_type, target_id);
CREATE INDEX community_feedback_gn ON ndi.community_feedback (gn_code, status);

-- ── Village Development Plan 2027–2031 (Proposal §6.1, §8; VDP Section 12 matrix) ──
CREATE TABLE ndi.development_plans (
    id bigserial PRIMARY KEY,
    gn_code varchar(20) NOT NULL,
    cdc_id bigint REFERENCES ndi.cdcs(id),
    period_start smallint NOT NULL DEFAULT 2027 CHECK (period_start BETWEEN 2000 AND 2100),
    period_end smallint NOT NULL DEFAULT 2031,
    title text NOT NULL,
    vision text,
    baseline_summary text,
    context_history text,
    participation_process text,
    resource_mobilisation text,
    implementation_arrangements text,
    mel_framework text,
    status varchar(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','community_validated','submitted','approved','active','closed')),
    access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential')),
    organization_id bigint REFERENCES ndi.organizations(id),
    created_by_sub varchar(64) NOT NULL,
    approved_by_sub varchar(64), approved_by_name text, approved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (gn_code, period_start),
    CHECK (period_end >= period_start)
);
CREATE TABLE ndi.plan_capital_assessments (
    plan_id bigint NOT NULL REFERENCES ndi.development_plans(id) ON DELETE CASCADE,
    capital_id smallint NOT NULL REFERENCES ndi.capitals(id),
    score smallint CHECK (score IS NULL OR score BETWEEN 1 AND 5),
    strengths text, gaps text, needs text, evidence text,
    assessed_on date,
    PRIMARY KEY (plan_id, capital_id)
);
CREATE TABLE ndi.plan_issues (
    id bigserial PRIMARY KEY,
    plan_id bigint NOT NULL REFERENCES ndi.development_plans(id) ON DELETE CASCADE,
    kind varchar(12) NOT NULL CHECK (kind IN ('problem','opportunity')),
    title text NOT NULL,
    description text,
    capital_id smallint REFERENCES ndi.capitals(id),
    ceycode varchar(6),
    priority smallint NOT NULL CHECK (priority BETWEEN 1 AND 99),
    evidence text
);
CREATE TABLE ndi.plan_objectives (
    id bigserial PRIMARY KEY,
    plan_id bigint NOT NULL REFERENCES ndi.development_plans(id) ON DELETE CASCADE,
    pillar_id smallint NOT NULL REFERENCES ndi.pillars(id),
    issue_id bigint REFERENCES ndi.plan_issues(id) ON DELETE SET NULL,
    baseline text,
    strategic_objective text NOT NULL,
    expected_outcome text,
    indicator_id bigint REFERENCES ndi.indicators(id),
    target_value numeric,
    target_year smallint CHECK (target_year IS NULL OR target_year BETWEEN 2000 AND 2100),
    responsible_organization_id bigint REFERENCES ndi.organizations(id),
    responsible_text text
);
CREATE TABLE ndi.plan_objective_capitals (
    objective_id bigint NOT NULL REFERENCES ndi.plan_objectives(id) ON DELETE CASCADE,
    capital_id smallint NOT NULL REFERENCES ndi.capitals(id),
    PRIMARY KEY (objective_id, capital_id)
);

-- ── Projects: plan link, factors, activities, funding, expenditure, five-year budget, social audits ──
ALTER TABLE ndi.projects
  ADD COLUMN plan_id bigint REFERENCES ndi.development_plans(id) ON DELETE SET NULL,
  ADD COLUMN objective_id bigint REFERENCES ndi.plan_objectives(id) ON DELETE SET NULL,
  ADD COLUMN beneficiaries integer CHECK (beneficiaries IS NULL OR beneficiaries >= 0),
  ADD COLUMN beneficiary_note text,
  ADD COLUMN access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential'));
CREATE TABLE ndi.project_factors (
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    ceycode varchar(6) NOT NULL,
    PRIMARY KEY (project_id, ceycode)
);
CREATE INDEX project_factors_ceycode ON ndi.project_factors (ceycode);
CREATE TABLE ndi.project_activities (
    id bigserial PRIMARY KEY,
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    title text NOT NULL,
    responsible text,
    start_date date, end_date date,
    status varchar(12) NOT NULL DEFAULT 'planned' CHECK (status IN ('planned','in_progress','completed','delayed','cancelled')),
    progress_pct smallint NOT NULL DEFAULT 0 CHECK (progress_pct BETWEEN 0 AND 100),
    completed_on date,
    sort_order integer NOT NULL DEFAULT 0,
    CHECK (end_date IS NULL OR start_date IS NULL OR end_date >= start_date),
    CHECK ((status = 'completed') = (completed_on IS NOT NULL))
);
CREATE TABLE ndi.project_budget_years (
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    year smallint NOT NULL CHECK (year BETWEEN 2000 AND 2100),
    amount numeric(18,2) NOT NULL CHECK (amount >= 0),
    PRIMARY KEY (project_id, year)
);
CREATE TABLE ndi.project_funding (
    id bigserial PRIMARY KEY,
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    source_type varchar(20) NOT NULL CHECK (source_type IN ('central_government','provincial_council','local_authority','community','donor','private','ngo','other')),
    funder text NOT NULL,
    contribution_type varchar(10) NOT NULL DEFAULT 'cash' CHECK (contribution_type IN ('cash','in_kind','labour')),
    amount numeric(18,2) NOT NULL CHECK (amount >= 0),
    status varchar(10) NOT NULL DEFAULT 'pledged' CHECK (status IN ('pledged','committed','received')),
    received_on date,
    CHECK ((status = 'received') = (received_on IS NOT NULL))
);
CREATE TABLE ndi.project_expenditures (
    id bigserial PRIMARY KEY,
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    activity_id bigint REFERENCES ndi.project_activities(id) ON DELETE SET NULL,
    spent_on date NOT NULL,
    amount numeric(18,2) NOT NULL CHECK (amount > 0),
    description text NOT NULL,
    reference varchar(80),
    recorded_by_sub varchar(64) NOT NULL, recorded_by_name text,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX project_expenditures_project ON ndi.project_expenditures (project_id);
CREATE TABLE ndi.social_audits (
    id bigserial PRIMARY KEY,
    project_id bigint REFERENCES ndi.projects(id) ON DELETE CASCADE,
    cdc_id bigint REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
    audit_date date NOT NULL,
    participants integer CHECK (participants IS NULL OR participants >= 0),
    findings text NOT NULL,
    recommendations text,
    rating varchar(20) NOT NULL CHECK (rating IN ('satisfactory','needs_improvement','unsatisfactory')),
    follow_up_status varchar(8) NOT NULL DEFAULT 'open' CHECK (follow_up_status IN ('open','closed')),
    evidence_note text,
    recorded_by_sub varchar(64) NOT NULL, recorded_by_name text,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (project_id IS NOT NULL OR cdc_id IS NOT NULL)
);

-- ── CDC: subcommittees, decisions, proposals (Proposal §6.3) ──
CREATE TABLE ndi.cdc_subcommittees (
    id bigserial PRIMARY KEY,
    cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
    name text NOT NULL,
    scope text,
    reporting text,
    -- Names come from scanned guidelines: proposed until checked against the official copy.
    status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','verified')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (cdc_id, name)
);
CREATE TABLE ndi.cdc_subcommittee_members (
    subcommittee_id bigint NOT NULL REFERENCES ndi.cdc_subcommittees(id) ON DELETE CASCADE,
    member_id bigint NOT NULL REFERENCES ndi.cdc_members(id) ON DELETE CASCADE,
    PRIMARY KEY (subcommittee_id, member_id)
);
CREATE TABLE ndi.cdc_decisions (
    id bigserial PRIMARY KEY,
    meeting_id bigint NOT NULL REFERENCES ndi.cdc_meetings(id) ON DELETE CASCADE,
    decision text NOT NULL,
    responsible text,
    due_date date,
    status varchar(12) NOT NULL DEFAULT 'open' CHECK (status IN ('open','in_progress','done','dropped')),
    completed_on date
);
CREATE TABLE ndi.cdc_proposals (
    id bigserial PRIMARY KEY,
    cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
    title text NOT NULL,
    description text,
    submitted_on date NOT NULL DEFAULT current_date,
    status varchar(10) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','approved','rejected','converted')),
    project_id bigint REFERENCES ndi.projects(id) ON DELETE SET NULL,
    decision_note text,
    CHECK (status <> 'converted' OR project_id IS NOT NULL),
    CHECK (status <> 'rejected' OR length(trim(coalesce(decision_note, ''))) > 0)
);

-- ── Governance & coordination layer (Praja Shakthi circular, Proposal §6.2) ──
CREATE TABLE ndi.coordination_bodies (
    id bigserial PRIMARY KEY,
    name text NOT NULL,
    body_type varchar(16) NOT NULL CHECK (body_type IN ('committee','coordination_unit','task_force','council','secretariat','other')),
    geo_level varchar(10) NOT NULL CHECK (geo_level IN ('national','province','district','ds','gn')),
    geo_code varchar(20) NOT NULL,
    organization_id bigint REFERENCES ndi.organizations(id),
    mandate text,
    reports_to_id bigint REFERENCES ndi.coordination_bodies(id),
    source_reference text,
    status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','verified','inactive')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((geo_level = 'national') = (geo_code = 'LK')),
    CHECK (reports_to_id IS NULL OR reports_to_id <> id)
);

-- ── SDG outcome monitoring (Proposal §6.4, §9) ──
ALTER TABLE ndi.sdg_indicators
  ADD COLUMN direction varchar(14) NOT NULL DEFAULT 'higher_better' CHECK (direction IN ('higher_better','lower_better','maintain')),
  ADD COLUMN calculation_method text,
  ADD COLUMN disaggregation text,
  ADD COLUMN tier varchar(8);
CREATE TABLE ndi.sdg_monitoring (
    id bigserial PRIMARY KEY,
    sdg_indicator_id bigint NOT NULL REFERENCES ndi.sdg_indicators(id) ON DELETE CASCADE,
    geo_level varchar(10) NOT NULL CHECK (geo_level IN ('national','province','district','ds','gn')),
    geo_code varchar(20) NOT NULL,
    -- When set, the current value is read from this NDI indicator's calculated result for the area.
    indicator_id bigint REFERENCES ndi.indicators(id),
    baseline_value numeric NOT NULL,
    baseline_year smallint NOT NULL CHECK (baseline_year BETWEEN 1990 AND 2100),
    baseline_source text NOT NULL CHECK (length(trim(baseline_source)) > 0),
    target_value numeric NOT NULL,
    target_year smallint NOT NULL CHECK (target_year BETWEEN 1990 AND 2100),
    current_value numeric,
    current_period varchar(7) CHECK (current_period IS NULL OR current_period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
    current_source text,
    responsible_organization_id bigint REFERENCES ndi.organizations(id),
    responsible_agency text,
    limitations text,
    created_by_sub varchar(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (sdg_indicator_id, geo_level, geo_code),
    CHECK (target_year >= baseline_year),
    CHECK ((geo_level = 'national') = (geo_code = 'LK')),
    CHECK (current_value IS NULL OR current_source IS NOT NULL)
);

-- ── Government portal: data requests, referrals and correction requests (UI/UX §8) ──
CREATE TABLE ndi.data_requests (
    id bigserial PRIMARY KEY,
    kind varchar(12) NOT NULL CHECK (kind IN ('data','referral','correction')),
    from_organization_id bigint NOT NULL REFERENCES ndi.organizations(id),
    to_organization_id bigint REFERENCES ndi.organizations(id),
    geo_level varchar(10) NOT NULL CHECK (geo_level IN ('national','province','district','ds','gn')),
    geo_code varchar(20) NOT NULL,
    subject_ceycode varchar(6),
    indicator_id bigint REFERENCES ndi.indicators(id),
    title text NOT NULL CHECK (length(trim(title)) >= 5),
    description text NOT NULL,
    due_date date,
    status varchar(12) NOT NULL DEFAULT 'open' CHECK (status IN ('open','accepted','in_progress','fulfilled','declined','withdrawn')),
    response text,
    requested_by_sub varchar(64) NOT NULL, requested_by_name text,
    responded_by_sub varchar(64), responded_by_name text, responded_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK (to_organization_id IS NULL OR to_organization_id <> from_organization_id),
    CHECK (status NOT IN ('fulfilled','declined') OR length(trim(coalesce(response, ''))) > 0)
);
CREATE INDEX data_requests_to ON ndi.data_requests (to_organization_id, status);
CREATE INDEX data_requests_from ON ndi.data_requests (from_organization_id, status);

-- ── Analytic quality flags: proposed by rules with a confidence score, decided by people (§16) ──
CREATE TABLE ndi.quality_flags (
    id bigserial PRIMARY KEY,
    observation_id bigint NOT NULL REFERENCES ndi.observations(id),
    flag_type varchar(20) NOT NULL CHECK (flag_type IN ('outlier','sudden_change','stale','inconsistent','duplicate_pattern')),
    confidence numeric(4,3) NOT NULL CHECK (confidence BETWEEN 0 AND 1),
    detail jsonb NOT NULL,
    status varchar(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open','confirmed','dismissed')),
    reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (status = 'open' OR length(trim(coalesce(review_note, ''))) > 0)
);
CREATE UNIQUE INDEX quality_flags_one_open ON ndi.quality_flags (observation_id, flag_type) WHERE status = 'open';
CREATE INDEX quality_flags_status ON ndi.quality_flags (status);

-- ── Simplified GN shapes for the map, built from public.gn_divisions (ndi:build-shapes) ──
CREATE TABLE ndi.gn_shapes (
    gn_code varchar(20) PRIMARY KEY,
    geom_coarse jsonb NOT NULL,
    geom_detail jsonb NOT NULL,
    centroid_lat numeric(9,6) NOT NULL,
    centroid_lng numeric(9,6) NOT NULL,
    min_lat numeric(9,6) NOT NULL, max_lat numeric(9,6) NOT NULL,
    min_lng numeric(9,6) NOT NULL, max_lng numeric(9,6) NOT NULL,
    built_at timestamptz NOT NULL DEFAULT now()
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS ndi.gn_shapes, ndi.quality_flags, ndi.data_requests, ndi.sdg_monitoring, ndi.coordination_bodies,
  ndi.cdc_proposals, ndi.cdc_decisions, ndi.cdc_subcommittee_members, ndi.cdc_subcommittees, ndi.social_audits,
  ndi.project_expenditures, ndi.project_funding, ndi.project_budget_years, ndi.project_activities, ndi.project_factors,
  ndi.plan_objective_capitals, ndi.plan_objectives, ndi.plan_issues, ndi.plan_capital_assessments,
  ndi.community_feedback, ndi.risk_profiles, ndi.resource_asset_attributes, ndi.resource_assets, ndi.village_profiles CASCADE;
ALTER TABLE ndi.sdg_indicators DROP COLUMN IF EXISTS direction, DROP COLUMN IF EXISTS calculation_method, DROP COLUMN IF EXISTS disaggregation, DROP COLUMN IF EXISTS tier;
ALTER TABLE ndi.projects DROP COLUMN IF EXISTS plan_id, DROP COLUMN IF EXISTS objective_id, DROP COLUMN IF EXISTS beneficiaries, DROP COLUMN IF EXISTS beneficiary_note, DROP COLUMN IF EXISTS access_level;
DROP TABLE IF EXISTS ndi.development_plans CASCADE;
ALTER TABLE ndi.indicator_results DROP COLUMN IF EXISTS rule_version;
ALTER TABLE ndi.indicators DROP COLUMN IF EXISTS question_en, DROP COLUMN IF EXISTS question_si, DROP COLUMN IF EXISTS question_ta, DROP COLUMN IF EXISTS required,
  DROP COLUMN IF EXISTS options, DROP COLUMN IF EXISTS show_if, DROP COLUMN IF EXISTS sort_order, DROP COLUMN IF EXISTS calculation_method,
  DROP COLUMN IF EXISTS denominator_note, DROP COLUMN IF EXISTS disaggregation, DROP COLUMN IF EXISTS data_owner, DROP COLUMN IF EXISTS verifying_authority, DROP COLUMN IF EXISTS rule_version;
DELETE FROM ndi.observations WHERE status = 'draft';
ALTER TABLE ndi.observations DROP CONSTRAINT observations_status_check;
ALTER TABLE ndi.observations ADD CONSTRAINT observations_status_check CHECK (status IN ('unverified','community_verified','officially_verified','expert_verified','rejected'));
DROP INDEX IF EXISTS ndi.observations_drafts;
ALTER TABLE ndi.observations DROP COLUMN IF EXISTS source_id;
DROP TABLE IF EXISTS ndi.data_sources;
SQL);
    }
};
