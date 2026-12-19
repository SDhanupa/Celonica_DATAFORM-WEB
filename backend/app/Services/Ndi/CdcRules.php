<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * What the Community Development Council guideline PS/DAD/PSS/01/25/G (10 September 2025) asks of a council, checked
 * against what is recorded. Numbers in the checks are the guideline's own clauses. A rule that cannot be judged from the
 * records is "unknown", never "not met".
 */
class CdcRules
{
    public const MEMBERS = [20, 25];          // 3.1
    public const WOMEN = 5;                   // 3.2
    public const YOUTH = 5;                   // 3.2
    public const YOUTH_AGE = [15, 29];        // 3.2
    public const COMMUNITY = [10, 15];        // 5.1
    public const STRATEGIC = 5;               // 6.1
    public const MEETINGS_A_YEAR = 6;         // 16.1
    public const MISSED_IN_A_ROW = 3;         // 18.2 vi
    public const TERM_YEARS = 3;              // 20
    /** The five who hold office by virtue of their post: 4.2–4.5 of the circular, 7.1–7.3 of the guideline. */
    public const EXECUTIVE = ['CHAIRPERSON', 'SECRETARY', 'GRAMA_NILADHARI', 'SAMURDHI_OFFICER', 'FIELD_OFFICER'];
    /** Whom the community members must represent (5.5–5.7) and where strategic members come from (6.4). */
    public const REPRESENTS = [
        'community' => ['very_poor', 'well_off', 'religious_group', 'ethnic_group', 'special_group', 'economic_activity'],
        'strategic' => ['academic', 'senior_management', 'business', 'employee', 'retired', 'overseas'],
    ];
    /** Ways a membership ends. Those marked true are the Divisional Coordinating Committee's decision (18.1, 18.2). */
    public const END_REASONS = ['term_ended' => false, 'resigned' => false, 'death' => false, 'transferred' => false,
        'moved_away' => true, 'absent' => true, 'convicted' => true, 'collective_responsibility' => true];

    /** @return list<array{code:string, clause:string, state:string, actual:int|string|null, needed:string}> */
    public static function check(object $cdc): array
    {
        $members = self::current((int) $cdc->id, date('Y-m-d'));
        $groups = array_count_values(array_map(fn ($m) => $m->member_group ?? 'other', $members));
        $community = array_filter($members, fn ($m) => $m->member_group === 'community');
        $checks = [];
        $add = function (string $code, string $clause, ?bool $met, int|string|null $actual, string $needed) use (&$checks) {
            $checks[] = ['code' => $code, 'clause' => $clause, 'state' => $met === null ? 'unknown' : ($met ? 'met' : 'not_met'), 'actual' => $actual, 'needed' => $needed];
        };
        // Counting a quality that some members have no entry for: too few is only known once everybody's is entered.
        $atLeast = function (string $code, string $clause, callable $value, callable $is, int $min) use ($members, $add) {
            $known = array_filter($members, fn ($m) => $value($m) !== null);
            $n = count(array_filter($known, $is));
            $add($code, $clause, $n >= $min ? true : (count($known) < count($members) || !$members ? null : false), $n, "≥ $min");
        };

        $n = count($members);
        $add('members', '3.1', $n >= self::MEMBERS[0] && $n <= self::MEMBERS[1], $n, implode('–', self::MEMBERS));
        $officers = count(array_intersect(self::EXECUTIVE, array_map(fn ($m) => $m->role_code, $members)));
        $add('executive', '4, 7.1–7.3', $officers === count(self::EXECUTIVE), $officers, (string) count(self::EXECUTIVE));
        $c = $groups['community'] ?? 0;
        $add('community', '5.1', $c >= self::COMMUNITY[0] && $c <= self::COMMUNITY[1], $c, implode('–', self::COMMUNITY));
        $s = $groups['strategic'] ?? 0;
        $add('strategic', '6.1', $s <= self::STRATEGIC, $s, '≤ ' . self::STRATEGIC);
        $atLeast('women', '3.2', fn ($m) => $m->gender, fn ($m) => $m->gender === 'female', self::WOMEN);
        $atLeast('youth', '3.2', fn ($m) => $m->birth_year, fn ($m) => self::isYouth($m), self::YOUTH);
        $away = count(array_filter($community, fn ($m) => $m->resident === false));
        $add('residents', '5.3', $away ? false : (!$community || array_filter($community, fn ($m) => $m->resident === null) ? null : true), $away, '0');
        $represented = array_unique(array_merge([], ...array_values(array_map(fn ($m) => self::pgArray($m->represents), $community))));
        $missing = array_diff(self::REPRESENTS['community'], $represented);
        $add('representation', '5.5–5.7', !$missing ? true : null, count(self::REPRESENTS['community']) - count($missing), (string) count(self::REPRESENTS['community']));
        $letters = count(array_filter($members, fn ($m) => $m->letter_on !== null));
        $add('letters', '7.8', $n ? $letters === $n : null, $letters, (string) $n);

        $meetings = DB::table('ndi.cdc_meetings')->where('cdc_id', $cdc->id);
        $lastYear = (clone $meetings)->where('status', 'held')->where('meeting_date', '>', date('Y-m-d', strtotime('-1 year')))->count();
        $young = $cdc->established_on === null || $cdc->established_on > date('Y-m-d', strtotime('-1 year'));
        $add('meetings', '16.1', $lastYear >= self::MEETINGS_A_YEAR ? true : ($young ? null : false), $lastYear, '≥ ' . self::MEETINGS_A_YEAR);
        $planned = (clone $meetings)->where('status', 'planned')->where('meeting_date', '>=', date('Y-m-d'))->count();
        $add('calendar', '16.2', $planned > 0, $planned, '≥ 1');
        $last = (clone $meetings)->where('status', 'held')->orderByDesc('meeting_date')->orderByDesc('id')->first();
        $add('quorum', '17.1', $last?->quorate, $last && $last->members_total !== null ? "$last->members_present/$last->members_total" : null, '≥ 50%');
        $absent = self::missedInARow((int) $cdc->id);
        $add('attendance', '18.2', (clone $meetings)->whereNotNull('quorate')->exists() ? !$absent : null, count($absent), '0');
        $ends = $cdc->established_on ? date('Y-m-d', strtotime("$cdc->established_on +" . self::TERM_YEARS . ' years')) : null;
        $add('term', '20', $ends === null ? null : $ends >= date('Y-m-d'), $ends, '');
        $audits = self::auditsDue($cdc->gn_code);
        $add('social_audits', '21.1, 21.3', !$audits['projects'] ? null : !$audits['due'], count($audits['due']), '0');
        return $checks;
    }

    /** Members holding office on a day, with the position's code and group. */
    public static function current(int $cdcId, string $day): array
    {
        return DB::select('SELECT m.*, r.code AS role_code, r.member_group FROM ndi.cdc_members m LEFT JOIN ndi.cdc_roles r ON r.id = m.role_id
            WHERE m.cdc_id = ? AND (m.appointed_on IS NULL OR m.appointed_on <= ?) AND (m.ended_on IS NULL OR m.ended_on > ?) ORDER BY m.id', [$cdcId, $day, $day]);
    }

    /** Aged 15–29 in the year of the appointment: the rule is about choosing representatives, not their whole term. */
    public static function isYouth(object $m): bool
    {
        $age = (int) substr($m->appointed_on ?? date('Y-m-d'), 0, 4) - (int) $m->birth_year;
        return $age >= self::YOUTH_AGE[0] && $age <= self::YOUTH_AGE[1];
    }

    /** Why this person cannot join now, or null. The number of holders comes from the position itself. */
    public static function obstacle(int $cdcId, ?object $role, array $person): ?string
    {
        if (($role->member_group ?? null) === 'community' && ($person['resident'] ?? null) === false) return 'A community representative must live in this GN division (guideline 5.3).';
        $today = self::current($cdcId, date('Y-m-d'));
        if (count($today) >= self::MEMBERS[1]) return 'This council already has 25 members, the most the guideline allows (3.1).';
        if ($role && $role->max_holders !== null && count(array_filter($today, fn ($m) => (int) $m->role_id === (int) $role->id)) >= $role->max_holders) {
            return "The position \"$role->name_en\" is already filled in this council. End the earlier term first.";
        }
        return null;
    }

    /**
     * Half of all representatives or more, the chairperson and the secretary among them (17.1).
     *
     * @param array<int, string> $attendance member id → present|excused|absent; a member without an entry counts as absent
     * @return array{members_total:int, members_present:int, quorate:bool}
     */
    public static function quorum(array $members, array $attendance): array
    {
        $present = array_filter($members, fn ($m) => ($attendance[$m->id] ?? 'absent') === 'present');
        $roles = array_map(fn ($m) => $m->role_code, $present);
        return ['members_total' => count($members), 'members_present' => count($present),
            'quorate' => $present && count($present) * 2 >= count($members) && in_array('CHAIRPERSON', $roles, true) && in_array('SECRETARY', $roles, true)];
    }

    /** Members who missed their last three recorded meetings without notice (18.2 vi). @return list<int> */
    public static function missedInARow(int $cdcId): array
    {
        return array_map(fn ($r) => (int) $r->member_id, DB::select(<<<'SQL'
            SELECT member_id FROM (
                SELECT a.member_id, a.attendance, row_number() OVER (PARTITION BY a.member_id ORDER BY mt.meeting_date DESC, mt.id DESC) AS n
                FROM ndi.cdc_attendance a JOIN ndi.cdc_meetings mt ON mt.id = a.meeting_id AND mt.status = 'held'
                JOIN ndi.cdc_members m ON m.id = a.member_id AND m.ended_on IS NULL
                WHERE mt.cdc_id = ?) x
            WHERE n <= ? GROUP BY member_id HAVING count(*) FILTER (WHERE attendance = 'absent') = ?
            SQL, [$cdcId, self::MISSED_IN_A_ROW, self::MISSED_IN_A_ROW]));
    }

    /** Public projects in the division and the social audits they still need: one while running, one at the end (21.1, 21.3). */
    public static function auditsDue(string $gnCode): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT p.id, p.code, p.title, p.status, p.budget, p.currency,
                   (SELECT coalesce(sum(e.amount), 0) FROM ndi.project_expenditures e WHERE e.project_id = p.id) AS spent,
                   CASE p.status WHEN 'completed' THEN 'after' ELSE 'during' END AS stage
            FROM ndi.projects p JOIN ndi.project_locations l ON l.project_id = p.id AND l.gn_code = ?
            WHERE p.status IN ('active', 'paused', 'completed') AND p.access_level = 'public' ORDER BY p.code
            SQL, [$gnCode]);
        $done = DB::table('ndi.social_audits')->whereIn('project_id', array_column($rows, 'id'))->get(['project_id', 'stage'])->groupBy('project_id');
        return ['projects' => count($rows), 'due' => array_values(array_filter($rows, fn ($r) => !($done[$r->id] ?? collect())->contains('stage', $r->stage)))];
    }

    /** @return list<string> */
    public static function pgArray(string|array|null $value): array
    {
        return is_array($value) ? $value : array_values(array_filter(explode(',', trim((string) $value, '{}')), 'strlen'));
    }

    /** Only for codes from a fixed list: nothing is escaped. */
    public static function toPg(array $codes): string
    {
        return '{' . implode(',', $codes) . '}';
    }
}
