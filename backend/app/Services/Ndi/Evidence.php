<?php

namespace App\Services\Ndi;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Evidence files and the records they support (Architecture §6: many-to-many, metadata and checksum preserved).
 *
 * A file is stored once, encrypted, with its own GN, data class and verification; ndi.evidence_links says which records
 * it supports. Nothing here deletes a file or a link: evidence stays available for audit.
 */
class Evidence
{
    public const TYPES = 'photo,document,survey_form,certificate,minutes,map,dataset,other';
    public const FILE_RULE = 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv';

    private const MAIN_GN = '(SELECT l.gn_code FROM ndi.project_locations l WHERE l.project_id = %s ORDER BY l.coverage_share DESC, l.gn_code LIMIT 1)';
    /** A project's factors and indicators as JSON, in the form NdiAccess::can() takes. */
    private const PROJECT_SUBJECT = "(SELECT coalesce(jsonb_agg(x.s), '[]') FROM (SELECT to_jsonb(ceycode) AS s FROM ndi.project_factors WHERE project_id = %1\$s UNION ALL SELECT to_jsonb(indicator_id) FROM ndi.project_indicators WHERE project_id = %1\$s) x)";

    /** owner => [link column, SQL giving the record's GN, subject, data class and whether it still takes evidence]. */
    private static function owner(string $kind): array
    {
        return match ($kind) {
            'observation' => ['observation_id', 'SELECT o.gn_code, to_jsonb(o.indicator_id) AS subject, o.access_level, o.is_current AS open FROM ndi.observations o WHERE o.id = ?'],
            'item_fact' => ['item_fact_id', 'SELECT gn_code, to_jsonb(ceycode) AS subject, access_level, is_current AS open FROM ndi.item_facts WHERE id = ?'],
            'asset' => ['asset_id', 'SELECT gn_code, to_jsonb(ceycode) AS subject, access_level, active AS open FROM ndi.resource_assets WHERE id = ?'],
            'risk' => ['risk_id', 'SELECT gn_code, to_jsonb(ceycode) AS subject, access_level, active AS open FROM ndi.risk_profiles WHERE id = ?'],
            'organization' => ['community_organization_id', 'SELECT gn_code, to_jsonb(ceycode) AS subject, access_level, active AS open FROM ndi.community_organizations WHERE id = ?'],
            'project' => ['project_id', 'SELECT ' . sprintf(self::MAIN_GN, 'p.id') . ' AS gn_code, ' . sprintf(self::PROJECT_SUBJECT, 'p.id') . ' AS subject, p.access_level, true AS open FROM ndi.projects p WHERE p.id = ?'],
            'project_report' => ['project_report_id', 'SELECT ' . sprintf(self::MAIN_GN, 'r.project_id') . ' AS gn_code, ' . sprintf(self::PROJECT_SUBJECT, 'r.project_id') . " AS subject, p.access_level, r.status <> 'returned' AS open FROM ndi.project_reports r JOIN ndi.projects p ON p.id = r.project_id WHERE r.id = ?"],
            'social_audit' => ['social_audit_id', 'SELECT coalesce(c.gn_code, ' . sprintf(self::MAIN_GN, 's.project_id') . ') AS gn_code, ' . sprintf(self::PROJECT_SUBJECT, 's.project_id') . " AS subject, coalesce(p.access_level, 'public') AS access_level, true AS open FROM ndi.social_audits s LEFT JOIN ndi.cdcs c ON c.id = s.cdc_id LEFT JOIN ndi.projects p ON p.id = s.project_id WHERE s.id = ?"],
            'governance_document' => ['governance_document_id', "SELECT NULL AS gn_code, NULL AS subject, 'public' AS access_level, true AS open FROM ndi.governance_documents WHERE id = ?"],
            'task' => ['work_task_id', "SELECT gn_code, NULL AS subject, 'internal' AS access_level, status <> 'cancelled' AS open FROM ndi.work_tasks WHERE id = ?"],
            default => throw ValidationException::withMessages(['owner' => 'Unknown kind of record.']),
        };
    }

    /** Attaches an uploaded file, or one already stored ($data['evidence_id']), to a record. */
    public static function attach(NdiAccess $access, string $kind, int $ownerId, ?UploadedFile $file, array $data): object
    {
        [$column, $sql] = self::owner($kind);
        $record = DB::selectOne($sql, [$ownerId]);
        if (!$record) throw new HttpException(404, 'Not found.');
        $record->subject = json_decode($record->subject ?? 'null', true);
        $allowed = $access->steward || ($record->gn_code !== null
            && ($access->can('submit', $record->gn_code, $record->subject, $record->access_level) || $access->can('verify', $record->gn_code, $record->subject, $record->access_level)));
        if (!$allowed || !$access->sub) throw new HttpException(403, 'You cannot add evidence to this record.');
        if (!$record->open) throw new HttpException(409, 'This record has been replaced or closed; attach evidence to the current one.');

        return DB::transaction(function () use ($access, $column, $ownerId, $record, $file, $data) {
            $evidence = $file ? self::store($access, $record, $file, $data) : self::find($access, (int) $data['evidence_id']);
            if (!$evidence) throw ValidationException::withMessages(['evidence_id' => 'Choose a file you can open.']);
            if ($evidence->gn_code !== $record->gn_code && $evidence->access_level !== 'public') throw ValidationException::withMessages(['evidence_id' => 'This file belongs to another GN division. Upload it here as well.']);
            $added = DB::table('ndi.evidence_links')->insertOrIgnore(['evidence_id' => $evidence->id, $column => $ownerId, 'relation_type' => $data['relation_type'] ?? 'supports',
                'linked_by_sub' => $access->sub, 'linked_by_name' => $access->name]);
            if (!$added) throw new HttpException(409, 'This file is already attached to this record.');
            Audit::log($access, 'evidence', $evidence->id, 'link', null, [$column => $ownerId, 'relation_type' => $data['relation_type'] ?? 'supports']);
            return $evidence;
        });
    }

    /** Stores the file encrypted on the private disk, or returns the copy this GN already has at the same data class. */
    private static function store(NdiAccess $access, object $record, UploadedFile $file, array $data): object
    {
        if (!EvidenceVault::configured()) throw new HttpException(503, 'Evidence uploads are off until the server has an encryption key (NDI_DATA_KEY).');
        // A scan often shows more than the value it supports (names, signatures), so it starts as internal unless the person opens it up.
        $rank = NdiAccess::ACCESS_RANK;
        $level = $data['access_level'] ?? ($rank[$record->access_level] > $rank['internal'] ? $record->access_level : 'internal');
        if ($rank[$level] < $rank[$record->access_level]) throw ValidationException::withMessages(['access_level' => 'The file cannot be more open than the record it supports.']);
        if ($record->gn_code !== null && !$access->can('view', $record->gn_code, $record->subject, $level)) throw ValidationException::withMessages(['access_level' => 'This data class is above your own access.']);

        $sha = hash_file('sha256', $file->getRealPath());
        $same = DB::selectOne('SELECT * FROM ndi.evidence WHERE sha256 = ? AND gn_code IS NOT DISTINCT FROM ? AND access_level = ? ORDER BY id LIMIT 1', [$sha, $record->gn_code, $level]);
        if ($same) return $same;

        $path = 'ndi-evidence/' . ($record->gn_code ?? 'national') . '/' . Str::uuid() . '.' . strtolower($file->getClientOriginalExtension()) . '.enc';
        $keyId = EvidenceVault::put($path, file_get_contents($file->getRealPath()));
        $id = DB::table('ndi.evidence')->insertGetId([
            'gn_code' => $record->gn_code, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'storage_path' => $path, 'sha256' => $sha,
            'mime' => $file->getMimeType() ?? 'application/octet-stream', 'size_bytes' => $file->getSize(), 'access_level' => $level,
            'title' => ($t = trim((string) ($data['title'] ?? ''))) === '' ? null : $t, 'evidence_type' => $data['evidence_type'] ?? 'document',
            'source_id' => $data['source_id'] ?? null, 'document_date' => $data['document_date'] ?? null,
            'uploaded_by_sub' => $access->sub, 'uploaded_by_name' => $access->name, 'encryption' => EvidenceVault::SCHEME, 'key_id' => $keyId,
        ]);
        Audit::log($access, 'evidence', $id, 'create', null, ['gn_code' => $record->gn_code, 'sha256' => $sha, 'access_level' => $level]);
        return DB::selectOne('SELECT * FROM ndi.evidence WHERE id = ?', [$id]);
    }

    /** The files attached to these records that the caller may open. $subject is what the records are about, as NdiAccess::can() takes it. */
    public static function of(NdiAccess $access, string $kind, array $ids, string|int|array|null $subject = null): array
    {
        if (!$ids) return [];
        [$column] = self::owner($kind);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select("SELECT l.$column AS owner_id, l.relation_type, l.created_at AS linked_at, e.*, s.name AS source_name
            FROM ndi.evidence_links l JOIN ndi.evidence e ON e.id = l.evidence_id LEFT JOIN ndi.data_sources s ON s.id = e.source_id
            WHERE l.$column IN ($marks) ORDER BY l.created_at DESC, l.id DESC", array_values($ids));
        return array_map(fn ($e) => self::present($access, $e, $subject), array_values(array_filter($rows, fn ($e) => self::visible($access, $e, [$subject]))));
    }

    /** One file with the subjects of the records it supports, or null when the caller may not open it. */
    public static function find(NdiAccess $access, int $id): ?object
    {
        $evidence = DB::selectOne('SELECT e.*, (SELECT jsonb_agg(DISTINCT coalesce(to_jsonb(o.indicator_id), to_jsonb(coalesce(f.ceycode, a.ceycode, r.ceycode, c.ceycode)), ' . sprintf(self::PROJECT_SUBJECT, 'coalesce(l.project_id, pr.project_id, sa.project_id)') . ')) FROM ndi.evidence_links l
                LEFT JOIN ndi.observations o ON o.id = l.observation_id LEFT JOIN ndi.project_reports pr ON pr.id = l.project_report_id LEFT JOIN ndi.social_audits sa ON sa.id = l.social_audit_id LEFT JOIN ndi.item_facts f ON f.id = l.item_fact_id
                LEFT JOIN ndi.resource_assets a ON a.id = l.asset_id LEFT JOIN ndi.risk_profiles r ON r.id = l.risk_id LEFT JOIN ndi.community_organizations c ON c.id = l.community_organization_id
                WHERE l.evidence_id = e.id) AS subjects FROM ndi.evidence e WHERE e.id = ?', [$id]);
        if (!$evidence) return null;
        $evidence->subjects = json_decode($evidence->subjects ?? '[null]', true);
        return self::visible($access, $evidence, $evidence->subjects) ? $evidence : null;
    }

    public static function verify(NdiAccess $access, int $id): object
    {
        $evidence = self::find($access, $id) ?? throw new HttpException(404, 'Not found.');
        $can = $access->steward || ($evidence->gn_code !== null && array_filter($evidence->subjects, fn ($c) => $access->can('verify', $evidence->gn_code, $c, $evidence->access_level)));
        if (!$can) throw new HttpException(403, 'You cannot verify files for this GN division.');
        if ($evidence->uploaded_by_sub === $access->sub && !$access->steward) throw new HttpException(403, 'You cannot verify a file you uploaded.');
        if ($evidence->verified_at !== null) throw new HttpException(409, 'This file is already verified.');
        DB::table('ndi.evidence')->where('id', $id)->update(['verified_by_sub' => $access->sub, 'verified_by_name' => $access->name, 'verified_at' => now()]);
        Audit::log($access, 'evidence', $id, 'verify', null, ['verified' => true]);
        return self::present($access, DB::selectOne('SELECT * FROM ndi.evidence WHERE id = ?', [$id]), $evidence->subjects[0] ?? null);
    }

    private static function visible(NdiAccess $access, object $e, array $subjects): bool
    {
        if ($access->steward || $e->access_level === 'public') return true;
        if ($e->gn_code === null) return $access->canAtArea('view', 'national', 'LK');
        foreach ($subjects ?: [null] as $c) if ($access->can('view', $e->gn_code, $c, $e->access_level)) return true;
        return false;
    }

    /** What the client sees: no storage details, and who uploaded it only for members. */
    public static function present(NdiAccess $access, object $e, string|int|array|null $subject): object
    {
        $e->can_verify = $e->verified_at === null && ($access->steward || ($e->gn_code !== null && $e->uploaded_by_sub !== $access->sub && $access->can('verify', $e->gn_code, $subject, $e->access_level)));
        unset($e->storage_path, $e->encryption, $e->key_id, $e->uploaded_by_sub, $e->verified_by_sub, $e->subjects);
        if (!$access->steward && !$access->isMember()) unset($e->uploaded_by_name, $e->verified_by_name);
        return $e;
    }
}
