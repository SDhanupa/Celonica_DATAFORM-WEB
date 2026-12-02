<?php

namespace App\GraphQL\Mutations;

use App\Models\Category;
use GraphQL\Type\Definition\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class CategoryMutations
{
    private function ensureSuperAdmin()
    {
        $admin = request()->get('current_admin');
        if (!$admin || !in_array($admin->role, ['super_admin'])) {
            throw new \GraphQL\Error\Error('Super Admin access required');
        }
    }

    public function createCategory($_, array $args)
    {
        $this->ensureSuperAdmin();
        // Check for duplicate name
        $nameEn = $args['name_en'] ?? '';
        $nameSi = $args['name_si'] ?? '';
        $nameTa = $args['name_ta'] ?? '';
        
        $parentId = $args['parent_id'] ?? null;
        
        $query = Category::where('parent_id', $parentId)->where(function($q) use ($nameEn, $nameSi, $nameTa) {
            $q->where('name_en', $nameEn);
            if (!empty($nameSi)) {
                $q->orWhere('name_si', $nameSi);
            }
            if (!empty($nameTa)) {
                $q->orWhere('name_ta', $nameTa);
            }
        });
        
        if ($query->exists()) {
            throw new \GraphQL\Error\Error("Same category already added in this section");
        }

        $code = trim((string) ($args['code'] ?? ''));
        $args['code'] = $code === '' ? null : $code;
        $number = trim((string) ($args['number'] ?? ''));
        $args['number'] = $number === '' ? null : $number;

        if ($number !== '') {
            // Excel category number (e.g. 1.10.1.1701) -> slug location-1-10-1-1701,
            // the same format the location importers use.
            if (! preg_match('/^\d+(\.\d+)*$/D', $number)) {
                throw new \GraphQL\Error\Error("Number must look like 1.10.1.1701 (digits and dots only)");
            }
            $slug = 'location-' . str_replace('.', '-', $number);
            if (Category::where('number', $number)->orWhere('slug', $slug)->exists()) {
                throw new \GraphQL\Error\Error("Category number {$number} already exists");
            }

            // The number must sit directly under its parent's number (1.10.1.1701 under 1.10.1).
            $parentNumber = $parentId ? Category::whereKey($parentId)->value('number') : null;
            $expectedParent = str_contains($number, '.') ? substr($number, 0, strrpos($number, '.')) : null;
            if ($parentNumber !== null && $expectedParent !== $parentNumber) {
                throw new \GraphQL\Error\Error("Category number {$number} does not belong under parent {$parentNumber}");
            }

            $args['slug'] = $slug;
        } else {
            // No category number given: keep the previous unique slug tag
            $args['slug'] = \Illuminate\Support\Str::slug($nameEn) . '-' . uniqid();
        }

        // parent_code is filled automatically by the Category model from parent_id.
        unset($args['parent_code']);

        return Category::create($args);
    }

    public function updateCategory($_, array $args)
    {
        $this->ensureSuperAdmin();
        $category = Category::findOrFail($args['id']);
        if (array_key_exists('name_en', $args) && is_null($args['name_en'])) {
            $args['name_en'] = '';
        }
        if (array_key_exists('name_si', $args) && is_null($args['name_si'])) {
            $args['name_si'] = '';
        }
        if (array_key_exists('name_ta', $args) && is_null($args['name_ta'])) {
            $args['name_ta'] = '';
        }
        $category->update($args);
        return $category;
    }

    public function deleteCategory($_, array $args)
    {
        $this->ensureSuperAdmin();
        $category = Category::findOrFail($args['id']);
        $category->delete();
        return true;
    }
}
