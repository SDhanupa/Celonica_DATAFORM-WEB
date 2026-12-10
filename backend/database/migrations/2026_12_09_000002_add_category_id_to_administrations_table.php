<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Link from an Administration row to its category (categories.id). Not the free-text `category` column ("GN").
// Filled by `php artisan administrations:link-categories` and on every save in the admin page.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('category')->constrained('categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('administrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
    }
};
