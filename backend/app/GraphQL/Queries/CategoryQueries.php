<?php

namespace App\GraphQL\Queries;

use App\Models\Category;
use GraphQL\Type\Definition\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class CategoryQueries
{
    public function categories($rootValue, array $args, GraphQLContext $context, ResolveInfo $resolveInfo)
    {
        // Get all root categories (parent_id is null) ordered by sort_order
        return Category::whereNull('parent_id')->orderBy('sort_order')->get();
    }

    public function categoryBySlug($rootValue, array $args, GraphQLContext $context, ResolveInfo $resolveInfo)
    {
        return Category::where('slug', $args['slug'])->first();
    }

    /**
     * Returns a flat list of all descendants under a root slug,
     * with their full breadcrumb path string included.
     */
    public function categoriesByRootSlug($rootValue, array $args, GraphQLContext $context, ResolveInfo $resolveInfo)
    {
        $rootSlug = $args['rootSlug'];
        $root = Category::where('slug', $rootSlug)->first();
        if (!$root) return [];

        // Load ALL categories from DB at once (avoid N+1 queries) and group them by parent
        $allCategories = Category::all();
        $childrenByParent = $allCategories->groupBy('parent_id');

        $allDescendants = [];
        $this->collectDescendants($root, [], $allDescendants, $childrenByParent);
        return $allDescendants;
    }

    private function collectDescendants(Category $category, array $ancestorNames, array &$result, $childrenByParent): void
    {
        $path = array_merge($ancestorNames, [$category->name_en]);
        $result[] = [
            'id'         => (string) $category->id,
            'slug'       => $category->slug,
            'nameEn'     => $category->name_en ?? '',
            'nameSi'     => $category->name_si ?? $category->name_en ?? '',
            'nameTa'     => $category->name_ta ?? $category->name_en ?? '',
            'parentId'   => $category->parent_id ? (string) $category->parent_id : null,
            'breadcrumb' => implode(' > ', $path),
            'depth'      => count($ancestorNames),
        ];
        // Get children directly from the grouped collection
        $children = $childrenByParent->get($category->id, collect())->sortBy('sort_order');
        foreach ($children as $child) {
            $this->collectDescendants($child, $path, $result, $childrenByParent);
        }
    }

    public function progress($category, array $args, GraphQLContext $context, ResolveInfo $resolveInfo)
    {
        try {
            $user = request()->get('current_user');
            if (!$user) {
                return null;
            }

            $roles = $user['realm_roles'] ?? [];
            if (in_array('super_admin', $roles) || in_array('admin', $roles) || in_array('moderator', $roles)) {
                return null; 
            }

            // Handle both array representation and eloquent model
            $categoryId = (int) (is_array($category) ? $category['id'] : $category->id);
            return $this->progressByCategory($user->id)[$categoryId] ?? 100.0;
        } catch (\Throwable $e) {
            error_log('[CategoryQueries@progress] Error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Progress (0-100) of every category for one user, its whole subtree included, built once per
     * request. A page lists a category's children with their progress, and one category has
     * 3,800+ children: asking the database twice per child ran past PHP's 60 s limit (and once
     * its 512 MB memory limit), so the page got a 500. This is 3 queries for any number of children.
     * Categories without active questions are left out; the caller treats them as 100%.
     */
    public function progressByCategory($userId): array
    {
        static $cache = [];
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }

        $parentOf = Category::query()->pluck('parent_id', 'id')->all();

        $questions = (new \App\Models\Question())->getTable();
        $answers = (new \App\Models\UserAnswer())->getTable();

        $totals = \App\Models\Question::query()
            ->where('is_active', true)
            ->whereNotNull('category_id')
            ->groupBy('category_id')
            ->selectRaw('category_id, count(*) as n')
            ->pluck('n', 'category_id')->all();

        // Distinct answered questions per category. A question belongs to one category, so the
        // subtree sums below equal the distinct count over the whole subtree.
        $answered = \App\Models\UserAnswer::query()
            ->join($questions, "$questions.id", '=', "$answers.question_id")
            ->where("$answers.user_id", $userId)
            ->where("$questions.is_active", true)
            ->groupBy("$questions.category_id")
            ->selectRaw("$questions.category_id as category_id, count(distinct $answers.question_id) as n")
            ->pluck('n', 'category_id')->all();

        // Add each category's own numbers to itself and every ancestor.
        $sumTotal = [];
        $sumAnswered = [];
        foreach ($totals as $categoryId => $total) {
            $own = (int) ($answered[$categoryId] ?? 0);
            $id = (int) $categoryId;
            $seen = [];
            while ($id !== 0 && !isset($seen[$id])) { // $seen guards against a parent loop in the data
                $seen[$id] = true;
                $sumTotal[$id] = ($sumTotal[$id] ?? 0) + (int) $total;
                $sumAnswered[$id] = ($sumAnswered[$id] ?? 0) + $own;
                $id = (int) ($parentOf[$id] ?? 0);
            }
        }

        $progress = [];
        foreach ($sumTotal as $id => $total) {
            $progress[$id] = $total > 0 ? ($sumAnswered[$id] / $total) * 100 : 100.0;
        }
        return $cache[$userId] = $progress;
    }
}
