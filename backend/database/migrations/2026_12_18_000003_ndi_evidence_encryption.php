<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Evidence files are encrypted at rest (App\Services\Ndi\EvidenceVault); null scheme = a plaintext file from before. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE ndi.evidence ADD COLUMN encryption varchar(20), ADD COLUMN key_id char(16),
                ADD CONSTRAINT evidence_encryption_check CHECK ((encryption IS NULL) = (key_id IS NULL));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE ndi.evidence DROP CONSTRAINT IF EXISTS evidence_encryption_check, DROP COLUMN IF EXISTS encryption, DROP COLUMN IF EXISTS key_id;');
    }
};
