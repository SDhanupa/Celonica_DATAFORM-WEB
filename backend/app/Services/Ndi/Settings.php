<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** System configuration (UI/UX §2 and §13). The defaults are here; the steward's changes are stored in ndi.settings. */
class Settings
{
    public const DEFAULTS = [
        'default_language' => 'si',
        'date_format' => 'iso',             // iso 2026-12-16 · dmy 16/12/2026 · long 16 December 2026
        'number_format' => 'thousands',     // thousands 1,234,567 · lakhs 12,34,567 · plain 1234567
        'currency' => 'LKR',
        'currency_symbol' => 'Rs.',
        'default_period' => '',             // blank = the latest period with data
        'stale_years' => 1,                 // an annual figure is out of date when it is older than last year
        'stale_months' => 3,
        'public_portal' => true,            // /village/{GN}: public data without signing in
        'boundary_version' => '',
        'backup_keep_days' => 30,
        'idle_minutes' => 30,               // signed out after this long without any action (UI/UX §16); 0 = never
        'support_days' => 3,                // a request for help is late after this many days without an answer
        'units' => [
            'ha' => ['ha', 'හෙක්.', 'ஹெக்.'], 'km' => ['km', 'කි.මී.', 'கி.மீ.'], 'm' => ['m', 'මී.', 'மீ.'], '%' => ['%', '%', '%'], 'per 100' => ['per 100', '100කට', '100க்கு'],
            'persons' => ['persons', 'පුද්ගලයන්', 'நபர்கள்'], 'households' => ['households', 'ගෘහ ඒකක', 'குடும்பங்கள்'], 'organisations' => ['organisations', 'සංවිධාන', 'அமைப்புகள்'],
            'institutions' => ['institutions', 'ආයතන', 'நிறுவனங்கள்'], 'enterprises' => ['enterprises', 'ව්‍යාපාර', 'தொழில்கள்'], 'facilities' => ['facilities', 'පහසුකම්', 'வசதிகள்'],
            'structures' => ['structures', 'ව්‍යුහ', 'கட்டமைப்புகள்'], 'sites' => ['sites', 'ස්ථාන', 'இடங்கள்'], 'centres' => ['centres', 'මධ්‍යස්ථාන', 'நிலையங்கள்'], 'units' => ['units', 'ඒකක', 'அலகுகள்'],
            'wells' => ['wells', 'ළිං', 'கிணறுகள்'], 'tanks' => ['tanks', 'වැව් / ටැංකි', 'குளங்கள் / தாங்கிகள்'], 'schools' => ['schools', 'පාසල්', 'பாடசாலைகள்'], 'preschools' => ['preschools', 'පෙර පාසල්', 'முன்பள்ளிகள்'],
            'clinics' => ['clinics', 'සායන', 'சிகிச்சை நிலையங்கள்'], 'shops' => ['shops', 'කඩ', 'கடைகள்'], 'stores' => ['stores', 'අලෙවිසැල්', 'விற்பனை நிலையங்கள்'], 'branches' => ['branches', 'ශාඛා', 'கிளைகள்'],
            'societies' => ['societies', 'සමිති', 'சங்கங்கள்'], 'schemes' => ['schemes', 'ක්‍රම', 'திட்டங்கள்'], 'agents' => ['agents', 'නියෝජිතයන්', 'முகவர்கள்'], 'machines' => ['machines', 'යන්ත්‍ර', 'இயந்திரங்கள்'],
            'vehicles' => ['vehicles', 'වාහන', 'வாகனங்கள்'], 'stands' => ['stands', 'නැවතුම්', 'தரிப்பிடங்கள்'], 'towers' => ['towers', 'කුලුනු', 'கோபுரங்கள்'], 'ponds' => ['ponds', 'පොකුණු', 'குளங்கள்'],
            'animals' => ['animals', 'සතුන්', 'விலங்குகள்'], 'fingerlings' => ['fingerlings', 'මත්ස්‍ය පැටවුන්', 'மீன் குஞ்சுகள்'], 'trips/day' => ['trips a day', 'ගමන් වාර/දිනකට', 'பயணங்கள்/நாள்'],
            'events/year' => ['events a year', 'වාර/වසරකට', 'நிகழ்வுகள்/ஆண்டு'], 'litres/day' => ['litres a day', 'ලීටර්/දිනකට', 'லீட்டர்/நாள்'], 't/year' => ['t a year', 'ටොන්/වසරකට', 'தொன்/ஆண்டு'],
            'kg/year' => ['kg a year', 'කි.ග්‍රෑ./වසරකට', 'கி.கி./ஆண்டு'], 'nuts/year' => ['nuts a year', 'ගෙඩි/වසරකට', 'காய்கள்/ஆண்டு'],
        ],
    ];

    public static function rules(): array
    {
        return [
            'default_language' => 'sometimes|in:en,si,ta', 'date_format' => 'sometimes|in:iso,dmy,long', 'number_format' => 'sometimes|in:thousands,lakhs,plain',
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'], 'currency_symbol' => 'sometimes|string|min:1|max:8',
            'default_period' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'],
            'stale_years' => 'sometimes|integer|min:0|max:20', 'stale_months' => 'sometimes|integer|min:1|max:60', 'public_portal' => 'sometimes|boolean',
            'boundary_version' => 'sometimes|nullable|string|max:200', 'backup_keep_days' => 'sometimes|integer|min:7|max:3650',
            'idle_minutes' => ['sometimes', 'integer', function ($name, $v, $fail) { if ((int) $v !== 0 && ($v < 5 || $v > 480)) $fail('Choose 0, or 5 to 480 minutes.'); }], 'support_days' => 'sometimes|integer|min:1|max:60',
            'units' => 'sometimes|array|max:200', 'units.*' => 'array|size:3', 'units.*.*' => 'required|string|max:60',
        ];
    }

    public static function all(): array
    {
        $saved = DB::table('ndi.settings')->pluck('value', 'key')->map(fn ($v) => json_decode($v, true))->all();
        $all = array_intersect_key($saved, self::DEFAULTS) + self::DEFAULTS;
        $all['units'] = ($saved['units'] ?? []) + self::DEFAULTS['units'];
        return $all;
    }

    public static function get(string $key): mixed
    {
        $saved = DB::table('ndi.settings')->where('key', $key)->value('value');
        return $saved === null ? self::DEFAULTS[$key] : json_decode($saved, true);
    }

    /** The period screens open on: the steward's choice, otherwise the newest period with published data (a draft never counts). */
    public static function defaultPeriod(): ?string
    {
        return self::get('default_period') ?: DB::table('ndi.observations')->where('is_current', true)->whereNotIn('status', ['draft', 'rejected'])->max('period');
    }

    /** Saves only the values that changed, each with its own audit entry. */
    public static function put(NdiAccess $access, array $values): void
    {
        $current = self::all();
        DB::transaction(function () use ($access, $values, $current) {
            foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
                if (is_int(self::DEFAULTS[$key])) $value = (int) $value;
                if (is_bool(self::DEFAULTS[$key])) $value = (bool) $value;
                $value ??= '';
                if ($value === $current[$key]) continue;
                DB::table('ndi.settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE),
                    'updated_by_sub' => $access->sub, 'updated_by_name' => $access->name, 'updated_at' => now()]);
                Audit::log($access, 'settings', $key, 'update', ['value' => $current[$key]], ['value' => $value]);
            }
        });
    }

    public static function isStale(?string $period, string $frequency): bool
    {
        return $period !== null && (bool) DB::scalar('SELECT ' . self::staleSql('x.p', 'x.f') . ' FROM (SELECT ?::text AS p, ?::text AS f) x', [$period, $frequency]);
    }

    /** The one rule for "out of date", as SQL over a period column ("2026" or "2026-05") and the indicator's frequency column. */
    public static function staleSql(string $period, string $frequency): string
    {
        $years = (int) self::get('stale_years');
        $months = (int) self::get('stale_months');
        return "(CASE $frequency WHEN 'annual' THEN left($period, 4)::int < extract(year FROM current_date)::int - $years
            WHEN 'monthly' THEN $period < to_char(current_date - interval '$months months', 'YYYY-MM') ELSE false END)";
    }
}
