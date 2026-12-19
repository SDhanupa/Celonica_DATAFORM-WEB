<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cross-component links (the "component grid"): one Administration item linked to related items in the other
 * components, e.g. Goods "seats / chairs" to Person "Carpenters and Joiners" and Services "upholstery repair".
 *
 * They are factor mappings with target_type 'component' and a second CEYCODE, so they share the proposal,
 * rationale, steward review, retirement and audit workflow of the Capital/Pillar/SDG mappings. A pair is stored once
 * (either direction) and read from both sides. The master itself is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE ndi.factor_mappings
                ADD COLUMN target_ceycode varchar(6),
                DROP CONSTRAINT factor_mappings_target_type_check,
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital', 'pillar', 'sdg_target', 'component')),
                DROP CONSTRAINT factor_mappings_check,
                ADD CONSTRAINT factor_mappings_check CHECK ((target_type = 'capital') = (capital_id IS NOT NULL)
                    AND (target_type = 'pillar') = (pillar_id IS NOT NULL)
                    AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)
                    AND (target_type = 'component') = (target_ceycode IS NOT NULL)),
                ADD CONSTRAINT factor_mappings_component_self CHECK (target_ceycode IS NULL OR target_ceycode <> ceycode),
                DROP CONSTRAINT factor_mappings_ceycode_capital_id_pillar_id_sdg_target_id__key,
                ADD CONSTRAINT factor_mappings_unique_target UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, target_ceycode, relation_type);
            -- A link between two items is one fact, whichever side proposed it.
            CREATE UNIQUE INDEX factor_mappings_component_pair ON ndi.factor_mappings (least(ceycode, target_ceycode), greatest(ceycode, target_ceycode), relation_type)
                WHERE target_type = 'component';
            CREATE INDEX factor_mappings_target_ceycode ON ndi.factor_mappings (target_ceycode) WHERE target_ceycode IS NOT NULL;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM ndi.factor_mappings WHERE target_type = 'component';
            DROP INDEX IF EXISTS ndi.factor_mappings_component_pair;
            DROP INDEX IF EXISTS ndi.factor_mappings_target_ceycode;
            ALTER TABLE ndi.factor_mappings
                DROP CONSTRAINT factor_mappings_unique_target,
                ADD CONSTRAINT factor_mappings_ceycode_capital_id_pillar_id_sdg_target_id__key UNIQUE NULLS NOT DISTINCT (ceycode, capital_id, pillar_id, sdg_target_id, relation_type),
                DROP CONSTRAINT factor_mappings_component_self,
                DROP CONSTRAINT factor_mappings_check,
                ADD CONSTRAINT factor_mappings_check CHECK ((target_type = 'capital') = (capital_id IS NOT NULL)
                    AND (target_type = 'pillar') = (pillar_id IS NOT NULL)
                    AND (target_type = 'sdg_target') = (sdg_target_id IS NOT NULL)),
                DROP CONSTRAINT factor_mappings_target_type_check,
                ADD CONSTRAINT factor_mappings_target_type_check CHECK (target_type IN ('capital', 'pillar', 'sdg_target')),
                DROP COLUMN target_ceycode;
        SQL);
    }
};
