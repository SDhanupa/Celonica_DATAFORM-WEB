<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Free-text category on Administration rows. "GN" marks the Location Level 4 rows
// whose CCODE is matched to a GN in grama_niladharis (GN mapping).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->string('category', 40)->nullable()->index()->after('section');
        });
    }

    public function down(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
