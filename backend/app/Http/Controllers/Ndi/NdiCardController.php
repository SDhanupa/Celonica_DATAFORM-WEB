<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\DataCards;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Universal Data Card (client guideline §15): GET /data-cards/{id}?geography_id=&field_id=. Both filters are applied here, on
 * the server, so a screen never receives records of another place or subject. Components, Capitals, Pillars and SDG links belong
 * to the item in every place and keep their own endpoints (/factors/{id}, /factors/{id}/components).
 */
class NdiCardController extends Controller
{
    private const CONTEXT = ['geography_id' => 'nullable|string|max:20', 'field_id' => 'nullable|string|max:6'];

    /** Items that have something recorded in a place, narrowed to a subject or a component. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(self::CONTEXT + ['section' => 'nullable|string|max:40', 'page' => 'nullable|integer|min:1|max:5000', 'below' => 'nullable|boolean']);
        return response()->json(DataCards::found(NdiAccess::fromRequest($request), DataCards::area($data['geography_id'] ?? null), $data['field_id'] ?? null, $data['section'] ?? null, (int) ($data['page'] ?? 1), (bool) ($data['below'] ?? false)));
    }

    public function show(Request $request, string $ceycode): JsonResponse
    {
        [$access, $item, $context] = $this->open($request, $ceycode);
        return response()->json(DataCards::card($access, $item, $context));
    }

    /** Legal tab: official documents linked by review, and laws the web research named, kept apart because nobody has checked those. */
    public function legal(Request $request, string $ceycode): JsonResponse
    {
        [$access, $item] = $this->open($request, $ceycode);
        $laws = DataCards::laws($access, $item->ceycode);
        $files = collect(Evidence::of($access, 'governance_document', $laws->pluck('id')->map(fn ($id) => (int) $id)->all()))->groupBy('owner_id');
        $today = now()->toDateString();
        foreach ($laws as $law) {
            $law->files = $files[$law->id] ?? [];
            $law->force = $law->status === 'superseded' || ($law->effective_to && $law->effective_to < $today) ? 'ended' : ($law->effective_from && $law->effective_from > $today ? 'not_yet' : ($law->effective_from ? 'in_force' : 'unknown'));
        }
        $research = DB::table('ndi.kb_records as r')->leftJoin('ndi.kb_sources as s', 's.source_id', '=', 'r.source_id')->where('r.ceycode', $item->ceycode)->whereIn('r.category', ['legal', 'legal_provision'])
            ->whereIn('r.review_status', $access->steward || $access->isMember() ? ['pending', 'accepted'] : ['accepted'])
            ->orderByRaw("r.category = 'legal' DESC")->orderByDesc('r.ai_confidence')->orderBy('r.id')->limit(50)
            ->get(['r.id', 'r.category', 'r.title', 'r.body', 'r.attrs', 'r.review_status', 's.title as source_title', 's.publisher', 's.url', 's.official']);
        foreach ($research as $r) {
            $attrs = json_decode($r->attrs, true) ?: [];
            $r->number = $attrs['Act_or_Regulation_No'] ?? null; $r->year = $attrs['Year'] ?? null; $r->issued_by = $attrs['Issuing_Authority'] ?? null; $r->kind = $attrs['Instrument_Type'] ?? null;
            unset($r->attrs);
        }
        return response()->json(['data' => $laws->values(), 'total' => $laws->count(), 'research' => $research]);
    }

    /** Evidence tab: the files behind the records of this context, newest first. */
    public function evidence(Request $request, string $ceycode): JsonResponse
    {
        [$access, , $context] = $this->open($request, $ceycode, ['page' => 'nullable|integer|min:1|max:5000']);
        $page = (int) $request->query('page', 1);
        if ($context['mismatch']) return response()->json(['data' => []] + DataCards::page(0, $page));
        $query = DataCards::evidenceQuery($access, $context);
        $total = (clone $query)->count();
        $rows = $query->leftJoin('ndi.data_sources as s', 's.id', '=', 'e.source_id')->leftJoin('ndi.gn_units as g', 'g.gn_code', '=', 'e.gn_code')
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->offset(($page - 1) * DataCards::PAGE)->limit(DataCards::PAGE)
            ->get(['e.id', 'e.title', 'e.original_name', 'e.evidence_type', 'e.document_date', 'e.access_level', 'e.verified_at', 'e.created_at', 's.name as source_name', 'g.name_en as gn_name_en', 'g.name_si as gn_name_si', 'g.name_ta as gn_name_ta']);
        Audit::restricted($access, 'evidence', $rows, "card:$ceycode");
        return response()->json(['data' => $rows] + DataCards::page($total, $page));
    }

    // ── Pictures (§7) ────────────────────────────────────────────────────────
    public function addImage(Request $request, string $ceycode): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->sub || (!$access->steward && !$access->hasAction('propose'))) return response()->json(['message' => 'You cannot add pictures.'], 403);
        if (!DataCards::item($ceycode)) return response()->json(['message' => 'No Administration factor has this CEYCODE.'], 404);
        $data = $request->validate(['image' => 'required|file|mimes:jpg,jpeg,png,webp|max:4096', 'alt_text' => 'required|string|min:3|max:300', 'owner' => 'required|string|min:2|max:200',
            'source' => 'nullable|string|max:500', 'licence' => 'required|in:own_work,permission,government,public_domain,cc_by,cc_by_sa']);
        $file = $request->file('image');
        $size = @getimagesize($file->getRealPath());
        $type = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$size['mime'] ?? ''] ?? null;
        $refuse = fn (string $why) => response()->json(['errors' => ['image' => [$why]]], 422);
        if (!$type) return $refuse('Choose a JPG, PNG or WebP picture.');
        if ($size[0] < 480 || $size[1] < 270 || $size[0] > 4000 || $size[1] > 4000) return $refuse('The picture must be between 480 by 270 and 4000 by 4000 pixels.');
        // A phone writes where a photo was taken into the file; everybody could read it there.
        if ($type === 'jpg' && !empty((@exif_read_data($file->getRealPath(), 'GPS', true) ?: [])['GPS'])) return $refuse('This photo carries the exact position where it was taken. Remove it and try again.');

        $sha = hash_file('sha256', $file->getRealPath());
        if (DB::table('ndi.media_register')->where(['ceycode' => $ceycode, 'sha256' => $sha])->where('status', '<>', 'rejected')->exists()) return response()->json(['message' => 'This picture has already been added.'], 409);
        $name = 'cards/' . Str::uuid() . ".$type";
        $bytes = $file->getSize();
        $file->move(public_path('uploads/cards'), basename($name));
        $row = ['ceycode' => $ceycode, 'path' => $name, 'sha256' => $sha, 'mime' => $size['mime'], 'width' => $size[0], 'height' => $size[1], 'size_bytes' => $bytes, 'alt_text' => trim($data['alt_text']), 'owner' => trim($data['owner']),
            'source' => trim((string) ($data['source'] ?? '')) ?: null, 'licence' => $data['licence'], 'added_by_sub' => $access->sub, 'added_by_name' => $access->name];
        $id = DB::table('ndi.media_register')->insertGetId($row);
        Audit::log($access, 'media_register', $id, 'create', null, array_diff_key($row, ['added_by_sub' => 1]));
        return response()->json(DataCards::image($access, DB::table('ndi.media_register')->find($id)), 201);
    }

    /** Pictures by decision, for the steward's list: what the picture is of, and what it was found by. */
    public function pictures(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward approves pictures.'], 403);
        $data = $request->validate(['status' => 'nullable|in:pending,approved,rejected', 'origin' => 'nullable|in:person,catalogue', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:5000']);
        $page = (int) ($data['page'] ?? 1);
        $query = DB::table('ndi.media_register as m')->join('public.administrations as a', 'a.ceycode', '=', 'm.ceycode')->where('m.status', $data['status'] ?? 'pending');
        if (!empty($data['origin'])) $query->where('m.origin', $data['origin']);
        if (!empty($data['q'])) $query->where(fn ($w) => $w->where('a.name_en', 'ilike', '%' . addcslashes($data['q'], '%_\\') . '%')->orWhere('m.ceycode', strtoupper($data['q'])));
        $total = (clone $query)->count();
        // What people sent comes before what was found by name.
        $rows = $query->orderByDesc('m.origin')->orderBy('a.name_en')->orderBy('m.id')->offset(($page - 1) * DataCards::PAGE)->limit(DataCards::PAGE)->get(['m.*', 'a.name_en', 'a.name_si', 'a.name_ta']);
        return response()->json(['data' => $rows->map(fn ($m) => DataCards::image($access, $m) + ['ceycode' => $m->ceycode, 'name_en' => $m->name_en, 'name_si' => $m->name_si, 'name_ta' => $m->name_ta, 'review_note' => $m->review_note])] + DataCards::page($total, $page));
    }

    /** Decides on one picture or several. An approved one can still be withdrawn, for example when its owner asks for it. */
    public function reviewImages(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward approves pictures.'], 403);
        $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'integer|distinct', 'status' => 'required|in:approved,rejected', 'note' => 'required_if:status,rejected|nullable|string|max:500']);
        return DB::transaction(function () use ($access, $data) {
            $media = fn () => DB::table('ndi.media_register');
            $rows = $media()->whereIn('id', $data['ids'])->whereIn('status', $data['status'] === 'approved' ? ['pending'] : ['pending', 'approved'])->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) return response()->json(['message' => 'This picture has already been decided.'], 409);
            foreach ($rows as $row) {
                // The first approved picture is the main one until the steward chooses another.
                $first = $data['status'] === 'approved' && !$media()->where(['ceycode' => $row->ceycode, 'is_primary' => true])->exists();
                $media()->where('id', $row->id)->update(['status' => $data['status'], 'is_primary' => $first, 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name, 'reviewed_at' => now()]);
                if ($row->is_primary && ($next = $media()->where(['ceycode' => $row->ceycode, 'status' => 'approved'])->min('id'))) $media()->where('id', $next)->update(['is_primary' => true]);
                Audit::log($access, 'media_register', $row->id, 'review', ['status' => $row->status], ['status' => $data['status'], 'is_primary' => $first], $data['note'] ?? null);
            }
            return response()->json(['decided' => $rows->count()]);
        });
    }

    public function makePrimary(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward chooses the main picture.'], 403);
        return DB::transaction(function () use ($access, $id) {
            $row = DB::table('ndi.media_register')->where('id', $id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'approved') return response()->json(['message' => 'Only an approved picture can be the main one.'], 409);
            DB::table('ndi.media_register')->where(['ceycode' => $row->ceycode, 'is_primary' => true])->update(['is_primary' => false]);
            DB::table('ndi.media_register')->where('id', $id)->update(['is_primary' => true]);
            Audit::log($access, 'media_register', $id, 'primary', null, ['ceycode' => $row->ceycode]);
            return response()->json(['ok' => true]);
        });
    }

    /** @return array{0: NdiAccess, 1: object, 2: array} */
    private function open(Request $request, string $ceycode, array $rules = []): array
    {
        $data = $request->validate(self::CONTEXT + $rules);
        $item = DataCards::item($ceycode) ?? abort(response()->json(['message' => 'No Administration factor has this CEYCODE.'], 404));
        return [NdiAccess::fromRequest($request), $item, DataCards::context($item, $data['geography_id'] ?? null, $data['field_id'] ?? null)];
    }
}
