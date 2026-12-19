<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AI mapping suggestions (Proposal §16): every model call is recorded with its input fingerprint, output, the items
 * validation dropped, and token use, so a reviewer can see exactly where a suggested mapping came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ndi.ai_suggestion_runs (
                id bigserial PRIMARY KEY,
                ceycode varchar(6) NOT NULL,
                method varchar(40) NOT NULL,
                model varchar(80) NOT NULL,
                input_hash char(64) NOT NULL,
                status varchar(20) NOT NULL CHECK (status IN ('ok', 'refused', 'truncated', 'invalid', 'error')),
                suggestions jsonb NOT NULL DEFAULT '[]',
                dropped jsonb NOT NULL DEFAULT '[]',
                error text,
                input_tokens integer, output_tokens integer, cache_read_tokens integer, cache_write_tokens integer,
                duration_ms integer,
                actor_sub varchar(80), actor_name varchar(200),
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX ai_suggestion_runs_lookup ON ndi.ai_suggestion_runs (ceycode, input_hash, created_at DESC);
            ALTER TABLE ndi.factor_mappings ADD COLUMN suggestion_run_id bigint REFERENCES ndi.ai_suggestion_runs(id);
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE ndi.factor_mappings DROP COLUMN IF EXISTS suggestion_run_id; DROP TABLE IF EXISTS ndi.ai_suggestion_runs;');
    }
};
