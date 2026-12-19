<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\ObservationImport;
use App\Support\SimpleXlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Answers in bulk from a spreadsheet: a template for the caller's own area, a check run, and the import. */
class NdiImportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->hasAction('submit')) return response()->json(['message' => 'You cannot import data.'], 403);
        return response()->json(DB::table('ndi.import_batches as b')->join('ndi.data_sources as s', 's.id', '=', 'b.source_id')->select('b.*', 's.name as source_name')
            ->when(!$access->steward, fn ($q) => $q->where('b.created_by_sub', $access->sub))->orderByDesc('b.id')->paginate(20));
    }

    /** One row per question and GN division the caller may answer for, ready to fill in. */
    public function template(Request $request)
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['level' => 'required|in:ds,gn', 'code' => 'required|string|max:20', 'period' => ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'], 'section' => 'required|string|max:24']);
        $gns = DB::table('ndi.gn_units')->where(NdiAccess::GEO_COLUMN[$data['level']], $data['code'])->orderBy('name_en')->get(['gn_code', 'name_en']);
        $questions = DB::table('ndi.indicators')->where(['active' => true, 'profile_section' => $data['section']])->where('aggregation', '<>', 'ratio')->orderBy('sort_order')->orderBy('code')->get();
        $rows = [];
        foreach ($gns as $gn) foreach ($questions as $q) if ($access->can('submit', $gn->gn_code, (int) $q->id, $q->access_level)) $rows[] = [$gn, $q];
        if (!$rows) return response()->json(['message' => 'There is nothing you may answer in this area and section.'], 403);
        if (count($rows) > ObservationImport::MAX_ROWS) return response()->json(['message' => 'That is ' . number_format(count($rows)) . ' rows; a file holds ' . number_format(ObservationImport::MAX_ROWS) . '. Choose one GN division.'], 422);

        $xlsx = new SimpleXlsxWriter('Answers');
        $xlsx->header([...ObservationImport::COLUMNS, 'GN division', 'Question', 'Unit', 'Answers']);
        foreach ($rows as [$gn, $q]) {
            $answers = match ($q->value_type) {
                'boolean' => 'yes / no',
                'category' => implode(' / ', array_column(json_decode($q->options ?? '[]', true), 'value')),
                'percent' => '0 – 100',
                default => $q->min_value !== null || $q->max_value !== null ? 'from ' . ($q->min_value ?? '…') . ' to ' . ($q->max_value ?? '…') : '',
            };
            $xlsx->row([$q->code, $gn->gn_code, $data['period'], null, null, null, null, null, null, null, $gn->name_en, $q->name_en, $q->unit, $answers]);
        }
        return response()->download($xlsx->finish(), preg_replace('/[^A-Za-z0-9_.-]/', '_', "ndi_answers_{$data['code']}_{$data['section']}_{$data['period']}") . '.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }

    public function store(Request $request, ObservationImport $import): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->hasAction('submit')) return response()->json(['message' => 'You cannot import data.'], 403);
        $data = $request->validate(['file' => 'required|file|max:5120', 'source_id' => 'required|integer|exists:pgsql.ndi.data_sources,id', 'source' => 'nullable|string|max:500',
            'method' => 'required|in:survey,field_visit,administrative_record,census,community_meeting,import', 'check_only' => 'nullable|boolean']);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, ['xlsx', 'csv'], true)) return response()->json(['errors' => ['file' => ['Choose an .xlsx or .csv file.']]], 422);
        $source = trim((string) ($data['source'] ?? '')) ?: (string) DB::table('ndi.data_sources')->where('id', $data['source_id'])->value('name');
        @set_time_limit(300);
        try {
            $result = $import->run($access, $file->getPathname(), $extension, ['source_id' => (int) $data['source_id'], 'source' => $source, 'method' => $data['method'], 'file_name' => $file->getClientOriginalName()], $request->boolean('check_only'));
        } catch (\RuntimeException $e) {
            return response()->json(['errors' => ['file' => [$e->getMessage()]]], 422);
        }
        return response()->json($result, $result['error_count'] ? 422 : ($result['saved'] ? 201 : 200));
    }
}
