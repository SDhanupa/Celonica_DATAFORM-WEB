<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Submitting and verifying GN-level observations.
 *
 * A new value for the same indicator + GN + period never overwrites: the old row stays as history
 * (is_current = false) and the new row points to it, starting again at 'unverified'. Every change is
 * audited, every status change goes to the append-only verification log, and the affected aggregates
 * are recalculated in the same request.
 */
class Observations
{
    public function __construct(private Aggregator $aggregator) {}

    /**
     * @param array{indicator_id:int, gn_code:string, period:string, value?:mixed, missing_reason?:?string, source:string, source_id?:?int, method?:string, collected_on?:?string, notes?:?string, draft?:bool,
     *              respondent_role?:?string, lower_bound?:mixed, upper_bound?:mixed, covers?:?list<string>} $data
     *
     * A draft answer belongs to a questionnaire that is not yet submitted: it is saved in place, never
     * aggregated and never verified. Drafts are only possible while nothing is published for that
     * indicator, GN and period, so saving a draft can never hide a published value.
     */
    public function submit(NdiAccess $access, array $data, bool $recalculate = true): object
    {
        $draft = (bool) ($data['draft'] ?? false);
        $indicator = DB::selectOne('SELECT * FROM ndi.indicators WHERE id = ? AND active', [$data['indicator_id']]);
        if (!$indicator) $this->invalid('indicator_id', 'This indicator does not exist or is inactive.');
        if ($indicator->aggregation === 'ratio') $this->invalid('indicator_id', 'This indicator is calculated from its numerator and denominator; enter those instead.');
        if (!$access->gn($data['gn_code'])) $this->invalid('gn_code', 'Unknown GN division code.');

        $grant = $access->grantFor('submit', $data['gn_code'], (int) $indicator->id, $indicator->access_level);
        if (!$grant) throw new HttpException(403, 'You are not allowed to submit this indicator for this GN division.');
        if (!$access->sub) throw new HttpException(403, 'Sign in to submit data.');

        [$numeric, $text] = $this->typedValue($indicator, $data);
        [$lower, $upper] = $this->bounds($numeric, $indicator, $data);

        if ($problem = DataSources::problem($data['source_id'] ?? null)) $this->invalid('source_id', $problem);

        $row = DB::transaction(function () use ($access, $data, $indicator, $grant, $numeric, $text, $lower, $upper, $draft) {
            $previous = DB::selectOne('SELECT * FROM ndi.observations WHERE indicator_id = ? AND gn_code = ? AND period = ? AND is_current FOR UPDATE',
                [$indicator->id, $data['gn_code'], $data['period']]);

            $values = [
                'value_numeric' => $numeric, 'value_text' => $text, 'missing_reason' => $data['missing_reason'] ?? null,
                'source' => trim($data['source']), 'source_id' => $data['source_id'] ?? null, 'method' => $data['method'] ?? 'survey',
                'collected_on' => $data['collected_on'] ?? null, 'notes' => $data['notes'] ?? null,
                'respondent_role' => $data['respondent_role'] ?? null, 'lower_bound' => $lower, 'upper_bound' => $upper,
            ];
            if ($draft && $previous && $previous->status !== 'draft') $this->invalid('value', 'This answer is already published. Saving it creates a new version for verification; it cannot go back to draft.');
            if ($previous && $previous->status === 'draft') {
                // Unpublished work is edited in place: only the person or organisation that started it may.
                if ($previous->collected_by_sub !== $access->sub && !$access->steward && $previous->organization_id !== $grant->organization_id) throw new HttpException(403, 'Another organisation is drafting this answer.');
                DB::table('ndi.observations')->where('id', $previous->id)->update($values + ['status' => $draft ? 'draft' : 'unverified', 'updated_at' => now()]);
                if (!$draft) DB::table('ndi.verification_log')->insert(['observation_id' => $previous->id, 'from_status' => 'draft', 'to_status' => 'unverified',
                    'actor_sub' => $access->sub, 'actor_name' => $access->name, 'organization_id' => $grant->organization_id, 'comment' => 'Submitted']);
                CoverageAreas::sync($access, 'observation_id', (int) $previous->id, $data['covers'] ?? null, $data['gn_code']);
                $row = DB::selectOne('SELECT * FROM ndi.observations WHERE id = ?', [$previous->id]);
                Audit::log($access, 'observations', $previous->id, $draft ? 'draft' : 'submit', (array) $previous, (array) $row);
                return $row;
            }
            if ($previous) DB::update('UPDATE ndi.observations SET is_current = false, updated_at = now() WHERE id = ?', [$previous->id]);

            $id = DB::table('ndi.observations')->insertGetId($values + [
                'status' => $draft ? 'draft' : 'unverified',
                'indicator_id' => $indicator->id,
                'gn_code' => $data['gn_code'],
                'period' => $data['period'],
                'unit' => $indicator->unit,
                'access_level' => $indicator->access_level,
                'organization_id' => $grant->organization_id,
                'collected_by_sub' => $access->sub,
                'collected_by_name' => $access->name,
                'supersedes_id' => $previous?->id,
            ]);
            // A new version covers the same areas as the one it replaces, unless it says otherwise.
            $covers = $data['covers'] ?? ($previous ? DB::table('ndi.coverage_areas')->where('observation_id', $previous->id)->pluck('gn_code')->all() : null);
            CoverageAreas::sync($access, 'observation_id', (int) $id, $covers, $data['gn_code']);
            if (!$draft) DB::table('ndi.verification_log')->insert(['observation_id' => $id, 'from_status' => null, 'to_status' => 'unverified',
                'actor_sub' => $access->sub, 'actor_name' => $access->name, 'organization_id' => $grant->organization_id,
                'comment' => $previous ? 'New version of observation #' . $previous->id : 'Submitted']);
            $row = DB::selectOne('SELECT * FROM ndi.observations WHERE id = ?', [$id]);
            Audit::log($access, 'observations', $id, $draft ? 'draft' : ($previous ? 'revise' : 'create'), $previous ? (array) $previous : null, (array) $row);
            return $row;
        });

        if (!$draft && $recalculate) $this->aggregator->run((int) $indicator->id, $data['period']);
        return $row;
    }

    public function verify(NdiAccess $access, int $observationId, string $to, ?string $comment): object
    {
        $row = DB::transaction(function () use ($access, $observationId, $to, $comment) {
            $obs = DB::selectOne('SELECT o.*, i.ceycode, i.evidence_required FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id WHERE o.id = ? FOR UPDATE OF o', [$observationId]);
            if (!$obs) throw new HttpException(404, 'Observation not found.');
            if (!$obs->is_current) throw new HttpException(409, 'A newer version of this observation exists; review that one.');
            if ($obs->status === 'draft') throw new HttpException(409, 'This answer is still a draft; it can be verified after the questionnaire is submitted.');

            $grant = $access->grantFor('verify', $obs->gn_code, (int) $obs->indicator_id, $obs->access_level);
            if (!$grant) throw new HttpException(403, 'You are not allowed to verify data for this GN division or subject.');
            if (!in_array($to, Verification::settableBy($grant), true)) throw new HttpException(403, "Your organisation cannot set the status '$to'.");
            if (!Verification::transitionAllowed($obs->status, $to)) $this->invalid('status', "A record that is '$obs->status' cannot become '$to'.");

            $comment = trim((string) $comment);
            // Separation of duties: nobody verifies their own data; a steward may, but must say why.
            if ($obs->collected_by_sub === $access->sub && !$access->steward) throw new HttpException(403, 'You cannot verify data you submitted.');
            if (($to === 'rejected' || $obs->collected_by_sub === $access->sub) && $comment === '') $this->invalid('comment', 'Give a reason.');
            if ($obs->evidence_required && in_array($to, ['officially_verified', 'expert_verified'], true) && $obs->missing_reason === null
                && !DB::table('ndi.evidence_links')->where('observation_id', $obs->id)->where('relation_type', 'supports')->exists()) {
                $this->invalid('status', 'This indicator needs a supporting evidence file before official or expert verification.');
            }

            DB::update('UPDATE ndi.observations SET status = ?, updated_at = now() WHERE id = ?', [$to, $obs->id]);
            DB::table('ndi.verification_log')->insert(['observation_id' => $obs->id, 'from_status' => $obs->status, 'to_status' => $to,
                'actor_sub' => $access->sub ?? 'unknown', 'actor_name' => $access->name, 'organization_id' => $grant->organization_id, 'comment' => $comment ?: null]);
            Audit::log($access, 'observations', $obs->id, 'status', ['status' => $obs->status], ['status' => $to], $comment ?: null);
            return DB::selectOne('SELECT * FROM ndi.observations WHERE id = ?', [$obs->id]);
        });

        $this->aggregator->run((int) $row->indicator_id, $row->period);
        return $row;
    }

    /** Value columns for the indicator's type; a missing value needs a reason and is never stored as 0. */
    private function typedValue(object $indicator, array $data): array
    {
        $value = $data['value'] ?? null;
        $missing = $data['missing_reason'] ?? null;
        if ($value === '' ) $value = null;
        if (($value === null) === ($missing === null)) $this->invalid('value', 'Enter a value, or choose why there is none (not applicable, no data, not collected).');
        if ($value === null) return [null, null];

        switch ($indicator->value_type) {
            case 'number':
            case 'percent':
                if (!is_numeric($value)) $this->invalid('value', 'Enter a number.');
                $number = (float) $value;
                if ($indicator->value_type === 'percent' && ($number < 0 || $number > 100)) $this->invalid('value', 'A percentage must be between 0 and 100.');
                if (in_array($indicator->aggregation, ['sum', 'count_true'], true) && $number < 0) $this->invalid('value', 'This count or quantity cannot be negative.');
                if ($indicator->min_value !== null && $number < (float) $indicator->min_value) $this->invalid('value', 'The lowest allowed value is ' . (float) $indicator->min_value . '.');
                if ($indicator->max_value !== null && $number > (float) $indicator->max_value) $this->invalid('value', 'The highest allowed value is ' . (float) $indicator->max_value . '.');
                return [(string) $value, null];
            case 'boolean':
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) $this->invalid('value', 'Answer yes or no.');
                return [$bool ? '1' : '0', null];
            default:
                $text = trim((string) $value);
                if ($text === '' || mb_strlen($text) > 500) $this->invalid('value', 'Enter a value of up to 500 characters.');
                $options = $indicator->value_type === 'category' ? array_column(json_decode($indicator->options ?? '[]', true), 'value') : [];
                if ($options && !in_array($text, $options, true)) $this->invalid('value', 'Choose one of the listed answers.');
                return [null, $text];
        }
    }

    /** For an estimate: the lowest and highest likely value, both or neither, around the value itself. */
    private function bounds(?string $numeric, object $indicator, array $data): array
    {
        $bounds = array_map(fn ($k) => ($data[$k] ?? '') === '' ? null : $data[$k], ['lower_bound', 'upper_bound']);
        if ($bounds === [null, null]) return $bounds;
        if ($numeric === null || $indicator->value_type === 'boolean' || in_array(null, $bounds, true) || !is_numeric($bounds[0]) || !is_numeric($bounds[1])) $this->invalid('lower_bound', 'Give both a lowest and a highest likely value, for a number.');
        if ((float) $bounds[0] > (float) $numeric || (float) $bounds[1] < (float) $numeric) $this->invalid('lower_bound', 'The value must lie between its lowest and highest likely value.');
        return array_map('strval', $bounds);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
