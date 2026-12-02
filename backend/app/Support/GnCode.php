<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * GN codes (grama_niladharis.CCODE) are case-sensitive: VKcAA (Wennoruwa West, Alawwa) and
 * VKCAA (Alawwa North) are different villages. Never strtoupper() a GN code; use these helpers.
 */
class GnCode
{
    /** @var array<string, string> */
    private static array $canonical = [];

    /**
     * The real CCODE for what was typed or stored: the exact code when it exists, otherwise the
     * one GN whose code matches ignoring case (old upper-cased links and rows). When the case
     * matters (two GNs differ only by case) or nothing matches, the input is kept as given.
     */
    public static function canonical(?string $code): string
    {
        $code = trim((string) $code);
        if ($code === '') return '';
        if (isset(self::$canonical[$code])) return self::$canonical[$code];

        if (DB::table('grama_niladharis')->where('CCODE', $code)->exists()) {
            return self::$canonical[$code] = $code;
        }
        $matches = DB::table('grama_niladharis')->whereRaw('upper("CCODE") = ?', [mb_strtoupper($code)])->limit(2)->pluck('CCODE');
        return self::$canonical[$code] = $matches->count() === 1 ? $matches->first() : $code;
    }

    /**
     * Values that a stored row may hold for this GN: the code itself, plus its upper-case form
     * (rows saved before codes kept their case), unless that upper-case form is another GN's code.
     *
     * @return string[]
     */
    public static function storedForms(string $code): array
    {
        $code = self::canonical($code);
        if ($code === '') return [];
        $upper = mb_strtoupper($code);
        if ($upper === $code || DB::table('grama_niladharis')->where('CCODE', $upper)->exists()) {
            return [$code];
        }
        return [$code, $upper];
    }
}
