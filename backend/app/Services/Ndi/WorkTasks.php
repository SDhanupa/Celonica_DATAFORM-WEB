<?php

namespace App\Services\Ndi;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tasks given to people and organisations for the steps of the work breakdown (the workbook's Task_Register).
 * A task names a person, so it is an internal record of its GN division: members with a say there read it, and the
 * person it was given to, wherever they work.
 */
class WorkTasks
{
    public const STATUSES = ['not_started', 'in_progress', 'on_hold', 'completed', 'cancelled'];
    public const OPEN = ['not_started', 'in_progress', 'on_hold'];
    /** Work is given at these levels; a programme or a process is too wide to have one person and one date. */
    public const LEVELS = ['activity', 'action', 'task'];
    private const LATE = "(k.due_date < current_date AND k.status IN ('not_started','in_progress','on_hold'))";

    /** Tasks the caller may read, with the names the lists show. */
    public static function query(NdiAccess $access): Builder
    {
        $query = DB::table('ndi.work_tasks as k')->join('ndi.work_items as w', 'w.work_id', '=', 'k.work_id')->join('ndi.gn_units as u', 'u.gn_code', '=', 'k.gn_code')
            ->leftJoin('ndi.organizations as o', 'o.id', '=', 'k.responsible_organization_id')->leftJoin('ndi.development_plans as d', 'd.id', '=', 'k.plan_id')->leftJoin('ndi.projects as p', 'p.id', '=', 'k.project_id')
            ->select('k.*', 'w.name_en as work_en', 'w.name_si as work_si', 'w.name_ta as work_ta', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 'u.dis_en',
                'o.name as organization', 'd.title as plan_title', 'p.code as project_code', 'p.title as project_title')
            ->selectRaw(self::LATE . ' AS overdue');
        if ($access->steward) return $query;
        return $query->where(fn (Builder $w) => $w->where('k.responsible_sub', $access->sub ?? '')->orWhere(fn (Builder $q) => $access->constrain($q, 'view', 'k.gn_code', null, "'internal'")));
    }

    public static function late(Builder $query): Builder
    {
        return $query->whereRaw(self::LATE);
    }

    /** What the caller may do with a task; the account of the person it was given to stays on the server. */
    public static function present(NdiAccess $access, object $task): object
    {
        $task->mine = $task->responsible_sub !== null && $task->responsible_sub === $access->sub;
        $task->can_edit = $access->can('submit', $task->gn_code, null, 'internal');
        $task->can_update = $task->can_edit || ($task->mine && $task->status !== 'cancelled');
        unset($task->responsible_sub, $task->created_by_sub);
        return $task;
    }

    /** People with an account in an organisation that works in this GN division today. $memberId looks one of them up. */
    public static function people(string $gnCode, ?int $memberId = null): array
    {
        return DB::select(<<<'SQL'
            SELECT min(m.id) AS id, m.keycloak_sub, coalesce(max(nullif(btrim(m.display_name), '')), o.name) AS name, o.id AS organization_id, o.name AS organization
            FROM ndi.org_members m JOIN ndi.organizations o ON o.id = m.organization_id AND o.active
            JOIN ndi.gn_units u ON u.gn_code = ?
            WHERE m.valid_from <= current_date AND (m.valid_to IS NULL OR m.valid_to >= current_date)
              AND EXISTS (SELECT 1 FROM ndi.org_scopes s WHERE s.organization_id = o.id AND s.valid_from <= current_date AND (s.valid_to IS NULL OR s.valid_to >= current_date)
                AND (s.geo_level = 'national' OR s.geo_code = CASE s.geo_level WHEN 'province' THEN u.province_code WHEN 'district' THEN u.district_code WHEN 'ds' THEN u.ds_code ELSE u.gn_code END))
            GROUP BY m.keycloak_sub, o.id, o.name HAVING ?::bigint IS NULL OR ?::bigint = ANY (array_agg(m.id)) ORDER BY 5, 3
            SQL, [$gnCode, $memberId, $memberId]);
    }
}
