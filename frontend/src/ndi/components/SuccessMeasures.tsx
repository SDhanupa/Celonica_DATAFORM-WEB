import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, LinearProgress, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { useMe } from '../NdiApp';
import { Empty, ErrorNote, Loading, Section, StatusChip, day, fmt, human, money, num, pct, useName, when } from '../ui';
import { t, today } from '../i18n';
import { DateField, FormDialog } from './FormDialog';

interface Measure {
  measure: string; group: string; unit: string | null; direction: string; value: number | null; baseline_value: number | null; baseline_on: string | null; target_value: number | null; target_on: string | null;
  decision: string | null; updated_by_name: string | null; progress_pct: number | null; expected_pct: number | null; status: string | null;
}
const right = { fontVariantNumeric: 'tabular-nums' as const, whiteSpace: 'nowrap' as const };

/** Two columns of label and figure. */
export const Pairs: React.FC<{ rows: [string, React.ReactNode, boolean?][] }> = ({ rows }) => (
  <>{rows.map(([k, v, warn]) => (
    <Stack key={k} direction="row" spacing={2} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}>
      <Typography variant="body2" sx={{ flex: 1 }}>{k}</Typography>
      <Typography variant="body2" component="div" sx={{ fontVariantNumeric: 'tabular-nums', fontWeight: 500, textAlign: 'right', color: warn ? 'warning.dark' : v === null || v === undefined ? 'text.secondary' : 'text.primary' }}>{v ?? t('Not measured')}</Typography>
    </Stack>
  ))}</>
);

/** Success measures (Proposal §20) for the country or the pilot areas (§21): now, baseline, approved target, and the way covered so far. */
const SuccessMeasures: React.FC = () => {
  const me = useMe();
  const name = useName();
  const act = useAction();
  const [scope, setScope] = useState<'national' | 'pilot'>('national');
  const r = useNdiQuery<any>(`/reports/kpis?scope=${scope}`);
  const [form, setForm] = useState<{ m: Measure; baseline_value: string; baseline_on: string; target_value: string; target_on: string; decision: string } | null>(null);
  const toggle = (
    <ToggleButtonGroup size="small" exclusive value={scope} onChange={(_, v) => v && setScope(v)} aria-label={t('Area')} sx={{ mb: 2 }}>
      <ToggleButton value="national">{t('Whole country')}</ToggleButton><ToggleButton value="pilot">{t('Pilot areas')}</ToggleButton>
    </ToggleButtonGroup>
  );
  if (!r.data || r.data.scope !== scope) return <Box>{toggle}{r.error ? <ErrorNote error={r.error} /> : <Loading />}</Box>;
  const d = r.data;
  if (scope === 'pilot' && !d.pilot_areas.length) {
    return <Box>{toggle}<Empty>{t('No pilot area has been chosen yet.')} {me?.steward && <Button component={RouterLink} to="/ndi/admin?tab=pilot" size="small">{t('Choose the pilot areas')}</Button>}</Empty></Box>;
  }
  const measures: Measure[] = d.measures;
  const missing = measures.filter(m => m.baseline_value === null && m.value !== null).length;
  const open = (m: Measure) => { act.clear(); setForm({ m, baseline_value: String(m.baseline_value ?? m.value ?? ''), baseline_on: m.baseline_on ?? today(), target_value: m.target_value === null ? '' : String(m.target_value), target_on: m.target_on ?? '', decision: m.decision ?? '' }); };
  const save = async () => {
    const { m, target_value, target_on, decision, ...base } = form!;
    const target = target_value === '' ? { target_value: null, target_on: null, decision: decision || null } : { target_value, target_on: target_on || null, decision };
    if (await act.run(`/admin/measures/${scope}/${m.measure}`, 'PUT', { ...base, ...target })) { setForm(null); r.reload(); }
  };
  const of = (a: unknown, b: unknown) => t('{0} of {1}', [num(a as number), num(b as number)]);
  const share = (v: number | null | undefined) => (v === null || v === undefined ? null : pct(v));
  const jobs: Record<string, string> = { backup: t('Last good backup'), restore_test: t('Last restore test passed'), reference_sync: t('Last check of the Administration master'), quality_scan: t('Last quality scan'), insights: t('Last search for trends') };
  const groups: [string, [string, React.ReactNode, boolean?][]][] = [
    [t('Coverage'), [
      [t('GN divisions with data, {0}', [d.period ?? '—']), d.coverage.gn_with_data_pct === null ? null : `${pct(d.coverage.gn_with_data_pct)} (${of(d.coverage.gn_with_data, d.coverage.gn_total)})`],
      [t('GN divisions with a village profile'), num(d.coverage.gn_with_profile)],
      ...(scope === 'national' ? [[t('Administration components present'), of(d.coverage.components_present, d.coverage.components_expected), d.coverage.components_present < d.coverage.components_expected] as [string, React.ReactNode, boolean]] : []),
    ]],
    [t('Data quality'), [
      [t('Verified records'), share(d.data_quality.verified_pct)], [t('Records with a named source'), share(d.data_quality.source_completeness_pct)],
      [t('Flags to check'), num(d.data_quality.open_flags), d.data_quality.open_flags > 0], [t('Confirmed errors'), `${num(d.data_quality.confirmed_errors)} (${pct(d.data_quality.error_rate_pct)})`],
    ]],
    [t('Integration'), [
      [t('Plans linked to a CDC'), of(d.integration.plans_with_cdc, d.integration.plans)], [t('Projects linked to an SDG target'), num(d.integration.projects_with_sdg)], [t('Active CDCs'), num(d.integration.cdcs_active)],
    ]],
    [t('Planning'), [[t('Projects that come from a village plan'), of(d.planning.projects_in_vdp, d.planning.projects)]]],
    [t('Implementation'), [
      [t('Activities finished on time'), share(d.implementation.activities_on_time_pct)], [t('Activities finished'), num(d.implementation.activities_completed)], [t('Activities overdue'), num(d.implementation.activities_overdue), d.implementation.activities_overdue > 0],
    ]],
    [t('Money'), [
      [t('Approved budgets'), money(d.financial.budget_approved)], [t('Spent'), `${money(d.financial.expenditure)}${d.financial.spent_pct === null ? '' : ` (${pct(d.financial.spent_pct)})`}`],
      [t('Funding secured'), money(d.financial.funding_secured)], [t('Funding gap'), money(d.financial.funding_gap), Number(d.financial.funding_gap) > 0],
    ]],
    [t('SDG results'), [[t('Indicators followed towards a target'), num(d.sdg_results.monitored)], ...Object.entries(d.sdg_results).filter(([k]) => !['monitored', 'on_track_pct'].includes(k)).map(([k, v]) => [human(k), num(v as number)] as [string, React.ReactNode])]],
    ...(scope === 'national' ? [[t('System, last {0} days', [d.system.days]), [
      [t('Average response'), d.system.avg_ms === null ? null : t('{0} ms', [num(d.system.avg_ms)])],
      [t('95 of 100 requests answered within'), d.system.p95_ms ? t('{0} ms', [num(d.system.p95_ms)]) : d.system.p95_over_5s ? t('more than 5 seconds') : null, d.system.p95_over_5s],
      [t('Requests that failed'), share(d.system.error_pct)], [t('Availability'), share(d.system.availability_pct)],
      ...d.system.jobs.map((j: any) => [jobs[j.job], j.last_ok ? when(j.last_ok) : t('Never'), j.overdue] as [string, React.ReactNode, boolean]),
      [t('Last calculation of results'), when(d.system.last_aggregation)],
    ]] as [string, [string, React.ReactNode, boolean?][]]] : []),
  ];
  const f = act.fields;
  return (
    <Box>
      {toggle}
      {scope === 'pilot' && <Typography variant="body2" sx={{ mb: 2 }}>{t('Pilot areas')}: {d.pilot_areas.map((a: any) => `${name(a)} (${t('{0} GN divisions', [num(a.gn_count)])})`).join(', ')}</Typography>}
      <Section title={t('Progress towards the targets')} action={me?.steward && missing > 0 && <Button variant="outlined" disabled={act.busy} onClick={async () => { if (await act.run('/admin/measures/baselines', 'POST', { scope })) r.reload(); }}>{t('Record today as the baseline ({0})', [missing])}</Button>}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('The baseline is where a measure stood when the work began. Progress is the part of the way from the baseline to the target, compared with the time that has passed.')}</Typography>
        {!form && act.error && <Alert severity="error" sx={{ mb: 1 }}>{act.error}</Alert>}
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Measure')}</TableCell><TableCell align="right">{t('Now')}</TableCell><TableCell align="right">{t('Baseline')}</TableCell><TableCell align="right">{t('Target')}</TableCell><TableCell sx={{ width: '22%', minWidth: 150 }}>{t('Progress')}</TableCell>{me?.steward && <TableCell />}</TableRow></TableHead>
          <TableBody>{measures.map(m => (
            <TableRow key={m.measure} hover>
              <TableCell>{human(m.measure, 'measure')}</TableCell>
              <TableCell align="right" sx={{ ...right, fontWeight: 600 }}>{m.value === null ? <Typography variant="body2" color="text.secondary" component="span">{t('Not measured')}</Typography> : fmt(m.value, m.unit)}</TableCell>
              <TableCell align="right" sx={right}>{fmt(m.baseline_value, m.unit)}{m.baseline_on && <Typography variant="caption" color="text.secondary" component="div">{day(m.baseline_on)}</Typography>}</TableCell>
              <TableCell align="right" sx={right}>{m.target_value === null ? <Typography variant="body2" color="text.secondary" component="span">{t('Not set')}</Typography> : fmt(m.target_value, m.unit)}{m.target_on && <Typography variant="caption" color="text.secondary" component="div">{day(m.target_on)}</Typography>}</TableCell>
              <TableCell>{m.status && (
                <>
                  <Stack direction="row" spacing={1} alignItems="center"><StatusChip status={m.status} />{m.progress_pct !== null && <Typography variant="body2" sx={right}>{pct(m.progress_pct)}</Typography>}</Stack>
                  {m.progress_pct !== null && <LinearProgress variant="determinate" value={Math.max(0, m.progress_pct)} aria-label={human(m.measure, 'measure')} sx={{ mt: 0.75, height: 6 }} />}
                  {m.expected_pct !== null && <Typography variant="caption" color="text.secondary">{t('{0} of the time has passed', [pct(m.expected_pct)])}</Typography>}
                </>
              )}</TableCell>
              {me?.steward && <TableCell align="right"><Button size="small" onClick={() => open(m)}>{m.target_value === null ? t('Set a target') : t('Change')}</Button></TableCell>}
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      </Section>
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr', xl: '1fr 1fr 1fr' }, gap: 2 }}>
        {groups.map(([title, rows]) => <Paper key={title} variant="outlined" sx={{ p: 2 }}><Typography variant="h5" component="h2" sx={{ mb: 0.5 }}>{title}</Typography><Pairs rows={rows} /></Paper>)}
      </Box>
      {form && (
        <FormDialog title={human(form.m.measure, 'measure')} error={act.error} busy={act.busy} ready={form.baseline_value !== '' && !!form.baseline_on && (form.target_value === '' || (!!form.target_on && form.decision.trim().length >= 5))} onClose={() => { act.clear(); setForm(null); }} onSave={save}>
          <Typography variant="body2" color="text.secondary">{t('Now: {0}. {1}', [fmt(form.m.value, form.m.unit), form.m.direction === 'lower_better' ? t('A lower value is better.') : t('A higher value is better.')])}</Typography>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <TextField fullWidth size="small" type="number" label={t('Baseline')} inputProps={{ min: 0, step: 'any' }} value={form.baseline_value} error={!!f.baseline_value} helperText={f.baseline_value} onChange={e => setForm({ ...form, baseline_value: e.target.value })} />
            <DateField label={t('Measured on')} max={today()} value={form.baseline_on} error={f.baseline_on} onChange={v => setForm({ ...form, baseline_on: v })} />
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <TextField fullWidth size="small" type="number" label={t('Target')} inputProps={{ min: 0, step: 'any' }} value={form.target_value} error={!!f.target_value} helperText={f.target_value ?? t('Empty: no target yet')} onChange={e => setForm({ ...form, target_value: e.target.value })} />
            <DateField label={t('To be reached by')} min={form.baseline_on} value={form.target_on} error={f.target_on} onChange={v => setForm({ ...form, target_on: v })} />
          </Stack>
          <TextField size="small" multiline minRows={2} label={t('Who decided this target, and where')} helperText={f.decision ?? t('For example the meeting and its date. Needed with a target.')} error={!!f.decision} value={form.decision} onChange={e => setForm({ ...form, decision: e.target.value })} />
        </FormDialog>
      )}
    </Box>
  );
};
export default SuccessMeasures;
