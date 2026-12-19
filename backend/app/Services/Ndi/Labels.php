<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** The words people see for stored codes, in English, Sinhala and Tamil (database/data/ndi_labels.txt), shared by screens and exports. */
class Labels
{
    private const LANGUAGES = ['en' => 0, 'si' => 1, 'ta' => 2];
    private static ?array $all = null;
    private static ?array $messages = null;

    /** @return array<string, array{0:string,1:string,2:string}> */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            foreach (file(database_path('data/ndi_labels.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if ($line[0] === '#') continue;
                $cells = explode('|', $line);
                self::$all[array_shift($cells)] = $cells;
            }
        }
        return self::$all;
    }

    /** Every label in one language, keyed by code. */
    public static function in(string $language): array
    {
        return array_column(array_map(fn ($code, $row) => [$code, $row[self::LANGUAGES[$language] ?? 0] ?: $row[0]], array_keys(self::all()), self::all()), 1, 0);
    }

    /** A message of the server in another language (database/data/ndi_messages.txt); unknown ones stay as they are. */
    public static function message(string $text, string $language): string
    {
        $column = (self::LANGUAGES[$language] ?? 0) ?: 3;
        if (self::$messages === null) {
            self::$messages = [];
            foreach (file(database_path('data/ndi_messages.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if ($line[0] === '#') continue;
                $row = explode('|', $line);
                self::$messages['/^' . preg_replace('/\\\\\{\d\\\\\}/', '(.*)', preg_quote($row[0], '/')) . '$/su'] = $row;
            }
        }
        foreach (self::$messages as $pattern => $row) {
            if (preg_match($pattern, $text, $parts)) return preg_replace_callback('/\{(\d)\}/', fn ($m) => $parts[$m[1] + 1] ?? '', $row[$column] ?? $text);
        }
        return $text;
    }

    /** Names of provinces, districts and DS divisions by their English name ("area.Colombo"), for rows that carry only that. */
    public static function areas(string $language): array
    {
        if (!in_array($language, ['si', 'ta'], true)) return [];
        return DB::table('ndi.geo_units')->whereIn('level', ['province', 'district', 'ds'])->whereNotNull("name_$language")
            ->pluck("name_$language", 'name_en')->mapWithKeys(fn ($name, $en) => ["area.$en" => $name])->all();
    }

    public static function of(?string $code, string $language = 'en', ?string $group = null): string
    {
        if ($code === null || $code === '') return '';
        $row = self::all()["$group.$code"] ?? self::all()[$code] ?? null;
        return $row ? ($row[self::LANGUAGES[$language] ?? 0] ?: $row[0]) : ucfirst(str_replace('_', ' ', $code));
    }
}
