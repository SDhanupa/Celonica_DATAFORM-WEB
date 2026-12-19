<?php

namespace App\Services\RapidFire;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The playable rapid-fire topics: every leaf category, grouped into decks by
 * top-level category, minus the roots configured as not answerable from memory.
 * Each topic knows the Administration item behind it, so a round can show the same Data Card as the explorer.
 */
class TopicCatalog
{
    private const CACHE_KEY = 'rapid_fire_catalog_v3';
    private const CACHE_SECONDS = 600;

    /** @var array{byId: array<int, object>, children: array<int, int[]>}|null */
    private ?array $tree = null;

    /** Top-level categories that can be played, in curated order. */
    public function decks(): Collection
    {
        $excluded = config('rapid_fire.excluded_root_slugs', []);

        return collect($this->tree()['byId'])
            ->filter(fn ($c) => $c->parent_id === null && !in_array($c->slug, $excluded, true))
            ->sortBy('sort_order')
            ->values();
    }

    public function deckBySlug(string $slug): ?object
    {
        return $this->decks()->firstWhere('slug', $slug);
    }

    /** @return int[] leaf category ids under a deck root */
    public function leafIdsUnder(int $rootId): array
    {
        $children = $this->tree()['children'];
        $leaves = [];
        $stack = [$rootId];
        $seen = [];

        while ($stack) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue; // defends against a cycle in hand-edited data
            }
            $seen[$id] = true;

            if (empty($children[$id])) {
                if ($id !== $rootId) {
                    $leaves[] = $id;
                }
                continue;
            }
            foreach ($children[$id] as $child) {
                $stack[] = $child;
            }
        }

        return $leaves;
    }

    /** The topic an Administration item is asked about as, or null when villages are not asked about it. */
    public function topicOf(string $ceycode): ?int
    {
        // Rows of category "GN" are the areas themselves; they share one category and are nothing to ask about.
        $id = DB::table('public.administrations')->where('ceycode', $ceycode)->whereRaw("coalesce(category, '') <> 'GN'")->value('category_id');
        return $id !== null && in_array((int) $id, $this->allPlayableLeafIds(), true) ? (int) $id : null;
    }

    /**
     * The category a Data Card answer is saved under, or null. The client asked for Yes / No / Not sure on every Location item,
     * so this is wider than topicOf: any place or facility with a category, groups too. Rapid Fire still deals only topicOf.
     */
    public function answerableOf(string $ceycode): ?int
    {
        $id = DB::table('public.administrations')->where('ceycode', $ceycode)->where('section', 'Location')->whereRaw("coalesce(category, '') <> 'GN'")->value('category_id');
        return $id !== null ? (int) $id : null;
    }

    /** @return int[] every playable leaf id */
    public function allPlayableLeafIds(): array
    {
        return $this->decks()->flatMap(fn ($deck) => $this->leafIdsUnder($deck->id))->values()->all();
    }

    /** The card a player sees for one topic. */
    public function cardFor(int $categoryId): ?array
    {
        $byId = $this->tree()['byId'];
        $topic = $byId[$categoryId] ?? null;
        if (!$topic) {
            return null;
        }

        $parent = $topic->parent_id ? ($byId[$topic->parent_id] ?? null) : null;
        $root = $topic;
        $guard = 0;
        while ($root->parent_id && isset($byId[$root->parent_id]) && $guard++ < 25) {
            $root = $byId[$root->parent_id];
        }

        return [
            'id' => $topic->id,
            'slug' => $topic->slug,
            'path' => $this->pathSlugs($topic),
            'name_en' => self::displayName($topic->name_en),
            'name_si' => self::displayName($topic->name_si),
            'name_ta' => self::displayName($topic->name_ta),
            'context_en' => $parent && $parent->id !== $root->id ? self::displayName($parent->name_en) : null,
            'context_si' => $parent && $parent->id !== $root->id ? self::displayName($parent->name_si) : null,
            'context_ta' => $parent && $parent->id !== $root->id ? self::displayName($parent->name_ta) : null,
            'deck_slug' => $root->slug,
            'deck_name_en' => $root->name_en,
            'deck_name_si' => $root->name_si,
            'deck_name_ta' => $root->name_ta,
            'ceycode' => $topic->ceycode,
        ];
    }

    /**
     * Many topic names carry a classification code ("1633 - Crop Grading",
     * "A1 - …"). The code means nothing to a resident answering in two seconds.
     */
    public static function displayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $clean = preg_replace('/^\s*[A-Za-z]{0,3}\d+(?:\.\d+)*[a-z]?\s*[-–:.]\s*/u', '', $name);

        return trim($clean) !== '' ? trim($clean) : trim($name);
    }

    /** Slug path from the deck root, as the contribute pages route it. */
    private function pathSlugs(object $topic): string
    {
        $byId = $this->tree()['byId'];
        $slugs = [$topic->slug];
        $node = $topic;
        $guard = 0;
        while ($node->parent_id && isset($byId[$node->parent_id]) && $guard++ < 25) {
            $node = $byId[$node->parent_id];
            array_unshift($slugs, $node->slug);
        }

        return implode('/', $slugs);
    }

    private function tree(): array
    {
        if ($this->tree !== null) {
            return $this->tree;
        }

        $rows = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => collect(DB::select(<<<'SQL'
            SELECT c.id, c.parent_id, c.slug, c.name_en, c.name_si, c.name_ta, c.sort_order, a.ceycode
            FROM public.categories c
            -- A few topics have two or three items: the one with the topic's own name, otherwise the first.
            LEFT JOIN (SELECT DISTINCT ON (category_id) category_id, ceycode FROM public.administrations a JOIN public.categories k ON k.id = a.category_id
                       WHERE coalesce(a.category, '') <> 'GN' AND a.ceycode IS NOT NULL ORDER BY category_id, (lower(a.name_en) = lower(k.name_en)) DESC NULLS LAST, a.ceycode) a ON a.category_id = c.id
            SQL))
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'parent_id' => $r->parent_id === null ? null : (int) $r->parent_id,
                'slug' => $r->slug,
                'name_en' => $r->name_en,
                'name_si' => $r->name_si,
                'name_ta' => $r->name_ta,
                'sort_order' => (int) $r->sort_order,
                'ceycode' => $r->ceycode,
            ])
            ->all());

        $byId = [];
        $children = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = (object) $row;
            if ($row['parent_id'] !== null) {
                $children[$row['parent_id']][] = $row['id'];
            }
        }

        return $this->tree = ['byId' => $byId, 'children' => $children];
    }
}
