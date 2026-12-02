<?php

namespace App\Services;

use App\Models\Administration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Keeps GN mapping (grama_niladharis) and every table that stores a GN code in step with
 * Administration data rows of category "GN".
 *
 * Location hierarchy by CCODE prefix:  Province W -> District WC -> DS WCC -> GN WCCAD.
 * The main GN page dropdowns (district -> DS -> GN) read grama_niladharis, so a GN added or
 * changed here shows there under the province / district / DS its CCODE points to.
 *
 * GN mapping rows are never deleted from here: surveys, answers and housing data hang off them.
 */
class AdministrationGnSync
{
    public const CATEGORY = 'GN';

    private const LEVELS = [
        'Level 1' => ['label' => 'province', 'code' => 'PCCODE', 'en' => 'pro_en', 'si' => 'pro_si', 'ta' => 'pro_ta'],
        'Level 2' => ['label' => 'district', 'code' => 'DCCODE', 'en' => 'dis_en', 'si' => 'dis_si', 'ta' => 'dis_ta'],
        'Level 3' => ['label' => 'DS', 'code' => 'DSCCODE', 'en' => 'ds_en', 'si' => 'ds_si', 'ta' => 'ds_ta'],
        'Level 4' => ['label' => 'GN', 'code' => 'CCODE', 'en' => 'name_en', 'si' => 'name_si', 'ta' => 'name_ta'],
    ];

    // Tables that point at a GN by its CCODE text (not by id).
    private const CCODE_TABLES = [
        ['village_topic_answers', 'ccode'],
        ['rapid_fire_sessions', 'ccode'],
        ['industry_surveys', 'ccode'],
        ['category_submissions', 'gn_code'],
        ['p_gns', 'CCODE'],
        ['gn_division_housings', 'CCODE'],
    ];

    /** @var string[] */
    private array $messages = [];
    /** @var string[] GN codes whose cached pages must be dropped */
    private array $touchedCodes = [];
    private bool $changed = false;

    public static function applies(?array $row): bool
    {
        return $row !== null
            && ($row['category'] ?? null) === self::CATEGORY
            && ($row['section'] ?? null) === 'Location'
            && isset(self::LEVELS[$row['level'] ?? '']);
    }

    /**
     * Run inside the transaction that saves the Administration row, before it is saved.
     * Updates GN mapping and the tables that copy its codes and names, and returns the
     * row data with province / district / ds filled from the hierarchy.
     */
    public function beforeSave(?Administration $existing, array $data): array
    {
        $old = $existing?->only(Administration::FIELDS);
        $was = self::applies($old);

        if (!self::applies($data)) {
            if ($was && $this->exists($old['level'], $old['ccode'])) {
                $this->messages[] = "This row is no longer category GN. GN mapping still keeps {$old['ccode']} (it is not deleted, because data is linked to it).";
            }
            return $data;
        }

        $level = $data['level'];
        $col = self::LEVELS[$level];
        $code = $data['ccode'] ?? null;
        abort_if(empty($code), 422, 'CCODE is required for a GN category row.');
        abort_if(preg_match('/\s/', $code) === 1, 422, 'CCODE cannot contain spaces.');
        $this->checkLength($level, $code);

        $dup = Administration::where('category', self::CATEGORY)->where('section', 'Location')->where('level', $level)
            ->where('ccode', $code)->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->value('id');
        abort_if($dup, 422, "CCODE {$code} is already used by another GN category row at this level ({$col['label']}, id {$dup}).");

        $oldCode = ($was && $old['level'] === $level) ? $old['ccode'] : null;
        $current = null;
        if ($oldCode && $this->exists($level, $oldCode)) $current = $oldCode;
        elseif ($this->exists($level, $code)) $current = $code;

        if ($current !== null && $current !== $code) {
            abort_if($this->exists($level, $code), 422, "CCODE {$code} is already used by another {$col['label']} in GN mapping.");
        }

        $current === null ? $this->create($level, $code, $data) : $this->update($level, $current, $code, $data, $old);

        $columns = $this->hierarchyColumns($level, $code);
        if ($level === 'Level 3' && $columns['ds'] === null) $columns['ds'] = $data['name_en'] ?? null;
        return array_merge($data, $columns);
    }

    /** Message for GN category rows being deleted from Administration data (GN mapping keeps them). */
    public function noteDeleted(iterable $rows): void
    {
        $codes = [];
        foreach ($rows as $row) {
            $r = $row->only(Administration::FIELDS);
            if (self::applies($r) && $this->exists($r['level'], $r['ccode'])) $codes[] = $r['ccode'];
        }
        if ($codes) {
            $this->messages[] = 'GN mapping still keeps ' . implode(', ', array_slice($codes, 0, 10)) . (count($codes) > 10 ? ' and ' . (count($codes) - 10) . ' more' : '')
                . ' (not deleted there, because surveys and data are linked to them).';
        }
    }

    /** Province / district / DS name columns for every category GN row, taken from GN mapping. */
    public function refreshAdministrationColumns(): int
    {
        $n = 0;
        $n += DB::update(<<<'SQL'
            update administrations a set province = g.pro_en, district = g.dis_en, ds = g.ds_en, updated_at = now()
            from grama_niladharis g
            where a.category = 'GN' and a.section = 'Location' and a.level = 'Level 4' and a.ccode = g."CCODE"
              and (a.province, a.district, a.ds) is distinct from (g.pro_en, g.dis_en, g.ds_en)
        SQL);
        foreach ([['Level 3', 'DSCCODE', 'g.dis_en', 'g.ds_en'], ['Level 2', 'DCCODE', 'g.dis_en', 'null::varchar'], ['Level 1', 'PCCODE', 'null::varchar', 'null::varchar']] as [$level, $codeCol, $district, $ds]) {
            $n += DB::update(<<<SQL
                update administrations a set province = g.pro_en, district = $district, ds = $ds, updated_at = now()
                from (select distinct on ("$codeCol") "$codeCol" code, pro_en, dis_en, ds_en from grama_niladharis
                      where coalesce("CCODE", '') <> '' order by "$codeCol", id) g
                where a.category = 'GN' and a.section = 'Location' and a.level = ? and a.ccode = g.code
                  and (a.province, a.district, a.ds) is distinct from (g.pro_en, $district, $ds)
            SQL, [$level]);
        }
        return $n;
    }

    /** Call after the transaction commits: the GN page reads cached GraphQL results. */
    public function clearCaches(): void
    {
        if (!$this->changed) return;
        try {
            $client = Redis::connection(config('cache.stores.redis.connection', 'cache'))->client();
            $optPrefix = (string) $client->getOption(\Redis::OPT_PREFIX);
            $cachePrefix = (string) config('cache.prefix');
            $patterns = [$cachePrefix . 'lighthouse:*', $cachePrefix . 'districts_*', $cachePrefix . 'gn_boundary_*'];
            foreach (array_unique($this->touchedCodes) as $c) $patterns[] = $cachePrefix . 'village_progress_' . strtoupper($c);
            foreach ($patterns as $pattern) {
                $it = null;
                do {
                    $keys = $client->scan($it, $optPrefix . $pattern, 500);
                    foreach ($keys ?: [] as $key) {
                        $key = str_starts_with($key, $optPrefix) ? substr($key, strlen($optPrefix)) : $key;
                        // Keep Lighthouse's parsed-query / validation caches: they do not hold data.
                        if (str_contains($key, 'lighthouse:query:') || str_contains($key, 'lighthouse:validation:')) continue;
                        $client->del($key);
                    }
                } while ($it > 0);
            }
        } catch (\Throwable $e) {
            Log::warning('AdministrationGnSync: cache clear failed', ['error' => $e->getMessage()]);
        }
    }

    public function messages(): array
    {
        return $this->messages;
    }

    // ---------------------------------------------------------------------------------------

    private function exists(string $level, ?string $code): bool
    {
        return $code !== null && $code !== '' && DB::table('grama_niladharis')->where(self::LEVELS[$level]['code'], $code)->exists();
    }

    private function checkLength(string $level, string $code): void
    {
        $len = mb_strlen($code);
        $need = ['Level 1' => 1, 'Level 2' => 2, 'Level 3' => 3][$level] ?? null;
        if ($need !== null) {
            abort_if($len !== $need, 422, "A GN category " . self::LEVELS[$level]['label'] . " CCODE must be {$need} character" . ($need > 1 ? 's' : '') . " (got {$code}).");
        } else {
            abort_if($len <= 3, 422, "A GN CCODE must start with its 3-letter DS code and have more letters after it (got {$code}).");
        }
    }

    /** Province, district and DS (names + codes) that a code prefix points to. */
    private function parentOf(string $level, string $code): array
    {
        return match ($level) {
            'Level 4' => $this->resolveDs(mb_substr($code, 0, 3)),
            'Level 3' => $this->resolveDistrict(mb_substr($code, 0, 2)),
            'Level 2' => $this->resolveProvince(mb_substr($code, 0, 1)),
            default => [],
        };
    }

    private function resolveProvince(string $p): array
    {
        $g = DB::table('grama_niladharis')->where('PCCODE', $p)->whereNotNull('province_code')
            ->select('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta')
            ->groupBy('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta')->orderByRaw('count(*) desc')->first();
        abort_unless($g, 422, "Province {$p} is not in GN mapping. Check the first letter of the CCODE.");
        return (array) $g;
    }

    private function resolveDistrict(string $d): array
    {
        $g = DB::table('grama_niladharis')->where('DCCODE', $d)->whereNotNull('district_code')
            ->select('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta')
            ->groupBy('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta')
            ->orderByRaw('count(*) desc')->first();
        abort_unless($g, 422, "District {$d} is not in GN mapping. Check the first 2 letters of the CCODE (a new district cannot be added to the GN page from here).");
        return (array) $g;
    }

    private function resolveDs(string $ds): array
    {
        $g = DB::table('grama_niladharis')->where('DSCCODE', $ds)->where('CCODE', '<>', '')
            ->select('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta',
                'DSCCODE', 'divisional_secretariat_code', 'ds_en', 'ds_si', 'ds_ta')
            ->groupBy('PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta',
                'DSCCODE', 'divisional_secretariat_code', 'ds_en', 'ds_si', 'ds_ta')
            ->orderByRaw('count(*) desc')->first();
        if ($g) return (array) $g;

        // A DS added in Administration data that has no GN yet.
        $a = Administration::where('category', self::CATEGORY)->where('section', 'Location')->where('level', 'Level 3')->where('ccode', $ds)->first();
        abort_unless($a, 422, "DS {$ds} is not in GN mapping or in Administration data (category GN, Level 3). Check the first 3 letters of the CCODE, or add the DS first.");
        return $this->resolveDistrict(mb_substr($ds, 0, 2)) + [
            'DSCCODE' => $ds, 'divisional_secretariat_code' => null,
            'ds_en' => $a->name_en, 'ds_si' => $a->name_si, 'ds_ta' => $a->name_ta,
        ];
    }

    private function hierarchyColumns(string $level, string $code): array
    {
        $col = self::LEVELS[$level];
        $g = DB::table('grama_niladharis')->where($col['code'], $code)->where('CCODE', '<>', '')->orderBy('id')->first();
        if ($g) {
            return [
                'province' => $g->pro_en,
                'district' => $level === 'Level 1' ? null : $g->dis_en,
                'ds' => in_array($level, ['Level 3', 'Level 4'], true) ? $g->ds_en : null,
            ];
        }
        // Not in GN mapping (a new DS / district / province): use the parent the prefix points to.
        try {
            $p = $level === 'Level 1' ? [] : $this->parentOf($level, $code);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            $p = [];
        }
        return ['province' => $p['pro_en'] ?? null, 'district' => $p['dis_en'] ?? null, 'ds' => null];
    }

    private function names(array $data, string $level, ?object $fallback = null): array
    {
        $col = self::LEVELS[$level];
        $out = [];
        foreach (['en', 'si', 'ta'] as $lang) {
            $value = $data["name_{$lang}"] ?? null;
            $out[$col[$lang]] = $value ?? ($fallback?->{$col[$lang]} ?? null);
        }
        return $out;
    }

    private function create(string $level, string $code, array $data): void
    {
        $label = self::LEVELS[$level]['label'];
        if ($level !== 'Level 4') {
            if ($level === 'Level 3') {
                $p = $this->parentOf($level, $code);
                $this->messages[] = "DS {$code} saved under {$p['pro_en']} › {$p['dis_en']}. It shows in the GN page dropdown once a GN under it (CCODE starting {$code}) is added.";
            } else {
                $this->messages[] = "New {$label} {$code} saved in Administration data only. A new {$label} cannot be added to the GN page from here.";
            }
            return;
        }

        $p = $this->parentOf($level, $code);
        $now = now();
        DB::table('grama_niladharis')->insert(array_merge([
            'province_code' => $p['province_code'], 'PCCODE' => $p['PCCODE'], 'pro_en' => $p['pro_en'], 'pro_si' => $p['pro_si'], 'pro_ta' => $p['pro_ta'],
            'district_code' => $p['district_code'], 'DCCODE' => $p['DCCODE'], 'dis_en' => $p['dis_en'], 'dis_si' => $p['dis_si'], 'dis_ta' => $p['dis_ta'],
            'divisional_secretariat_code' => $p['divisional_secretariat_code'], 'DSCCODE' => $p['DSCCODE'],
            'ds_en' => $p['ds_en'], 'ds_si' => $p['ds_si'], 'ds_ta' => $p['ds_ta'],
            'code' => null, 'CCODE' => $code, 'created_at' => $now, 'updated_at' => $now,
        ], $this->names($data, $level)));
        $this->changed = true;
        $this->touchedCodes[] = $code;
        $this->messages[] = "GN {$code} added to GN mapping under {$p['pro_en']} › {$p['dis_en']} › {$p['ds_en']}. It now shows in the GN page dropdown.";
    }

    private function update(string $level, string $current, string $code, array $data, ?array $old): void
    {
        $col = self::LEVELS[$level];
        $codeCol = $col['code'];
        $ref = DB::table('grama_niladharis')->where($codeCol, $current)->orderBy('id')->first();
        $ids = DB::table('grama_niladharis')->where($codeCol, $current)->pluck('id')->all();
        $set = [];
        $done = [];

        // Names (an empty name keeps the GN mapping value).
        $names = $this->names($data, $level, $ref);
        foreach ($names as $field => $value) {
            if ($value !== $ref->{$field}) { $set[$field] = $value; }
        }
        if ($set) $done[] = 'names';

        // Code and, when its prefix now points elsewhere, the parent.
        if ($code !== $current) {
            $set[$codeCol] = $code;
            $done[] = "CCODE {$current} → {$code}";
            $prefixLen = ['Level 2' => 1, 'Level 3' => 2, 'Level 4' => 3][$level] ?? 0;
            if ($prefixLen && mb_substr($code, 0, $prefixLen) !== mb_substr($current, 0, $prefixLen)) {
                $p = $this->parentOf($level, $code);
                $keep = ['Level 4' => ['PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta', 'DSCCODE', 'divisional_secretariat_code', 'ds_en', 'ds_si', 'ds_ta'],
                         'Level 3' => ['PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta', 'DCCODE', 'district_code', 'dis_en', 'dis_si', 'dis_ta'],
                         'Level 2' => ['PCCODE', 'province_code', 'pro_en', 'pro_si', 'pro_ta']][$level];
                foreach ($keep as $f) $set[$f] = $p[$f];
                $where = $level === 'Level 4' ? "{$p['pro_en']} › {$p['dis_en']} › {$p['ds_en']}" : ($level === 'Level 3' ? "{$p['pro_en']} › {$p['dis_en']}" : $p['pro_en']);
                $done[] = "moved under {$where}";
            }
        }

        if (!$set) return;
        $set['updated_at'] = now();
        DB::table('grama_niladharis')->whereIn('id', $ids)->update($set);
        $this->changed = true;

        $this->updateCopies($level, $ref, $set, $ids, $current, $code);
        $what = $level === 'Level 4' ? "GN {$code}" : "{$col['label']} {$code} (" . count($ids) . ' GNs)';
        $this->messages[] = "GN mapping updated for {$what}: " . implode(', ', $done) . '.';
    }

    /** Other tables that copy GN codes and names. */
    private function updateCopies(string $level, object $ref, array $set, array $ids, string $current, string $code): void
    {
        $now = now();

        if ($level === 'Level 4') {
            $this->touchedCodes[] = $current;
            $this->touchedCodes[] = $code;
            if ($code !== $current) {
                foreach (self::CCODE_TABLES as [$table, $column]) {
                    $q = DB::table($table)->where($column, $current);
                    if (in_array($table, ['p_gns', 'gn_division_housings'], true)) {
                        $q = DB::table($table)->where(fn ($w) => $w->where($column, $current)->orWhereIn('grama_niladhari_id', $ids));
                    }
                    $q->update([$column => $code]);
                }
                if ($ref->code) DB::table('police')->where('gnd_id', $ref->code)->update(['ccode' => $code, 'updated_at' => $now]);
            }
            if (isset($set['name_en'])) {
                DB::table('p_gns')->whereIn('grama_niladhari_id', $ids)->where('gn_name', $ref->name_en)->update(['gn_name' => $set['name_en'], 'updated_at' => $now]);
                DB::table('gn_division_housings')->whereIn('grama_niladhari_id', $ids)->where('gn_division', $ref->name_en)->update(['gn_division' => $set['name_en']]);
                if ($ref->code) DB::table('police')->where('gnd_id', $ref->code)->where('name', $ref->name_en)->update(['name' => $set['name_en'], 'updated_at' => $now]);
            }
        }

        // Housing rows keep English DS / district / province names.
        foreach (['ds_en' => 'ds_division', 'dis_en' => 'district', 'pro_en' => 'province'] as $field => $housingCol) {
            if (isset($set[$field]) && $set[$field] !== $ref->{$field}) {
                DB::table('gn_division_housings')->whereIn('grama_niladhari_id', $ids)->where($housingCol, $ref->{$field})->update([$housingCol => $set[$field]]);
            }
        }

        // District and province name tables used by the GN page district dropdown.
        if ($level === 'Level 2' && $ref->district_code) {
            $this->renameIn('p_district', 'admin2Pcode', $ref->district_code, ['dis_en' => 'admin2Name_en', 'dis_si' => 'admin2Name_si', 'dis_ta' => 'admin2Name_ta'], $ref, $set);
        }
        if ($level === 'Level 1' && $ref->province_code) {
            $this->renameIn('p_province', 'admin1Pcode', $ref->province_code, ['pro_en' => 'admin1Name_en', 'pro_si' => 'admin1Name_si', 'pro_ta' => 'admin1Name_ta'], $ref, $set);
            $this->renameIn('p_district', 'admin1Pcode', $ref->province_code, ['pro_en' => 'admin1Name_en', 'pro_si' => 'admin1Name_si', 'pro_ta' => 'admin1Name_ta'], $ref, $set);
        }
    }

    /** Replace the old name at the start of a value, keeping a suffix such as "දිස්ත්‍රික්කය". */
    private function renameIn(string $table, string $keyCol, string $key, array $map, object $ref, array $set): void
    {
        $row = DB::table($table)->where($keyCol, $key)->get();
        foreach ($row as $r) {
            $upd = [];
            foreach ($map as $field => $target) {
                $oldName = (string) $ref->{$field};
                if (!isset($set[$field]) || $oldName === '') continue;
                $value = (string) ($r->{$target} ?? '');
                if ($value === $oldName) $upd[$target] = $set[$field];
                elseif (str_starts_with($value, $oldName . ' ')) $upd[$target] = $set[$field] . substr($value, strlen($oldName));
            }
            if ($upd) DB::table($table)->where('id', $r->id)->update($upd + ['updated_at' => now()]);
        }
    }
}
