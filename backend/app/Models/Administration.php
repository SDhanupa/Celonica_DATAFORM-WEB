<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Administration extends Model
{
    public const FIELDS = ['section', 'category', 'province', 'district', 'ds', 'ccode', 'code', 'name_si', 'name_en', 'name_ta', 'geo_level', 'level', 'parent', 'extra_1', 'extra_2', 'extra_3', 'extra_4'];

    // Pending / Needs Review come from the CEYCODE workbook; admins set Verified in the admin page.
    public const STATUSES = ['Pending', 'Needs Review', 'Verified'];

    protected $fillable = [...self::FIELDS, 'excel_row', 'category_id', 'verification_status', 'verified_by', 'verified_at'];

    protected $casts = ['verified_at' => 'datetime'];

    // The admin who marked this row Verified.
    public function verifier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Admin::class, 'verified_by');
    }

    // The category this row belongs to (see App\Services\AdministrationCategoryLink).
    public function linkedCategory(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
}
