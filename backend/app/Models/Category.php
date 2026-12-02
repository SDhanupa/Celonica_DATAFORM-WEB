<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'number',
        'parent_id',
        'slug',
        'name_en',
        'name_si',
        'name_ta',
        'description_en',
        'description_si',
        'description_ta',
        'image_path',
        'sort_order',
    ];

    /**
     * parent_code always mirrors the parent's Excel number. It is never set by hand:
     * it is derived from parent_id whenever a category is created or moved.
     */
    protected static function booted(): void
    {
        static::saving(function (Category $category) {
            if (! $category->exists || $category->isDirty('parent_id')) {
                $category->parent_code = $category->parent_id
                    ? static::whereKey($category->parent_id)->value('number')
                    : null;
            }
        });

        static::updated(function (Category $category) {
            if ($category->wasChanged('number')) {
                static::where('parent_id', $category->id)->update(['parent_code' => $category->number]);
            }
        });
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort_order');
    }

    public function questions()
    {
        return $this->hasMany(Question::class)->orderBy('sort_order');
    }

    public function getAncestorsAttribute()
    {
        $ancestors = collect();
        $parent = $this->parent;
        
        while ($parent) {
            $ancestors->prepend($parent);
            $parent = $parent->parent;
        }
        
        return $ancestors;
    }
}
