<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Administration extends Model
{
    public const FIELDS = ['section', 'category', 'province', 'district', 'ds', 'ccode', 'code', 'name_si', 'name_en', 'name_ta', 'geo_level', 'level', 'parent', 'extra_1', 'extra_2', 'extra_3', 'extra_4'];

    protected $fillable = [...self::FIELDS, 'excel_row'];
}
