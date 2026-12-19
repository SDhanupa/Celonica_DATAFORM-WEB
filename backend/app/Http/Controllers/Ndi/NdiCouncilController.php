<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\CdcRules;
use App\Services\Ndi\NdiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Joining and answering to a Community Development Council, as the guideline PS/DAD/PSS/01/25/G sets it out:
 * nominations (7.4–7.8) and complaints (19). The executive committee is whoever edits the council here; the Divisional
 * Coordinating Committee is whoever verifies for the division.
 */
class NdiCouncilController extends Controller
{
    private const GROUP_ROLE = ['community' => 'COMMUNITY_MEMBER', 'strategic' => 'STRATEGIC_MEMBER'];

    /** Any signed-in person may put somebody forward, themselves included (1, 7.4). */
    public function nominate(Request $request, int $cdcId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->sub) return response()->json(['message' => 'Sign in to nominate somebody.'], 403);
        $cdc = DB::table('ndi.cdcs')->find($cdcId);
        if (!$cdc || $cdc->status === 'inactive') return response()->json(['message' => 'Not found.'], 404);
        $data = $request->validate(self::personRules() + ['member_group' => 'required|in:community,strategic', 'person_name' => 'required|string|max:200', 'resident' => 'required|boolean',
            'reason' => 'required|string|min:10|max:2000']);
        if ($data['member_group'] === 'community' && !$data['resident']) return response()->json(['errors' => ['resident' => ['A community representative must live in this GN division (guideline 5.3).']]], 422);
        if ($error = self::wrongGroup($data['member_group'], $data['represents'] ?? [])) return $error;
        $saved = DB::table('ndi.cdc_nominations')->insertOrIgnore(['represents' => CdcRules::toPg($data['represents'] ?? []), 'cdc_id' => $cdcId, 'gn_code' => $cdc->gn_code,
            'submitted_by_sub' => $access->sub, 'submitted_by_name' => $access->name] + $data);
        if (!$saved) return response()->json(['message' => 'This person is already nominated. The earlier nomination is still being decided.'], 409);
        $id = DB::table('ndi.cdc_nominations')->where(['cdc_id' => $cdcId, 'submitted_by_sub' => $access->sub])->max('id');
        Audit::log($access, 'cdc_nominations', $id, 'create', null, ['cdc_id' => $cdcId, 'member_group' => $data['member_group']]);
        return response()->json(['id' => $id], 201);
    }

    /** The executive committee checks the nomination and passes it on with its recommendation (7.6). */
    public function recommend(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:recommended,not_recommended', 'note' => 'nullable|required_if:status,not_recommended|string|max:2000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::table('ndi.cdc_nominations')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->can('submit', $row->gn_code, null, 'restricted')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
            if ($row->status !== 'received') return response()->json(['message' => 'The executive committee has already dealt with this nomination.'], 409);
            $change = ['status' => $data['status'], 'committee_note' => $data['note'] ?? null, 'committee_by_sub' => $access->sub, 'committee_by_name' => $access->name, 'committee_at' => now()];
            DB::table('ndi.cdc_nominations')->where('id', $id)->update($change);
            Audit::log($access, 'cdc_nominations', $id, 'status', ['status' => $row->status], $change);
            return response()->json(['ok' => true]);
        });
    }

    /** The Divisional Coordinating Committee appoints or declines; an appointment makes the person a member (7.7, 7.8). */
    public function decide(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:appointed,declined', 'note' => 'nullable|required_if:status,declined|string|max:2000',
            'appointed_on' => 'nullable|required_if:status,appointed|date|before_or_equal:today', 'letter_on' => 'nullable|date|before_or_equal:today|after_or_equal:appointed_on', 'letter_ref' => 'nullable|string|max:100'], self::LETTER_MESSAGE);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::table('ndi.cdc_nominations')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->can('verify', $row->gn_code, null, 'restricted')) return response()->json(['message' => 'Only the Divisional Coordinating Committee decides on a nomination.'], 403);
            if ($row->status === 'received') return response()->json(['message' => 'The executive committee has to give its recommendation first.'], 409);
            if (!in_array($row->status, ['recommended', 'not_recommended'], true)) return response()->json(['message' => 'This nomination is already decided.'], 409);
            if ($row->committee_by_sub === $access->sub && !$access->steward) return response()->json(['message' => 'The person who gave the recommendation cannot also decide.'], 403);
            $memberId = null;
            if ($data['status'] === 'appointed') {
                // Two appointments at once must not both take the last place.
                DB::table('ndi.cdcs')->where('id', $row->cdc_id)->lockForUpdate()->first();
                $role = DB::table('ndi.cdc_roles')->where(['code' => self::GROUP_ROLE[$row->member_group], 'active' => true])->first();
                if (!$role) return response()->json(['message' => 'The positions of the guideline are not loaded yet. Ask the national data steward.'], 409);
                if ($why = CdcRules::obstacle((int) $row->cdc_id, $role, ['resident' => $row->resident])) return response()->json(['message' => $why], 409);
                $memberId = DB::table('ndi.cdc_members')->insertGetId(['cdc_id' => $row->cdc_id, 'member_name' => $row->person_name, 'role' => $role->name_en, 'role_id' => $role->id, 'role_status' => 'verified',
                    'appointed_on' => $data['appointed_on'], 'letter_on' => $data['letter_on'] ?? null, 'letter_ref' => $data['letter_ref'] ?? null,
                    'gender' => $row->gender, 'birth_year' => $row->birth_year, 'resident' => $row->resident, 'village' => $row->village, 'represents' => $row->represents]);
                Audit::log($access, 'cdc_members', $memberId, 'create', null, ['cdc_id' => $row->cdc_id, 'role' => $role->name_en, 'nomination' => $id]);
            }
            $change = ['status' => $data['status'], 'decision_note' => $data['note'] ?? null, 'decided_by_sub' => $access->sub, 'decided_by_name' => $access->name, 'decided_at' => now(), 'member_id' => $memberId];
            DB::table('ndi.cdc_nominations')->where('id', $id)->update($change);
            Audit::log($access, 'cdc_nominations', $id, 'status', ['status' => $row->status], $change);
            return response()->json(['ok' => true, 'member_id' => $memberId]);
        });
    }

    /** Anybody signed in may complain about a council (19.1). Without a name, nothing that identifies the sender is kept. */
    public function complain(Request $request, int $cdcId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->sub) return response()->json(['message' => 'Sign in to send a complaint.'], 403);
        $cdc = DB::table('ndi.cdcs')->find($cdcId);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        $data = $request->validate(['body' => 'required|string|min:10|max:5000', 'anonymous' => 'required|boolean']);
        $reference = Str::upper(Str::random(8));
        // No id is read back: the sender of an unnamed complaint may not see the row, not even their own.
        DB::table('ndi.cdc_complaints')->insert(['reference' => $reference, 'cdc_id' => $cdcId, 'gn_code' => $cdc->gn_code, 'body' => $data['body'],
            'submitted_by_sub' => $data['anonymous'] ? null : $access->sub, 'submitted_by_name' => $data['anonymous'] ? null : $access->name]);
        if (!$data['anonymous']) Audit::log($access, 'cdc_complaints', $reference, 'create', null, ['cdc_id' => $cdcId]);
        return response()->json(['reference' => $reference], 201);
    }

    /** The coordinating committee deals with it; the council sees what was done, a named sender gets an answer (19.3). */
    public function handleComplaint(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:in_review,resolved,dismissed', 'action_taken' => 'nullable|required_unless:status,in_review|string|max:4000', 'reply' => 'nullable|string|max:4000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::table('ndi.cdc_complaints')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->can('verify', $row->gn_code, null, 'restricted')) return response()->json(['message' => 'Only the Divisional Coordinating Committee deals with complaints.'], 403);
            if (in_array($row->status, ['resolved', 'dismissed'], true)) return response()->json(['message' => 'This complaint is already closed.'], 409);
            if ($data['status'] !== 'in_review' && $row->submitted_by_sub && trim((string) ($data['reply'] ?? '')) === '') return response()->json(['errors' => ['reply' => ['The person gave their name, so they must get an answer (guideline 19.3).']]], 422);
            $change = $data + ['handled_by_sub' => $access->sub, 'handled_by_name' => $access->name, 'handled_at' => now()];
            DB::table('ndi.cdc_complaints')->where('id', $id)->update($change);
            Audit::log($access, 'cdc_complaints', $id, 'status', ['status' => $row->status], $change);
            return response()->json(['ok' => true]);
        });
    }

    /** The nominations and complaints this reader may see of one council. */
    public static function of(NdiAccess $access, object $cdc): array
    {
        $edits = $access->can('submit', $cdc->gn_code, null, 'restricted');
        $decides = $access->can('verify', $cdc->gn_code, null, 'restricted');
        $own = fn (string $table) => DB::table("ndi.$table")->where('cdc_id', $cdc->id)->when(!$edits && !$decides, fn ($q) => $q->where('submitted_by_sub', $access->sub ?? ''))->orderByDesc('id')->limit(200)->get();
        $nominations = $own('cdc_nominations');
        foreach ($nominations as $n) {
            $n->represents = CdcRules::pgArray($n->represents);
            $n->can_recommend = $edits && $n->status === 'received';
            $n->can_decide = $decides && in_array($n->status, ['recommended', 'not_recommended'], true) && ($access->steward || $n->committee_by_sub !== $access->sub);
            unset($n->submitted_by_sub, $n->committee_by_sub, $n->decided_by_sub);
        }
        $complaints = $own('cdc_complaints');
        foreach ($complaints as $c) {
            // The council itself learns only what was done about it, not who complained or what they wrote.
            if (!$decides && $c->submitted_by_sub !== $access->sub) $c->body = $c->submitted_by_name = $c->reply = null;
            $c->named = $c->submitted_by_sub !== null;
            $c->can_handle = $decides && !in_array($c->status, ['resolved', 'dismissed'], true);
            unset($c->submitted_by_sub, $c->handled_by_sub);
        }
        return ['nominations' => $nominations, 'complaints' => $complaints, 'can_nominate' => $access->sub !== null && $cdc->status !== 'inactive', 'can_complain' => $access->sub !== null];
    }

    public const LETTER_MESSAGE = ['letter_on.after_or_equal' => 'The letter cannot be dated before the appointment.'];

    public static function personRules(): array
    {
        return ['gender' => 'nullable|in:female,male,other', 'birth_year' => 'nullable|integer|between:1900,' . date('Y'), 'village' => 'nullable|string|max:200',
            'represents' => 'nullable|array|max:6', 'represents.*' => 'string|distinct|in:' . implode(',', array_merge(...array_values(CdcRules::REPRESENTS)))];
    }

    public static function wrongGroup(?string $group, array $represents): ?JsonResponse
    {
        return array_diff($represents, CdcRules::REPRESENTS[$group ?? ''] ?? []) ? response()->json(['errors' => ['represents' => ['Choose whom the person represents from the list for their group.']]], 422) : null;
    }
}
