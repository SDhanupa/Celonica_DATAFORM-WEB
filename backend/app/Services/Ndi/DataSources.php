<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** Whether new records may name a source: it must be in use and, where it needs one, have a data-sharing agreement in force (Proposal §19). */
class DataSources
{
    public const IN_FORCE = "g.status = 'active' AND g.starts_on <= current_date AND (g.ends_on IS NULL OR g.ends_on >= current_date)";

    /** The reason the source cannot be used, or null. No source is not a problem here: the caller decides whether one is required. */
    public static function problem(mixed $id): ?string
    {
        if ($id === null || $id === '') return null;
        $row = DB::selectOne('SELECT s.needs_agreement, EXISTS (SELECT 1 FROM ndi.data_agreements g WHERE g.source_id = s.id AND ' . self::IN_FORCE . ') AS agreed FROM ndi.data_sources s WHERE s.id = ? AND s.active', [(int) $id]);
        if (!$row) return 'Unknown or inactive data source.';
        return $row->needs_agreement && !$row->agreed ? 'This source needs a data-sharing agreement, and none is in force today.' : null;
    }
}
