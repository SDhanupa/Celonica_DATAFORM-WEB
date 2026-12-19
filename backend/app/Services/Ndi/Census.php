<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Census figures copied from public.p_gns, which does not say which census they come from: the year given must fit the published results. */
class Census
{
    /** National population and the % under 15 and 65 and above (Department of Census and Statistics, CPH 2024 press release and final report, Table 3.3). */
    private const PUBLISHED = [
        '2012' => ['total' => 20_359_439, 'under15' => 25.2, 'over64' => 7.9],
        '2024' => ['total' => 21_781_800, 'under15' => 20.7, 'over64' => 12.6],
    ];

    /** The two censuses are about 4.6 points apart on both shares. */
    private const TOLERANCE = 1.5;

    private const AGES = ['POP_AGE_0_14', 'POP_AGE_15_59', 'POP_AGE_60_64', 'POP_AGE_65_PLUS'];

    /** Why these national sums cannot be the census of $year, or null when they fit. Not every division is needed. */
    public static function mismatch(string $year, array $sums): ?string
    {
        $known = self::PUBLISHED[$year] ?? null;
        if (!$known) return "There are no published results for a $year census to check against. Add them to " . self::class . ' first.';
        $total = (float) ($sums['POP_TOTAL'] ?? 0);
        $aged = array_sum(array_map(fn ($code) => (float) ($sums[$code] ?? 0), self::AGES));
        if ($total <= 0 || $aged <= 0) return 'The figures have no population or no age groups, so their year cannot be checked.';
        if ($total > $known['total']) return sprintf('The figures add up to %s people, more than the %s counted in %s.', number_format($total), number_format($known['total']), $year);
        foreach (['under15' => ['POP_AGE_0_14', 'under 15'], 'over64' => ['POP_AGE_65_PLUS', 'aged 65 and above']] as $key => [$code, $words]) {
            $share = 100 * (float) ($sums[$code] ?? 0) / $aged;
            if (abs($share - $known[$key]) > self::TOLERANCE) return sprintf('%.1f%% of the people in these figures are %s; the %s census found %.1f%%.', $share, $words, $year, $known[$key]);
        }
        return null;
    }

    /** Stops the surrounding transaction when the stored census figures of $year cannot be from that year. */
    public static function assertFits(string $year): void
    {
        $sums = DB::table('ndi.observations as o')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')
            ->where(['o.source_table' => 'p_gns', 'o.period' => $year, 'o.is_current' => true])
            ->groupBy('i.code')->selectRaw('i.code, sum(o.value_numeric) AS total')->pluck('total', 'code')->all();
        if ($problem = self::mismatch($year, $sums)) throw new RuntimeException($problem);
    }

    /** The registered source of that census, added when it is missing. */
    public static function sourceId(string $year): int
    {
        DB::table('ndi.data_sources')->insertOrIgnore(['code' => "CENSUS-$year", 'name' => 'Census of Population and Housing (GN-level tables in CEYSTEM)',
            'source_type' => 'census', 'owner' => 'Department of Census and Statistics', 'source_version' => $year]);
        return (int) DB::table('ndi.data_sources')->where('code', "CENSUS-$year")->value('id');
    }

    /**
     * Moves the imported census figures from a wrong year to the right one. Values and verification statuses stay as they are;
     * every record gets the reason in its history. All or nothing, results included. Returns the number of records moved.
     */
    public static function correctYear(Aggregator $aggregator, string $from, string $to): int
    {
        return DB::transaction(function () use ($aggregator, $from, $to) {
            $old = DB::table('ndi.data_sources')->where('code', "CENSUS-$from")->value('id');
            $source = self::sourceId($to);
            $rows = fn () => DB::table('ndi.observations')->where(['source_table' => 'p_gns', 'period' => $from]);
            $indicators = $rows()->distinct()->pluck('indicator_id');
            if ($indicators->isEmpty()) throw new RuntimeException("There are no imported census figures for $from.");
            $taken = DB::table('ndi.observations as a')->join('ndi.observations as b', fn ($j) => $j->on('b.indicator_id', '=', 'a.indicator_id')->on('b.gn_code', '=', 'a.gn_code'))
                ->where(['a.source_table' => 'p_gns', 'a.period' => $from, 'a.is_current' => true, 'b.period' => $to, 'b.is_current' => true])->count();
            if ($taken) throw new RuntimeException("$taken of these records already have a figure for $to. Nothing was changed.");

            $reason = "Census year corrected from $from to $to: the figures match the published $to census, not $from.";
            DB::insert("INSERT INTO ndi.verification_log (observation_id, from_status, to_status, actor_sub, actor_name, comment)
                SELECT id, status, status, 'system:import', 'Census import', ? FROM ndi.observations WHERE source_table = 'p_gns' AND period = ?", [$reason, $from]);
            $moved = $rows()->update(['period' => $to, 'source_id' => $source, 'updated_at' => now()]);
            self::assertFits($to);
            DB::table('ndi.audit_log')->insert(['table_name' => 'observations', 'record_id' => "import:p_gns:$to", 'action' => 'correct_period',
                'old_values' => json_encode(['period' => $from, 'source_id' => $old]), 'new_values' => json_encode(['period' => $to, 'source_id' => $source, 'rows' => $moved]),
                'actor_sub' => 'system:import', 'actor_name' => 'Census import', 'reason' => $reason]);
            // The wrong year's source stays on record but can no longer be chosen, unless other figures use it.
            if ($old && !DB::table('ndi.observations')->where('source_id', $old)->exists()) DB::table('ndi.data_sources')->where('id', $old)->update(['active' => false, 'updated_at' => now()]);
            foreach ($indicators as $id) foreach ([$from, $to] as $year) $aggregator->run((int) $id, $year);
            return $moved;
        });
    }
}
