<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database Architecture §5/§12 step 2 and Proposal §10: a versioned, read-only bridge to the Administration master.
 * public.administrations is never altered; ndi.admin_item_refs keeps every version of each row so links made by CEYCODE
 * stay traceable when a code, name or parent changes (code versioning with a stable internal id).
 * Proposal §16: machine suggestions for mappings carry a confidence score and are never approved without a person.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ndi.admin_item_refs (
                id bigserial PRIMARY KEY,
                admin_id bigint NOT NULL,                  -- public.administrations.id: the stable internal id
                version integer NOT NULL CHECK (version >= 1),
                ceycode varchar(6),
                parent_ceycode varchar(6),
                section varchar(40) NOT NULL,
                code varchar(64),
                level varchar(20),
                cey_level smallint,
                name_en text, name_si text, name_ta text,
                change_type varchar(10) NOT NULL CHECK (change_type IN ('added','changed','removed','restored')),
                changed_fields text[],
                valid_from timestamptz NOT NULL DEFAULT now(),
                valid_to timestamptz,
                sync_id bigint NOT NULL,
                UNIQUE (admin_id, version),
                CHECK (valid_to IS NULL OR valid_to >= valid_from)
            );
            -- At most one open version per Administration row (CEYCODE uniqueness is enforced by the master itself).
            CREATE UNIQUE INDEX admin_item_refs_current ON ndi.admin_item_refs (admin_id) WHERE valid_to IS NULL;
            CREATE INDEX admin_item_refs_ceycode ON ndi.admin_item_refs (ceycode);

            CREATE TABLE ndi.admin_ref_syncs (
                id bigserial PRIMARY KEY,
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                source_version text,
                rows_seen integer NOT NULL DEFAULT 0,
                added integer NOT NULL DEFAULT 0,
                changed integer NOT NULL DEFAULT 0,
                removed integer NOT NULL DEFAULT 0,
                restored integer NOT NULL DEFAULT 0,
                duplicate_ceycodes integer NOT NULL DEFAULT 0,
                actor_sub varchar(64),
                actor_name text
            );
            ALTER TABLE ndi.admin_item_refs ADD CONSTRAINT admin_item_refs_sync_fk FOREIGN KEY (sync_id) REFERENCES ndi.admin_ref_syncs(id);

            ALTER TABLE ndi.factor_mappings
                ADD COLUMN suggested boolean NOT NULL DEFAULT false,
                ADD COLUMN confidence numeric(4,3),
                ADD COLUMN suggestion_method varchar(40),
                ADD CONSTRAINT factor_mappings_suggestion_check CHECK (NOT suggested OR (confidence BETWEEN 0 AND 1 AND suggestion_method IS NOT NULL));

            -- Sinhala Capital names exactly as written in the Sinhala proposal, §7 (only where still empty).
            UPDATE ndi.capitals c SET name_si = v.si, updated_at = now()
            FROM (VALUES ('HUMAN','මානව ප්‍රාග්ධනය'), ('SOCIAL','සමාජ ප්‍රාග්ධනය'), ('NATURAL','ස්වභාවික ප්‍රාග්ධනය'), ('PHYSICAL','භෞතික ප්‍රාග්ධනය'),
                         ('ECONOMIC','ආර්ථික ප්‍රාග්ධනය'), ('INSTITUTIONAL','ආයතනික ප්‍රාග්ධනය'), ('CULTURAL','සංස්කෘතික ප්‍රාග්ධනය'), ('TECHNOLOGICAL','තාක්ෂණික ප්‍රාග්ධනය')) AS v(code, si)
            WHERE c.code = v.code AND coalesce(c.name_si, '') = '';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE ndi.factor_mappings DROP CONSTRAINT IF EXISTS factor_mappings_suggestion_check,
                DROP COLUMN IF EXISTS suggested, DROP COLUMN IF EXISTS confidence, DROP COLUMN IF EXISTS suggestion_method;
            DROP TABLE IF EXISTS ndi.admin_item_refs;
            DROP TABLE IF EXISTS ndi.admin_ref_syncs;
            SQL);
    }
};
