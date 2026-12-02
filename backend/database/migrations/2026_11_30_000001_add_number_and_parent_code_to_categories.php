<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * number      = the category's own Excel number      e.g. 1.10.1.1701
 * parent_code = the parent category's Excel number    e.g. 1.10.1
 *
 * parent_id is unchanged and remains the real link (parent's database id).
 * Both new columns are filled from existing data; no rows are added or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('number', 64)->nullable()->after('slug');
            $table->string('parent_code', 64)->nullable()->after('parent_id');
            $table->unique('number');
            $table->index('parent_code');
        });

        // 1. Own number from numbered slugs: location-1-10-1 -> 1.10.1
        DB::statement(<<<'SQL'
            UPDATE categories
               SET number = replace(substr(slug, 10), '-', '.')
             WHERE slug ~ '^location-[0-9]+(-[0-9]+)*$'
        SQL);

        // 2. Categories added from the admin page (random slug) whose code is a number: use it
        DB::statement(<<<'SQL'
            UPDATE categories c
               SET number = c.code
             WHERE c.number IS NULL
               AND c.code ~ '^[0-9]+(\.[0-9]+)*$'
               AND NOT EXISTS (SELECT 1 FROM categories o WHERE o.number = c.code)
        SQL);

        // 3. parent_code = the parent's number
        DB::statement(<<<'SQL'
            UPDATE categories c
               SET parent_code = p.number
              FROM categories p
             WHERE p.id = c.parent_id
        SQL);
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['number']);
            $table->dropIndex(['parent_code']);
            $table->dropColumn(['number', 'parent_code']);
        });
    }
};
