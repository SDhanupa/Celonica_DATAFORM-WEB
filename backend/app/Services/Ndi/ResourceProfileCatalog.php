<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Village-Level Resource Profile questionnaire (proposal Appendix 4, "Village resource profile questions EN.docx").
 *
 * The questions live in two reviewable files, database/data/ndi_questionnaire_categories.txt and ndi_questionnaire.txt.
 * Only what the appendix names is listed; headings it leaves blank become categories that await a definition (A4.2,
 * A4.9), and a unit the appendix does not state is left for the data owner to confirm.
 */
class ResourceProfileCatalog
{
    public const METHOD = 'questionnaire-v1';

    // section => [capital code or null, pillar code or null]. Financial, food security and risk have no section Capital
    // (A4.4 leaves that crosswalk open); ndi_indicator_links.txt gives each of their indicators one, and every SDG link.
    private const SECTIONS = [
        'natural' => ['NATURAL', null], 'physical' => ['PHYSICAL', null], 'human' => ['HUMAN', 'HRD'],
        'financial' => [null, 'PRODUCTION'], 'social' => ['SOCIAL', 'SOCIAL_ENV'], 'institutional' => ['INSTITUTIONAL', null],
        'cultural' => ['CULTURAL', null], 'food_security' => [null, 'FOOD_SECURITY'], 'risk' => [null, null],
    ];
    private const TYPES = ['n' => ['number', 'sum'], 'm' => ['number', 'median'], 'y' => ['boolean', 'count_true'],
        'c' => ['category', 'distribution'], 't' => ['text', 'none'], 'r' => ['percent', 'ratio']];

    // Answer options per set: value => [English, Sinhala, Tamil]. A proposal for the data owner, like the units.
    private const OPTIONS = [
        'condition' => ['good' => ['Good', 'හොඳයි', 'நல்லது'], 'fair' => ['Fair', 'සාමාන්‍යයි', 'நடுத்தரம்'], 'poor' => ['Poor', 'දුර්වලයි', 'மோசம்']],
        'level' => ['low' => ['Low', 'අඩුයි', 'குறைவு'], 'medium' => ['Medium', 'මධ්‍යමයි', 'நடுத்தரம்'], 'high' => ['High', 'ඉහළයි', 'அதிகம்']],
        'working' => ['working' => ['Working', 'ක්‍රියාත්මකයි', 'இயங்குகிறது'], 'partly' => ['Partly working', 'අර්ධ වශයෙන් ක්‍රියාත්මකයි', 'பகுதியாக இயங்குகிறது'], 'not_working' => ['Not working', 'අක්‍රියයි', 'இயங்கவில்லை']],
        'security' => ['secure' => ['Secure', 'සුරක්ෂිතයි', 'பாதுகாப்பானது'], 'partly' => ['Partly secure', 'අර්ධ වශයෙන් සුරක්ෂිතයි', 'பகுதியாகப் பாதுகாப்பானது'], 'insecure' => ['Not secure', 'සුරක්ෂිත නැත', 'பாதுகாப்பற்றது']],
        'waste' => ['collected' => ['Collected by the local authority', 'පළාත් පාලන ආයතනය රැස් කරයි', 'உள்ளூராட்சி சேகரிக்கிறது'], 'composted' => ['Composted', 'කොම්පෝස්ට් කරයි', 'உரமாக்கப்படுகிறது'],
            'buried' => ['Buried', 'වළලයි', 'புதைக்கப்படுகிறது'], 'burned' => ['Burned', 'පුළුස්සයි', 'எரிக்கப்படுகிறது'], 'dumped' => ['Dumped in the open', 'එළිමහනේ දමයි', 'திறந்த வெளியில் கொட்டப்படுகிறது']],
        'network' => ['3g' => ['3G', '3G', '3G'], '4g' => ['4G', '4G', '4G'], '5g' => ['5G', '5G', '5G'], 'voice' => ['Voice only', 'හඬ ඇමතුම් පමණි', 'குரல் அழைப்பு மட்டும்']],
        'frequency' => ['daily' => ['Daily', 'දිනපතා', 'தினமும்'], 'weekly' => ['Weekly', 'සතිපතා', 'வாரந்தோறும்'], 'fortnightly' => ['Every two weeks', 'සති දෙකකට වරක්', 'இரு வாரங்களுக்கு ஒருமுறை'],
            'monthly' => ['Monthly', 'මාසිකව', 'மாதந்தோறும்'], 'none' => ['No fair', 'පොළක් නැත', 'சந்தை இல்லை']],
    ];

    /**
     * Adds missing questions and completes existing ones. A question nobody has answered or edited is brought up to
     * date; otherwise only its blank fields are filled, so answers and steward edits are never reinterpreted.
     */
    public function seed(): array
    {
        $report = ['questions' => 0, 'added' => 0, 'updated' => 0, 'filled' => 0, 'links' => 0, 'notes' => []];
        DB::transaction(function () use (&$report) {
            $capitals = DB::table('ndi.capitals')->pluck('id', 'code');
            $pillars = DB::table('ndi.pillars')->pluck('id', 'code');
            $edited = DB::table('ndi.audit_log')->where(['table_name' => 'indicators', 'action' => 'update'])->distinct()->pluck('record_id')->flip();
            $used = DB::table('ndi.observations')->distinct()->pluck('indicator_id')->flip();
            $existing = DB::table('ndi.indicators')->where('code', 'like', 'RP\_%')->get()->keyBy('code');
            $ids = $existing->map(fn ($i) => $i->id)->all();

            $categories = [];
            foreach (self::rows('ndi_questionnaire_categories.txt', 7) as $n => [$code, $section, $status, $pillar, $en, $si, $ta]) {
                [$capital, $sectionPillar] = self::SECTIONS[$section];
                $row = ['section' => $section, 'name_en' => $en, 'name_si' => $si, 'name_ta' => $ta, 'sort_order' => ($n + 1) * 10,
                    'capital_id' => $capital ? $capitals[$capital] : null, 'pillar_id' => ($p = $pillar ?: $sectionPillar) ? $pillars[$p] : null];
                // The status is set once: a heading the steward has defined since must not go back to "awaiting".
                DB::table('ndi.resource_categories')->upsert(['code' => $code, 'status' => $status === 'blank' ? 'awaiting_definition' : 'defined'] + $row, ['code'], array_keys($row));
                $categories[$code] = DB::table('ndi.resource_categories')->where('code', $code)->first();
            }

            $order = [];
            $links = [];
            $questions = self::rows('ndi_questionnaire.txt', 13);
            $crosswalk = $this->crosswalk(array_column($questions, 0), $capitals, $report);
            // Ratios name their numerator and denominator by code, so those must exist first on a fresh database.
            usort($questions, fn ($a, $b) => ($a[2] === 'r') <=> ($b[2] === 'r'));
            foreach ($questions as [$code, $categoryCode, $type, $unit, $direction, $access, $required, $showIf, $options, $link, $en, $si, $ta]) {
                $category = $categories[$categoryCode] ?? throw new RuntimeException("$code: unknown category $categoryCode.");
                [$valueType, $aggregation] = self::TYPES[$type];
                $order[$category->section] = ($order[$category->section] ?? 0) + 10;
                $accessLevel = ['' => 'public', 'I' => 'internal', 'R' => 'restricted'][$access];
                $row = [
                    'name_en' => $en, 'name_si' => $si, 'name_ta' => $ta, 'unit' => $unit ?: null, 'value_type' => $valueType, 'aggregation' => $aggregation,
                    'direction' => ['' => 'neutral', '+' => 'higher_better', '-' => 'lower_better'][$direction], 'access_level' => $accessLevel,
                    // Sensitive counts stay hidden publicly until enough GN divisions report (de-identified analysis, A4.5).
                    'min_public_sample' => $accessLevel === 'restricted' ? 5 : 1,
                    'profile_section' => $category->section, 'category_id' => $category->id, 'sort_order' => $order[$category->section], 'frequency' => 'annual',
                    'capital_id' => $crosswalk[$code][0] ?? $category->capital_id, 'sdg_indicator_id' => $crosswalk[$code][1] ?? null,
                    'pillar_id' => $category->pillar_id, 'required' => $required === '1',
                    'min_value' => in_array($type, ['n', 'm'], true) ? 0 : null,
                    'show_if' => $showIf ? json_encode(self::condition($showIf)) : null,
                    'options' => $type === 'c' ? json_encode(array_map(fn ($value, $l) => ['value' => (string) $value, 'label_en' => $l[0], 'label_si' => $l[1], 'label_ta' => $l[2]],
                        array_keys(self::OPTIONS[$options]), self::OPTIONS[$options]), JSON_UNESCAPED_UNICODE) : null,
                    'definition' => $type === 'c' ? 'The answer options are a proposal, to be confirmed by the data owner.' : ($type === 'n' && !$unit ? 'Unit to be confirmed by the data owner.' : null),
                ];
                if ($type === 'r') {
                    [$numerator, $denominator] = explode('/', $options);
                    // The aggregator states ratios per 100 and recalculates them from the summed counts at every level.
                    $row = ['numerator_id' => $ids[$numerator], 'denominator_id' => $ids[$denominator], 'min_value' => null,
                        'calculation_method' => '100 × numerator ÷ denominator, recalculated from the summed counts at every level.'] + $row;
                    if ($unit !== '%') $row['value_type'] = 'number';
                }

                $old = $existing[$code] ?? null;
                if (!$old) {
                    $ids[$code] = DB::table('ndi.indicators')->insertGetId(['code' => $code] + $row);
                    $report['added']++;
                } else {
                    $free = !isset($edited[$old->id]) && !isset($used[$old->id]);
                    $change = $free ? $row : array_filter($row, fn ($v, $k) => $v !== null && $old->$k === null, ARRAY_FILTER_USE_BOTH);
                    $change = array_filter($change, fn ($v, $k) => !self::same($v, $old->$k), ARRAY_FILTER_USE_BOTH);
                    if ($change) {
                        DB::table('ndi.indicators')->where('id', $old->id)->update($change + ['updated_at' => now()]);
                        $report[$free ? 'updated' : 'filled']++;
                    }
                }
                if ($link) $links[] = [$code, $link];
            }

            // Two earlier questions stood for headings the source leaves blank; unanswered, they step aside for the category.
            DB::table('ndi.indicators')->whereIn('code', ['RP_NAT_COASTAL', 'RP_NAT_RENEWABLE'])->where('active', true)
                ->whereNotIn('id', $used->keys())->whereNotIn('id', $edited->keys())->update(['active' => false, 'updated_at' => now()]);

            foreach ($links as [$code, $link]) $this->link($ids[$code], $code, $link, $report);
            $report['questions'] = count($questions);
        });
        return $report;
    }

    /**
     * code => [capital id or null, SDG indicator id or null] from ndi_indicator_links.txt. A misspelt code stops the
     * seed; SDG links wait, with a note, until ndi:import-sdg has loaded the SDG indicators.
     *
     * @return array<string, array{0: ?int, 1: ?int}>
     */
    private function crosswalk(array $questionCodes, $capitals, array &$report): array
    {
        $known = array_flip($questionCodes);
        $sdg = DB::table('ndi.sdg_indicators')->pluck('id', 'code');
        $result = [];
        $waiting = 0;
        foreach (self::rows('ndi_indicator_links.txt', 3) as [$code, $capital, $sdgCode]) {
            if (!isset($known[$code])) throw new RuntimeException("ndi_indicator_links.txt: $code is not a questionnaire indicator.");
            if (isset($result[$code])) throw new RuntimeException("ndi_indicator_links.txt: $code is listed twice.");
            if ($capital !== '' && !isset($capitals[$capital])) throw new RuntimeException("ndi_indicator_links.txt: $code names unknown Capital $capital.");
            if ($sdgCode !== '' && $sdg->isNotEmpty() && !isset($sdg[$sdgCode])) throw new RuntimeException("ndi_indicator_links.txt: $code names unknown SDG indicator $sdgCode.");
            if ($sdgCode !== '' && $sdg->isEmpty()) $waiting++;
            $result[$code] = [$capital !== '' ? $capitals[$capital] : null, $sdgCode !== '' ? ($sdg[$sdgCode] ?? null) : null];
        }
        if ($waiting) $report['notes'][] = "$waiting SDG links wait for the SDG indicators: run ndi:import-sdg, then ndi:setup again.";
        return $result;
    }

    /** Proposes the Administration item a question measures. The steward approves it; nothing is approved here. */
    private function link(int $indicatorId, string $code, string $link, array &$report): void
    {
        [$section, $name] = explode(':', $link, 2);
        $items = DB::select('SELECT ceycode, cey_level FROM public.administrations WHERE ceycode IS NOT NULL AND section = ? AND lower(trim(name_en)) = lower(?) ORDER BY cey_level NULLS LAST, ceycode', [$section, $name]);
        // Of several items with the same name, the highest one is meant; two on the same level are for a person to choose.
        if (!$items || (isset($items[1]) && $items[1]->cey_level === $items[0]->cey_level)) {
            $report['notes'][] = "$code: " . ($items ? count($items) . " Administration items are named \"$name\"; choose one in Factor links." : "no Administration item is named \"$name\".");
            return;
        }
        $report['links'] += DB::table('ndi.factor_mappings')->insertOrIgnore([
            'ceycode' => $items[0]->ceycode, 'target_type' => 'indicator', 'indicator_id' => $indicatorId, 'relation_type' => 'direct', 'relevance' => 'high',
            'rationale' => "The question measures the Administration item \"$name\".", 'status' => 'pending', 'suggested' => true, 'confidence' => 0.9,
            'suggestion_method' => self::METHOD, 'proposed_by_sub' => 'system:questionnaire', 'proposed_by_name' => 'Questionnaire catalogue',
        ]);
    }

    /** "CODE=yes" → equals yes; "CODE>0" → any amount above zero. */
    private static function condition(string $text): array
    {
        if (preg_match('/^(\w+)=(.+)$/', $text, $m)) return ['indicator_code' => $m[1], 'equals' => $m[2]];
        if (preg_match('/^(\w+)>(\d+)$/', $text, $m)) return ['indicator_code' => $m[1], 'above' => (int) $m[2]];
        throw new RuntimeException("Unreadable condition: $text");
    }

    private static function same(mixed $new, mixed $old): bool
    {
        if (is_string($new) && str_starts_with($new, '{') || is_string($new) && str_starts_with($new, '[')) return json_decode($new, true) == json_decode((string) $old, true);
        if (is_bool($new)) return $new === (bool) $old;
        return $new === null || $old === null ? $new === $old : (string) $new === (string) $old;
    }

    /** @return list<list<string>> */
    private static function rows(string $file, int $columns): array
    {
        $rows = [];
        foreach (file(database_path("data/$file"), FILE_IGNORE_NEW_LINES) ?: throw new RuntimeException("Cannot read $file.") as $n => $line) {
            if ($line === '' || $line[0] === '#') continue;
            $row = explode('|', $line);
            if (count($row) !== $columns) throw new RuntimeException("$file line " . ($n + 1) . ': expected ' . $columns . ' columns, found ' . count($row) . '.');
            $rows[] = $row;
        }
        return $rows;
    }
}
