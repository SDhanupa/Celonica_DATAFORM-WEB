<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Parents for Location items the master leaves without one. (In the other components the codes do not settle it.) The item's own classification code names its parent: 1.10.2.4 lies in 1.10.2.
 * A parent is taken only when exactly one item has that code one level up. Where the master uses a code twice,
 * a person chose (database/data/ndi_parent_choices.txt); what is left stays in the list "without a parent". Kept beside the master, which is never changed, and dropped once the master has its own.
 */
class FactorParents
{
    private const CHOICES = 'data/ndi_parent_choices.txt';

    /** @return int how many items have a parent here */
    public static function refresh(): int
    {
        return DB::transaction(function () {
            DB::delete('DELETE FROM ndi.factor_parents');
            $n = 0;
            foreach (file(database_path(self::CHOICES), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if ($line[0] === '#') continue;
                [$item, $parent] = explode('|', $line);
                // Only while the master has no parent of its own and both items still exist.
                $n += DB::affectingStatement('INSERT INTO ndi.factor_parents (ceycode, parent_ceycode) SELECT a.ceycode, p.ceycode FROM public.administrations a, public.administrations p WHERE a.ceycode = ? AND p.ceycode = ? AND a.parent_ceycode IS NULL', [$item, $parent]);
            }
            return $n + DB::affectingStatement(<<<'SQL'
                INSERT INTO ndi.factor_parents (ceycode, parent_ceycode)
                SELECT a.ceycode, min(p.ceycode) FROM public.administrations a
                JOIN public.administrations p ON p.section = a.section AND p.code = regexp_replace(a.code, '[.][^.]*$', '') AND p.cey_level = a.cey_level - 1 AND p.ceycode IS NOT NULL
                WHERE a.section = 'Location' AND a.ceycode IS NOT NULL AND a.parent_ceycode IS NULL AND a.cey_level > 1 AND a.code ~ '^[0-9]+([.][0-9]+)+$' AND NOT EXISTS (SELECT 1 FROM ndi.factor_parents f WHERE f.ceycode = a.ceycode)
                GROUP BY a.ceycode HAVING count(*) = 1
                SQL);
        });
    }

    /** The parent of one item, from the master or from its code. */
    public static function of(string $ceycode): ?object
    {
        return DB::selectOne('SELECT parent_ceycode, by_code FROM ndi.factor_links WHERE ceycode = ? ORDER BY by_code LIMIT 1', [$ceycode]);
    }
}
