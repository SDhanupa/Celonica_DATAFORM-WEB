<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Which category an Administration row belongs to (administrations.category_id -> categories.id).
 *
 * Only the Location section has categories. Three rules:
 *  - Places (category "GN", Level 1-4: province, district, DS, GN) belong to the category for their kind of place,
 *    e.g. Western -> 1.1.1.1 Provincial boundaries, Madampitiya -> 1.1.1.1.1.1.1 Grama Niladhari divisions.
 *    Their dotted code is not a category number (1.1.1.1.1 is Western, but category 1.1.1.1.1 is District boundaries).
 *  - Trees (code 1.10.1.*) are numbered differently in the two lists (admin 1.10.1.1809 Prunus persica is
 *    category 1.10.1.1812), so they link by name: the English (Latin) name, else the Sinhala name, and only when
 *    exactly one tree category has that name.
 *  - Every other Location row belongs to the category with the same number as its dotted code (1.1.10 Rocky regions).
 */
class AdministrationCategoryLink
{
    public const PLACE_CATEGORY = [
        'Level 1' => '1.1.1.1',
        'Level 2' => '1.1.1.1.1',
        'Level 3' => '1.1.1.1.1.1',
        'Level 4' => '1.1.1.1.1.1.1',
    ];

    public const TREE_BRANCH = '1.10.1.';

    private const IS_PLACE = "(coalesce(a.category, '') = 'GN' AND a.level IN ('Level 1','Level 2','Level 3','Level 4'))";

    /**
     * A name compared the same way everywhere: ignore case, hidden characters (zero-width, no-break space)
     * and repeated spaces. $expr is a column (a.name_en) or a ? placeholder.
     */
    private static function norm(string $expr): string
    {
        $hidden = '[\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00A0}[:space:]]+';
        $hidden = str_replace(['\x{', '}'], ['\u', ''], $hidden); // PostgreSQL regex escapes: ​
        return "lower(trim(regexp_replace(coalesce($expr, ''), '$hidden', ' ', 'g')))";
    }

    private static function isTree(array $row): bool
    {
        return str_starts_with(trim((string) ($row['code'] ?? '')), self::TREE_BRANCH);
    }

    /** The category id for one row (used when a row is saved in the admin page), or null. */
    public static function idFor(array $row): ?int
    {
        if (trim((string) ($row['section'] ?? '')) !== 'Location') return null;

        $level = trim((string) ($row['level'] ?? ''));
        if (trim((string) ($row['category'] ?? '')) === 'GN' && isset(self::PLACE_CATEGORY[$level])) {
            return self::idForNumber(self::PLACE_CATEGORY[$level]);
        }

        if (self::isTree($row)) {
            foreach (['name_en', 'name_si'] as $field) {
                $name = trim((string) ($row[$field] ?? ''));
                if ($name === '') continue;
                $ids = DB::table('categories')->where('number', 'like', self::TREE_BRANCH . '%')
                    ->whereRaw(self::norm($field) . ' = ' . self::norm('?::text'), [$name])
                    ->limit(2)->pluck('id');
                if ($ids->count() === 1) return (int) $ids->first();
            }
            return null;
        }

        return self::idForNumber($row['code'] ?? null);
    }

    public static function idForNumber(?string $number): ?int
    {
        if ($number === null || trim($number) === '') return null;
        $id = DB::table('categories')->where('number', trim($number))->value('id');
        return $id === null ? null : (int) $id;
    }

    /**
     * Link every Location row. Rows that already have a link keep it unless $relink is true, which recomputes
     * every Location row from the rules (and clears links the rules no longer support).
     */
    public static function linkAll(bool $relink = false): int
    {
        if ($relink) {
            DB::update("UPDATE administrations SET category_id = NULL WHERE section = 'Location' AND category_id IS NOT NULL");
        }
        $keep = $relink ? '' : 'AND a.category_id IS NULL';
        $tree = self::TREE_BRANCH . '%';
        $place = self::IS_PLACE;
        $placeCase = collect(self::PLACE_CATEGORY)
            ->map(fn ($number, $level) => "WHEN a.level = '{$level}' THEN '{$number}'")
            ->implode(' ');

        // places -> their kind of place
        $linked = DB::update("
            UPDATE administrations a SET category_id = c.id, updated_at = now()
              FROM categories c
             WHERE a.section = 'Location' AND {$place} AND c.number = CASE {$placeCase} END {$keep}");

        // everything except trees -> same number
        $linked += DB::update("
            UPDATE administrations a SET category_id = c.id, updated_at = now()
              FROM categories c
             WHERE a.section = 'Location' AND NOT {$place} AND a.code NOT LIKE ? AND c.number = a.code {$keep}", [$tree]);

        // trees -> by English name, else Sinhala name, only when exactly one tree category has it
        $linked += DB::update("
            WITH cat AS (SELECT id, " . self::norm('name_en') . " AS en, " . self::norm('name_si') . " AS si
                           FROM categories WHERE number LIKE ?),
                 en1 AS (SELECT en, min(id) AS id FROM cat WHERE en <> '' GROUP BY en HAVING count(*) = 1),
                 si1 AS (SELECT si, min(id) AS id FROM cat WHERE si <> '' GROUP BY si HAVING count(*) = 1),
                 pick AS (
                    SELECT a.id, coalesce(e.id, s.id) AS category_id
                      FROM administrations a
                      LEFT JOIN en1 e ON e.en = " . self::norm('a.name_en') . "
                      LEFT JOIN si1 s ON s.si = " . self::norm('a.name_si') . "
                     WHERE a.section = 'Location' AND NOT {$place} AND a.code LIKE ? {$keep})
            UPDATE administrations a SET category_id = p.category_id, updated_at = now()
              FROM pick p WHERE a.id = p.id AND p.category_id IS NOT NULL", [$tree, $tree]);

        return $linked;
    }
}
