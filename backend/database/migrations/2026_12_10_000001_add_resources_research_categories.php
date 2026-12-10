<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// New main category 1.11 "Resources & Research" (shown next to Flora on the GN page) with
// starter sub-categories in English, Sinhala and Tamil. Adds only rows whose number/slug is
// not there yet, so it is safe to run again and never changes existing categories.
return new class extends Migration
{
    private const ROWS = [
        // number, code, name_en, name_si, name_ta, description_en, description_si, description_ta
        ['1.11', 'RR', 'Resources & Research', 'සම්පත් සහ පර්යේෂණ', 'வளங்கள் மற்றும் ஆராய்ச்சி', 'Resources available in the area and research done about it.', 'ප්‍රදේශයේ ඇති සම්පත් සහ ඒ පිළිබඳව කළ පර්යේෂණ.', 'பகுதியில் உள்ள வளங்களும் அதைப் பற்றிய ஆராய்ச்சிகளும்.'],
        ['1.11.1', 'RRS', 'Resources', 'සම්පත්', 'வளங்கள்', 'Natural, economic, human and cultural resources of the area.', 'ප්‍රදේශයේ ස්වාභාවික, ආර්ථික, මානව සහ සංස්කෘතික සම්පත්.', 'பகுதியின் இயற்கை, பொருளாதார, மனித மற்றும் கலாச்சார வளங்கள்.'],
        ['1.11.1.1', 'RRSN', 'Natural resources', 'ස්වාභාවික සම්පත්', 'இயற்கை வளங்கள்', null, null, null],
        ['1.11.1.2', 'RRSW', 'Water resources', 'ජල සම්පත්', 'நீர் வளங்கள்', null, null, null],
        ['1.11.1.3', 'RRSM', 'Mineral resources', 'ඛනිජ සම්පත්', 'கனிம வளங்கள்', null, null, null],
        ['1.11.1.4', 'RRSE', 'Energy resources', 'බලශක්ති සම්පත්', 'ஆற்றல் வளங்கள்', null, null, null],
        ['1.11.1.5', 'RRSF', 'Forest resources', 'වන සම්පත්', 'வன வளங்கள்', null, null, null],
        ['1.11.1.6', 'RRSA', 'Agricultural resources', 'කෘෂිකාර්මික සම්පත්', 'விவசாய வளங்கள்', null, null, null],
        ['1.11.1.7', 'RRSH', 'Human resources', 'මානව සම්පත්', 'மனித வளங்கள்', null, null, null],
        ['1.11.1.8', 'RRSC', 'Cultural and heritage resources', 'සංස්කෘතික සහ උරුම සම්පත්', 'கலாச்சார மற்றும் பாரம்பரிய வளங்கள்', null, null, null],
        ['1.11.2', 'RRH', 'Research', 'පර්යේෂණ', 'ஆராய்ச்சி', 'Research institutes, projects, studies and data about the area.', 'ප්‍රදේශය පිළිබඳ පර්යේෂණ ආයතන, ව්‍යාපෘති, අධ්‍යයන සහ දත්ත.', 'பகுதி தொடர்பான ஆராய்ச்சி நிறுவனங்கள், திட்டங்கள், ஆய்வுகள் மற்றும் தரவு.'],
        ['1.11.2.1', 'RRHI', 'Research institutes', 'පර්යේෂණ ආයතන', 'ஆராய்ச்சி நிறுவனங்கள்', null, null, null],
        ['1.11.2.2', 'RRHU', 'Universities and higher education', 'විශ්වවිද්‍යාල සහ උසස් අධ්‍යාපන ආයතන', 'பல்கலைக்கழகங்கள் மற்றும் உயர்கல்வி நிறுவனங்கள்', null, null, null],
        ['1.11.2.3', 'RRHP', 'Research projects', 'පර්යේෂණ ව්‍යාපෘති', 'ஆராய்ச்சித் திட்டங்கள்', null, null, null],
        ['1.11.2.4', 'RRHF', 'Field studies and surveys', 'ක්ෂේත්‍ර අධ්‍යයන සහ සමීක්ෂණ', 'கள ஆய்வுகள் மற்றும் கணக்கெடுப்புகள்', null, null, null],
        ['1.11.2.5', 'RRHB', 'Publications and reports', 'ප්‍රකාශන සහ වාර්තා', 'வெளியீடுகள் மற்றும் அறிக்கைகள்', null, null, null],
        ['1.11.2.6', 'RRHD', 'Research data', 'පර්යේෂණ දත්ත', 'ஆராய்ச்சித் தரவு', null, null, null],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $now = now();
            foreach (self::ROWS as $i => [$number, $code, $en, $si, $ta, $dEn, $dSi, $dTa]) {
                $slug = 'location-' . str_replace('.', '-', $number);
                if (DB::table('categories')->where('number', $number)->orWhere('slug', $slug)->exists()) continue;
                $parentNumber = str_contains($number, '.') ? substr($number, 0, strrpos($number, '.')) : null;
                $parentId = $number === '1.11' ? null : DB::table('categories')->where('number', $parentNumber)->value('id');
                DB::table('categories')->insert([
                    'number' => $number, 'code' => $code, 'slug' => $slug,
                    'name_en' => $en, 'name_si' => $si, 'name_ta' => $ta,
                    'description_en' => $dEn, 'description_si' => $dSi, 'description_ta' => $dTa,
                    'parent_id' => $parentId, 'parent_code' => $number === '1.11' ? null : $parentNumber,
                    'sort_order' => (int) substr($number, strrpos($number, '.') + 1),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Remove only these categories, deepest first, and only while nothing was recorded under them.
        $slugs = array_map(fn ($r) => 'location-' . str_replace('.', '-', $r[0]), array_reverse(self::ROWS));
        foreach ($slugs as $slug) {
            $id = DB::table('categories')->where('slug', $slug)->value('id');
            if (!$id || DB::table('categories')->where('parent_id', $id)->exists()) continue;
            $used = DB::table('village_topic_answers')->where('category_id', $id)->exists()
                || DB::table('category_submissions')->where('category_id', $id)->exists();
            if (!$used) DB::table('categories')->where('id', $id)->delete();
        }
    }
};
