<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Province / District / DS names on the GN rows of Administration data (category "GN"),
// taken from grama_niladharis (GN mapping) by CCODE.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->string('province', 120)->nullable()->index()->after('category');
            $table->string('district', 120)->nullable()->index()->after('province');
            $table->string('ds', 120)->nullable()->index()->after('district');
        });
    }

    public function down(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->dropColumn(['province', 'district', 'ds']);
        });
    }
};
