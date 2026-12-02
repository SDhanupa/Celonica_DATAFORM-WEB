<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The single definition of "records that belong to this Grama Niladhari
 * division". Category rows are linked to a GN in several historical ways, so
 * the public data list and the contribution/progress figures must use the same
 * rule — otherwise a village could show records its progress bar says it lacks.
 */
class GnRecordScope
{
    /** Resolves a GN by CCODE, or by numeric id for older links. */
    public static function resolveGn(string $gnCode): ?object
    {
        $gnCode = trim($gnCode);
        if ($gnCode === '') {
            return null;
        }
        // Case-sensitive codes (VKcAA and VKCAA are different villages); see GnCode.
        $gnCode = GnCode::canonical($gnCode);

        $query = DB::table('grama_niladharis')->where('CCODE', $gnCode);
        if (ctype_digit($gnCode)) {
            $query->orWhere('id', $gnCode);
        }

        return $query->first();
    }

    public static function apply(Builder $query, string $table, string $gnCode, ?object $gn): void
    {
        $gnCode = $gn->CCODE ?? GnCode::canonical($gnCode);
        $forms = GnCode::storedForms($gnCode) ?: [$gnCode];
        $gnNames = $gn ? array_values(array_filter([$gn->name_en ?? null, $gn->name_si ?? null, $gn->name_ta ?? null])) : [];
        $has = fn (string $column) => self::hasColumn($table, $column);

        // Rules 2 and 3 are fallbacks for rows with no GN id. A row that has one belongs to that GN only,
        // even if its registration number starts with a code that now names a different village.
        $unmapped = function ($w) use ($table, $has) {
            if ($has('gn_id')) {
                $w->where(fn ($u) => $u->whereNull($table . '.gn_id')->orWhere($table . '.gn_id', ''));
            }
        };

        $query->where(function ($q) use ($table, $gnCode, $forms, $gn, $gnNames, $has, $unmapped) {
            $matchedAny = false;

            // 1. Mapped to this GN, by internal id or by code.
            if ($has('gn_id')) {
                $q->orWhere($table . '.gn_id', $gn ? (string) $gn->id : $gnCode)
                  ->orWhereIn($table . '.gn_id', $forms);
                $matchedAny = true;
            }

            // 2. Unmapped, but carries a registration number issued for this GN.
            if ($has('reg_number')) {
                // like, not ilike: VKcAA/… and VKCAA/… belong to different villages.
                $q->orWhere(function ($r) use ($table, $forms, $unmapped) {
                    $r->where(function ($any) use ($table, $forms) {
                        foreach ($forms as $form) {
                            $any->orWhere($table . '.reg_number', 'like', $form . '/%'); // GN codes are letters and digits only
                        }
                    });
                    $unmapped($r);
                });
                $matchedAny = true;
            }

            // 3. Unmapped, but its raw location text names exactly this GN.
            if ($gn && $gnNames && $has('raw_gn')) {
                $q->orWhere(function ($sub) use ($table, $gnNames, $gn, $has, $unmapped) {
                    $sub->whereIn($table . '.raw_gn', $gnNames);
                    $unmapped($sub);
                    if (!empty($gn->ds_en) && $has('raw_ds')) {
                        $sub->where($table . '.raw_ds', $gn->ds_en);
                    }
                    if (!empty($gn->dis_en) && $has('raw_district')) {
                        $sub->where($table . '.raw_district', $gn->dis_en);
                    }
                });
                $matchedAny = true;
            }

            // A table with no location columns cannot belong to any village.
            if (!$matchedAny) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    /** @var array<string, array<string, true>> */
    private static array $columns = [];

    public static function hasColumn(string $table, string $column): bool
    {
        if (!isset(self::$columns[$table])) {
            self::$columns[$table] = array_fill_keys(\Illuminate\Support\Facades\Schema::getColumnListing($table), true);
        }

        return isset(self::$columns[$table][$column]);
    }
}
