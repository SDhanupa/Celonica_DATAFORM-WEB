<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CEYSTEM National Development Intelligence (NDI), see docs/ceystem-ndi-integration-plan.md.
 *
 * Everything lives in its own schema `ndi`; no table in `public` is created, altered or written.
 * Geography is read from public.grama_niladharis through materialised views keyed by the official
 * P-codes (LK1 > LK11 > LK1103 > LK1103025), because CCODE is shared by several real GN divisions.
 * Integrity rules are enforced here, not only in PHP: one current observation per
 * indicator + GN + period, typed values, append-only verification and audit logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE SCHEMA IF NOT EXISTS ndi;

CREATE FUNCTION ndi.forbid_change() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'ndi.% is append-only', TG_TABLE_NAME;
END $$;

-- ── Frameworks ────────────────────────────────────────────────────────────────
CREATE TABLE ndi.capitals (
    id smallserial PRIMARY KEY,
    code varchar(32) NOT NULL UNIQUE,
    name_en text NOT NULL, name_si text, name_ta text,
    description text,
    sort_order smallint NOT NULL DEFAULT 0,
    framework_version varchar(40) NOT NULL DEFAULT 'proposal-1.0',
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE ndi.pillars (
    id smallserial PRIMARY KEY,
    code varchar(32) NOT NULL UNIQUE,
    name_en text NOT NULL, name_si text, name_ta text,
    description text,
    sort_order smallint NOT NULL DEFAULT 0,
    framework_version varchar(40) NOT NULL DEFAULT 'proposal-1.0',
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE ndi.sdg_goals (
    id smallint PRIMARY KEY CHECK (id BETWEEN 1 AND 17),
    title_en text NOT NULL, title_si text, title_ta text
);
CREATE TABLE ndi.sdg_targets (
    id bigserial PRIMARY KEY,
    goal_id smallint NOT NULL REFERENCES ndi.sdg_goals(id),
    code varchar(10) NOT NULL UNIQUE,
    description_en text NOT NULL, description_si text, description_ta text
);
CREATE TABLE ndi.sdg_indicators (
    id bigserial PRIMARY KEY,
    target_id bigint NOT NULL REFERENCES ndi.sdg_targets(id) ON DELETE CASCADE,
    code varchar(16) NOT NULL UNIQUE,
    description_en text NOT NULL,
    unit text, custodian text
);

-- ── Indicator registry ───────────────────────────────────────────────────────
CREATE TABLE ndi.indicators (
    id bigserial PRIMARY KEY,
    code varchar(40) NOT NULL UNIQUE CHECK (code ~ '^[A-Z0-9_.-]+$'),
    name_en text NOT NULL, name_si text, name_ta text,
    definition text,
    unit varchar(40),
    value_type varchar(12) NOT NULL CHECK (value_type IN ('number','percent','boolean','category','text')),
    direction varchar(14) NOT NULL DEFAULT 'neutral' CHECK (direction IN ('higher_better','lower_better','neutral')),
    aggregation varchar(16) NOT NULL CHECK (aggregation IN ('sum','count_true','mean','median','weighted_mean','ratio','distribution','none')),
    numerator_id bigint REFERENCES ndi.indicators(id),
    denominator_id bigint REFERENCES ndi.indicators(id),
    weight_id bigint REFERENCES ndi.indicators(id),
    profile_section varchar(24) CHECK (profile_section IN ('identification','natural','physical','human','financial','social','institutional','cultural','food_security','risk')),
    ceycode varchar(6),
    capital_id smallint REFERENCES ndi.capitals(id),
    pillar_id smallint REFERENCES ndi.pillars(id),
    sdg_indicator_id bigint REFERENCES ndi.sdg_indicators(id),
    access_level varchar(12) NOT NULL DEFAULT 'public' CHECK (access_level IN ('public','internal','restricted','confidential')),
    min_public_sample integer NOT NULL DEFAULT 1 CHECK (min_public_sample >= 1),
    frequency varchar(10) NOT NULL DEFAULT 'annual' CHECK (frequency IN ('annual','monthly','once')),
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    -- A ratio is derived (sum of numerators / sum of denominators); it is never averaged.
    CHECK (aggregation <> 'ratio' OR (numerator_id IS NOT NULL AND denominator_id IS NOT NULL AND numerator_id <> denominator_id)),
    CHECK (aggregation <> 'weighted_mean' OR weight_id IS NOT NULL),
    CHECK (value_type NOT IN ('category','text') OR aggregation IN ('distribution','none')),
    CHECK (value_type <> 'boolean' OR aggregation IN ('count_true','none'))
);

-- ── Geography (read-only views over public.grama_niladharis) ────────────────
CREATE MATERIALIZED VIEW ndi.gn_units AS
SELECT DISTINCT ON (g.code)
    g.code::text AS gn_code, g."CCODE"::text AS ccode,
    g.name_en::text, g.name_si::text, g.name_ta::text,
    g.divisional_secretariat_code::text AS ds_code, g.ds_en::text, g.ds_si::text, g.ds_ta::text,
    g.district_code::text, g.dis_en::text, g.dis_si::text, g.dis_ta::text,
    g.province_code::text, g.pro_en::text, g.pro_si::text, g.pro_ta::text
FROM public.grama_niladharis g
WHERE g.code IS NOT NULL AND g.divisional_secretariat_code IS NOT NULL
  AND g.district_code IS NOT NULL AND g.province_code IS NOT NULL
  AND coalesce(g.name_en, '') <> '[unknown]'
ORDER BY g.code, g.id;
CREATE UNIQUE INDEX gn_units_code ON ndi.gn_units (gn_code);
CREATE INDEX gn_units_ds ON ndi.gn_units (ds_code);
CREATE INDEX gn_units_district ON ndi.gn_units (district_code);
CREATE INDEX gn_units_province ON ndi.gn_units (province_code);
CREATE INDEX gn_units_ccode ON ndi.gn_units (ccode);

CREATE MATERIALIZED VIEW ndi.geo_units AS
SELECT 'national'::text AS level, 'LK'::text AS code, NULL::text AS parent_code,
       'Sri Lanka'::text AS name_en, 'ශ්‍රී ලංකාව'::text AS name_si, 'இலங்கை'::text AS name_ta,
       (SELECT count(*) FROM ndi.gn_units)::int AS gn_count
UNION ALL
SELECT 'province', province_code, 'LK', min(pro_en), min(pro_si), min(pro_ta), count(*)::int FROM ndi.gn_units GROUP BY province_code
UNION ALL
SELECT 'district', district_code, min(province_code), min(dis_en), min(dis_si), min(dis_ta), count(*)::int FROM ndi.gn_units GROUP BY district_code
UNION ALL
SELECT 'ds', ds_code, min(district_code), min(ds_en), min(ds_si), min(ds_ta), count(*)::int FROM ndi.gn_units GROUP BY ds_code
UNION ALL
SELECT 'gn', gn_code, ds_code, name_en, name_si, name_ta, 1 FROM ndi.gn_units;
CREATE UNIQUE INDEX geo_units_key ON ndi.geo_units (level, code);
CREATE INDEX geo_units_parent ON ndi.geo_units (parent_code);

-- ── Organisations and access scope (identity stays in Keycloak) ─────────────
CREATE TABLE ndi.organizations (
    id bigserial PRIMARY KEY,
    code varchar(40) NOT NULL UNIQUE,
    name text NOT NULL,
    org_type varchar(24) NOT NULL CHECK (org_type IN ('national_agency','provincial_council','district_secretariat','divisional_secretariat','gn_office','government_institution','cdc','expert_panel','ngo','other')),
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE ndi.org_members (
    id bigserial PRIMARY KEY,
    organization_id bigint NOT NULL REFERENCES ndi.organizations(id) ON DELETE CASCADE,
    keycloak_sub varchar(64) NOT NULL,
    display_name text,
    role varchar(16) NOT NULL CHECK (role IN ('viewer','contributor','verifier','analyst','org_admin')),
    valid_from date NOT NULL DEFAULT current_date,
    valid_to date,
    created_by_sub varchar(64),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (organization_id, keycloak_sub, role),
    CHECK (valid_to IS NULL OR valid_to >= valid_from)
);
CREATE INDEX org_members_sub ON ndi.org_members (keycloak_sub);
CREATE TABLE ndi.org_scopes (
    id bigserial PRIMARY KEY,
    organization_id bigint NOT NULL REFERENCES ndi.organizations(id) ON DELETE CASCADE,
    geo_level varchar(10) NOT NULL CHECK (geo_level IN ('national','province','district','ds','gn')),
    geo_code varchar(20) NOT NULL,
    subject_prefix varchar(6),
    max_access_level varchar(12) NOT NULL DEFAULT 'internal' CHECK (max_access_level IN ('public','internal','restricted','confidential')),
    valid_from date NOT NULL DEFAULT current_date,
    valid_to date,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (valid_to IS NULL OR valid_to >= valid_from),
    CHECK ((geo_level = 'national') = (geo_code = 'LK'))
);

-- ── Observations (GN level only; higher levels are calculated) ───────────────
CREATE TABLE ndi.observations (
    id bigserial PRIMARY KEY,
    indicator_id bigint NOT NULL REFERENCES ndi.indicators(id),
    gn_code varchar(20) NOT NULL,
    period varchar(7) NOT NULL CHECK (period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
    value_numeric numeric,
    value_text text,
    -- Missing is never zero: a row either has a value or says why it has none.
    missing_reason varchar(16) CHECK (missing_reason IN ('not_applicable','no_data','not_collected')),
    unit varchar(40),
    source text NOT NULL CHECK (length(trim(source)) > 0),
    method varchar(24) NOT NULL DEFAULT 'survey' CHECK (method IN ('survey','field_visit','administrative_record','census','community_meeting','import')),
    status varchar(24) NOT NULL DEFAULT 'unverified' CHECK (status IN ('unverified','community_verified','officially_verified','expert_verified','rejected')),
    access_level varchar(12) NOT NULL CHECK (access_level IN ('public','internal','restricted','confidential')),
    organization_id bigint REFERENCES ndi.organizations(id),
    collected_by_sub varchar(64) NOT NULL,
    collected_by_name text,
    collected_on date,
    notes text,
    is_current boolean NOT NULL DEFAULT true,
    supersedes_id bigint REFERENCES ndi.observations(id),
    source_table varchar(64),
    source_key varchar(64),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((missing_reason IS NULL) = (value_numeric IS NOT NULL OR value_text IS NOT NULL)),
    CHECK (value_numeric IS NULL OR value_text IS NULL)
);
CREATE UNIQUE INDEX observations_one_current ON ndi.observations (indicator_id, gn_code, period) WHERE is_current;
CREATE UNIQUE INDEX observations_import_key ON ndi.observations (source_table, source_key, indicator_id, period) WHERE source_table IS NOT NULL AND is_current;
CREATE INDEX observations_status ON ndi.observations (status) WHERE is_current;
CREATE INDEX observations_gn ON ndi.observations (gn_code);
CREATE INDEX observations_ind_period ON ndi.observations (indicator_id, period) WHERE is_current;

CREATE TABLE ndi.verification_log (
    id bigserial PRIMARY KEY,
    observation_id bigint NOT NULL REFERENCES ndi.observations(id),
    from_status varchar(24),
    to_status varchar(24) NOT NULL,
    actor_sub varchar(64) NOT NULL,
    actor_name text,
    organization_id bigint REFERENCES ndi.organizations(id),
    comment text,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX verification_log_obs ON ndi.verification_log (observation_id);
CREATE TRIGGER verification_log_append_only BEFORE UPDATE OR DELETE ON ndi.verification_log FOR EACH ROW EXECUTE FUNCTION ndi.forbid_change();

CREATE TABLE ndi.evidence (
    id bigserial PRIMARY KEY,
    observation_id bigint NOT NULL REFERENCES ndi.observations(id),
    original_name text NOT NULL,
    storage_path text NOT NULL UNIQUE,
    sha256 char(64) NOT NULL,
    mime varchar(120) NOT NULL,
    size_bytes integer NOT NULL CHECK (size_bytes > 0),
    access_level varchar(12) NOT NULL CHECK (access_level IN ('public','internal','restricted','confidential')),
    uploaded_by_sub varchar(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX evidence_obs ON ndi.evidence (observation_id);

CREATE TABLE ndi.audit_log (
    id bigserial PRIMARY KEY,
    table_name varchar(64) NOT NULL,
    record_id varchar(64) NOT NULL,
    action varchar(24) NOT NULL,
    old_values jsonb,
    new_values jsonb,
    actor_sub varchar(64),
    actor_name text,
    reason text,
    ip varchar(64),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_log_record ON ndi.audit_log (table_name, record_id);
CREATE TRIGGER audit_log_append_only BEFORE UPDATE OR DELETE ON ndi.audit_log FOR EACH ROW EXECUTE FUNCTION ndi.forbid_change();

-- ── Administration factor ↔ framework mappings ───────────────────────────────
CREATE TABLE ndi.factor_mappings (
    id bigserial PRIMARY KEY,
    ceycode varchar(6) NOT NULL,
    target_type varchar(12) NOT NULL CHECK (target_type IN ('capital','pillar','sdg_target')),
    capital_id smallint REFERENCES ndi.capitals(id),
    pillar_id smallint REFERENCES ndi.pillars(id),
    sdg_target_id bigint REFERENCES ndi.sdg_targets(id),
    relation_type varchar(10) NOT NULL CHECK (relation_type IN ('direct','indirect','enabling')),
    relevance varchar(6) NOT NULL DEFAULT 'medium' CHECK (relevance IN ('high','medium','low')),
    rationale text NOT NULL CHECK (length(trim(rationale)) >= 10),
    evidence text,
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
    proposed_by_sub varchar(64) NOT NULL, proposed_by_name text,
    reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
    valid_from date NOT NULL DEFAULT current_date,
    valid_to date,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((target_type = 'capital') = (capital_id IS NOT NULL)
       AND (target_type = 'pillar') = (pillar_id IS NOT NULL)
       AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)),
    CHECK (status <> 'rejected' OR length(trim(coalesce(review_note, ''))) > 0),
    UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, relation_type)
);
CREATE INDEX factor_mappings_ceycode ON ndi.factor_mappings (ceycode);

-- ── Projects (VDP interventions) ─────────────────────────────────────────────
CREATE TABLE ndi.projects (
    id bigserial PRIMARY KEY,
    code varchar(40) NOT NULL UNIQUE,
    title text NOT NULL,
    description text,
    status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed','approved','active','paused','completed','cancelled')),
    start_date date, end_date date,
    budget numeric(18,2) CHECK (budget >= 0),
    currency char(3) NOT NULL DEFAULT 'LKR',
    lead_organization_id bigint REFERENCES ndi.organizations(id),
    created_by_sub varchar(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CHECK (end_date IS NULL OR start_date IS NULL OR end_date >= start_date)
);
-- coverage_share splits a multi-GN project's budget so area totals never double count it.
CREATE TABLE ndi.project_locations (
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    gn_code varchar(20) NOT NULL,
    coverage_share numeric(6,5) NOT NULL CHECK (coverage_share > 0 AND coverage_share <= 1),
    PRIMARY KEY (project_id, gn_code)
);
CREATE TABLE ndi.project_links (
    id bigserial PRIMARY KEY,
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    target_type varchar(12) NOT NULL CHECK (target_type IN ('capital','pillar','sdg_target')),
    capital_id smallint REFERENCES ndi.capitals(id),
    pillar_id smallint REFERENCES ndi.pillars(id),
    sdg_target_id bigint REFERENCES ndi.sdg_targets(id),
    relation_type varchar(10) NOT NULL DEFAULT 'direct' CHECK (relation_type IN ('direct','indirect','enabling')),
    CHECK ((target_type = 'capital') = (capital_id IS NOT NULL)
       AND (target_type = 'pillar') = (pillar_id IS NOT NULL)
       AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)),
    UNIQUE NULLS NOT DISTINCT (project_id, capital_id, pillar_id, sdg_target_id)
);
CREATE TABLE ndi.project_indicators (
    id bigserial PRIMARY KEY,
    project_id bigint NOT NULL REFERENCES ndi.projects(id) ON DELETE CASCADE,
    indicator_id bigint NOT NULL REFERENCES ndi.indicators(id),
    period varchar(7) NOT NULL CHECK (period ~ '^[0-9]{4}(-(0[1-9]|1[0-2]))?$'),
    baseline numeric, target_value numeric, achieved_value numeric,
    UNIQUE (project_id, indicator_id, period)
);

-- ── CDC governance register ──────────────────────────────────────────────────
CREATE TABLE ndi.cdcs (
    id bigserial PRIMARY KEY,
    gn_code varchar(20) NOT NULL,
    name text NOT NULL,
    established_on date,
    status varchar(10) NOT NULL DEFAULT 'active' CHECK (status IN ('proposed','active','inactive')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (gn_code, name)
);
-- Positions stay 'proposed' until checked against the official CDC Guideline (Proposal §6.3).
CREATE TABLE ndi.cdc_members (
    id bigserial PRIMARY KEY,
    cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
    member_name text NOT NULL,
    role text NOT NULL,
    role_status varchar(10) NOT NULL DEFAULT 'proposed' CHECK (role_status IN ('proposed','verified')),
    appointed_on date, ended_on date,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (ended_on IS NULL OR appointed_on IS NULL OR ended_on >= appointed_on)
);
CREATE TABLE ndi.cdc_meetings (
    id bigserial PRIMARY KEY,
    cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
    meeting_date date NOT NULL,
    agenda text, decisions text, responsible text,
    created_at timestamptz NOT NULL DEFAULT now()
);

-- ── Analytics: precomputed, traceable aggregation results ────────────────────
CREATE TABLE ndi.indicator_results (
    indicator_id bigint NOT NULL REFERENCES ndi.indicators(id) ON DELETE CASCADE,
    period varchar(7) NOT NULL,
    basis varchar(8) NOT NULL CHECK (basis IN ('all','verified')),
    geo_level varchar(10) NOT NULL,
    geo_code varchar(20) NOT NULL,
    value_numeric numeric,
    distribution jsonb,
    sample_size integer NOT NULL,
    expected_units integer NOT NULL,
    coverage_pct numeric(6,2) NOT NULL,
    verified_share numeric(6,2),
    method varchar(16) NOT NULL,
    calculated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (indicator_id, period, basis, geo_level, geo_code)
);

-- ── Framework masters as named in the proposal (§7, §8, §6.4) ────────────────
-- Names marked framework_version 'proposal-1.0' until the approved master lists replace them
-- (plan §8: the resource profile says Financial where the proposal says Economic).
INSERT INTO ndi.capitals (code, name_en, description, sort_order) VALUES
 ('HUMAN', 'Human Capital', 'Education, health, skills, labour, leadership', 1),
 ('SOCIAL', 'Social Capital', 'Trust, cooperation, social networks, community organisations', 2),
 ('NATURAL', 'Natural Capital', 'Land, water, forests, biodiversity, ecosystems', 3),
 ('PHYSICAL', 'Physical Capital', 'Roads, buildings, irrigation, electricity, storage facilities', 4),
 ('ECONOMIC', 'Economic Capital', 'Income, savings, businesses, production, markets', 5),
 ('INSTITUTIONAL', 'Institutional Capital', 'Governing institutions, laws, policies, coordination', 6),
 ('CULTURAL', 'Cultural Capital', 'Heritage, tradition, identity, local knowledge', 7),
 ('TECHNOLOGICAL', 'Technological Capital', 'Technological equipment, digital access, innovation', 8);
INSERT INTO ndi.pillars (code, name_en, description, sort_order) VALUES
 ('PRODUCTION', 'Production Economy', 'Agriculture, industry, services, enterprise and production productivity', 1),
 ('FOOD_SECURITY', 'Food Security', 'Food production, access, nutrition and food stability', 2),
 ('SUPPLY_CHAIN', 'Supply Chain Development and Access', 'Supply, storage, transport, markets and connectivity', 3),
 ('SOCIAL_ENV', 'Social Environment', 'Social participation, social relationships and community well-being', 4),
 ('HRD', 'Human Resource Development', 'Education, training, skills and employment readiness', 5),
 ('CARE', 'Care / Protection', 'Vulnerable groups, care and protection services', 6);
INSERT INTO ndi.sdg_goals (id, title_en) VALUES
 (1, 'No Poverty'), (2, 'Zero Hunger'), (3, 'Good Health and Well-being'), (4, 'Quality Education'),
 (5, 'Gender Equality'), (6, 'Clean Water and Sanitation'), (7, 'Affordable and Clean Energy'),
 (8, 'Decent Work and Economic Growth'), (9, 'Industry, Innovation and Infrastructure'), (10, 'Reduced Inequalities'),
 (11, 'Sustainable Cities and Communities'), (12, 'Responsible Consumption and Production'), (13, 'Climate Action'),
 (14, 'Life Below Water'), (15, 'Life on Land'), (16, 'Peace, Justice and Strong Institutions'), (17, 'Partnerships for the Goals');
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP SCHEMA IF EXISTS ndi CASCADE');
    }
};
