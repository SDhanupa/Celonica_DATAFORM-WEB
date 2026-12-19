import React, { useState } from 'react';
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, LinearProgress, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { Indicator, LEVEL_LABEL, qs, useAction, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, StatusChip, num, pct, useName } from '../ui';
import { label, t } from '../i18n';
import { useScope } from '../Scope';
import { FormDialog } from './FormDialog';
import { IndicatorPick, Pick, frameworkOptions } from './Pick';
import TrendChart from './TrendChart';

const number = (v: any) => (v === '' || v === null || v === undefined ? null : Number(v));
const MONITOR = ['id', 'sdg_indicator_id', 'indicator_id', 'baseline_value', 'baseline_year', 'baseline_source', 'target_value', 'target_year', 'current_value', 'current_period', 'current_source', 'responsible_organization_id', 'responsible_agency', 'limitations'];
const META = ['id', 'target_id', 'code', 'description_en', 'unit', 'custodian', 'direction', 'calculation_method', 'disaggregation', 'tier'];
const strings = (row: any, keys: string[]): Record<string, any> => Object.fromEntries(keys.map(k => [k, row[k] === null || row[k] === undefined ? '' : String(row[k])]));
const areaOf = (r: any, name: (x: any) => string) => (r.geo_level === 'national' ? label('LK') === 'LK' ? t('Whole country') : label('LK') : name({ name_en: r.area_name, name_si: r.area_name_si, name_ta: r.area_name_ta }) || r.geo_code);

/** The figures recorded for one target, period by period, and a place to add the next one (Proposal §10). */
const Series: React.FC<{ row: any; onClose: () => void; onSaved: () => void }> = ({ row, onClose, onSaved }) => {
  const name = useName();
  const act = useAction();
  const [form, setForm] = useState({ period: '', value: '', source: '' });
  const f = act.fields;
  const points: { period: string; value: number; source: string }[] = [{ period: String(row.baseline_year), value: Number(row.baseline_value), source: t('{0} (baseline)', [row.baseline_source]) }, ...row.observations.filter((o: any) => o.period !== String(row.baseline_year))];
  const years = [...points.map(p => p.period), String(row.target_year)];
  const add = async () => { if (await act.run(`/sdg/monitoring/${row.id}/observations`, 'POST', { period: form.period, value: number(form.value), source: form.source })) { setForm({ period: '', value: '', source: '' }); onSaved(); } };
  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="md">
      <DialogTitle>{row.sdg_indicator_code} · {areaOf(row, name)}</DialogTitle>
      <DialogContent>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{row.sdg_indicator_description}</Typography>
        <TrendChart title={t('Figures against the target')} periods={years} unit={row.unit} series={[
          { id: 'recorded', name: t('Recorded'), values: years.map(y => points.find(p => p.period === y)?.value ?? null) },
          { id: 'target', name: t('Target'), values: years.map(() => Number(row.target_value)) }]} />
        <Table size="small" sx={{ mt: 2 }}>
          <TableHead><TableRow><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Value')}</TableCell><TableCell>{t('Source')}</TableCell></TableRow></TableHead>
          <TableBody>{points.map(p => <TableRow key={p.period}><TableCell>{p.period}</TableCell><TableCell align="right">{num(p.value)} {row.unit ?? ''}</TableCell><TableCell>{p.source}</TableCell></TableRow>)}</TableBody>
        </Table>
        {row.indicator_id && <Alert severity="info" sx={{ mt: 2 }}>{t('The current value comes from a linked NDI indicator whenever that has data.')}</Alert>}
        {row.can_edit && (
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mt: 2.5 }}>
            <TextField size="small" label={t('Period')} placeholder="2026" value={form.period} error={!!f.period} helperText={f.period} onChange={e => setForm({ ...form, period: e.target.value.trim() })} sx={{ width: { sm: 130 } }} />
            <TextField size="small" type="number" label={t('Value')} value={form.value} error={!!f.value} helperText={f.value} onChange={e => setForm({ ...form, value: e.target.value })} sx={{ width: { sm: 150 } }} />
            <TextField size="small" fullWidth label={t('Source')} value={form.source} error={!!f.source} helperText={f.source} onChange={e => setForm({ ...form, source: e.target.value })} />
            <Button variant="contained" disabled={act.busy || !form.period || form.value === '' || !form.source.trim()} onClick={add}>{t('Record')}</Button>
          </Stack>
        )}
        {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
      </DialogContent>
      <DialogActions><Button onClick={onClose}>{t('Close')}</Button></DialogActions>
    </Dialog>
  );
};

/** SDG outcomes (Proposal §6.4): from baseline to target per area, compared with the time that has passed. Project progress is separate. */
const SdgMonitoring: React.FC<{ goals: any[] }> = ({ goals }) => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const [view, setView] = useState('progress');
  const [goal, setGoal] = useState('');
  const rows = useNdiQuery<any[]>(`/sdg/monitoring${qs({ goal, ...scope.params })}`);
  const sdg = useNdiQuery<any[]>(`/sdg/indicators${qs({ goal })}`);
  const indicators = useNdiQuery<Indicator[]>('/indicators');
  const manage = can(me, 'manage');
  const orgs = useNdiQuery<any>(manage ? '/organizations' : null);
  const act = useAction();
  const [form, setForm] = useState<any>(null);
  const [meta, setMeta] = useState<any>(null);
  const [series, setSeries] = useState<number | null>(null);
  const targets = useNdiQuery<any[]>(meta?.goal ? `/frameworks/sdg/${meta.goal}/targets` : null);
  const f = act.fields;
  const goalOptions = frameworkOptions(goals, 'sdg');
  const opened = rows.data?.find(r => r.id === series);

  const save = async () => {
    const { id, area, ...b } = form as { id: string; area: GeoOption | null } & Record<string, any>;
    const body = { geo_level: area?.level ?? 'national', geo_code: area?.code ?? 'LK', baseline_source: b.baseline_source, current_period: b.current_period || null, current_source: b.current_source || null, responsible_agency: b.responsible_agency || null, limitations: b.limitations || null,
      ...Object.fromEntries(['sdg_indicator_id', 'indicator_id', 'baseline_value', 'baseline_year', 'target_value', 'target_year', 'current_value', 'responsible_organization_id'].map(k => [k, number(b[k])])) };
    if (await act.run(id ? `/sdg/monitoring/${id}` : '/sdg/monitoring', id ? 'PUT' : 'POST', body)) { setForm(null); rows.reload(); }
  };
  const saveMeta = async () => {
    const { id, goal: _, ...b } = meta;
    if (await act.run(id ? `/sdg/indicators/${id}` : '/sdg/indicators', id ? 'PUT' : 'POST', { ...Object.fromEntries(Object.entries(b).map(([k, v]) => [k, v || null])), target_id: Number(b.target_id) })) { setMeta(null); sdg.reload(); }
  };
  const text = (state: any, set: (v: any) => void, k: string, title: string, more: object = {}) => <TextField fullWidth size="small" label={title} value={state[k]} error={!!f[k]} helperText={f[k]} onChange={e => set({ ...state, [k]: e.target.value })} {...more} />;

  return (
    <Box>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
        <Tabs value={view} onChange={(_, v) => setView(v)}><Tab value="progress" label={t('Progress')} /><Tab value="indicators" label={t('Official indicators')} /></Tabs>
        <Box sx={{ minWidth: 260 }}><Pick label={t('Goal')} value={goal} options={goalOptions} empty={t('All goals')} onChange={setGoal} /></Box>
        <Box sx={{ flex: 1 }} />
        {view === 'progress' && manage && <Button variant="contained" onClick={() => { act.clear(); setForm({ ...strings({ target_year: 2030 }, MONITOR), area: scope.level === 'national' || !scope.unit ? null : { level: scope.level, code: scope.code, name_en: scope.unit.name_en } }); }}>{t('Follow an indicator')}</Button>}
        {view === 'indicators' && me?.steward && <Button variant="contained" onClick={() => { act.clear(); setMeta({ ...strings({ direction: 'higher_better' }, META), goal }); }}>{t('Add an official indicator')}</Button>}
      </Stack>

      {view === 'progress' && <>
        <ErrorNote error={rows.error} />
        {rows.loading && !rows.data && <Loading />}
        {rows.data && !rows.data.length && <Empty>{t('No SDG indicator is followed for this choice yet.')}</Empty>}
        {!!rows.data?.length && (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Area')}</TableCell><TableCell align="right">{t('Baseline')}</TableCell><TableCell align="right">{t('Target')}</TableCell><TableCell align="right">{t('Now')}</TableCell><TableCell sx={{ width: 190 }}>{t('Progress')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell /></TableRow></TableHead>
            <TableBody>{rows.data.map(r => (
              <TableRow key={r.id} hover>
                <TableCell sx={{ minWidth: 220 }}><Typography variant="body2" sx={{ fontWeight: 600 }}>{r.sdg_indicator_code}</Typography><Typography variant="caption" color="text.secondary">{r.sdg_indicator_description}</Typography></TableCell>
                <TableCell>{areaOf(r, name)}<Typography variant="caption" color="text.secondary" component="div">{LEVEL_LABEL[r.geo_level as keyof typeof LEVEL_LABEL]}</Typography></TableCell>
                <TableCell align="right">{num(r.baseline_value)}<Typography variant="caption" color="text.secondary" component="div">{r.baseline_year}</Typography></TableCell>
                <TableCell align="right">{num(r.target_value)}<Typography variant="caption" color="text.secondary" component="div">{r.target_year}</Typography></TableCell>
                <TableCell align="right">{r.current === null ? <Typography variant="body2" color="text.secondary">{label('no_data')}</Typography> : <>{num(r.current)} {r.unit ?? ''}<Typography variant="caption" color="text.secondary" component="div">{r.current_period}</Typography></>}</TableCell>
                <TableCell>{r.progress_pct === null ? <Typography variant="caption" color="text.secondary">{r.current === null ? t('No figure recorded yet.') : r.note ?? '—'}</Typography> : <>
                  <LinearProgress variant="determinate" value={Math.max(0, Math.min(100, r.progress_pct))} sx={{ height: 6 }} aria-label={t('Progress towards the target')} />
                  <Typography variant="caption">{t('{0} of the way', [pct(r.progress_pct)])}{r.expected_pct !== null && ` · ${t('{0} of the time', [pct(r.expected_pct)])}`}</Typography></>}</TableCell>
                <TableCell><StatusChip status={r.status} /></TableCell>
                <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}><Button size="small" onClick={() => setSeries(r.id)}>{t('Figures')}</Button>
                  {r.can_edit && <Button size="small" onClick={() => { act.clear(); setForm({ ...strings(r, MONITOR), area: r.geo_level === 'national' ? null : { level: r.geo_level, code: r.geo_code, name_en: r.area_name ?? r.geo_code } }); }}>{t('Change')}</Button>}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
        <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1.5 }}>{t('Progress shows how far the value has moved from the baseline to the target, next to the share of the time that has passed. It says nothing about the progress of projects.')}</Typography>
      </>}

      {view === 'indicators' && <>
        <ErrorNote error={sdg.error} />
        {sdg.loading && !sdg.data && <Loading />}
        {!!sdg.data?.length && (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Code')}</TableCell><TableCell>{t('Description')}</TableCell><TableCell>{t('Unit')}</TableCell><TableCell>{t('Direction')}</TableCell><TableCell>{t('Tier')}</TableCell><TableCell>{t('Custodian')}</TableCell>{me?.steward && <TableCell />}</TableRow></TableHead>
            <TableBody>{sdg.data.map(i => (
              <TableRow key={i.id} hover><TableCell>{i.code}</TableCell><TableCell sx={{ minWidth: 260 }}>{i.description_en}{i.disaggregation && <Typography variant="caption" color="text.secondary" component="div">{t('By: {0}', [i.disaggregation])}</Typography>}</TableCell>
                <TableCell>{i.unit ?? '—'}</TableCell><TableCell>{label(i.direction)}</TableCell><TableCell>{i.tier ?? '—'}</TableCell><TableCell>{i.custodian ?? '—'}</TableCell>
                {me?.steward && <TableCell align="right"><Button size="small" onClick={() => { act.clear(); setMeta({ ...strings(i, META), goal: String(i.goal_id) }); }}>{t('Change')}</Button></TableCell>}</TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </>}

      {opened && <Series row={opened} onClose={() => setSeries(null)} onSaved={rows.reload} />}
      {form && (
        <FormDialog wide title={form.id ? t('Change the target') : t('Follow an indicator')} error={act.error} busy={act.busy} ready={!!form.sdg_indicator_id && form.baseline_value !== '' && form.target_value !== ''} onClose={() => setForm(null)} onSave={save}>
          <Grid container spacing={1.5}>
            <Grid item xs={12} md={7}><Pick label={t('Official indicator')} value={form.sdg_indicator_id} options={(sdg.data ?? []).map(i => [String(i.id), `${i.code} ${i.description_en.slice(0, 90)}`] as [string, string])} error={f.sdg_indicator_id} onChange={v => setForm({ ...form, sdg_indicator_id: v })} /></Grid>
            <Grid item xs={12} md={5}><GeoPicker value={form.area} onChange={v => setForm({ ...form, area: v })} label={t('Area (empty: whole country)')} /></Grid>
            <Grid item xs={6} md={3}>{text(form, setForm, 'baseline_value', t('Baseline'), { type: 'number' })}</Grid>
            <Grid item xs={6} md={2}>{text(form, setForm, 'baseline_year', t('Year'), { type: 'number' })}</Grid>
            <Grid item xs={12} md={7}>{text(form, setForm, 'baseline_source', t('Source of the baseline'))}</Grid>
            <Grid item xs={6} md={3}>{text(form, setForm, 'target_value', t('Target'), { type: 'number' })}</Grid>
            <Grid item xs={6} md={2}>{text(form, setForm, 'target_year', t('Target year'), { type: 'number' })}</Grid>
            <Grid item xs={12} md={7}><IndicatorPick list={indicators.data} value={form.indicator_id} label={t('NDI indicator that measures it (optional)')} error={f.indicator_id} onChange={v => setForm({ ...form, indicator_id: v })} /></Grid>
            {!form.id && !form.indicator_id && <>
              <Grid item xs={6} md={3}>{text(form, setForm, 'current_value', t('Latest value'), { type: 'number' })}</Grid>
              <Grid item xs={6} md={2}>{text(form, setForm, 'current_period', t('Period'))}</Grid>
              <Grid item xs={12} md={7}>{text(form, setForm, 'current_source', t('Source of the latest value'))}</Grid>
            </>}
            <Grid item xs={12} md={6}><Pick label={t('Responsible organisation')} value={form.responsible_organization_id} options={(orgs.data?.organizations ?? []).map((o: any) => [String(o.id), o.name] as [string, string])} empty={t('None')} onChange={v => setForm({ ...form, responsible_organization_id: v })} /></Grid>
            <Grid item xs={12} md={6}>{text(form, setForm, 'responsible_agency', t('Agency, when it is not registered'))}</Grid>
            <Grid item xs={12}>{text(form, setForm, 'limitations', t('Limits of the data'), { multiline: true })}</Grid>
          </Grid>
        </FormDialog>
      )}
      {meta && (
        <FormDialog title={meta.id ? meta.code : t('Add an official indicator')} error={act.error} busy={act.busy} ready={!!meta.target_id && !!meta.code && !!meta.description_en.trim()} onClose={() => setMeta(null)} onSave={saveMeta}>
          <Pick label={t('Goal')} value={meta.goal} options={goalOptions} onChange={v => setMeta({ ...meta, goal: v, target_id: '' })} />
          <Pick label={t('Target')} value={targets.data ? meta.target_id : ''} options={(targets.data ?? []).map(x => [String(x.id), `${x.code} ${(x.description_en ?? '').slice(0, 80)}`] as [string, string])} error={f.target_id} onChange={v => setMeta({ ...meta, target_id: v })} />
          {text(meta, setMeta, 'code', t('Code'), { placeholder: '6.1.1' })}
          {text(meta, setMeta, 'description_en', t('Description'), { multiline: true })}
          <Stack direction="row" spacing={1.5}><Pick label={t('Direction')} value={meta.direction} options={['higher_better', 'lower_better', 'maintain']} onChange={v => setMeta({ ...meta, direction: v })} /><Pick label={t('Tier')} value={meta.tier} options={[['I', 'I'], ['II', 'II'], ['III', 'III']]} empty={t('Not stated')} onChange={v => setMeta({ ...meta, tier: v })} /></Stack>
          <Stack direction="row" spacing={1.5}>{text(meta, setMeta, 'unit', t('Unit'))}{text(meta, setMeta, 'custodian', t('Custodian'))}</Stack>
          {text(meta, setMeta, 'calculation_method', t('How it is calculated'), { multiline: true })}
          {text(meta, setMeta, 'disaggregation', t('Broken down by'))}
        </FormDialog>
      )}
    </Box>
  );
};
export default SdgMonitoring;
