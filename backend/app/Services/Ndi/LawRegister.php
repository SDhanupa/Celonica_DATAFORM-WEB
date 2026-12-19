<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * The main laws of Sri Lanka and the groups of items they govern (guideline §9), from database/data/ndi_laws.txt. The laws enter as
 * proposed documents and the links as waiting ones: the national data steward decides. Can be repeated; it never changes a law or a
 * link that exists, so a decision, a correction or a refusal stays.
 */
class LawRegister
{
    private const FILE = 'data/ndi_laws.txt';

    /** @return array{laws: int, links: int, unknown: list<string>} what was added, and codes that are not in the master */
    public static function load(): array
    {
        $done = ['laws' => 0, 'links' => 0, 'unknown' => []];
        foreach (file(database_path(self::FILE), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line[0] === '#') continue;
            [$number, $title, $since, $uri, $purpose, $links] = explode('|', $line);
            $code = "ACT-$number";
            $done['laws'] += DB::table('ndi.governance_documents')->insertOrIgnore(['code' => $code, 'title' => $title, 'doc_type' => 'act', 'effective_from' => $since ?: null, 'summary' => $purpose !== '' ? ucfirst($purpose) . '.' : null,
                'uri' => $uri, 'status' => 'proposed', 'created_by_sub' => 'system:laws', 'created_by_name' => 'List of main laws']);
            $law = DB::table('ndi.governance_documents')->where('code', $code)->value('id');
            foreach (explode(';', $links) as $link) {
                [$ceycode, $relation, $relevance] = explode(' ', $link);
                if (!DataCards::item($ceycode)) { $done['unknown'][] = $ceycode; continue; }
                if (DB::table('ndi.factor_mappings')->where(['ceycode' => $ceycode, 'governance_document_id' => $law])->exists()) continue;
                DB::table('ndi.factor_mappings')->insert(['ceycode' => $ceycode, 'target_type' => 'document', 'governance_document_id' => $law, 'relation_type' => $relation, 'relevance' => $relevance,
                    'rationale' => "$title governs this subject.", 'evidence' => $uri, 'proposed_by_sub' => 'system:laws', 'proposed_by_name' => 'List of main laws']);
                $done['links']++;
            }
        }
        return $done;
    }
}
