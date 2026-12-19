<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** Append-only change log (Proposal §14): previous value, new value, who, when, why. */
class Audit
{
    /** Records that restricted records were shown in a list or report (Architecture §11), with the first 100 ids. */
    public static function restricted(NdiAccess $access, string $table, iterable $rows, string $where): void
    {
        $ids = [];
        foreach ($rows as $r) if (in_array($r->access_level ?? null, ['restricted', 'confidential'], true)) $ids[] = $r->id;
        if ($ids) self::log($access, $table, $where, 'view', null, ['restricted_records' => count($ids), 'ids' => array_slice($ids, 0, 100)]);
    }

    public static function log(NdiAccess $access, string $table, string|int $recordId, string $action, ?array $old, ?array $new, ?string $reason = null): void
    {
        DB::table('ndi.audit_log')->insert([
            'table_name' => $table,
            'record_id' => (string) $recordId,
            'action' => $action,
            'old_values' => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
            'new_values' => $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
            'actor_sub' => $access->sub,
            'actor_name' => $access->name,
            'reason' => $reason,
            'ip' => request()?->ip(),
        ]);
    }
}
