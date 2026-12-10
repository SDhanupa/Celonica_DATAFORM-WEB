<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CEYCODE Standard v1.0 identity fields from "CEYCODE_Complete_Administration_Database_v1.xlsx".
// CEYCODE is a separate 6-character identity; ccode / code keep their existing meaning.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->string('ceycode', 6)->nullable()->unique()->after('code');
            $table->string('parent_ceycode', 6)->nullable()->index()->after('ceycode');
            $table->string('namespace', 2)->nullable()->after('parent_ceycode');
            $table->unsignedTinyInteger('cey_level')->nullable()->after('namespace');
            $table->text('canonical_en')->nullable()->after('cey_level');
            $table->string('mnemonic', 2)->nullable()->after('canonical_en');
            $table->string('serial36', 3)->nullable()->after('mnemonic');
            $table->string('legacy_code', 64)->nullable()->after('serial36');
            $table->string('source_code', 64)->nullable()->after('legacy_code');
            $table->string('code_status', 40)->nullable()->after('source_code');
            $table->string('verification_status', 20)->nullable()->index()->after('code_status');
            $table->text('validation_notes')->nullable()->after('verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->dropUnique(['ceycode']);
            $table->dropIndex(['parent_ceycode']);
            $table->dropIndex(['verification_status']);
            $table->dropColumn(['ceycode', 'parent_ceycode', 'namespace', 'cey_level', 'canonical_en', 'mnemonic',
                'serial36', 'legacy_code', 'source_code', 'code_status', 'verification_status', 'validation_notes']);
        });
    }
};
