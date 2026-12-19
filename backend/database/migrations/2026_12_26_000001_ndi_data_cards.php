<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Universal Data Card (CEYSTEM UI/UX Developer Guideline v1.0):
 *
 *  - media_register: the pictures of an Administration item with who made them, their licence and their alternative text (§7).
 *    A picture is shown to everybody only after the steward approves it; one approved picture per item is its main one.
 *  - factor_mappings: a link from an item to an official document, its law, regulation or circular (§8 Legal), proposed and
 *    reviewed like every other link.
 *
 *    Pictures found in an open catalogue by an exact scientific name carry their basis and are shown as not checked until the
 *    steward decides; a picture a person sends is shown only after that decision.
 *  - factor_parents: the parent of items the master leaves without one, read from their own classification code. The master
 *    stays as it is; factor_links is both together.
 *  - capitals and pillars get the guideline's codes (§10, §11) and say where their names come from.
 *
 * The answers "Yes / No / Not sure" need no table: they are the Rapid Fire answers in public.village_topic_answers.
 */
return new class extends Migration
{
    public function up(): void
    {
        $steward = "(SELECT coalesce(current_setting('ndi.steward', true), '') = '1')";
        $sub = "(SELECT nullif(current_setting('ndi.sub', true), ''))";
        DB::unprepared(<<<SQL
            CREATE TABLE ndi.media_register (
                id bigserial PRIMARY KEY,
                ceycode varchar(6) NOT NULL,
                path varchar(120) NOT NULL UNIQUE CHECK (path ~ '^cards/[0-9a-f-]+[.](jpg|png|webp)$'),
                sha256 char(64) NOT NULL,
                mime varchar(20) NOT NULL CHECK (mime IN ('image/jpeg','image/png','image/webp')),
                width smallint NOT NULL CHECK (width > 0), height smallint NOT NULL CHECK (height > 0), size_bytes integer NOT NULL CHECK (size_bytes > 0),
                alt_text text NOT NULL CHECK (length(btrim(alt_text)) BETWEEN 3 AND 300),
                owner text NOT NULL CHECK (length(btrim(owner)) BETWEEN 2 AND 200),
                source text CHECK (length(btrim(source)) BETWEEN 1 AND 500),
                licence_version varchar(40), licence_url text CHECK (licence_url ~* '^https?://'),
                origin varchar(10) NOT NULL DEFAULT 'person' CHECK (origin IN ('person','catalogue')),
                basis text CHECK (origin <> 'catalogue' OR length(btrim(coalesce(basis, ''))) > 0),
                licence varchar(16) NOT NULL CHECK (licence IN ('own_work','permission','government','public_domain','cc_by','cc_by_sa')),
                status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
                is_primary boolean NOT NULL DEFAULT false CHECK (NOT is_primary OR status = 'approved'),
                added_by_sub varchar(64) NOT NULL, added_by_name text,
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz,
                review_note text CHECK (status <> 'rejected' OR length(btrim(coalesce(review_note, ''))) > 0),
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (status = 'pending' OR reviewed_at IS NOT NULL)
            );
            CREATE UNIQUE INDEX media_register_primary ON ndi.media_register (ceycode) WHERE is_primary;
            CREATE UNIQUE INDEX media_register_once ON ndi.media_register (ceycode, sha256) WHERE status <> 'rejected';
            CREATE INDEX media_register_item ON ndi.media_register (ceycode, status);
            ALTER TABLE ndi.media_register ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.media_register FOR SELECT TO ndi_web USING (status = 'approved' OR (status = 'pending' AND origin = 'catalogue') OR $steward OR added_by_sub = $sub);
            CREATE POLICY ndi_add ON ndi.media_register FOR INSERT TO ndi_web WITH CHECK (status = 'pending' AND origin = 'person' AND added_by_sub = $sub);
            CREATE POLICY ndi_steward ON ndi.media_register TO ndi_web USING ($steward) WITH CHECK ($steward);

            ALTER TABLE ndi.factor_mappings ADD COLUMN governance_document_id bigint REFERENCES ndi.governance_documents(id),
                DROP CONSTRAINT factor_mappings_target_type_check, DROP CONSTRAINT factor_mappings_check, DROP CONSTRAINT factor_mappings_unique_target;
            ALTER TABLE ndi.factor_mappings
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital','pillar','sdg_target','component','indicator','document')),
                ADD CONSTRAINT factor_mappings_check CHECK (
                    (target_type = 'capital') = (capital_id IS NOT NULL) AND (target_type = 'pillar') = (pillar_id IS NOT NULL) AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)
                    AND (target_type = 'component') = (target_ceycode IS NOT NULL) AND (target_type = 'indicator') = (indicator_id IS NOT NULL) AND (target_type = 'document') = (governance_document_id IS NOT NULL)),
                ADD CONSTRAINT factor_mappings_unique_target UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, target_ceycode, indicator_id, governance_document_id, relation_type);
            CREATE TABLE ndi.factor_parents (
                ceycode varchar(6) PRIMARY KEY,
                parent_ceycode varchar(6) NOT NULL CHECK (parent_ceycode <> ceycode),
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX factor_parents_parent ON ndi.factor_parents (parent_ceycode);
            ALTER TABLE ndi.factor_parents ENABLE ROW LEVEL SECURITY;
            CREATE POLICY ndi_read ON ndi.factor_parents FOR SELECT TO ndi_web USING (true);
            CREATE POLICY ndi_steward ON ndi.factor_parents TO ndi_web USING ($steward) WITH CHECK ($steward);
            CREATE VIEW ndi.factor_links WITH (security_invoker = true) AS
                SELECT ceycode, parent_ceycode, false AS by_code FROM public.administrations WHERE ceycode IS NOT NULL AND parent_ceycode IS NOT NULL
                UNION ALL SELECT ceycode, parent_ceycode, true FROM ndi.factor_parents;

            ALTER TABLE ndi.capitals ADD COLUMN ref_code varchar(8) UNIQUE;
            ALTER TABLE ndi.pillars ADD COLUMN ref_code varchar(8) UNIQUE;
            UPDATE ndi.capitals SET ref_code = 'CAP-' || lpad(sort_order::text, 2, '0');
            UPDATE ndi.pillars SET ref_code = 'PIL-' || lpad(sort_order::text, 2, '0');
            -- Names a steward has already changed carry another version and stay.
            UPDATE ndi.capitals SET framework_version = 'Guideline v1.0 (10)' WHERE framework_version = 'proposal-1.0';
            UPDATE ndi.pillars SET framework_version = 'Circular 7/2025 (7.2.3)' WHERE framework_version = 'proposal-1.0';

            CREATE INDEX factor_mappings_document ON ndi.factor_mappings (governance_document_id) WHERE governance_document_id IS NOT NULL;
            SQL);
        \App\Services\Ndi\FactorParents::refresh();
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE ndi.media_register;
            DROP VIEW ndi.factor_links;
            DROP TABLE ndi.factor_parents;
            UPDATE ndi.capitals SET framework_version = 'proposal-1.0' WHERE framework_version = 'Guideline v1.0 (10)';
            UPDATE ndi.pillars SET framework_version = 'proposal-1.0' WHERE framework_version = 'Circular 7/2025 (7.2.3)';
            ALTER TABLE ndi.capitals DROP COLUMN ref_code;
            ALTER TABLE ndi.pillars DROP COLUMN ref_code;
            DELETE FROM ndi.factor_mappings WHERE target_type = 'document';
            ALTER TABLE ndi.factor_mappings DROP CONSTRAINT factor_mappings_target_type_check, DROP CONSTRAINT factor_mappings_check, DROP CONSTRAINT factor_mappings_unique_target;
            ALTER TABLE ndi.factor_mappings DROP COLUMN governance_document_id;
            ALTER TABLE ndi.factor_mappings
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital','pillar','sdg_target','component','indicator')),
                ADD CONSTRAINT factor_mappings_check CHECK (
                    (target_type = 'capital') = (capital_id IS NOT NULL) AND (target_type = 'pillar') = (pillar_id IS NOT NULL) AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)
                    AND (target_type = 'component') = (target_ceycode IS NOT NULL) AND (target_type = 'indicator') = (indicator_id IS NOT NULL)),
                ADD CONSTRAINT factor_mappings_unique_target UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, target_ceycode, indicator_id, relation_type);
            SQL);
    }
};
