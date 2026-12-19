<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data dictionary, roles as data, and factor-to-indicator mapping.
 *
 *  - resource_categories: A4.6 Resource_Category_Master. A heading the questionnaire leaves blank is kept with status
 *    'awaiting_definition' and gets no questions, because A4.2 forbids inventing them.
 *  - indicators: allowed range, whether official verification needs evidence, and the category they belong to.
 *  - observations: who answered (Respondent_Role) and, for estimates, the lower and upper bound (Architecture §5).
 *  - roles, permissions, role_permissions: Architecture §5; "approve" becomes separate from "administer" (UI/UX §8).
 *  - factor_mappings: assessment date (Proposal §7) and the factor-to-indicator link (Architecture admin_indicator_map).
 *  - org_scopes: a scope limited to one indicator group.
 *  - factor_aliases: other names and keywords people search by (UI/UX §5); the master itself is never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $steward = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";
        DB::unprepared(<<<SQL
            CREATE TABLE ndi.resource_categories (
                id bigserial PRIMARY KEY,
                code varchar(40) NOT NULL UNIQUE CHECK (code ~ '^[A-Z0-9_]+$'),
                section varchar(24) NOT NULL CHECK (section IN ('identification','natural','physical','human','financial','social','institutional','cultural','food_security','risk')),
                name_en text NOT NULL, name_si text, name_ta text,
                capital_id smallint REFERENCES ndi.capitals(id),
                pillar_id smallint REFERENCES ndi.pillars(id),
                ceycode varchar(6),
                status varchar(20) NOT NULL DEFAULT 'defined' CHECK (status IN ('defined','awaiting_definition')),
                sort_order integer NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX resource_categories_section ON ndi.resource_categories (section, sort_order);

            ALTER TABLE ndi.indicators
                ADD COLUMN category_id bigint REFERENCES ndi.resource_categories(id),
                ADD COLUMN min_value numeric,
                ADD COLUMN max_value numeric,
                ADD COLUMN evidence_required boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT indicators_range CHECK (min_value IS NULL OR max_value IS NULL OR max_value >= min_value);

            ALTER TABLE ndi.observations
                ADD COLUMN respondent_role varchar(20) CHECK (respondent_role IN ('household','resident','farmer','community_leader','cdc_member','gn_officer','field_officer','institution','other')),
                ADD COLUMN lower_bound numeric,
                ADD COLUMN upper_bound numeric,
                ADD CONSTRAINT observations_bounds CHECK ((lower_bound IS NULL AND upper_bound IS NULL)
                    OR (value_numeric IS NOT NULL AND lower_bound IS NOT NULL AND upper_bound IS NOT NULL AND lower_bound <= value_numeric AND value_numeric <= upper_bound));

            -- ── Roles and permissions ──
            CREATE TABLE ndi.permissions (code varchar(16) PRIMARY KEY, description text NOT NULL, sort_order smallint NOT NULL);
            CREATE TABLE ndi.roles (
                code varchar(16) PRIMARY KEY CHECK (code ~ '^[a-z][a-z_]+$'),
                name text NOT NULL,
                description text NOT NULL,
                sort_order smallint NOT NULL DEFAULT 99,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE TABLE ndi.role_permissions (
                role_code varchar(16) NOT NULL REFERENCES ndi.roles(code),
                permission_code varchar(16) NOT NULL REFERENCES ndi.permissions(code),
                PRIMARY KEY (role_code, permission_code)
            );
            INSERT INTO ndi.permissions (code, description, sort_order) VALUES
                ('view', 'See records in the organisation''s areas and subjects', 1),
                ('submit', 'Enter and correct data, plans and projects', 2),
                ('verify', 'Verify or reject data that other people entered', 3),
                ('approve', 'Approve plans, projects and council proposals', 4),
                ('export', 'Download reports and data', 5),
                ('propose', 'Propose links between factors and frameworks', 6),
                ('manage', 'Manage the organisation''s members and coordination records', 7);
            INSERT INTO ndi.roles (code, name, description, sort_order) VALUES
                ('viewer', 'Organisation viewer', 'Reads the records in scope.', 1),
                ('contributor', 'Data contributor', 'Enters data for the areas in scope.', 2),
                ('verifier', 'Verifier', 'Checks data entered by others.', 3),
                ('analyst', 'Subject analyst', 'Analyses, exports and proposes links.', 4),
                ('org_admin', 'Organisation administrator', 'Runs the organisation''s workspace and approves its plans.', 5);
            INSERT INTO ndi.role_permissions (role_code, permission_code) VALUES
                ('viewer','view'),
                ('contributor','view'), ('contributor','submit'),
                ('verifier','view'), ('verifier','verify'),
                ('analyst','view'), ('analyst','export'), ('analyst','propose'),
                ('org_admin','view'), ('org_admin','submit'), ('org_admin','approve'), ('org_admin','export'), ('org_admin','propose'), ('org_admin','manage');
            ALTER TABLE ndi.org_members DROP CONSTRAINT org_members_role_check;
            ALTER TABLE ndi.org_members ADD CONSTRAINT org_members_role_fk FOREIGN KEY (role) REFERENCES ndi.roles(code);
            -- Who may do what is changed only by the steward, also at database level.
            ALTER TABLE ndi.roles ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.roles FOR SELECT TO ndi_web USING (true);
            CREATE POLICY ndi_steward ON ndi.roles TO ndi_web USING ($steward) WITH CHECK ($steward);
            ALTER TABLE ndi.role_permissions ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.role_permissions FOR SELECT TO ndi_web USING (true);
            CREATE POLICY ndi_steward ON ndi.role_permissions TO ndi_web USING ($steward) WITH CHECK ($steward);
            REVOKE INSERT, UPDATE, DELETE ON ndi.permissions FROM ndi_web;

            -- ── A scope may be limited to one indicator group instead of one factor (UI/UX §8) ──
            ALTER TABLE ndi.org_scopes
                ADD COLUMN indicator_group varchar(24) CHECK (indicator_group IN ('identification','natural','physical','human','financial','social','institutional','cultural','food_security','risk')),
                ADD CONSTRAINT org_scopes_one_subject CHECK (subject_prefix IS NULL OR indicator_group IS NULL);

            -- ── Mappings: assessment date, and a factor linked to the indicators that measure it ──
            ALTER TABLE ndi.factor_mappings
                ADD COLUMN assessed_on date NOT NULL DEFAULT current_date,
                ADD COLUMN indicator_id bigint REFERENCES ndi.indicators(id);
            UPDATE ndi.factor_mappings SET assessed_on = valid_from;
            ALTER TABLE ndi.factor_mappings DROP CONSTRAINT factor_mappings_target_type_check, DROP CONSTRAINT factor_mappings_check;
            ALTER TABLE ndi.factor_mappings
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital','pillar','sdg_target','component','indicator')),
                ADD CONSTRAINT factor_mappings_check CHECK (
                    (target_type = 'capital') = (capital_id IS NOT NULL) AND (target_type = 'pillar') = (pillar_id IS NOT NULL) AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)
                    AND (target_type = 'component') = (target_ceycode IS NOT NULL) AND (target_type = 'indicator') = (indicator_id IS NOT NULL));
            ALTER TABLE ndi.factor_mappings DROP CONSTRAINT factor_mappings_unique_target;
            ALTER TABLE ndi.factor_mappings ADD CONSTRAINT factor_mappings_unique_target UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, target_ceycode, indicator_id, relation_type);
            CREATE INDEX factor_mappings_indicator ON ndi.factor_mappings (indicator_id) WHERE indicator_id IS NOT NULL;

            CREATE TABLE ndi.factor_aliases (
                id bigserial PRIMARY KEY,
                ceycode varchar(6) NOT NULL,
                alias text NOT NULL CHECK (length(btrim(alias)) BETWEEN 2 AND 120),
                language varchar(2) NOT NULL CHECK (language IN ('en','si','ta')),
                created_by_sub varchar(64) NOT NULL, created_by_name text,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX factor_aliases_once ON ndi.factor_aliases (ceycode, lower(btrim(alias)));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Without its group a scope would open every subject, so those scopes end first.
            UPDATE ndi.org_scopes SET valid_to = current_date - 1, valid_from = least(valid_from, current_date - 1) WHERE indicator_group IS NOT NULL;
            ALTER TABLE ndi.org_scopes DROP COLUMN indicator_group;
            DROP TABLE ndi.factor_aliases;
            DELETE FROM ndi.factor_mappings WHERE target_type = 'indicator';
            ALTER TABLE ndi.factor_mappings DROP CONSTRAINT factor_mappings_unique_target, DROP CONSTRAINT factor_mappings_target_type_check, DROP CONSTRAINT factor_mappings_check;
            ALTER TABLE ndi.factor_mappings DROP COLUMN indicator_id, DROP COLUMN assessed_on;
            ALTER TABLE ndi.factor_mappings
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital','pillar','sdg_target','component')),
                ADD CONSTRAINT factor_mappings_check CHECK (
                    (target_type = 'capital') = (capital_id IS NOT NULL) AND (target_type = 'pillar') = (pillar_id IS NOT NULL) AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)
                    AND (target_type = 'component') = (target_ceycode IS NOT NULL));
            ALTER TABLE ndi.factor_mappings ADD CONSTRAINT factor_mappings_unique_target UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, target_ceycode, relation_type);

            UPDATE ndi.org_members SET role = 'viewer' WHERE role NOT IN ('viewer','contributor','verifier','analyst','org_admin');
            ALTER TABLE ndi.org_members DROP CONSTRAINT org_members_role_fk;
            ALTER TABLE ndi.org_members ADD CONSTRAINT org_members_role_check CHECK (role IN ('viewer','contributor','verifier','analyst','org_admin'));
            DROP TABLE ndi.role_permissions;
            DROP TABLE ndi.roles;
            DROP TABLE ndi.permissions;

            ALTER TABLE ndi.observations DROP CONSTRAINT observations_bounds, DROP COLUMN respondent_role, DROP COLUMN lower_bound, DROP COLUMN upper_bound;
            ALTER TABLE ndi.indicators DROP CONSTRAINT indicators_range, DROP COLUMN category_id, DROP COLUMN min_value, DROP COLUMN max_value, DROP COLUMN evidence_required;
            DROP TABLE ndi.resource_categories;
            SQL);
    }
};
