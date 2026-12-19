<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\EvidenceVault;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class NdiEvidenceController extends Controller
{
    private const OWNERS = 'observation,item_fact,asset,risk,organization,project,project_report,social_audit,governance_document,task';

    /** The files already held for a GN division, so one scan can support several records without a second upload. */
    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20', 'q' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1']);
        $query = DB::table('ndi.evidence as e')->leftJoin('ndi.data_sources as s', 's.id', '=', 'e.source_id')->where('e.gn_code', $data['gn_code'])
            ->select('e.*', 's.name as source_name')->selectRaw('(SELECT count(*) FROM ndi.evidence_links l WHERE l.evidence_id = e.id) AS used_by');
        if (!$access->steward) $query->where(fn ($w) => $w->where('e.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'e.gn_code', null, 'e.access_level')));
        if (!empty($data['q'])) $query->where(fn ($w) => $w->where('e.title', 'ilike', '%' . $data['q'] . '%')->orWhere('e.original_name', 'ilike', '%' . $data['q'] . '%'));
        $page = $query->orderByDesc('e.created_at')->paginate(25);
        $page->getCollection()->transform(fn ($e) => Evidence::present($access, $e, null));
        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'owner' => 'required|in:' . self::OWNERS, 'owner_id' => 'required|integer',
            'file' => 'required_without:evidence_id|' . Evidence::FILE_RULE, 'evidence_id' => 'nullable|integer',
            'title' => 'nullable|string|max:300', 'evidence_type' => 'nullable|in:' . Evidence::TYPES, 'document_date' => 'nullable|date|before_or_equal:today',
            'source_id' => 'nullable|integer|exists:pgsql.ndi.data_sources,id', 'relation_type' => 'nullable|in:supports,contradicts,context',
            'access_level' => 'nullable|in:public,internal,restricted,confidential',
        ]);
        $access = NdiAccess::fromRequest($request);
        return response()->json(Evidence::present($access, Evidence::attach($access, $data['owner'], (int) $data['owner_id'], $request->file('file'), $data), null), 201);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        return response()->json(Evidence::verify(NdiAccess::fromRequest($request), $id));
    }

    public function download(Request $request, int $id)
    {
        $access = NdiAccess::fromRequest($request);
        $evidence = Evidence::find($access, $id);
        if (!$evidence) return response()->json(['message' => 'Not found.'], 404);
        if (!Storage::disk('local')->exists($evidence->storage_path)) return response()->json(['message' => 'The file is missing from storage.'], 410);
        try {
            $contents = EvidenceVault::get($evidence->storage_path, $evidence->encryption, $evidence->key_id);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            report($e);
            return response()->json(['message' => 'The stored file failed its integrity check and was not served.'], 500);
        }
        if (!hash_equals($evidence->sha256, hash('sha256', $contents))) return response()->json(['message' => 'The stored file does not match its recorded checksum and was not served.'], 500);
        Audit::log($access, 'evidence', $id, 'download', null, null);
        return response()->streamDownload(fn () => print($contents), $evidence->original_name, ['Content-Type' => $evidence->mime, 'X-Content-Type-Options' => 'nosniff']);
    }
}
