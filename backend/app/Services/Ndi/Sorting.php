<?php

namespace App\Services\Ndi;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/** Lists sorted by a column the reader chose (UI/UX §12): "?sort=name" or "?sort=-name". Only the named columns can be used. */
class Sorting
{
    /** @param array<string, string> $columns name in the address => trusted SQL expression */
    public static function by(Builder $query, Request $request, array $columns): Builder
    {
        $sort = (string) $request->query('sort', '');
        $column = $columns[ltrim($sort, '-')] ?? null;
        // Empty values last either way; the list's own order follows and settles ties.
        return $column === null ? $query : $query->orderByRaw("$column " . (str_starts_with($sort, '-') ? 'DESC' : 'ASC') . ' NULLS LAST');
    }

    /** A worded scale in its own order instead of the alphabet's. */
    public static function scale(string $column, string ...$codes): string
    {
        return "array_position(ARRAY['" . implode("','", $codes) . "']::text[], $column::text)";
    }
}
