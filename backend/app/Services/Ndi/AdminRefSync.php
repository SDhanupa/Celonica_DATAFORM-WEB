<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Reconciles ndi.admin_item_refs with public.administrations (read-only). Each run closes the open version of every
 * row whose tracked fields changed and opens a new one, so history is never overwritten (Architecture §7, Proposal §10).
 */
class AdminRefSync
{
    private const FIELDS = ['ceycode', 'parent_ceycode', 'section', 'code', 'level', 'cey_level', 'name_en', 'name_si', 'name_ta'];

    /** Rows of the master that differ from their open reference, or have none, or disappeared. Cheap enough to show live. */
    public static function pending(): object
    {
        $diff = implode(' OR ', array_map(fn ($f) => "a.$f IS DISTINCT FROM r.$f", self::FIELDS));
        return DB::selectOne(<<<SQL
            SELECT
              (SELECT count(*) FROM public.administrations a LEFT JOIN ndi.admin_item_refs r ON r.admin_id = a.id AND r.valid_to IS NULL
                WHERE r.id IS NULL OR r.change_type = 'removed' OR $diff) AS changed_or_new,
              (SELECT count(*) FROM ndi.admin_item_refs r WHERE r.valid_to IS NULL AND r.change_type <> 'removed'
                AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.id = r.admin_id)) AS removed,
              (SELECT max(finished_at) FROM ndi.admin_ref_syncs) AS last_sync
            SQL);
    }

    /** @return array{sync_id:int, rows_seen:int, added:int, changed:int, removed:int, restored:int, duplicate_ceycodes:int} */
    public function run(?string $actorSub = null, ?string $actorName = null, ?string $sourceVersion = null): array
    {
        $cols = implode(', ', self::FIELDS);
        $aCols = implode(', ', array_map(fn ($f) => "a.$f", self::FIELDS));
        $diff = implode(' OR ', array_map(fn ($f) => "a.$f IS DISTINCT FROM r.$f", self::FIELDS));
        $changedList = implode(', ', array_map(fn ($f) => "CASE WHEN a.$f IS DISTINCT FROM r.$f THEN '$f' END", self::FIELDS));

        return DB::transaction(function () use ($cols, $aCols, $diff, $changedList, $actorSub, $actorName, $sourceVersion) {
            // One sync at a time; a second caller waits instead of writing interleaved versions.
            DB::statement('LOCK TABLE ndi.admin_item_refs IN SHARE ROW EXCLUSIVE MODE');
            $syncId = (int) DB::table('ndi.admin_ref_syncs')->insertGetId(['source_version' => $sourceVersion, 'actor_sub' => $actorSub, 'actor_name' => $actorName]);
            $now = DB::scalar('SELECT now()');

            // Rows that left the master: close the open version and record a 'removed' version so links can be reported.
            $removed = DB::affectingStatement(<<<SQL
                WITH gone AS (
                    UPDATE ndi.admin_item_refs r SET valid_to = ? WHERE r.valid_to IS NULL AND r.change_type <> 'removed'
                      AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.id = r.admin_id)
                    RETURNING r.*
                )
                INSERT INTO ndi.admin_item_refs (admin_id, version, $cols, change_type, valid_from, sync_id)
                SELECT admin_id, version + 1, $cols, 'removed', ?, ? FROM gone
                SQL, [$now, $now, $syncId]);

            // Changed rows: close the open version, open the next one with the fields that changed.
            $changed = DB::affectingStatement(<<<SQL
                WITH diff AS (
                    SELECT r.id AS ref_id, r.admin_id, r.version, array_remove(ARRAY[$changedList], NULL) AS fields
                    FROM public.administrations a JOIN ndi.admin_item_refs r ON r.admin_id = a.id AND r.valid_to IS NULL AND r.change_type <> 'removed'
                    WHERE $diff
                ), closed AS (
                    UPDATE ndi.admin_item_refs r SET valid_to = ? FROM diff WHERE r.id = diff.ref_id RETURNING diff.admin_id, diff.version, diff.fields
                )
                INSERT INTO ndi.admin_item_refs (admin_id, version, $cols, change_type, changed_fields, valid_from, sync_id)
                SELECT a.id, c.version + 1, $aCols, 'changed', c.fields, ?, ? FROM closed c JOIN public.administrations a ON a.id = c.admin_id
                SQL, [$now, $now, $syncId]);

            // Rows that came back after being removed.
            $restored = DB::affectingStatement(<<<SQL
                WITH back AS (
                    UPDATE ndi.admin_item_refs r SET valid_to = ? WHERE r.valid_to IS NULL AND r.change_type = 'removed'
                      AND EXISTS (SELECT 1 FROM public.administrations a WHERE a.id = r.admin_id)
                    RETURNING r.admin_id, r.version
                )
                INSERT INTO ndi.admin_item_refs (admin_id, version, $cols, change_type, valid_from, sync_id)
                SELECT a.id, b.version + 1, $aCols, 'restored', ?, ? FROM back b JOIN public.administrations a ON a.id = b.admin_id
                SQL, [$now, $now, $syncId]);

            // New rows (never seen before).
            $added = DB::affectingStatement(<<<SQL
                INSERT INTO ndi.admin_item_refs (admin_id, version, $cols, change_type, valid_from, sync_id)
                SELECT a.id, 1, $aCols, 'added', ?, ? FROM public.administrations a
                WHERE NOT EXISTS (SELECT 1 FROM ndi.admin_item_refs r WHERE r.admin_id = a.id)
                SQL, [$now, $syncId]);

            $result = [
                'sync_id' => $syncId,
                'rows_seen' => (int) DB::table('public.administrations')->count(),
                'added' => $added, 'changed' => $changed, 'removed' => $removed, 'restored' => $restored,
                // The master enforces CEYCODE uniqueness today; this guards against a future import that does not.
                'duplicate_ceycodes' => (int) DB::scalar('SELECT count(*) FROM (SELECT ceycode FROM public.administrations WHERE ceycode IS NOT NULL GROUP BY 1 HAVING count(*) > 1) d'),
            ];
            FactorParents::refresh();
            DB::table('ndi.admin_ref_syncs')->where('id', $syncId)->update(array_merge(array_diff_key($result, ['sync_id' => 1]), ['finished_at' => DB::raw('now()')]));
            DB::table('ndi.audit_log')->insert(['table_name' => 'admin_item_refs', 'record_id' => 'sync:' . $syncId, 'action' => 'sync',
                'new_values' => json_encode($result), 'actor_sub' => $actorSub ?? 'system:sync', 'actor_name' => $actorName ?? 'Administration sync']);
            return $result;
        });
    }
}
