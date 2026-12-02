<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration reference list (Location, Person, Organisation, Goods, Services, Knowledge)
// imported from "Administration .xlsx". CCODE is not unique in the source sheet, so it is indexed only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('administrations', function (Blueprint $table) {
            $table->id();
            $table->string('section', 40)->index();
            $table->string('ccode', 64)->nullable()->index();
            $table->string('code', 64)->nullable()->index();
            $table->text('name_si')->nullable();
            $table->text('name_en')->nullable();
            $table->text('name_ta')->nullable();
            $table->string('geo_level', 120)->nullable();
            $table->string('level', 20)->nullable()->index();
            $table->string('parent', 255)->nullable()->index();
            $table->text('extra_1')->nullable();
            $table->string('extra_2', 64)->nullable();
            $table->string('extra_3', 64)->nullable();
            $table->string('extra_4', 64)->nullable();
            $table->unsignedInteger('excel_row')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('administrations');
    }
};
