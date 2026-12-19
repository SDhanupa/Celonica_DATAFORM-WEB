<?php

namespace App\Services\Ndi;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pictures for items that have none, from open catalogues (guideline §7: source, owner, licence and alternative text are kept).
 *
 *  - Plants: only where the scientific name in the item's name is exactly the name of one taxon in Wikidata. A common name is never
 *    guessed, and a name that belongs to several taxa is left out. The photo is one that iNaturalist's users confirmed for that
 *    taxon, or else the one Wikidata shows for it.
 *  - Groups of places and activities: the files a person chose in database/data/ndi_group_pictures.txt (Wikimedia Commons).
 *
 * Only public domain, CC0, CC BY and CC BY-SA pictures are taken. Everything is stored here, so visitors never contact another site,
 * and stays "not checked yet" until the national data steward decides. Can be repeated: it only looks at items without a picture.
 */
class CataloguePictures
{
    private const WIDTH = 900;

    private ?\GuzzleHttp\Client $client = null;

    /** Told how far the work is and when it has to wait. */
    public ?\Closure $tell = null;

    private const GROUPS = 'data/ndi_group_pictures.txt';
    private const NAME = '/^([A-Z][a-z]{2,}(?:-[a-z]+)?) (?:[x×] ?)?([a-z]{3,}(?:-[a-z]+)*)(?: (var|subsp|ssp|f)\. ([a-z-]{3,}))?/u';

    /** The scientific name at the start of an item's name, without the author: "Panicum repens L." gives "Panicum repens". */
    public static function scientificName(?string $name): ?string
    {
        if (!preg_match(self::NAME, trim((string) $name), $m)) return null;
        $rank = ['ssp' => 'subsp'][$m[3] ?? ''] ?? ($m[3] ?? '');
        return "$m[1] $m[2]" . ($rank !== '' ? " $rank. $m[4]" : '');
    }

    /** @return array{0: string, 1: ?string, 2: ?string}|null our licence, its version and address; null when the file may not be used here */
    public static function licence(?string $short, ?string $url): ?array
    {
        $s = strtolower(trim((string) $short));
        $url = $url ? preg_replace('~^(https?:)?//~', 'https://', trim($url)) : null;
        if (str_starts_with($s, 'cc0') || str_starts_with($s, 'public domain') || preg_match('/^pd\b/', $s)) return ['public_domain', null, $url];
        // "NC" and "ND" are not free enough for a public service, and GFDL asks for its whole text beside the picture.
        if (preg_match('/^cc[ -]by([ -]sa)?[ -](\d\.\d)([ -][a-z]{2,})?$/', $s, $m)) return [$m[1] === '' ? 'cc_by' : 'cc_by_sa', trim((string) $short), $url ?? 'https://creativecommons.org/licenses/by' . ($m[1] === '' ? '' : '-sa') . "/$m[2]/"];
        return null;
    }

    /** @return Collection<int, array{ceycode: string, alt: string, basis: string, taxon: string, inat: ?int, file: ?string}> */
    public function plants(int $limit = 0): Collection
    {
        $items = DB::table('public.administrations as a')->where('a.section', 'Location')->where('a.code', 'like', DataCards::PLANTS . '%')->whereNotNull('a.ceycode')
            ->whereNotIn('a.ceycode', fn ($q) => $q->select('ceycode')->from('ndi.media_register'))->whereNotExists(fn ($q) => $q->selectRaw('1')->from('public.categories as c')->whereColumn('c.id', 'a.category_id')->where('c.image_path', '<>', ''))
            ->orderBy('a.ceycode')->get(['a.ceycode', 'a.name_en'])
            ->map(fn ($a) => ['ceycode' => $a->ceycode, 'name' => self::scientificName($a->name_en)])->filter(fn ($a) => $a['name'] !== null)->when($limit, fn ($c) => $c->take($limit));
        $found = [];
        foreach ($items->pluck('name')->unique()->chunk(150) as $n => $names) {
            $found += $this->taxa($names->values()->all());
            if ($this->tell) ($this->tell)(($n + 1) * 150 . ' names looked up, ' . count($found) . ' known');
        }
        return $items->filter(fn ($a) => isset($found[$a['name']]))->map(fn ($a) => ['ceycode' => $a['ceycode'], 'alt' => $a['name'], 'basis' => "Scientific name {$a['name']}, Wikidata {$found[$a['name']]['taxon']}"] + $found[$a['name']])->values();
    }

    public function groups(): Collection
    {
        if (!is_file(database_path(self::GROUPS))) return collect();
        $have = DB::table('ndi.media_register')->pluck('ceycode')->flip();
        return collect(file(database_path(self::GROUPS), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))->reject(fn ($l) => $l[0] === '#')->map(fn ($l) => explode('|', $l))
            ->filter(fn ($p) => count($p) === 3 && !isset($have[$p[0]]) && DataCards::item($p[0]))->map(fn ($p) => ['ceycode' => $p[0], 'file' => $p[1], 'alt' => $p[2], 'basis' => 'Chosen for this group'])->values();
    }

    /** @return array<string, array{taxon: string, inat: ?int, file: ?string}> what is known about each plant whose name is exactly one taxon */
    private function taxa(array $names): array
    {
        $values = implode(' ', array_map(fn ($n) => '"' . addcslashes($n, '"\\') . '"', $names));
        $out = [];
        // The taxon itself first; then the one that lists the name as its synonym. Two questions: together they time out.
        foreach (['?t wdt:P225 ?n .', '?s wdt:P225 ?n . ?t wdt:P1420 ?s .'] as $where) {
            $sparql = "SELECT ?n ?t ?img ?inat WHERE { VALUES ?n { $values } $where OPTIONAL { ?t wdt:P18 ?img } OPTIONAL { ?t wdt:P3151 ?inat } }";
            $rows = $this->get(fn () => $this->http()->asForm()->withHeaders(['Accept' => 'application/sparql-results+json'])->post('https://query.wikidata.org/sparql', ['query' => $sparql]))['results']['bindings'];
            $rows = array_filter($rows, fn ($r) => isset($r['img']) || isset($r['inat']));
            foreach (collect($rows)->groupBy(fn ($r) => $r['n']['value']) as $name => $hits) {
                if (isset($out[$name]) || $hits->pluck('t.value')->unique()->count() !== 1) continue;
                $img = $hits->pluck('img.value')->filter()->sort()->first();
                $inat = $hits->pluck('inat.value')->filter()->unique();
                $out[$name] = ['taxon' => basename($hits->first()['t']['value']), 'inat' => $inat->count() === 1 ? (int) $inat->first() : null, 'file' => $img ? rawurldecode(substr($img, strrpos($img, '/') + 1)) : null];
            }
        }
        return $out;
    }

    /** Stores one picture for each item where an open catalogue has one that may be used. @return array<string, int> */
    public function store(Collection $wanted): array
    {
        $done = ['stored' => 0, 'licence' => 0, 'size' => 0, 'missing' => 0, 'twice' => 0];
        $left = $wanted->filter(fn ($w) => empty($w['inat']));
        foreach ($wanted->filter(fn ($w) => !empty($w['inat']))->chunk(30) as $part) {
            $photos = $this->naturalistPhotos($part->pluck('inat')->unique()->values()->all());
            foreach ($part as $w) {
                $result = isset($photos[$w['inat']]) ? $this->save($w, $photos[$w['inat']]) : 'missing';
                if ($result !== 'stored' && $result !== 'twice' && $w['file']) $left->push($w); else $done[$result]++;
            }
            if ($this->tell) ($this->tell)(json_encode($done));
        }
        foreach ($left->filter(fn ($w) => $w['file'])->chunk(40) as $part) {
            $info = $this->info($part->pluck('file')->unique()->values()->all());
            foreach ($part as $w) $done[$this->fromCommons($w, $info[self::title($w['file'])] ?? null)]++;
            if ($this->tell) ($this->tell)(json_encode($done));
        }
        return $done;
    }

    /** @return array<int, array{url: string, page: string, owner: string, licence: array, from: string}> the best photo of each taxon that may be used */
    private function naturalistPhotos(array $ids): array
    {
        $api = fn (string $path, array $query = []) => $this->get(function () use ($path, $query) {
            sleep(1); // They ask for no more than one question a second.
            return $this->http()->get("https://api.inaturalist.org/v1/$path", $query);
        })['results'];
        $out = [];
        foreach ($api('taxa/' . implode(',', $ids)) as $taxon) {
            // The same scientific name can exist for an animal.
            if (($taxon['iconic_taxon_name'] ?? '') !== 'Plantae') continue;
            $photo = self::usable(array_column($taxon['taxon_photos'] ?? [], 'photo'));
            if (!$photo && ($taxon['observations_count'] ?? 0) > 0) {
                $seen = $api('observations', ['taxon_id' => $taxon['id'], 'quality_grade' => 'research', 'photo_license' => 'cc0,cc-by,cc-by-sa', 'order_by' => 'votes', 'per_page' => 5]);
                $photo = self::usable(array_merge([], ...array_column($seen, 'photos')));
            }
            if ($photo) $out[$taxon['id']] = $photo;
        }
        return $out;
    }

    /** The first photo under an open licence, one wider than high if there is any. */
    private static function usable(array $photos): ?array
    {
        $open = collect($photos)->map(function ($p) {
            $licence = ['cc0' => ['public_domain', null, 'https://creativecommons.org/publicdomain/zero/1.0/'], 'cc-by' => ['cc_by', 'CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/'], 'cc-by-sa' => ['cc_by_sa', 'CC BY-SA 4.0', 'https://creativecommons.org/licenses/by-sa/4.0/']][$p['license_code'] ?? ''] ?? null;
            $owner = preg_match('/^(?:\(c\) )?(.+?),? (?:some|no) rights reserved/iu', (string) ($p['attribution'] ?? ''), $m) ? trim($m[1]) : null;
            if (!$licence || !$owner || !str_contains($p['url'] ?? '', '/square.')) return null;
            return ['url' => str_replace('/square.', '/large.', $p['url']), 'page' => "https://www.inaturalist.org/photos/$p[id]", 'owner' => $owner, 'licence' => $licence, 'from' => 'iNaturalist', 'wide' => ($p['original_dimensions']['width'] ?? 0) > ($p['original_dimensions']['height'] ?? 1)];
        })->filter();
        return $open->firstWhere('wide', true) ?? $open->first();
    }

    private static function title(string $file): string
    {
        return Str::ucfirst(str_replace('_', ' ', $file));
    }

    private function info(array $files): array
    {
        $pages = $this->get(fn () => $this->http()->asForm()->post('https://commons.wikimedia.org/w/api.php', ['action' => 'query', 'format' => 'json', 'formatversion' => 2, 'redirects' => 1, 'prop' => 'imageinfo',
            'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => 960, 'iiextmetadatafilter' => 'LicenseShortName|LicenseUrl|Artist|Credit', 'titles' => implode('|', array_map(fn ($f) => "File:$f", $files))]))['query'];
        $by = collect($pages['pages'])->filter(fn ($p) => isset($p['imageinfo']))->mapWithKeys(fn ($p) => [substr($p['title'], 5) => $p['imageinfo'][0]])->all();
        foreach ([...$pages['normalized'] ?? [], ...$pages['redirects'] ?? []] as $r) if (isset($by[substr($r['to'], 5)])) $by[substr($r['from'], 5)] = $by[substr($r['to'], 5)];
        return $by;
    }

    private function fromCommons(array $w, ?array $info): string
    {
        if (!$info) return 'missing';
        // Only scaled copies: Wikimedia refuses original files to programs, and a file this small has no scaled copy.
        if (($info['width'] ?? 0) <= 960) return 'size';
        $meta = fn (string $k) => trim(html_entity_decode(strip_tags((string) ($info['extmetadata'][$k]['value'] ?? '')), ENT_QUOTES | ENT_HTML5));
        $licence = self::licence($meta('LicenseShortName'), $meta('LicenseUrl') ?: null);
        if (!$licence) return 'licence';
        $owner = preg_replace('/\s+/u', ' ', $meta('Artist') ?: $meta('Credit'));
        if (mb_strlen($owner) < 2) { if ($licence[0] !== 'public_domain') return 'licence'; $owner = 'Unknown'; }
        sleep(2);
        return $this->save($w, ['url' => $info['thumburl'] ?? $info['url'], 'page' => $info['descriptionurl'], 'owner' => $owner, 'licence' => $licence, 'from' => 'Wikimedia Commons']);
    }

    /** @param array{url: string, page: string, owner: string, licence: array, from: string} $photo */
    private function save(array $w, array $photo): string
    {
        $bytes = self::fit($this->get(fn () => $this->http()->get($photo['url']), false));
        $size = @getimagesizefromstring($bytes);
        $type = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png']][$size[2] ?? 0] ?? null;
        if (!$type) return 'missing';
        if ($size[0] < 480 || $size[1] < 270 || strlen($bytes) > 2_000_000) return 'size';
        $path = 'cards/' . Str::uuid() . ".$type[0]";
        $file = public_path("uploads/$path");
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0775, true);
        file_put_contents($file, $bytes);
        $saved = DB::table('ndi.media_register')->insertOrIgnore(['ceycode' => $w['ceycode'], 'path' => $path, 'sha256' => hash('sha256', $bytes), 'mime' => $type[1], 'width' => $size[0], 'height' => $size[1], 'size_bytes' => strlen($bytes),
            'alt_text' => $w['alt'], 'owner' => Str::limit($photo['owner'], 190), 'source' => $photo['page'], 'licence' => $photo['licence'][0], 'licence_version' => $photo['licence'][1], 'licence_url' => $photo['licence'][2], 'origin' => 'catalogue', 'basis' => $w['basis'],
            'added_by_sub' => 'system:catalogue', 'added_by_name' => $photo['from']]);
        if (!$saved) { unlink($file); return 'twice'; }
        return 'stored';
    }

    /** At card size, on white, and written anew, which leaves out what a camera wrote into it. */
    public static function fit(string $bytes): string
    {
        $image = function_exists('imagecreatefromjpeg') ? @imagecreatefromstring($bytes) : false;
        // shortcut: without JPEG support in PHP the file keeps its size; the Dockerfile builds it in.
        if (!$image) return self::withoutMetadata($bytes);
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, self::WIDTH / max($w, $h));
        [$nw, $nh] = [(int) round($w * $scale), (int) round($h * $scale)];
        $flat = imagecreatetruecolor($nw, $nh);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imageinterlace($flat, true);
        ob_start();
        imagejpeg($flat, null, 78);
        return ob_get_clean();
    }

    /** A JPEG without what the camera or an editor wrote into it (position, names); the picture data itself is not touched. */
    public static function withoutMetadata(string $jpeg): string
    {
        if (!str_starts_with($jpeg, "\xFF\xD8")) return $jpeg;
        $out = "\xFF\xD8";
        for ($at = 2; $at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF"; $at += 2 + $length) {
            $mark = ord($jpeg[$at + 1]);
            if ($mark === 0xDA) break; // the picture data begins
            $length = unpack('n', $jpeg, $at + 2)[1];
            // JFIF (E0), the colour profile (E2) and Adobe's colour order (EE) decide how it looks.
            if (($mark < 0xE0 || $mark > 0xEF || in_array($mark, [0xE0, 0xE2, 0xEE], true)) && $mark !== 0xFE) $out .= substr($jpeg, $at, 2 + $length);
        }
        return $out . substr($jpeg, $at);
    }

    private function http(): PendingRequest
    {
        // One client for the whole run keeps its connections open; a new one for each photo spends most of its time on finding the server.
        return Http::setClient($this->client ??= new \GuzzleHttp\Client(['cookies' => false]))->withHeaders(['User-Agent' => 'DataCardPictures/1.0 (catalogue of plants and places; PHP)'])->connectTimeout(15)->timeout(70);
    }

    /** One request after another, waiting as long as the other side asks. */
    private function get(callable $request, bool $json = true): mixed
    {
        for ($try = 1; ; $try++) {
            $r = null;
            // One picture that cannot be fetched is skipped like any other refused download; a lookup that cannot be made still stops the run.
            try { $r = $request(); } catch (ConnectionException $e) { if ($try > 5) { if (!$json) return ''; throw $e; } }
            if ($r?->ok()) return $json ? $r->json() : $r->body();
            if ($r && !in_array($r->status(), [429, 500, 502, 503, 504], true)) { if (!$json) return ''; $r->throw(); }
            if ($try > 5) { if (!$json) return ''; throw new \RuntimeException('The picture catalogue does not answer.'); }
            $wait = min(3600, max((int) $r?->header('Retry-After'), 5 * $try));
            if ($this->tell) ($this->tell)(($r ? 'Answer ' . $r->status() : 'No answer') . ", waiting $wait seconds");
            sleep($wait);
        }
    }
}
