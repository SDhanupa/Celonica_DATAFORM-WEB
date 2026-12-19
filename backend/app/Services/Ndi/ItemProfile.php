<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * The "Data Item Detail" record: one Administration item in one GN division.
 *
 * The catalogue below is the client's layout (twelve profiles). Profiles tied to one of the nine components also show
 * the item's approved component links there, so the component grid says what relates and the facts say what is true
 * in this place. Every field resolves to exactly one state (see state()); nothing is shown as a value unless a fact
 * was recorded, and a fact is "verified" only after someone other than its author checks it against a source.
 */
class ItemProfile
{
    /** field => [label_en, label_si, type (text|number|point), unit, access level]. */
    public const SECTIONS = [
        'activity' => ['title_en' => 'Activity profile', 'title_si' => 'ක්‍රියාවලි පැතිකඩ', 'components' => [], 'fields' => [
            'definition' => ['Definition', 'අර්ථ දැක්වීම', 'text', null, 'public'],
            'scope' => ['Scope', 'විෂය පරාසය', 'text', null, 'public'],
            'key_features' => ['Key features', 'ප්‍රධාන ලක්ෂණ', 'text', null, 'public'],
        ]],
        'technical' => ['title_en' => 'Technical parameters', 'title_si' => 'තාක්ෂණික පරාමිතීන්', 'components' => [], 'fields' => [
            'method' => ['Method', 'ක්‍රමය', 'text', null, 'public'],
            'system' => ['System', 'පද්ධතිය', 'text', null, 'public'],
            'standards' => ['Standards', 'ප්‍රමිති', 'text', null, 'public'],
        ]],
        'sites' => ['title_en' => 'Sites & locations', 'title_si' => 'ස්ථාන හා පිහිටීම', 'components' => ['Location'], 'fields' => [
            'site' => ['Site', 'ස්ථානය', 'text', null, 'public'],
            'area' => ['Area', 'භූ ප්‍රමාණය', 'number', 'ha', 'public'],
            // Exact positions are restricted, as on the map and the resource register.
            'coordinates' => ['Coordinates', 'ඛණ්ඩාංක', 'point', null, 'restricted'],
            'land_use' => ['Land use', 'ඉඩම් භාවිතය', 'text', null, 'public'],
            'water_source' => ['Water source', 'ජල ප්‍රභවය', 'text', null, 'public'],
        ]],
        'goods' => ['title_en' => 'Species & goods', 'title_si' => 'විශේෂ / භාණ්ඩ', 'components' => ['Goods'], 'fields' => [
            'examples' => ['Species or goods (examples)', 'උදාහරණ', 'text', null, 'public'],
            'inputs' => ['Inputs', 'ආදාන', 'text', null, 'public'],
            'outputs' => ['Outputs', 'නිමැවුම්', 'text', null, 'public'],
            'quality' => ['Quality', 'ගුණාත්මකභාවය', 'text', null, 'public'],
        ]],
        'people' => ['title_en' => 'People & organisations', 'title_si' => 'පුද්ගලයින් හා සංවිධාන', 'components' => ['Person', 'Organisation'], 'fields' => [
            'roles' => ['Roles', 'භූමිකා', 'text', null, 'public'],
            'skills' => ['Skills', 'කුසලතා', 'text', null, 'public'],
            'workforce' => ['Workforce', 'ශ්‍රම බලකාය', 'number', 'persons', 'public'],
            'organisations' => ['Organisations', 'සංවිධාන', 'text', null, 'public'],
        ]],
        'process' => ['title_en' => 'Production process', 'title_si' => 'නිෂ්පාදන ක්‍රියාවලිය', 'components' => ['Process'], 'fields' => [
            'stages' => ['Process stages', 'ක්‍රියාවලි අදියර', 'text', null, 'public'],
            'inputs' => ['Inputs', 'ආදාන', 'text', null, 'public'],
            'methods' => ['Methods', 'ක්‍රම', 'text', null, 'public'],
            'outputs' => ['Outputs', 'ප්‍රතිදාන', 'text', null, 'public'],
            'equipment' => ['Equipment', 'උපකරණ', 'text', null, 'public'],
        ]],
        'economic' => ['title_en' => 'Economic profile', 'title_si' => 'ආර්ථික පැතිකඩ', 'components' => [], 'fields' => [
            'cost' => ['Cost (estimated, per year)', 'වියදම', 'number', 'LKR', 'internal'],
            'revenue' => ['Revenue (estimated, per year)', 'ආදායම', 'number', 'LKR', 'internal'],
            'market' => ['Market', 'වෙළඳපොළ', 'text', null, 'public'],
            'value_chain' => ['Value chain', 'වටිනාකම් දාමය', 'text', null, 'public'],
        ]],
        'time' => ['title_en' => 'Time profile', 'title_si' => 'කාල පැතිකඩ', 'components' => ['Time'], 'fields' => [
            'season' => ['Season', 'කාල සීමාව', 'text', null, 'public'],
            'cycle' => ['Cycle', 'චක්‍රය', 'text', null, 'public'],
            'frequency' => ['Frequency', 'සංඛ්‍යාතය', 'text', null, 'public'],
        ]],
        'management' => ['title_en' => 'Management profile', 'title_si' => 'කළමනාකරණ පැතිකඩ', 'components' => ['Management'], 'fields' => [
            'responsibility' => ['Responsibility', 'වගකීම', 'text', null, 'public'],
            'planning' => ['Planning', 'සැලසුම්', 'text', null, 'public'],
            'monitoring' => ['Monitoring', 'නිරීක්ෂණය', 'text', null, 'public'],
        ]],
        'knowledge' => ['title_en' => 'Knowledge profile', 'title_si' => 'දැනුම් පැතිකඩ', 'components' => ['Knowledge'], 'fields' => [
            'traditional' => ['Traditional knowledge', 'සාම්ප්‍රදායික දැනුම', 'text', null, 'public'],
            'technical' => ['Technical knowledge', 'තාක්ෂණික දැනුම', 'text', null, 'public'],
            'research' => ['Research', 'පර්යේෂණ', 'text', null, 'public'],
        ]],
        'laws' => ['title_en' => 'Applicable laws', 'title_si' => 'අදාළ නීති', 'components' => [], 'fields' => [
            'law' => ['Law', 'නීතිය', 'text', null, 'public'],
            'provision' => ['Legal provision', 'විධිවිධාන', 'text', null, 'public'],
        ]],
        'services' => ['title_en' => 'Services profile', 'title_si' => 'සේවා පැතිකඩ', 'components' => ['Services'], 'fields' => [
            'service' => ['Service', 'සේවාව', 'text', null, 'public'],
            'provider' => ['Provider', 'සපයන්නා', 'text', null, 'public'],
            'coverage' => ['Coverage', 'ආවරණය', 'text', null, 'public'],
        ]],
    ];

    public const MISSING = ['not_applicable', 'no_data', 'not_collected'];

    /** ['label_en', 'label_si', 'type', 'unit', 'access'] for "section.field", or null. */
    public static function field(string $key): ?array
    {
        [$section, $field] = array_pad(explode('.', $key, 2), 2, '');
        $def = self::SECTIONS[$section]['fields'][$field] ?? null;
        return $def ? array_combine(['label_en', 'label_si', 'type', 'unit', 'access'], $def) : null;
    }

    /**
     * The one state a field is in, in order of precedence:
     * restricted (outside the caller's scope) → not_recorded → the stated reason there is no value →
     * rejected → awaiting_source (a value nobody can check yet) → its verification status.
     */
    public static function state(?object $fact, bool $visible, int $evidence): string
    {
        if (!$visible) return 'restricted';
        if (!$fact) return 'not_recorded';
        if ($fact->status === 'rejected') return 'rejected';
        if ($fact->missing_reason) return $fact->missing_reason;
        if (!$fact->source_id && $evidence === 0) return 'awaiting_source';
        return $fact->status;
    }

    /** A value can be verified once it names a source or has a file; a stated "no value" needs neither. */
    public static function checkable(object $fact, int $evidence): bool
    {
        return $fact->missing_reason !== null || $fact->source_id !== null || $evidence > 0;
    }

    /**
     * Overall verification and review status of the record (right-hand panel).
     * @param array<array{state:string, status:?string}> $rows one per field
     */
    public static function summarise(array $rows): array
    {
        $count = fn (callable $test) => count(array_filter($rows, $test));
        $visible = $count(fn ($r) => $r['state'] !== 'restricted');
        $recorded = $visible - $count(fn ($r) => $r['state'] === 'not_recorded');
        $verified = $count(fn ($r) => in_array($r['status'], Verification::VERIFIED, true));
        $awaitingSource = $count(fn ($r) => $r['state'] === 'awaiting_source');
        $awaitingReview = $count(fn ($r) => $r['status'] === 'unverified' && $r['state'] !== 'awaiting_source');
        $rejected = $count(fn ($r) => $r['state'] === 'rejected');
        return [
            'fields' => count($rows), 'visible' => $visible, 'recorded' => $recorded, 'verified' => $verified,
            'awaiting_review' => $awaitingReview, 'awaiting_source' => $awaitingSource, 'rejected' => $rejected, 'restricted' => count($rows) - $visible,
            'completeness_pct' => $visible ? round(100 * $recorded / $visible, 1) : null,
            'verified_pct' => $recorded ? round(100 * $verified / $recorded, 1) : null,
            'verification' => $verified === 0 ? 'not_verified' : ($verified === $recorded ? 'verified' : 'partly_verified'),
            'review' => $rejected ? 'needs_correction' : ($awaitingReview || $awaitingSource ? 'pending' : ($recorded ? 'up_to_date' : 'not_started')),
        ];
    }

    /** Industry code carried in the names of the industry classification (1.4.4…), e.g. "0321.02 - Farming of …". */
    public static function industryCode(object $item): ?string
    {
        if (!str_starts_with((string) $item->code, '1.4.4')) return null;
        return preg_match('/^(\d{2,4}(?:\.\d{1,2})?)\s+-\s+/', (string) $item->name_en, $m) ? $m[1] : null;
    }

    /**
     * Where an item sits, top first: exactly the parents the Explorer tree follows (ndi.factor_links), so the card, the item page and
     * the tree never disagree. A step the master gives no parent for comes from ndi.factor_parents (one exact code level up, or the
     * steward's choice) and is marked source 'code' with how many rows share that code. The master's codes alone are not read: they
     * often do not nest (Sigiriya 1.1.1.1.1.1.1.3788 sits under Dambulla 1.1.1.1.1.1.62) and skip levels.
     */
    public static function classificationPath(object $item): array
    {
        return array_map(fn ($p) => (object) ['ceycode' => $p->ceycode, 'code' => $p->code, 'level' => $p->level, 'name_en' => $p->name_en, 'name_si' => $p->name_si,
            'name_ta' => $p->name_ta, 'source' => $p->by_code ? 'code' : 'master', 'shared_by' => (int) $p->shared_by], DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT l.parent_ceycode AS ceycode, l.by_code, 1 AS depth, ARRAY[l.ceycode]::varchar[] AS seen FROM ndi.factor_links l WHERE l.ceycode = ?
                UNION ALL
                SELECT l.parent_ceycode, l.by_code, up.depth + 1, up.seen || l.ceycode FROM up JOIN ndi.factor_links l ON l.ceycode = up.ceycode
                 WHERE up.depth < 30 AND NOT l.parent_ceycode = ANY(up.seen)
            )
            SELECT a.ceycode, a.code, a.level, a.name_en, a.name_si, a.name_ta, up.by_code,
                   CASE WHEN up.by_code THEN (SELECT count(*) FROM public.administrations s WHERE s.section = a.section AND s.code = a.code) ELSE 1 END AS shared_by
            FROM up JOIN public.administrations a ON a.ceycode = up.ceycode ORDER BY up.depth DESC
            SQL, [$item->ceycode]));
    }

    /** Everything the page needs, filtered to what the caller may see. Null when the item or GN does not exist. */
    public static function dossier(NdiAccess $access, string $ceycode, string $gnCode): ?array
    {
        $item = DB::selectOne('SELECT ceycode, parent_ceycode, section, code, level, cey_level, name_en, name_si, name_ta, source_code, legacy_code,
                code_status, verification_status, validation_notes FROM public.administrations WHERE ceycode = ?', [$ceycode]);
        $gn = $access->gn($gnCode) ? DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$gnCode]) : null;
        if (!$item || !$gn) return null;
        $item->industry_code = self::industryCode($item);
        $item->path = self::classificationPath($item);

        $facts = collect(DB::select(<<<'SQL'
            SELECT f.*, s.code AS source_code, s.name AS source_name,
                   (SELECT count(*) FROM ndi.evidence_links l WHERE l.item_fact_id = f.id) AS evidence_count
            FROM ndi.item_facts f LEFT JOIN ndi.data_sources s ON s.id = f.source_id
            WHERE f.ceycode = ? AND f.gn_code = ? AND f.is_current
            SQL, [$ceycode, $gnCode]))->keyBy('field_key');

        $grid = ComponentLinks::grid($ceycode, false);
        $linksBySection = collect($grid['components'])->mapWithKeys(fn ($c) => [$c['section'] => $c['links']]);

        $states = [];
        $sections = [];
        foreach (self::SECTIONS as $sectionKey => $section) {
            $fields = [];
            foreach ($section['fields'] as $fieldKey => $_) {
                $key = "$sectionKey.$fieldKey";
                $def = self::field($key);
                $visible = $def['access'] === 'public' || $access->can('view', $gnCode, $ceycode, $def['access']);
                $fact = $visible ? $facts->get($key) : null;
                $evidence = (int) ($fact->evidence_count ?? 0);
                $state = self::state($fact, $visible, $evidence);
                $states[] = ['state' => $state, 'status' => $fact->status ?? null];
                $fields[] = ['key' => $key, 'label_en' => $def['label_en'], 'label_si' => $def['label_si'], 'type' => $def['type'], 'unit' => $def['unit'],
                    'access' => $def['access'], 'state' => $state,
                    'fact' => $fact ? self::present($fact) : null,
                    'can_submit' => $access->sub !== null && $access->can('submit', $gnCode, $ceycode, $def['access']),
                    'settable' => $fact ? self::settable($access, $fact, $evidence) : []];
            }
            $components = $section['components'];
            $sections[] = ['key' => $sectionKey, 'title_en' => $section['title_en'], 'title_si' => $section['title_si'], 'components' => $components,
                'own_component' => in_array($item->section, $components, true),
                'links' => collect($components)->flatMap(fn ($c) => $linksBySection[$c] ?? [])->values()->all(),
                'fields' => $fields];
        }

        return ['item' => $item, 'gn' => $gn, 'sections' => $sections, 'summary' => self::summarise($states),
            'sources' => $facts->filter(fn ($f) => $f->source_id && in_array("$f->field_key", self::visibleKeys($sections), true))
                ->map(fn ($f) => ['id' => $f->source_id, 'code' => $f->source_code, 'name' => $f->source_name])->unique('id')->values(),
            'linked' => self::linked($access, $ceycode, $gnCode, $grid, $facts),
            'ai' => self::aiConfidence($grid)];
    }

    /** The verification statuses this caller may set on this fact now; empty when none. */
    public static function settable(NdiAccess $access, object $fact, int $evidence): array
    {
        if (!$fact->is_current || !$access->sub) return [];
        $grant = $access->grantFor('verify', $fact->gn_code, $fact->ceycode, $fact->access_level);
        if (!$grant) return [];
        if ($fact->collected_by_sub === $access->sub && !$access->steward) return [];
        $statuses = array_filter(Verification::settableBy($grant), fn ($s) => Verification::transitionAllowed($fact->status, $s));
        if (!self::checkable($fact, $evidence)) $statuses = array_filter($statuses, fn ($s) => $s === 'rejected');
        return array_values($statuses);
    }

    /** A fact as the page shows it: never the collector's account id. */
    public static function present(object $f): array
    {
        return ['id' => $f->id, 'value_text' => $f->value_text, 'value_numeric' => $f->value_numeric === null ? null : (float) $f->value_numeric,
            'latitude' => $f->latitude === null ? null : (float) $f->latitude, 'longitude' => $f->longitude === null ? null : (float) $f->longitude,
            'unit' => $f->unit, 'missing_reason' => $f->missing_reason, 'status' => $f->status, 'method' => $f->method, 'access_level' => $f->access_level,
            'source_id' => $f->source_id, 'source_code' => $f->source_code ?? null, 'source_name' => $f->source_name ?? null, 'source_note' => $f->source_note,
            'evidence_count' => (int) ($f->evidence_count ?? 0), 'collected_by_name' => $f->collected_by_name, 'collected_on' => $f->collected_on,
            'notes' => $f->notes, 'is_current' => $f->is_current, 'supersedes_id' => $f->supersedes_id, 'created_at' => $f->created_at, 'updated_at' => $f->updated_at];
    }

    private static function visibleKeys(array $sections): array
    {
        return collect($sections)->flatMap(fn ($s) => $s['fields'])->filter(fn ($f) => $f['state'] !== 'restricted')->pluck('key')->all();
    }

    /** Counts for the "Linked data" panel: approved component links by component, projects here, evidence files. */
    private static function linked(NdiAccess $access, string $ceycode, string $gnCode, array $grid, $facts): array
    {
        $bySection = collect($grid['components'])->mapWithKeys(fn ($c) => [$c['section'] => count($c['links'])]);
        $projects = collect(DB::select(<<<'SQL'
            SELECT DISTINCT p.id, p.access_level FROM ndi.projects p
            JOIN ndi.project_factors pf ON pf.project_id = p.id AND pf.ceycode = ?
            JOIN ndi.project_locations l ON l.project_id = p.id AND l.gn_code = ?
            SQL, [$ceycode, $gnCode]))->filter(fn ($p) => $p->access_level === 'public' || $access->can('view', $gnCode, null, $p->access_level));
        return ['organisations' => $bySection['Organisation'] ?? 0, 'persons' => $bySection['Person'] ?? 0, 'goods' => $bySection['Goods'] ?? 0,
            'services' => $bySection['Services'] ?? 0, 'knowledge' => $bySection['Knowledge'] ?? 0, 'locations' => $bySection['Location'] ?? 0,
            'projects' => $projects->count(), 'evidence' => (int) $facts->sum('evidence_count')];
    }

    /** Mean confidence of the approved component links that came from an AI suggestion; null when there are none. */
    private static function aiConfidence(array $grid): ?array
    {
        $ai = collect($grid['components'])->flatMap(fn ($c) => $c['links'])
            ->filter(fn ($l) => $l->status === 'approved' && $l->suggested && str_starts_with((string) $l->suggestion_method, 'claude') && $l->confidence !== null);
        return $ai->isEmpty() ? null : ['links' => $ai->count(), 'mean_confidence' => round((float) $ai->avg(fn ($l) => (float) $l->confidence), 3)];
    }
}
