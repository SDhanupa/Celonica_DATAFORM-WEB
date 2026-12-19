<?php

namespace App\Services\Ndi;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An Administration factor and everything below it, read from the parent links (FactorParents adds those the master lacks). A child's CEYCODE does not start with its
 * parent's in this master, so matching on the code's first characters finds only the factor itself.
 */
class FactorTree
{
    private const BELOW = 'WITH RECURSIVE below AS (SELECT ?::varchar AS ceycode UNION SELECT l.ceycode FROM ndi.factor_links l JOIN below b ON l.parent_ceycode = b.ceycode) SELECT ceycode FROM below';

    /** Keeps rows whose CEYCODE is the factor or lies below it. $column is a trusted expression, never user input. */
    public static function within(Builder $query, string $column, string $ceycode): Builder
    {
        return $query->whereRaw("$column IN (" . self::BELOW . ')', [$ceycode]);
    }

    /** @return array<string, int> the factor and everything below it, as keys */
    public static function codes(string $ceycode): array
    {
        return array_flip(array_column(DB::select(self::BELOW, [$ceycode]), 'ceycode'));
    }

    /** @return list<int> indicators classified under the factor or below it, or linked there by an approved mapping in force */
    public static function indicators(string $ceycode): array
    {
        return DB::table('ndi.indicators as i')->where(fn (Builder $w) => self::within($w, 'i.ceycode', $ceycode)
            // Not tied to each indicator row, so the branch is walked once and not once per indicator.
            ->orWhereIn('i.id', fn (Builder $e) => self::within($e->select('m.indicator_id')->from('ndi.factor_mappings as m')->whereNotNull('m.indicator_id')->where('m.status', 'approved')
                ->whereRaw('(m.valid_to IS NULL OR m.valid_to >= current_date)'), 'm.ceycode', $ceycode)))->pluck('i.id')->map(fn ($id) => (int) $id)->all();
    }
}
