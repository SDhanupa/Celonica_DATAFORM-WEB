<?php

namespace App\Services\Ndi;

use App\Services\RapidFire\VillageAnswers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Universal Data Card: one Administration item seen in one context, a place AND a subject (client guideline §6, §15).
 *
 * Place and subject are two independent dimensions. A record belongs to the context only when its GN division lies in the place
 * and its CEYCODE in the subject; nothing from another place or subject is ever used instead. Links to Capitals, Pillars, SDG
 * targets, laws and other items belong to the item itself, so they are the same in every place.
 */
class DataCards
{
    public const PAGE = 20;

    /** Codes of plants in the master: forest trees, woody, medicinal, annual and perennial. */
    public const PLANTS = '1.10.';

    /** Where records about an item are kept: table, the column that marks a live row, and the column the verification log names it by. */
    private const RECORDS = ['details' => ['item_facts', 'is_current', 'item_fact_id'], 'assets' => ['resource_assets', 'active', 'asset_id'],
        'risks' => ['risk_profiles', 'active', 'risk_id'], 'organizations' => ['community_organizations', 'active', 'community_organization_id']];

    public static function item(string $ceycode): ?object
    {
        return DB::selectOne('SELECT * FROM public.administrations WHERE ceycode = ?', [$ceycode]);
    }

    /**
     * The card's place and subject after both are applied. A narrower choice wins over a wider one that contains it; when neither
     * contains the other the context is empty, and `mismatch` says which dimension ruled it out.
     *
     * @return array{area: object, subject: string, place: ?object, mismatch: ?string, field: object}
     */
    public static function context(object $item, ?string $geographyId, ?string $fieldId): array
    {
        $area = self::area($geographyId);
        $field = $fieldId === null || $fieldId === $item->ceycode ? $item : self::item($fieldId);
        if (!$field) throw ValidationException::withMessages(['field_id' => 'No Administration item has this CEYCODE.']);
        $mismatch = null;

        $subject = $item->ceycode;
        if ($field !== $item && !isset(FactorTree::codes($field->ceycode)[$item->ceycode])) {
            if (isset(FactorTree::codes($item->ceycode)[$field->ceycode])) $subject = $field->ceycode;
            else $mismatch = 'field';
        }
        // A Location item that is itself a province, district, DS or GN division holds the records of that place only.
        $place = FactorArea::of($item);
        if ($place) {
            if (self::contains($area, $place)) $area = $place;
            elseif (!self::contains($place, $area)) $mismatch ??= 'geography';
        }
        return ['area' => $area, 'subject' => $subject, 'place' => $place, 'mismatch' => $mismatch, 'field' => $field];
    }

    public static function area(?string $geographyId): object
    {
        return DB::selectOne('SELECT * FROM ndi.geo_units WHERE code = ?', [$geographyId ?? 'LK']) ?? throw ValidationException::withMessages(['geography_id' => 'Unknown area.']);
    }

    private static function contains(object $outer, object $inner): bool
    {
        if ($outer->level === 'national' || $outer->code === $inner->code) return true;
        $order = ['national', ...array_keys(NdiAccess::GEO_COLUMN)];
        if (array_search($outer->level, $order, true) >= array_search($inner->level, $order, true)) return false;
        return DB::table('ndi.gn_units')->where(NdiAccess::GEO_COLUMN[$outer->level], $outer->code)->where(NdiAccess::GEO_COLUMN[$inner->level], $inner->code)->exists();
    }

    /** Keeps rows whose GN division lies in the area. $gnColumn is a trusted expression. */
    public static function inArea(Builder $query, string $gnColumn, object $area): Builder
    {
        if ($area->level === 'national') return $query;
        if ($area->level === 'gn') return $query->where($gnColumn, $area->code);
        return $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.gn_units as area_gn')->whereColumn('area_gn.gn_code', $gnColumn)->where('area_gn.' . NdiAccess::GEO_COLUMN[$area->level], $area->code));
    }

    /** From the country down to the area itself. @return list<object> */
    public static function areaPath(object $area): array
    {
        $path = [$area];
        while ($path[0]->parent_code) {
            $up = DB::selectOne('SELECT * FROM ndi.geo_units WHERE code = ?', [$path[0]->parent_code]);
            if (!$up) break;
            array_unshift($path, $up);
        }
        return $path;
    }

    /** Everything above the tabs, with one summary line per kind of record in this context. */
    public static function card(NdiAccess $access, object $item, array $context): array
    {
        ['area' => $area, 'mismatch' => $mismatch, 'field' => $field] = $context;
        $answers = self::answers($access, $item, $context);
        $summary = $mismatch ? [] : self::summary($access, $item, $context);

        $records = array_intersect_key($summary, self::RECORDS + ['indicators' => 1]);
        $count = array_sum(array_column($records, 'count'));
        $verified = array_sum(array_column($records, 'verified'));
        $asked = $answers['summary'];
        $restricted = collect($summary)->contains(fn ($l) => $l['restricted'] ?? false);
        return [
            'id' => $item->ceycode, 'code' => $item->code, 'type' => $item->section, 'level' => $item->level, 'cey_level' => $item->cey_level,
            'name_en' => $item->name_en, 'name_si' => $item->name_si, 'name_ta' => $item->name_ta,
            'description' => self::description($item), 'status' => $item->verification_status,
            'images' => $images = self::images($access, $item), 'primary_image' => self::primary($images),
            'context' => [
                'geography_id' => $area->code, 'geography_path' => self::areaPath($area),
                'field_id' => $field->ceycode, 'field_path' => [...ItemProfile::classificationPath($field), self::node($field)],
                'place' => $context['place'], 'mismatch' => $mismatch,
            ],
            'answers' => $answers,
            'summary' => $summary + ['legal' => ['count' => self::laws($access, $item->ceycode)->where('link_status', 'approved')->count()]],
            'quality' => [
                'status' => $mismatch ? 'not_applicable' : self::state($count, $verified, $summary['indicators']['stale'], ($asked['places_answered'] ?? 0) > 0, ($asked['pending'] ?? 0) > 0, $restricted),
                'records' => $count, 'restricted' => $restricted, 'verified' => $verified, 'verified_at' => self::newest(array_column($records, 'verified_at')),
                'source_count' => count(array_unique(array_merge([], ...array_values(array_column($records, 'sources'))))),
                'last_updated' => self::newest([...array_column($records, 'updated_at'), $asked['updated_at'] ?? null]),
            ],
        ];
    }

    private static function newest(array $dates): ?string
    {
        return collect($dates)->filter()->sortBy(fn ($d) => strtotime($d))->last();
    }

    /**
     * The one data status of a context (guideline §12). Nothing recorded is said as such and never shown as zero, and figures past
     * their reporting cycle need an update whether or not they were verified once.
     */
    public static function state(int $records, int $verified, bool $stale = false, bool $answered = false, bool $waiting = false, bool $restricted = false): string
    {
        if ($records === 0) return $answered ? 'available' : ($waiting ? 'pending' : ($restricted ? 'restricted' : 'not_recorded'));
        if ($stale) return 'needs_update';
        return $verified === $records ? 'verified' : ($verified > 0 || $answered ? 'available' : 'pending');
    }

    private static function node(object $item): object
    {
        return (object) ['ceycode' => $item->ceycode, 'code' => $item->code, 'level' => $item->level, 'name_en' => $item->name_en, 'name_si' => $item->name_si, 'name_ta' => $item->name_ta];
    }

    private static function description(object $item): ?array
    {
        $row = $item->category_id && $item->category !== 'GN' ? DB::table('public.categories')->where('id', $item->category_id)->first(['description_en', 'description_si', 'description_ta']) : null;
        return $row && ($row->description_en || $row->description_si || $row->description_ta) ? ['name_en' => $row->description_en, 'name_si' => $row->description_si, 'name_ta' => $row->description_ta] : null;
    }

    /** Pictures everybody may see: approved ones, and those of an open catalogue, whose owner and licence are known. A trusted expression. */
    public const SHOWN = "(status = 'approved' OR (status = 'pending' AND origin = 'catalogue'))";

    /**
     * The pictures of an item, main one first; a waiting one only for the person who sent it and the steward. The main picture is an
     * approved one, then that of its category, then one found in an open catalogue, then that of the nearest group above it, named as such.
     */
    /** The card's main picture (guideline §7, §15.1): the one chosen as main, else an approved one, else one from an open catalogue; none means the placeholder. */
    public static function primary(array $images): ?array
    {
        foreach ([fn ($i) => $i['is_primary'], fn ($i) => $i['status'] === 'approved', fn ($i) => $i['origin'] === 'catalogue'] as $rule) {
            foreach ($images as $i) if ($rule($i)) return $i;
        }
        return null;
    }

    public static function images(NdiAccess $access, object $item): array
    {
        $rows = DB::table('ndi.media_register')->where('ceycode', $item->ceycode)->where('status', '<>', 'rejected')
            ->when(!$access->steward, fn ($q) => $q->where(fn ($w) => $w->whereRaw(self::SHOWN)->orWhere('added_by_sub', $access->sub ?? '')))
            ->orderByDesc('is_primary')->orderBy('status')->orderBy('id')->get();
        $images = $rows->map(fn ($m) => self::image($access, $m))->all();
        if ($item->category === 'GN' || $rows->contains('status', 'approved')) return $images;
        $category = $item->category_id ? DB::table('public.categories')->where('id', $item->category_id)->first(['name_en', 'image_path']) : null;
        if ($category?->image_path) return [self::categoryImage($category), ...$images];
        $group = $rows->contains('origin', 'catalogue') ? null : self::groupImage($access, $item);
        return $group ? [$group, ...$images] : $images;
    }

    private static function categoryImage(object $category): array
    {
        return ['id' => null, 'url' => $category->image_path, 'alt_text' => $category->name_en, 'owner' => null, 'source' => null, 'licence' => null, 'status' => 'approved', 'is_primary' => true, 'origin' => 'category'];
    }

    /** The picture of the nearest group above an item. Never for plants: the picture of one would pass for another. */
    private static function groupImage(NdiAccess $access, object $item): ?array
    {
        if ($item->section !== 'Location' || str_starts_with((string) $item->code, self::PLANTS)) return null;
        $path = array_reverse(ComponentLinks::path($item->ceycode));
        $codes = array_column($path, 'ceycode');
        // Best last: keyBy keeps the last one of each group.
        $media = DB::table('ndi.media_register')->whereIn('ceycode', $codes)->whereRaw(self::SHOWN)->orderBy('is_primary')->orderByDesc('status')->orderByDesc('id')->get()->keyBy('ceycode');
        $categories = DB::table('public.administrations as a')->join('public.categories as c', 'c.id', '=', 'a.category_id')->whereIn('a.ceycode', $codes)->where('c.image_path', '<>', '')->get(['a.ceycode', 'c.name_en', 'c.image_path'])->keyBy('ceycode');
        foreach ($path as $i => $group) {
            // Only the two nearest groups, and the top of a branch ("Building/Land") only for its own children: a fruit seller standing
            // for a jewellery shop would mislead the people who answer.
            if ($i > 1 || ($i > 0 && $i === count($path) - 1)) break;
            $own = $media[$group->ceycode] ?? null;
            $category = $categories[$group->ceycode] ?? null;
            $image = $category && $own?->status !== 'approved' ? self::categoryImage($category) : ($own ? self::image($access, $own) : null);
            // Its review belongs to the group's own card.
            if ($image) return ['id' => null, 'of' => ['ceycode' => $group->ceycode, 'name_en' => $group->name_en, 'name_si' => $group->name_si, 'name_ta' => $group->name_ta]] + $image;
        }
        return null;
    }

    /** The main picture of each item as everybody sees it, for lists. @return array<string, array> */
    public static function mainImages(NdiAccess $access, array $ceycodes): array
    {
        return DB::table('public.administrations')->whereIn('ceycode', $ceycodes)->get()->mapWithKeys(fn ($item) => [$item->ceycode => collect(self::images($access, $item))->first(fn ($i) => $i['status'] === 'approved' || $i['origin'] === 'catalogue')])->filter()->all();
    }

    public static function image(NdiAccess $access, object $m): array
    {
        return ['id' => $m->id, 'url' => "/api/uploads/$m->path", 'alt_text' => $m->alt_text, 'owner' => $m->owner, 'source' => $m->source, 'licence' => $m->licence, 'licence_version' => $m->licence_version, 'licence_url' => $m->licence_url, 'basis' => $m->basis,
            'status' => $m->status, 'is_primary' => $m->is_primary, 'origin' => $m->origin === 'catalogue' ? 'catalogue' : 'register', 'added_by_name' => $access->steward ? $m->added_by_name : null,
            'added_at' => $m->created_at, 'reviewed_at' => $m->status === 'approved' ? $m->reviewed_at : null];
    }

    /**
     * "Is this in this village?" Yes, No or Not sure, about one place or facility (a Location item that has a category) in one GN division.
     *
     * The rule, the same for every card:
     * - Only a GN division is answered. A wider area is the sum of its GN divisions, never answered as a whole (guideline §4, §6, §19).
     * - A village's answer is what its checked answers say: more yes than no is Yes, more no than yes is No, any other answer is Not sure.
     *   Answers waiting to be checked, and those given too fast to have been read, count for nothing yet.
     * - A group is in a village when it is said to be, or when anything below it is: a confirmed tourist attraction is a tourist space.
     * - No answer at all is Not recorded, never No (guideline §1, §12).
     */
    private static function answers(NdiAccess $access, object $item, array $context): array
    {
        $none = ['asked' => false, 'reason' => null, 'ccode' => null, 'mine' => null, 'summary' => null];
        if ($item->section !== 'Location' || $context['mismatch']) return $none;
        // Provinces, districts, DS and GN divisions in the master are areas themselves: a village is not asked whether it contains one.
        if ($item->category === 'GN') return ['reason' => 'area'] + $none;
        // Answers are kept by category: an item the master gives none (mostly plant species filed under forest trees) has nowhere to keep one.
        if ($item->category_id === null) return ['reason' => 'no_category'] + $none;
        $own = (int) $item->category_id;
        $area = $context['area'];
        $single = $area->level === 'gn';
        $ccode = $single ? DB::table('ndi.gn_units')->where('gn_code', $area->code)->value('ccode') : null;

        $cats = FactorTree::within(DB::table('public.administrations')->where('section', 'Location')->whereRaw("coalesce(category, '') <> 'GN'")->whereNotNull('category_id'), 'ceycode', $item->ceycode)
            ->distinct()->pluck('category_id')->map(fn ($id) => (int) $id)->push($own)->unique()->values()->all();
        $per = self::topicAnswers($area)->whereRaw('v.category_id = ANY(?::int[])', ['{' . implode(',', $cats) . '}'])->whereIn('v.status', ['approved', 'pending'])->groupBy('v.ccode', 'v.category_id')
            ->selectRaw("v.ccode, v.category_id, count(*) FILTER (WHERE v.status = 'approved' AND v.answer = 'yes') AS yes, count(*) FILTER (WHERE v.status = 'approved' AND v.answer = 'no') AS no,
                count(*) FILTER (WHERE v.status = 'approved' AND v.answer = 'unsure') AS unsure, count(*) FILTER (WHERE v.status = 'pending') AS pending, max(v.updated_at) FILTER (WHERE v.status = 'approved') AS updated_at");
        $villages = DB::query()->fromSub($per, 'p')->groupBy('p.ccode')->selectRaw('p.ccode, coalesce(sum(p.yes) FILTER (WHERE p.category_id = ?), 0) AS yes, coalesce(sum(p.no) FILTER (WHERE p.category_id = ?), 0) AS no,
            coalesce(sum(p.unsure) FILTER (WHERE p.category_id = ?), 0) AS unsure, coalesce(sum(p.pending) FILTER (WHERE p.category_id = ?), 0) AS pending, max(p.updated_at) FILTER (WHERE p.category_id = ?) AS updated_at,
            coalesce(bool_or(p.yes > p.no) FILTER (WHERE p.category_id <> ?), false) AS below_yes', array_fill(0, 6, $own))->get();
        $by = $villages->countBy(fn ($v) => self::verdict($v) ?? 'none');
        $here = $single ? $villages->firstWhere('ccode', $ccode) : null;
        $verdict = $here ? self::verdict($here) : null;
        // Which items below made a village say yes to the group, so the card can say why.
        $because = $here && $here->below_yes && (int) $here->yes <= (int) $here->no
            ? DB::query()->fromSub((clone $per)->where('v.ccode', $ccode), 'p')->whereColumn('p.yes', '>', 'p.no')->where('p.category_id', '<>', $own)
                ->join('public.administrations as a', 'a.category_id', '=', 'p.category_id')->where('a.section', 'Location')->whereRaw("coalesce(a.category, '') <> 'GN'")
                ->tap(fn ($q) => FactorTree::within($q, 'a.ceycode', $item->ceycode))->orderBy('a.name_en')->limit(3)->get(['a.ceycode', 'a.name_en', 'a.name_si', 'a.name_ta'])
            : collect();

        return ['asked' => true, 'reason' => null, 'ccode' => $ccode, 'mine' => $ccode && $access->sub ? VillageAnswers::mine($ccode, $own, $access->sub) : null, 'summary' => [
            'answered' => (int) $villages->sum(fn ($v) => $v->yes + $v->no + $v->unsure), 'yes' => (int) $villages->sum('yes'), 'no' => (int) $villages->sum('no'), 'unsure' => (int) $villages->sum('unsure'),
            'pending' => (int) $villages->sum('pending'), 'updated_at' => $villages->max('updated_at'),
            'places' => (int) $area->gn_count, 'places_yes' => $by['yes'] ?? 0, 'places_no' => $by['no'] ?? 0, 'places_unsure' => $by['unsure'] ?? 0,
            'places_answered' => $villages->count() - ($by['none'] ?? 0), 'verdict' => $verdict, 'found_below' => $because->all(),
        ]];
    }

    /** One village's answer about an item: yes, no or unsure, or null when nothing checked has been said there. */
    private static function verdict(object $v): ?string
    {
        [$yes, $no, $unsure] = [(int) $v->yes, (int) $v->no, (int) $v->unsure];
        if ($v->below_yes || $yes > $no) return 'yes';
        if ($no > $yes) return 'no';
        return $yes + $unsure > 0 ? 'unsure' : null;
    }

    /** Residents' answers (alias v) in an area, without those given too fast to have been read. */
    private static function topicAnswers(object $area): Builder
    {
        $query = DB::table('public.village_topic_answers as v')->join('ndi.gn_units as vg', 'vg.ccode', '=', 'v.ccode')->where('v.is_hasty', false);
        return $area->level === 'national' ? $query : $query->where('vg.' . NdiAccess::GEO_COLUMN[$area->level], $area->code);
    }

    /** Live records (alias r) of one kind that the caller may see. */
    private static function records(NdiAccess $access, string $kind): Builder
    {
        [$table, $live] = self::RECORDS[$kind];
        return $access->visibleRecords(DB::table("ndi.$table as r")->where("r.$live", true)->where('r.status', '<>', 'rejected'), 'r');
    }

    /** How much is recorded in the context, kind by kind: count, verified, sources and the newest change. */
    private static function summary(NdiAccess $access, object $item, array $context): array
    {
        ['area' => $area, 'subject' => $subject, 'place' => $place] = $context;
        $out = [];
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        // Records that exist in the context but lie outside the caller's access (guideline §12 Restricted, §18 Partial data):
        // the card says so, and never counts or shows them.
        $hidden = fn (Builder $all, int $seen) => self::hiddenBeyond($access, $all, $seen);
        foreach (self::RECORDS as $kind => [$table, $live, $owner]) {
            $query = self::inArea(self::records($access, $kind), 'r.gn_code', $area);
            $all = self::inArea(DB::table("ndi.$table as r")->where("r.$live", true)->where('r.status', '<>', 'rejected'), 'r.gn_code', $area);
            // An item that is a place holds everything recorded there, whatever the subject.
            if (!$place) { FactorTree::within($query, 'r.ceycode', $subject); FactorTree::within($all, 'r.ceycode', $subject); }
            $row = $query->selectRaw("count(*) AS count, count(*) FILTER (WHERE r.status IN ($verified)) AS verified, max(r.updated_at) AS updated_at, jsonb_agg(DISTINCT r.source_id) FILTER (WHERE r.source_id IS NOT NULL) AS sources,
                max((SELECT max(l.created_at) FROM ndi.verification_log l WHERE l.$owner = r.id AND l.to_status IN ($verified))) AS verified_at")->first();
            $out[$kind] = ['count' => (int) $row->count, 'verified' => (int) $row->verified, 'updated_at' => $row->updated_at, 'verified_at' => $row->verified_at, 'sources' => json_decode($row->sources ?? '[]', true), 'restricted' => $hidden($all, (int) $row->count)];
        }
        $out['indicators'] = self::indicators($access, $area, $subject, $place);

        $allProjects = DB::table('ndi.projects as p');
        if (!$place) $allProjects->whereExists(fn ($e) => FactorTree::within($e->selectRaw('1')->from('ndi.project_factors as f')->whereColumn('f.project_id', 'p.id'), 'f.ceycode', $subject));
        if ($area->level !== 'national') $allProjects->whereExists(fn ($e) => self::inArea($e->selectRaw('1')->from('ndi.project_locations as pl')->whereColumn('pl.project_id', 'p.id'), 'pl.gn_code', $area));
        $seen = $access->visibleProjects(clone $allProjects)->count();
        $out['projects'] = ['count' => $seen, 'restricted' => $hidden($allProjects, $seen)];

        $files = self::evidenceQuery($access, $context)->selectRaw('count(*) AS count, count(*) FILTER (WHERE e.verified_at IS NOT NULL) AS verified')->first();
        $out['evidence'] = ['count' => (int) $files->count, 'verified' => (int) $files->verified, 'restricted' => $hidden(self::evidenceQuery($access, $context, true), (int) $files->count)];
        // In one GN division the detail record has a fixed list of fields, so it can be said how much of it is filled in.
        if ($area->level === 'gn' && !$place) $out['details'] += array_intersect_key(ItemProfile::dossier($access, $subject, $area->code)['summary'], array_flip(['visible', 'recorded', 'completeness_pct']));
        return $out;
    }

    /**
     * Whether rows exist in a card's context beyond the $seen the caller may see (guideline §12 "Access restricted", §18 "Partial data").
     * Row-level security rightly hides such rows from the request's role, ndi_web, so they are counted once as the owner and only
     * "yes, some exist" leaves this method: never a row, a count or a value. The role is put back whatever happens.
     */
    private static function hiddenBeyond(NdiAccess $access, Builder $all, int $seen): bool
    {
        if ($access->steward) return false;
        $scoped = DB::scalar('SELECT current_user') === 'ndi_web';
        if ($scoped) DB::statement('RESET ROLE');
        try {
            return $all->count() > $seen;
        } finally {
            if ($scoped) DB::statement('SET ROLE ndi_web');
        }
    }

    /** Figures of the indicators that measure the subject, at the newest period each one has in the area. */
    private static function indicators(NdiAccess $access, object $area, string $subject, ?object $place): array
    {
        $ids = $place ? null : FactorTree::indicators($subject);
        $none = ['linked' => $ids === null ? null : count($ids), 'count' => 0, 'verified' => 0, 'updated_at' => null, 'verified_at' => null, 'sources' => [], 'with_data' => 0, 'period' => null, 'stale' => false, 'restricted' => false];
        if ($ids === []) return $none;
        $query = DB::table('ndi.observations as r')->join('ndi.indicators as i', 'i.id', '=', 'r.indicator_id')->where(['r.is_current' => true, 'i.active' => true])->whereNotIn('r.status', ['draft', 'rejected']);
        if ($ids !== null) $query->whereIn('r.indicator_id', $ids);
        self::inArea($query, 'r.gn_code', $area);
        $all = clone $query;
        if (!$access->steward) $query->where(fn ($w) => $w->where('r.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'r.gn_code', 'indicator:i.id', 'r.access_level')));
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $rows = (clone $query)->groupBy('i.id', 'i.frequency')->selectRaw("i.frequency, count(*) AS count, count(*) FILTER (WHERE r.status IN ($verified)) AS verified, max(r.period) AS period,
            max(r.updated_at) AS updated_at, jsonb_agg(DISTINCT coalesce(r.source_id::text, r.source)) AS sources")->get();
        $none['restricted'] = self::hiddenBeyond($access, $all, (int) $rows->sum('count'));
        if ($rows->isEmpty()) return $none;
        return ['count' => (int) $rows->sum('count'), 'verified' => (int) $rows->sum('verified'), 'updated_at' => $rows->max('updated_at'), 'with_data' => $rows->count(), 'period' => $rows->max('period'),
            'stale' => $rows->contains(fn ($r) => Settings::isStale($r->period, $r->frequency)),
            'sources' => $rows->flatMap(fn ($r) => array_filter(json_decode($r->sources, true)))->unique()->values()->all()] + $none;
    }

    /** Official documents linked to the item or to an item above it, once each; waiting links only for people who propose or review. */
    public static function laws(NdiAccess $access, string $ceycode): Collection
    {
        return collect(DB::select(<<<'SQL'
            WITH RECURSIVE up AS (SELECT ?::varchar AS ceycode, 0 AS depth
                UNION ALL SELECT l.parent_ceycode, up.depth + 1 FROM up JOIN ndi.factor_links l ON l.ceycode = up.ceycode WHERE up.depth < 12)
            SELECT * FROM (
                SELECT DISTINCT ON (d.id) d.id, d.code, d.title, d.doc_type, d.issued_by, d.issued_on, d.effective_from, d.effective_to, d.summary, d.uri, d.status,
                       m.relation_type, m.relevance, m.rationale, m.status AS link_status, up.depth, a.ceycode AS item_ceycode, a.name_en, a.name_si, a.name_ta,
                       (SELECT count(*) FROM ndi.governance_provisions p WHERE p.document_id = d.id) AS provisions
                FROM up JOIN ndi.factor_mappings m ON m.ceycode = up.ceycode AND m.target_type = 'document' AND (m.status = 'approved' OR (m.status = 'pending' AND ?)) AND (m.valid_to IS NULL OR m.valid_to >= current_date)
                JOIN ndi.governance_documents d ON d.id = m.governance_document_id JOIN public.administrations a ON a.ceycode = up.ceycode
                ORDER BY d.id, m.status, up.depth) x
            ORDER BY depth, issued_on DESC NULLS LAST, code
            SQL, [$ceycode, $access->steward || $access->hasAction('propose')]));
    }

    /** Evidence files (alias e) that support a record of the context and that the caller may open. */
    public static function evidenceQuery(NdiAccess $access, array $context, bool $everything = false): Builder
    {
        ['area' => $area, 'subject' => $subject, 'place' => $place] = $context;
        $query = DB::table('ndi.evidence as e');
        if (!$access->steward && !$everything) $query->where(fn ($w) => $w->where('e.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'e.gn_code', null, 'e.access_level')));
        self::inArea($query, 'e.gn_code', $area);
        if ($place) return $query->whereNotNull('e.gn_code');
        return $query->whereExists(fn ($l) => $l->selectRaw('1')->from('ndi.evidence_links as l')->whereColumn('l.evidence_id', 'e.id')->where(function ($any) use ($subject) {
            foreach (self::RECORDS as [$table, , $owner]) {
                $any->orWhereExists(fn ($r) => FactorTree::within($r->selectRaw('1')->from("ndi.$table as r")->whereColumn('r.id', "l.$owner"), 'r.ceycode', $subject));
            }
            $any->orWhereExists(fn ($r) => FactorTree::within($r->selectRaw('1')->from('ndi.project_factors as r')->whereColumn('r.project_id', 'l.project_id'), 'r.ceycode', $subject));
            if ($ids = FactorTree::indicators($subject)) $any->orWhereExists(fn ($r) => $r->selectRaw('1')->from('ndi.observations as r')->whereColumn('r.id', 'l.observation_id')->whereIn('r.indicator_id', $ids));
        }));
    }

    /**
     * The items that have something in an area: confirmed there by residents, or with details, resources, risks, organisations or
     * projects. This is the first screen of the Data Cards, when a place is chosen and no item yet.
     */
    public static function found(NdiAccess $access, object $area, ?string $field, ?string $section, int $page, bool $below = false): array
    {
        $yes = self::topicAnswers($area)->where('v.status', 'approved')->groupBy('v.ccode', 'v.category_id')
            ->havingRaw("count(*) FILTER (WHERE v.answer = 'yes') > count(*) FILTER (WHERE v.answer = 'no')")->select('v.ccode', 'v.category_id');
        $hits = DB::query()->fromSub($yes, 'y')->join('public.administrations as t', fn ($j) => $j->on('t.category_id', '=', 'y.category_id')->whereRaw("coalesce(t.category, '') <> 'GN'"))
            ->groupBy('t.ceycode')->selectRaw('t.ceycode, count(*) AS places, 0 AS records');
        foreach (array_keys(self::RECORDS) as $kind) {
            $hits->unionAll(self::inArea(self::records($access, $kind)->whereNotNull('r.ceycode'), 'r.gn_code', $area)->groupBy('r.ceycode')->selectRaw('r.ceycode, 0, count(*)'));
        }
        $projects = $access->visibleProjects(DB::table('ndi.project_factors as f')->join('ndi.projects as p', 'p.id', '=', 'f.project_id'));
        if ($area->level !== 'national') $projects->whereExists(fn ($e) => self::inArea($e->selectRaw('1')->from('ndi.project_locations as pl')->whereColumn('pl.project_id', 'p.id'), 'pl.gn_code', $area));
        $hits->unionAll($projects->groupBy('f.ceycode')->selectRaw('f.ceycode, 0, count(*)'));

        $query = DB::query()->fromSub($hits, 'h')->join('public.administrations as a', 'a.ceycode', '=', 'h.ceycode')->groupBy('a.ceycode', 'a.section', 'a.code', 'a.level', 'a.name_en', 'a.name_si', 'a.name_ta');
        if ($section) $query->where('a.section', $section);
        if ($field) FactorTree::within($query, 'a.ceycode', $field);
        // "Found below it" on the field's own card: the card already says what the field itself has.
        if ($field && $below) $query->where('a.ceycode', '<>', $field);
        $total = DB::query()->fromSub((clone $query)->select('a.ceycode'), 'n')->count();
        $rows = $query->selectRaw('a.ceycode, a.section, a.code, a.level, a.name_en, a.name_si, a.name_ta, sum(h.places)::int AS places, sum(h.records)::int AS records')
            ->orderByRaw('sum(h.records) DESC, sum(h.places) DESC')->orderBy('a.name_en')->orderBy('a.ceycode')->offset(($page - 1) * self::PAGE)->limit(self::PAGE)->get();
        return ['data' => $rows] + self::page($total, $page);
    }

    public static function page(int $total, int $page): array
    {
        return ['total' => $total, 'page' => $page, 'page_size' => self::PAGE, 'has_more' => $page * self::PAGE < $total];
    }
}
