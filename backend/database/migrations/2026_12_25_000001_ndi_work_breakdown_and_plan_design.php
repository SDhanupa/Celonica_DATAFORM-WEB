<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The client's work breakdown for councils and village plans (CDC_VDP_Process_Activity_Action_Database.xlsx):
 *
 *  - work_items: programme → process → activity → action → task, as listed in the workbook (loaded by ndi:work-breakdown).
 *  - work_tasks: the workbook's Task_Register in use. A task is one piece of work given to somebody in one GN division.
 *    It names a person, so only members with a say in that division and the person themselves can read it.
 *  - what the steps ask a plan to record and it could not: root causes and affected groups, risks, numeric baselines and
 *    yearly targets, outputs, outcomes and capital formation, partners and reporting frequency, missed targets and lessons.
 *  - plan_versions: an approved plan can be revised after its annual review; each approved version is kept as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        $steward = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";
        $sub = "(SELECT nullif(current_setting('ndi.sub', true), ''))";
        DB::unprepared(<<<SQL
            CREATE TABLE ndi.work_items (
                work_id varchar(10) PRIMARY KEY,
                work_type varchar(10) NOT NULL CHECK (work_type IN ('programme','process','activity','action','task')),
                parent_id varchar(10) REFERENCES ndi.work_items(work_id),
                name_en text NOT NULL, name_si text NOT NULL, name_ta text,
                functional_area text, source_document text, source_pages varchar(20), note text,
                sort_order smallint NOT NULL,
                CHECK ((work_type = 'programme') = (parent_id IS NULL))
            );
            CREATE TABLE ndi.work_tasks (
                id bigserial PRIMARY KEY,
                work_id varchar(10) NOT NULL REFERENCES ndi.work_items(work_id),
                gn_code varchar(20) NOT NULL,
                plan_id bigint REFERENCES ndi.development_plans(id),
                project_id bigint REFERENCES ndi.projects(id),
                title text NOT NULL CHECK (length(btrim(title)) > 0),
                responsible_organization_id bigint REFERENCES ndi.organizations(id),
                responsible_sub varchar(64), responsible_name text,
                start_date date,
                due_date date CHECK (due_date >= start_date),
                status varchar(11) NOT NULL DEFAULT 'not_started' CHECK (status IN ('not_started','in_progress','on_hold','completed','cancelled')),
                completed_on date,
                budget_lkr numeric(18,2) CHECK (budget_lkr >= 0),
                beneficiaries text, output text, note text,
                evidence_url text CHECK (evidence_url ~* '^https?://'),
                created_by_sub varchar(64) NOT NULL, created_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((status = 'completed') = (completed_on IS NOT NULL)),
                CHECK (responsible_sub IS NULL OR responsible_name IS NOT NULL)
            );
            CREATE INDEX work_tasks_gn ON ndi.work_tasks (gn_code, due_date);
            CREATE INDEX work_tasks_plan ON ndi.work_tasks (plan_id) WHERE plan_id IS NOT NULL;
            CREATE INDEX work_tasks_project ON ndi.work_tasks (project_id) WHERE project_id IS NOT NULL;
            CREATE INDEX work_tasks_person ON ndi.work_tasks (responsible_sub) WHERE responsible_sub IS NOT NULL;
            ALTER TABLE ndi.work_tasks ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.work_tasks TO ndi_web USING ($steward OR responsible_sub = $sub OR ndi.rls_in_scope(gn_code, 'internal'));
            ALTER TABLE ndi.work_items ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.work_items FOR SELECT TO ndi_web USING (true);

            ALTER TABLE ndi.evidence_links ADD COLUMN work_task_id bigint REFERENCES ndi.work_tasks(id),
                DROP CONSTRAINT evidence_links_one_owner,
                ADD CONSTRAINT evidence_links_one_owner CHECK (num_nonnulls(observation_id, item_fact_id, asset_id, risk_id, community_organization_id, project_id, project_report_id, social_audit_id, governance_document_id, work_task_id) = 1);
            CREATE UNIQUE INDEX evidence_links_task ON ndi.evidence_links (work_task_id, evidence_id) WHERE work_task_id IS NOT NULL;

            ALTER TABLE ndi.plan_issues ADD COLUMN root_causes text, ADD COLUMN affected_groups text,
                DROP CONSTRAINT plan_issues_kind_check, ADD CONSTRAINT plan_issues_kind_check CHECK (kind IN ('problem','opportunity','risk'));
            ALTER TABLE ndi.plan_objectives ADD COLUMN baseline_value numeric, ADD COLUMN baseline_year smallint CHECK (baseline_year BETWEEN 1990 AND 2100);
            CREATE TABLE ndi.plan_objective_targets (
                objective_id bigint NOT NULL REFERENCES ndi.plan_objectives(id) ON DELETE CASCADE,
                year smallint NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                target_value numeric NOT NULL,
                PRIMARY KEY (objective_id, year)
            );
            ALTER TABLE ndi.projects ADD COLUMN outputs text, ADD COLUMN outcomes text, ADD COLUMN capital_formation text, ADD COLUMN partners text,
                ADD COLUMN reporting_frequency varchar(9) CHECK (reporting_frequency IN ('monthly','quarterly','annual')),
                ADD COLUMN plan_priority smallint CHECK (plan_priority BETWEEN 1 AND 99);
            ALTER TABLE ndi.plan_reports ADD COLUMN missed_targets text, ADD COLUMN lessons text;

            ALTER TABLE ndi.development_plans ADD COLUMN risk_sustainability text, ADD COLUMN version smallint NOT NULL DEFAULT 1 CHECK (version > 0), ADD COLUMN first_approved_at timestamptz;
            UPDATE ndi.development_plans SET first_approved_at = approved_at WHERE approved_at IS NOT NULL;
            CREATE TABLE ndi.plan_versions (
                plan_id bigint NOT NULL REFERENCES ndi.development_plans(id) ON DELETE CASCADE,
                version smallint NOT NULL CHECK (version > 0),
                content jsonb NOT NULL,
                approved_by_name text, approved_at timestamptz NOT NULL,
                reason text NOT NULL CHECK (length(btrim(reason)) >= 5),
                replaced_by_sub varchar(64) NOT NULL, replaced_by_name text,
                replaced_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (plan_id, version)
            );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE ndi.plan_versions;
            ALTER TABLE ndi.development_plans DROP COLUMN first_approved_at, DROP COLUMN version, DROP COLUMN risk_sustainability;
            ALTER TABLE ndi.plan_reports DROP COLUMN lessons, DROP COLUMN missed_targets;
            ALTER TABLE ndi.projects DROP COLUMN plan_priority, DROP COLUMN reporting_frequency, DROP COLUMN partners, DROP COLUMN capital_formation, DROP COLUMN outcomes, DROP COLUMN outputs;
            DROP TABLE ndi.plan_objective_targets;
            ALTER TABLE ndi.plan_objectives DROP COLUMN baseline_year, DROP COLUMN baseline_value;
            UPDATE ndi.plan_issues SET kind = 'problem' WHERE kind = 'risk';
            ALTER TABLE ndi.plan_issues DROP CONSTRAINT plan_issues_kind_check, ADD CONSTRAINT plan_issues_kind_check CHECK (kind IN ('problem','opportunity')),
                DROP COLUMN affected_groups, DROP COLUMN root_causes;
            DELETE FROM ndi.evidence_links WHERE work_task_id IS NOT NULL;
            ALTER TABLE ndi.evidence_links DROP COLUMN work_task_id;
            ALTER TABLE ndi.evidence_links ADD CONSTRAINT evidence_links_one_owner CHECK (num_nonnulls(observation_id, item_fact_id, asset_id, risk_id, community_organization_id, project_id, project_report_id, social_audit_id, governance_document_id) = 1);
            DROP TABLE ndi.work_tasks; DROP TABLE ndi.work_items;
            SQL);
    }
};
