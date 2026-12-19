<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Recording and verifying item facts (see ItemProfile).
 *
 * Same rules as GN observations: a new answer never overwrites, it supersedes the current row and starts again at
 * 'unverified'; status only rises through the tiers the verifier's organisation may grant; nobody verifies their own
 * fact (a steward may, with a reason); a rejection needs a reason. One rule is stricter here: a value cannot be
 * verified until it names a data source or has an evidence file, so "verified" always means checked against something.
 */
class ItemFacts
{
    /**
     * @param array{value?:mixed, latitude?:mixed, longitude?:mixed, missing_reason?:?string, source_id?:?int, source_note?:?string,
     *              method?:string, collected_on?:?string, notes?:?string} $data
     */
    public function submit(NdiAccess $access, string $ceycode, string $gnCode, string $fieldKey, array $data): object
    {
        $field = ItemProfile::field($fieldKey) ?? $this->invalid('field_key', 'Unknown profile field.');
        if (!DB::table('public.administrations')->where('ceycode', $ceycode)->exists()) throw new HttpException(404, 'No Administration item has this CEYCODE.');
        if (!$access->gn($gnCode)) throw new HttpException(404, 'Unknown GN division code.');
        if (!$access->sub) throw new HttpException(403, 'Sign in to record data.');
        $grant = $access->grantFor('submit', $gnCode, $ceycode, $field['access']);
        if (!$grant) throw new HttpException(403, 'You are not allowed to record this field for this item in this GN division.');

        $values = $this->typedValue($field, $data) + [
            'source_id' => $data['source_id'] ?? null,
            'source_note' => ($note = trim((string) ($data['source_note'] ?? ''))) === '' ? null : $note,
            'method' => $data['method'] ?? 'survey',
            'collected_on' => $data['collected_on'] ?? null,
            'notes' => ($notes = trim((string) ($data['notes'] ?? ''))) === '' ? null : $notes,
        ];
        if ($problem = DataSources::problem($values['source_id'])) $this->invalid('source_id', $problem);

        return DB::transaction(function () use ($access, $ceycode, $gnCode, $fieldKey, $field, $grant, $values) {
            $previous = DB::selectOne('SELECT * FROM ndi.item_facts WHERE ceycode = ? AND gn_code = ? AND field_key = ? AND is_current FOR UPDATE', [$ceycode, $gnCode, $fieldKey]);
            if ($previous && $this->same($previous, $values)) throw new HttpException(409, 'This is already the current answer. Change the value or its source to record a new version.');
            if ($previous) DB::update('UPDATE ndi.item_facts SET is_current = false, updated_at = now() WHERE id = ?', [$previous->id]);

            $id = DB::table('ndi.item_facts')->insertGetId($values + [
                'ceycode' => $ceycode, 'gn_code' => $gnCode, 'field_key' => $fieldKey, 'unit' => $field['unit'], 'status' => 'unverified',
                'access_level' => $field['access'], 'organization_id' => $grant->organization_id,
                'collected_by_sub' => $access->sub, 'collected_by_name' => $access->name, 'supersedes_id' => $previous?->id,
            ]);
            DB::table('ndi.verification_log')->insert(['item_fact_id' => $id, 'from_status' => null, 'to_status' => 'unverified',
                'actor_sub' => $access->sub, 'actor_name' => $access->name, 'organization_id' => $grant->organization_id,
                'comment' => $previous ? "New version of fact #$previous->id" : 'Recorded']);
            $row = DB::selectOne('SELECT * FROM ndi.item_facts WHERE id = ?', [$id]);
            Audit::log($access, 'item_facts', $id, $previous ? 'revise' : 'create', $previous ? (array) $previous : null, (array) $row);
            return $row;
        });
    }

    public function verify(NdiAccess $access, int $factId, string $to, ?string $comment): object
    {
        return DB::transaction(function () use ($access, $factId, $to, $comment) {
            $fact = DB::selectOne('SELECT * FROM ndi.item_facts WHERE id = ? FOR UPDATE', [$factId]);
            if (!$fact || !($fact->access_level === 'public' || $access->can('view', $fact->gn_code, $fact->ceycode, $fact->access_level))) throw new HttpException(404, 'Fact not found.');
            if (!$fact->is_current) throw new HttpException(409, 'A newer version of this fact exists; review that one.');

            $grant = $access->grantFor('verify', $fact->gn_code, $fact->ceycode, $fact->access_level);
            if (!$grant || !$access->sub) throw new HttpException(403, 'You are not allowed to verify data for this GN division or subject.');
            if (!in_array($to, Verification::settableBy($grant), true)) throw new HttpException(403, "Your organisation cannot set the status '$to'.");
            if (!Verification::transitionAllowed($fact->status, $to)) $this->invalid('status', "A fact that is '$fact->status' cannot become '$to'.");

            $comment = trim((string) $comment);
            if ($fact->collected_by_sub === $access->sub && !$access->steward) throw new HttpException(403, 'You cannot verify data you recorded.');
            if (($to === 'rejected' || $fact->collected_by_sub === $access->sub) && $comment === '') $this->invalid('comment', 'Give a reason.');
            $evidence = (int) DB::scalar('SELECT count(*) FROM ndi.evidence_links WHERE item_fact_id = ?', [$fact->id]);
            if ($to !== 'rejected' && !ItemProfile::checkable($fact, $evidence)) $this->invalid('status', 'Name a data source or attach an evidence file before verifying this value.');

            DB::update('UPDATE ndi.item_facts SET status = ?, updated_at = now() WHERE id = ?', [$to, $fact->id]);
            DB::table('ndi.verification_log')->insert(['item_fact_id' => $fact->id, 'from_status' => $fact->status, 'to_status' => $to,
                'actor_sub' => $access->sub, 'actor_name' => $access->name, 'organization_id' => $grant->organization_id, 'comment' => $comment ?: null]);
            Audit::log($access, 'item_facts', $fact->id, 'status', ['status' => $fact->status], ['status' => $to], $comment ?: null);
            return DB::selectOne('SELECT * FROM ndi.item_facts WHERE id = ?', [$fact->id]);
        });
    }

    /** Exactly one of: text, number, point, or the reason there is none. Returns all four value columns. */
    private function typedValue(array $field, array $data): array
    {
        $none = ['value_text' => null, 'value_numeric' => null, 'latitude' => null, 'longitude' => null, 'missing_reason' => null];
        $missing = $data['missing_reason'] ?? null;
        $value = $data['value'] ?? null;
        $hasValue = $field['type'] === 'point'
            ? (($data['latitude'] ?? '') !== '' || ($data['longitude'] ?? '') !== '')
            : $value !== null && trim((string) $value) !== '';
        if ($hasValue === ($missing !== null)) $this->invalid('value', 'Enter a value, or choose why there is none (not applicable, no data, not collected).');
        if ($missing !== null) {
            if (!in_array($missing, ItemProfile::MISSING, true)) $this->invalid('missing_reason', 'Choose not applicable, no data or not collected.');
            return ['missing_reason' => $missing] + $none;
        }

        switch ($field['type']) {
            case 'number':
                if (!is_numeric($value) || (float) $value < 0) $this->invalid('value', 'Enter a number of zero or more.');
                return ['value_numeric' => (string) $value] + $none;
            case 'point':
                $lat = $data['latitude'] ?? null;
                $lng = $data['longitude'] ?? null;
                if (!is_numeric($lat) || !is_numeric($lng)) $this->invalid('latitude', 'Enter both latitude and longitude in decimal degrees.');
                if ($lat < 5.8 || $lat > 10.0 || $lng < 79.4 || $lng > 82.0) $this->invalid('latitude', 'This point is outside Sri Lanka (latitude 5.8–10.0, longitude 79.4–82.0).');
                return ['latitude' => round((float) $lat, 6), 'longitude' => round((float) $lng, 6)] + $none;
            default:
                $text = trim((string) $value);
                if (mb_strlen($text) > 1000) $this->invalid('value', 'Keep the answer to 1,000 characters.');
                return ['value_text' => $text] + $none;
        }
    }

    private function same(object $previous, array $values): bool
    {
        foreach (['value_text', 'missing_reason', 'source_id', 'source_note'] as $k) if ((string) $previous->$k !== (string) $values[$k]) return false;
        foreach (['value_numeric', 'latitude', 'longitude'] as $k) if (($previous->$k === null) !== ($values[$k] === null) || ($values[$k] !== null && (float) $previous->$k !== (float) $values[$k])) return false;
        return true;
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
