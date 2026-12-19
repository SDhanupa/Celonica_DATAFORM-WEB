<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Item profiles from the CEYSTEM component scraper workbooks (CEYSTEM_Location_*, CEYSTEM_Organisation_*):
 * one short description and up to two openly licensed photos per Administration item (App\Services\Ndi\ProfileImport).
 *
 * Like the knowledge base these are AI drafts: the public sees a profile only after the steward accepts it.
 * A photo is kept only with its licence and attribution, which are shown with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ndi.item_profiles (
                id bigserial PRIMARY KEY,
                batch_id bigint NOT NULL REFERENCES ndi.kb_batches(id),
                admin_id integer NOT NULL UNIQUE,
                ceycode varchar(6) NOT NULL,
                description text,
                key_facts jsonb NOT NULL DEFAULT '[]',
                source_title text,
                source_url text CHECK (source_url IS NULL OR source_url ~* '^https?://'),
                source_name text,
                retrieved_on date,
                ai_confidence numeric(4,3) CHECK (ai_confidence BETWEEN 0 AND 1),
                scraper_status varchar(24),
                images jsonb NOT NULL DEFAULT '[]',
                flags jsonb NOT NULL DEFAULT '{}',
                review_status varchar(10) NOT NULL DEFAULT 'pending' CHECK (review_status IN ('pending', 'accepted', 'rejected')),
                reviewed_by_sub varchar(64), reviewed_by_name text, reviewed_at timestamptz, review_note text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (review_status <> 'rejected' OR length(btrim(coalesce(review_note, ''))) > 0)
            );
            CREATE INDEX item_profiles_item ON ndi.item_profiles (ceycode);
            GRANT SELECT, INSERT, UPDATE, DELETE ON ndi.item_profiles TO ndi_web;
            GRANT USAGE, SELECT ON SEQUENCE ndi.item_profiles_id_seq TO ndi_web;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE ndi.item_profiles;');
    }
};
