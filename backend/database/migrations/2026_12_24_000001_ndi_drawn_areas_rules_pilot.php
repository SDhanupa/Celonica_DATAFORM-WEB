<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What the proposal asks for beyond the records themselves:
 *
 *  - drawn areas: the outline of farmland, forest or a danger zone, with its measured size (Proposal §11 "polygon area / spatial
 *    union", Appendix 4.5 "authorised GIS geometry"). The outline comes from people; the size is always calculated from it.
 *  - aggregation_rules: every version of an indicator's calculation rule with its dates and approval (Architecture §5). Two triggers
 *    keep it complete, whichever program changes an indicator. Existing rules start as proposed: only the steward can approve them.
 *  - pilot_areas and measure_targets: where the pilot runs, and the success measures' baselines and approved targets (Proposal §20–22).
 *  - data_agreements: data-sharing agreements between institutions (Proposal §19). A source that needs one accepts no new records without it.
 *  - support_requests and support_replies: the helpdesk (Proposal §19). A request is seen by its sender, the managers of the sender's
 *    organisation and the steward, and by nobody else.
 */
return new class extends Migration
{
    public function up(): void
    {
        $steward = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";
        $sub = "(SELECT nullif(current_setting('ndi.sub', true), ''))";
        foreach (['resource_assets', 'risk_profiles'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE ndi.$table
                    ADD COLUMN area_geom geometry(MultiPolygon, 4326) CHECK (area_geom IS NULL OR (ST_IsValid(area_geom) AND NOT ST_IsEmpty(area_geom))),
                    ADD COLUMN area_ha numeric GENERATED ALWAYS AS (round((ST_Area(area_geom::geography) / 10000)::numeric, 4)) STORED;
                CREATE INDEX {$table}_area_gist ON ndi.$table USING gist (area_geom) WHERE active AND area_geom IS NOT NULL;
                SQL);
        }
        DB::unprepared(<<<SQL
            CREATE TABLE ndi.aggregation_rules (
                id bigserial PRIMARY KEY,
                indicator_id bigint NOT NULL REFERENCES ndi.indicators(id) ON DELETE CASCADE,
                version integer NOT NULL CHECK (version > 0),
                method varchar(16) NOT NULL,
                numerator_id bigint, denominator_id bigint, weight_id bigint,
                min_sample integer NOT NULL,
                approval_status varchar(8) NOT NULL DEFAULT 'proposed' CHECK (approval_status IN ('proposed','approved')),
                approved_by_sub varchar(64), approved_by_name text, approved_at timestamptz, approval_note text,
                valid_from date NOT NULL DEFAULT current_date,
                valid_to date CHECK (valid_to >= valid_from),
                UNIQUE (indicator_id, version),
                CHECK ((approval_status = 'approved') = (approved_at IS NOT NULL))
            );
            CREATE UNIQUE INDEX aggregation_rules_current ON ndi.aggregation_rules (indicator_id) WHERE valid_to IS NULL;
            INSERT INTO ndi.aggregation_rules (indicator_id, version, method, numerator_id, denominator_id, weight_id, min_sample, valid_from)
                SELECT id, rule_version, aggregation, numerator_id, denominator_id, weight_id, min_public_sample, created_at::date FROM ndi.indicators;
            CREATE FUNCTION ndi.indicator_rule_version() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF (OLD.aggregation, OLD.numerator_id, OLD.denominator_id, OLD.weight_id, OLD.min_public_sample) IS DISTINCT FROM (NEW.aggregation, NEW.numerator_id, NEW.denominator_id, NEW.weight_id, NEW.min_public_sample)
                THEN NEW.rule_version := OLD.rule_version + 1; ELSE NEW.rule_version := OLD.rule_version; END IF;
                RETURN NEW;
            END \$\$;
            CREATE TRIGGER indicator_rule_version BEFORE UPDATE ON ndi.indicators FOR EACH ROW EXECUTE FUNCTION ndi.indicator_rule_version();
            CREATE FUNCTION ndi.indicator_rule_history() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.rule_version = OLD.rule_version THEN RETURN NULL; END IF;
                UPDATE ndi.aggregation_rules SET valid_to = current_date WHERE indicator_id = NEW.id AND valid_to IS NULL;
                INSERT INTO ndi.aggregation_rules (indicator_id, version, method, numerator_id, denominator_id, weight_id, min_sample)
                    VALUES (NEW.id, NEW.rule_version, NEW.aggregation, NEW.numerator_id, NEW.denominator_id, NEW.weight_id, NEW.min_public_sample);
                RETURN NULL;
            END \$\$;
            CREATE TRIGGER indicator_rule_history AFTER INSERT OR UPDATE ON ndi.indicators FOR EACH ROW EXECUTE FUNCTION ndi.indicator_rule_history();

            CREATE TABLE ndi.pilot_areas (
                id bigserial PRIMARY KEY,
                geo_level varchar(10) NOT NULL CHECK (geo_level IN ('province','district','ds','gn')),
                geo_code varchar(20) NOT NULL,
                started_on date NOT NULL,
                ended_on date CHECK (ended_on >= started_on),
                decision text NOT NULL CHECK (length(btrim(decision)) >= 5),
                created_by_sub varchar(64) NOT NULL, created_by_name text,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX pilot_areas_once ON ndi.pilot_areas (geo_level, geo_code) WHERE ended_on IS NULL;

            CREATE TABLE ndi.measure_targets (
                measure varchar(32) NOT NULL,
                scope varchar(8) NOT NULL CHECK (scope IN ('national','pilot')),
                baseline_value numeric NOT NULL,
                baseline_on date NOT NULL,
                target_value numeric,
                target_on date CHECK (target_on > baseline_on),
                decision text,
                updated_by_sub varchar(64) NOT NULL, updated_by_name text,
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (measure, scope),
                CHECK (target_value IS NULL OR (target_on IS NOT NULL AND length(btrim(coalesce(decision, ''))) >= 5))
            );

            ALTER TABLE ndi.data_sources ADD COLUMN needs_agreement boolean NOT NULL DEFAULT false;
            CREATE TABLE ndi.data_agreements (
                id bigserial PRIMARY KEY,
                reference varchar(60) NOT NULL UNIQUE,
                title text NOT NULL CHECK (length(btrim(title)) > 0),
                source_id bigint REFERENCES ndi.data_sources(id),
                organization_id bigint REFERENCES ndi.organizations(id),
                document_id bigint REFERENCES ndi.governance_documents(id),
                provider text NOT NULL CHECK (length(btrim(provider)) > 0),
                recipient text NOT NULL CHECK (length(btrim(recipient)) > 0),
                purpose text NOT NULL CHECK (length(btrim(purpose)) > 0),
                data_covered text NOT NULL CHECK (length(btrim(data_covered)) > 0),
                personal_data boolean NOT NULL DEFAULT false,
                legal_basis text,
                max_access_level varchar(12) NOT NULL CHECK (max_access_level IN ('public','internal','restricted','confidential')),
                frequency varchar(10) NOT NULL CHECK (frequency IN ('once','monthly','quarterly','annual','continuous')),
                starts_on date NOT NULL,
                ends_on date CHECK (ends_on >= starts_on),
                status varchar(9) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','active','suspended','ended')),
                created_by_sub varchar(64) NOT NULL, created_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (NOT personal_data OR length(btrim(coalesce(legal_basis, ''))) > 0),
                CHECK (status <> 'active' OR document_id IS NOT NULL)
            );
            CREATE INDEX data_agreements_source ON ndi.data_agreements (source_id) WHERE status = 'active';

            CREATE FUNCTION ndi.rls_manages(org bigint) RETURNS boolean LANGUAGE sql STABLE AS \$\$
                SELECT EXISTS (
                    SELECT 1 FROM ndi.org_members m JOIN ndi.organizations o ON o.id = m.organization_id AND o.active
                    JOIN ndi.role_permissions p ON p.role_code = m.role AND p.permission_code = 'manage'
                    WHERE m.organization_id = org AND m.keycloak_sub = nullif(current_setting('ndi.sub', true), '')
                      AND m.valid_from <= current_date AND (m.valid_to IS NULL OR m.valid_to >= current_date))
            \$\$;
            CREATE TABLE ndi.support_requests (
                id bigserial PRIMARY KEY,
                reference varchar(12) NOT NULL UNIQUE,
                kind varchar(10) NOT NULL CHECK (kind IN ('question','problem','access','training','suggestion')),
                subject varchar(200) NOT NULL CHECK (length(btrim(subject)) >= 5),
                body text NOT NULL CHECK (length(btrim(body)) >= 10),
                page varchar(300),
                organization_id bigint REFERENCES ndi.organizations(id),
                status varchar(8) NOT NULL DEFAULT 'open' CHECK (status IN ('open','answered','closed')),
                submitted_by_sub varchar(64) NOT NULL, submitted_by_name text,
                first_answer_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX support_requests_open ON ndi.support_requests (created_at) WHERE status = 'open';
            CREATE INDEX support_requests_sender ON ndi.support_requests (submitted_by_sub);
            CREATE TABLE ndi.support_replies (
                id bigserial PRIMARY KEY,
                request_id bigint NOT NULL REFERENCES ndi.support_requests(id) ON DELETE CASCADE,
                body text NOT NULL CHECK (length(btrim(body)) >= 2),
                from_desk boolean NOT NULL,
                author_sub varchar(64) NOT NULL, author_name text,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX support_replies_request ON ndi.support_replies (request_id, id);

            ALTER TABLE ndi.support_requests ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.support_requests TO ndi_web USING ($steward OR submitted_by_sub = $sub OR ndi.rls_manages(organization_id));
            ALTER TABLE ndi.support_replies ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.support_replies TO ndi_web USING (EXISTS (SELECT 1 FROM ndi.support_requests r WHERE r.id = request_id));
            SQL);
        // Everyone reads these; only the steward changes them. The check also holds if a screen forgets to ask.
        foreach (['aggregation_rules', 'pilot_areas', 'measure_targets', 'data_agreements'] as $table) {
            DB::unprepared("ALTER TABLE ndi.$table ENABLE ROW LEVEL SECURITY; CREATE POLICY ndi_read ON ndi.$table FOR SELECT TO ndi_web USING (true); CREATE POLICY ndi_steward ON ndi.$table TO ndi_web USING ($steward) WITH CHECK ($steward);");
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE ndi.support_replies; DROP TABLE ndi.support_requests; DROP FUNCTION ndi.rls_manages(bigint);
            DROP TABLE ndi.data_agreements; ALTER TABLE ndi.data_sources DROP COLUMN needs_agreement;
            DROP TABLE ndi.measure_targets; DROP TABLE ndi.pilot_areas;
            DROP TRIGGER indicator_rule_history ON ndi.indicators; DROP FUNCTION ndi.indicator_rule_history();
            DROP TRIGGER indicator_rule_version ON ndi.indicators; DROP FUNCTION ndi.indicator_rule_version();
            DROP TABLE ndi.aggregation_rules;
            ALTER TABLE ndi.resource_assets DROP COLUMN area_ha, DROP COLUMN area_geom;
            ALTER TABLE ndi.risk_profiles DROP COLUMN area_ha, DROP COLUMN area_geom;
            SQL);
    }
};
