<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Praja Shakthi rules: circular PS/DASA/Circular/7/2025 (22 August 2025) and the Community Development Council
 * guideline PS/DAD/PSS/01/25/G (10 September 2025), called C and G below.
 *
 *  - members: the three groups (G3.1), what the composition rules count (G3.2, G5, G6), why a membership ended (G18.2).
 *  - nominations: nomination → executive committee's recommendation → Divisional Coordinating Committee's decision (G7.4–7.8).
 *  - meetings: yearly calendar, venue, attendance and quorum (G15–G17). complaints: G19.
 *  - social audits during and after a project, with public satisfaction (G21). plan reports: monthly, quarterly, yearly (G10.8).
 *  - plan problems: dimension of multidimensional poverty (C1.3, C10.2); objectives: empowerment or protection (C10.3).
 *  - boundary decisions: which GN division keeps ground that two boundaries claim (Proposal §11). NDI's own map copy only.
 *
 * Nominations and complaints name people: the database lets a row through only for the steward, someone with restricted
 * access to that GN division, or the person who sent it. A complaint sent without a name stores nobody.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mine = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1') OR ndi.rls_in_scope(gn_code, 'restricted') OR submitted_by_sub = (SELECT nullif(current_setting('ndi.sub', true), ''))";
        DB::unprepared(<<<SQL
            ALTER TABLE ndi.cdc_roles
                ADD COLUMN member_group varchar(10) CHECK (member_group IN ('executive','community','strategic'));
            ALTER TABLE ndi.cdc_members
                ADD COLUMN gender varchar(6) CHECK (gender IN ('female','male','other')),
                ADD COLUMN birth_year smallint CHECK (birth_year BETWEEN 1900 AND 2100),
                ADD COLUMN resident boolean,
                ADD COLUMN village text,
                ADD COLUMN represents text[] NOT NULL DEFAULT '{}' CHECK (represents <@ ARRAY['very_poor','well_off','religious_group','ethnic_group','special_group','economic_activity','academic','senior_management','business','employee','retired','overseas']),
                ADD COLUMN letter_on date,
                ADD COLUMN letter_ref text,
                ADD COLUMN end_reason varchar(24) CHECK (end_reason IN ('collective_responsibility','convicted','death','resigned','moved_away','absent','term_ended','transferred')),
                ADD COLUMN end_note text;

            ALTER TABLE ndi.cdc_meetings
                ADD COLUMN status varchar(9) NOT NULL DEFAULT 'held' CHECK (status IN ('planned','held','cancelled')),
                ADD COLUMN kind varchar(8) NOT NULL DEFAULT 'regular' CHECK (kind IN ('regular','special')),
                ADD COLUMN start_time time,
                ADD COLUMN venue text,
                ADD COLUMN venue_type varchar(16) CHECK (venue_type IN ('community_hall','school','society_hall','multipurpose','government','temporary','other')),
                ADD COLUMN others_present integer CHECK (others_present >= 0),
                ADD COLUMN members_total smallint CHECK (members_total >= 0),
                ADD COLUMN members_present smallint CHECK (members_present >= 0),
                ADD COLUMN quorate boolean,
                ADD CHECK (members_present IS NULL OR members_present <= members_total),
                ADD CHECK ((quorate IS NULL) = (members_total IS NULL));
            CREATE TABLE ndi.cdc_attendance (
                meeting_id bigint NOT NULL REFERENCES ndi.cdc_meetings(id) ON DELETE CASCADE,
                member_id bigint NOT NULL REFERENCES ndi.cdc_members(id) ON DELETE CASCADE,
                attendance varchar(8) NOT NULL CHECK (attendance IN ('present','excused','absent')),
                PRIMARY KEY (meeting_id, member_id)
            );
            CREATE INDEX cdc_attendance_member ON ndi.cdc_attendance (member_id);

            CREATE TABLE ndi.cdc_nominations (
                id bigserial PRIMARY KEY,
                cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
                gn_code varchar(20) NOT NULL,
                member_group varchar(10) NOT NULL CHECK (member_group IN ('community','strategic')),
                person_name text NOT NULL CHECK (length(btrim(person_name)) > 0),
                gender varchar(6) CHECK (gender IN ('female','male','other')),
                birth_year smallint CHECK (birth_year BETWEEN 1900 AND 2100),
                resident boolean NOT NULL,
                village text,
                represents text[] NOT NULL DEFAULT '{}',
                reason text NOT NULL CHECK (length(btrim(reason)) >= 10),
                status varchar(16) NOT NULL DEFAULT 'received' CHECK (status IN ('received','recommended','not_recommended','appointed','declined')),
                submitted_by_sub varchar(64) NOT NULL, submitted_by_name text,
                committee_by_sub varchar(64), committee_by_name text, committee_at timestamptz, committee_note text,
                decided_by_sub varchar(64), decided_by_name text, decided_at timestamptz, decision_note text,
                member_id bigint REFERENCES ndi.cdc_members(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (member_group <> 'community' OR resident),
                CHECK (status NOT IN ('not_recommended') OR length(btrim(coalesce(committee_note, ''))) > 0),
                CHECK (status <> 'declined' OR length(btrim(coalesce(decision_note, ''))) > 0)
            );
            CREATE UNIQUE INDEX cdc_nominations_open ON ndi.cdc_nominations (cdc_id, lower(btrim(person_name))) WHERE status IN ('received','recommended','not_recommended');

            CREATE TABLE ndi.cdc_complaints (
                id bigserial PRIMARY KEY,
                reference varchar(12) NOT NULL UNIQUE,
                cdc_id bigint NOT NULL REFERENCES ndi.cdcs(id) ON DELETE CASCADE,
                gn_code varchar(20) NOT NULL,
                body text NOT NULL CHECK (length(btrim(body)) >= 10),
                submitted_by_sub varchar(64), submitted_by_name text,
                status varchar(9) NOT NULL DEFAULT 'open' CHECK (status IN ('open','in_review','resolved','dismissed')),
                action_taken text, reply text,
                handled_by_sub varchar(64), handled_by_name text, handled_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (status NOT IN ('resolved','dismissed') OR length(btrim(coalesce(action_taken, ''))) > 0),
                CHECK (status NOT IN ('resolved','dismissed') OR submitted_by_sub IS NULL OR length(btrim(coalesce(reply, ''))) > 0)
            );
            CREATE INDEX cdc_complaints_cdc ON ndi.cdc_complaints (cdc_id, status);
            ALTER TABLE ndi.cdc_nominations ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.cdc_nominations TO ndi_web USING ($mine);
            ALTER TABLE ndi.cdc_complaints ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_scope ON ndi.cdc_complaints TO ndi_web USING ($mine) WITH CHECK (true);

            ALTER TABLE ndi.social_audits
                ADD COLUMN stage varchar(6) CHECK (stage IN ('during','after')),
                ADD COLUMN satisfaction_pct smallint CHECK (satisfaction_pct BETWEEN 0 AND 100);

            ALTER TABLE ndi.plan_issues
                ADD COLUMN poverty_dimension varchar(16) CHECK (poverty_dimension IN ('living_standard','education','health')),
                ADD COLUMN affected_households integer CHECK (affected_households >= 0);
            ALTER TABLE ndi.plan_objectives
                ADD COLUMN approach varchar(11) CHECK (approach IN ('empowerment','protection'));
            CREATE TABLE ndi.plan_reports (
                id bigserial PRIMARY KEY,
                plan_id bigint NOT NULL REFERENCES ndi.development_plans(id) ON DELETE CASCADE,
                kind varchar(9) NOT NULL CHECK (kind IN ('monthly','quarterly','annual')),
                period_from date NOT NULL,
                period_to date NOT NULL CHECK (period_to > period_from),
                figures jsonb NOT NULL,
                achievements text NOT NULL CHECK (length(btrim(achievements)) > 0),
                issues text, next_steps text,
                submitted_by_sub varchar(64) NOT NULL, submitted_by_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (plan_id, kind, period_from)
            );

            CREATE TABLE ndi.boundary_decisions (
                gn_a varchar(20) NOT NULL, gn_b varchar(20) NOT NULL CHECK (gn_a < gn_b),
                keeps varchar(20) NOT NULL CHECK (keeps IN (gn_a, gn_b)),
                note text NOT NULL CHECK (length(btrim(note)) >= 10),
                decided_by_sub varchar(64) NOT NULL, decided_by_name text,
                decided_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (gn_a, gn_b)
            );
            -- A decision is checked against the overlaps and changes them at once.
            GRANT INSERT, DELETE ON ndi.boundary_overlaps TO ndi_web;
            -- Census rows loaded after the sources were registered never got theirs, so screens showed the table name.
            UPDATE ndi.observations SET source_id = (SELECT id FROM ndi.data_sources WHERE code = 'CENSUS-' || period) WHERE source_table = 'p_gns' AND source_id IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE INSERT, DELETE ON ndi.boundary_overlaps FROM ndi_web;
            DROP TABLE ndi.boundary_decisions;
            DROP TABLE ndi.plan_reports;
            ALTER TABLE ndi.plan_objectives DROP COLUMN approach;
            ALTER TABLE ndi.plan_issues DROP COLUMN poverty_dimension, DROP COLUMN affected_households;
            ALTER TABLE ndi.social_audits DROP COLUMN stage, DROP COLUMN satisfaction_pct;
            DROP TABLE ndi.cdc_complaints;
            DROP TABLE ndi.cdc_nominations;
            DROP TABLE ndi.cdc_attendance;
            ALTER TABLE ndi.cdc_meetings DROP COLUMN status, DROP COLUMN kind, DROP COLUMN start_time, DROP COLUMN venue, DROP COLUMN venue_type, DROP COLUMN others_present, DROP COLUMN members_total, DROP COLUMN members_present, DROP COLUMN quorate;
            ALTER TABLE ndi.cdc_members DROP COLUMN gender, DROP COLUMN birth_year, DROP COLUMN resident, DROP COLUMN village, DROP COLUMN represents, DROP COLUMN letter_on, DROP COLUMN letter_ref, DROP COLUMN end_reason, DROP COLUMN end_note;
            ALTER TABLE ndi.cdc_roles DROP COLUMN member_group;
            SQL);
    }
};
