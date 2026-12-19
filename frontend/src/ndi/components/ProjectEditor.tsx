import React, { useEffect, useState } from 'react';
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, IconButton, Stack, TextField, Typography } from '@mui/material';
import { DeleteOutline } from '@mui/icons-material';
import { Indicator, Paged, useAction, useNdiQuery } from '../api';
import { ErrorNote, GeoPicker, Loading, num, useName } from '../ui';
import { config, label, t } from '../i18n';
import FactorSearch from './FactorSearch';
import { frameworkOptions, IndicatorPick, Pick } from './Pick';

export const PROJECT_FLOW: Record<string, string[]> = { proposed: ['approved', 'cancelled'], approved: ['active', 'cancelled'], active: ['paused', 'completed', 'cancelled'], paused: ['active', 'cancelled'], completed: [], cancelled: [] };
const TARGETS = ['capital', 'pillar', 'sdg_target'];

interface Loc { gn_code: string; name: string; coverage_share: string }
interface LinkRow { target_type: string; target_id: string; goal: string; relation_type: string }
interface Result { indicator_id: string; period: string; baseline: string; target_value: string; achieved_value: string }
export interface ProjectStart { plan_id?: number; objective_id?: number; gn?: { code: string; name: string } }
const value = (v: unknown) => (v === '' || v === null || v === undefined ? null : Number(v));

const TargetRow: React.FC<{ row: LinkRow; frameworks: any; onChange: (l: LinkRow) => void; onRemove: () => void }> = ({ row, frameworks, onChange, onRemove }) => {
  const name = useName();
  const targets = useNdiQuery<any[]>(row.target_type === 'sdg_target' && row.goal ? `/frameworks/sdg/${row.goal}/targets` : null);
  const options = row.target_type === 'capital' ? frameworkOptions(frameworks?.capitals, 'capital') : row.target_type === 'pillar' ? frameworkOptions(frameworks?.pillars, 'pillar')
    : (targets.data ?? []).map((x: any) => [String(x.id), `${x.code} · ${name({ name_en: x.description_en, name_si: x.description_si, name_ta: x.description_ta })}`] as [string, string]);
  return (
    <Grid container spacing={1} alignItems="center" sx={{ py: 0.5 }}>
      <Grid item xs={6} sm={2.5}><Pick label={t('Framework')} value={row.target_type} options={TARGETS} onChange={v => onChange({ ...row, target_type: v, target_id: '' })} /></Grid>
      {row.target_type === 'sdg_target' && <Grid item xs={6} sm={3}><Pick label={t('SDG goal')} value={row.goal} options={frameworkOptions((frameworks?.sdg_goals ?? []).filter((g: any) => Number(g.target_count)), 'sdg')} onChange={v => onChange({ ...row, goal: v, target_id: '' })} /></Grid>}
      <Grid item xs={12} sm><Pick label={row.target_type === 'sdg_target' ? t('Target') : label(row.target_type)} value={options.some(([k]) => k === row.target_id) ? row.target_id : ''} options={options} onChange={v => onChange({ ...row, target_id: v })} /></Grid>
      <Grid item xs={10} sm={2}><Pick label={t('Contribution')} value={row.relation_type} options={['direct', 'indirect', 'enabling']} onChange={v => onChange({ ...row, relation_type: v })} /></Grid>
      <Grid item xs={2} sm="auto"><IconButton aria-label={t('Remove')} onClick={onRemove}><DeleteOutline /></IconButton></Grid>
    </Grid>
  );
};

/** Creates or changes a project: its plan, factors, places, frameworks, yearly budget and expected results (Proposal §13). */
const ProjectEditor: React.FC<{ id: number | null; start?: ProjectStart; onClose: (saved: boolean) => void }> = ({ id, start, onClose }) => {
  const name = useName();
  const existing = useNdiQuery<any>(id ? `/projects/${id}` : null);
  const frameworks = useNdiQuery<any>('/frameworks').data;
  const indicators = useNdiQuery<Indicator[]>('/indicators').data;
  const orgs = useNdiQuery<{ organizations: { id: number; name: string }[] }>('/organizations').data;
  const act = useAction();
  const [form, setForm] = useState<any>(null);
  const [factors, setFactors] = useState<{ ceycode: string; name: string }[]>([]);
  const [locs, setLocs] = useState<Loc[]>([]);
  const [links, setLinks] = useState<LinkRow[]>([]);
  const [results, setResults] = useState<Result[]>([]);
  const [years, setYears] = useState<{ year: string; amount: string }[]>([]);
  // Plans of the places this project is in: a plan project must include the plan's own division.
  const plans = useNdiQuery<Paged<any>>(locs.length ? `/plans?level=gn&code=${encodeURIComponent(locs[0].gn_code)}` : null);
  const plan = useNdiQuery<any>(form?.plan_id ? `/plans/${form.plan_id}` : null);

  useEffect(() => {
    if (form || (id && !existing.data)) return;
    const d = existing.data; const p = d?.project;
    setForm({ code: p?.code ?? '', title: p?.title ?? '', description: p?.description ?? '', status: p?.status ?? 'proposed', was: p?.status ?? null, start_date: p?.start_date ?? '', end_date: p?.end_date ?? '', budget: p?.budget ?? '', currency: p?.currency ?? config().currency ?? 'LKR',
      lead_organization_id: p?.lead_organization_id ? String(p.lead_organization_id) : '', plan_id: String(p?.plan_id ?? start?.plan_id ?? ''), objective_id: String(p?.objective_id ?? start?.objective_id ?? ''), beneficiaries: p?.beneficiaries ?? '', beneficiary_note: p?.beneficiary_note ?? '', outputs: p?.outputs ?? '', outcomes: p?.outcomes ?? '', capital_formation: p?.capital_formation ?? '', partners: p?.partners ?? '', reporting_frequency: p?.reporting_frequency ?? '', plan_priority: p?.plan_priority ?? '', access_level: p?.access_level ?? 'public' });
    setFactors((d?.factors ?? []).map((f: any) => ({ ceycode: f.ceycode, name: name(f) })));
    setYears((d?.budget_years ?? []).map((y: any) => ({ year: String(y.year), amount: String(y.amount) })));
    setLocs(d ? d.locations.map((l: any) => ({ gn_code: l.gn_code, name: name(l) || l.gn_code, coverage_share: String(Number(l.coverage_share)) })) : start?.gn ? [{ gn_code: start.gn.code, name: start.gn.name, coverage_share: '1' }] : []);
    setLinks((d?.links ?? []).map((l: any) => ({ target_type: l.target_type, target_id: String(l.capital_id ?? l.pillar_id ?? l.sdg_target_id), relation_type: l.relation_type, goal: l.sdg_target_code?.split('.')[0] ?? '' })));
    setResults((d?.indicators ?? []).map((r: any) => ({ indicator_id: String(r.indicator_id), period: r.period, baseline: r.baseline ?? '', target_value: r.target_value ?? '', achieved_value: r.achieved_value ?? '' })));
  }, [existing.data]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!form) return <Dialog open onClose={() => onClose(false)}><DialogContent>{existing.error ? <ErrorNote error={existing.error} /> : <Loading />}</DialogContent></Dialog>;
  const set = (patch: Record<string, unknown>) => setForm({ ...form, ...patch });
  const f = act.fields;
  const share = locs.reduce((s, l) => s + (Number(l.coverage_share) || 0), 0);
  const statuses = form.was ? [form.was, ...PROJECT_FLOW[form.was]] : ['proposed'];
  const amount = t('Amount ({0})', [form.currency]);
  const planOptions = (plans.data?.data ?? []).map(p => [String(p.id), `${p.title} (${p.period_start}–${p.period_end})`] as [string, string]);
  if (form.plan_id && !planOptions.some(([k]) => k === form.plan_id)) planOptions.push([form.plan_id, plan.data?.plan.title ?? existing.data?.project.plan_title ?? `#${form.plan_id}`]);
  const objectives = (plan.data?.objectives ?? []).map((o: any) => [String(o.id), o.strategic_objective] as [string, string]);

  const save = async () => {
    const { was, ...rest } = form; void was;
    const ok = await act.run(id ? `/projects/${id}` : '/projects', id ? 'PUT' : 'POST', {
      ...rest, description: form.description || null, start_date: form.start_date || null, end_date: form.end_date || null, budget: value(form.budget), lead_organization_id: value(form.lead_organization_id), plan_id: value(form.plan_id), objective_id: value(form.objective_id),
      beneficiaries: value(form.beneficiaries), beneficiary_note: form.beneficiary_note || null, outputs: form.outputs || null, outcomes: form.outcomes || null, capital_formation: form.capital_formation || null, partners: form.partners || null, reporting_frequency: form.reporting_frequency || null, plan_priority: form.plan_id ? value(form.plan_priority) : null, factors: factors.map(x => x.ceycode), budget_years: years.filter(y => y.year && y.amount !== '').map(y => ({ year: Number(y.year), amount: Number(y.amount) })),
      locations: locs.map(l => ({ gn_code: l.gn_code, coverage_share: Number(l.coverage_share) })), links: links.filter(l => l.target_id).map(l => ({ target_type: l.target_type, target_id: Number(l.target_id), relation_type: l.relation_type })),
      indicators: results.filter(r => r.indicator_id && r.period).map(r => ({ indicator_id: Number(r.indicator_id), period: r.period, baseline: value(r.baseline), target_value: value(r.target_value), achieved_value: value(r.achieved_value) })),
    });
    if (ok) onClose(true);
  };
  const patchAt = <T,>(list: T[], i: number, patch: Partial<T>) => list.map((x, j) => (j === i ? { ...x, ...patch } : x));
  const heading = (text: string) => <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{text}</Typography>;

  return (
    <Dialog open onClose={() => onClose(false)} fullWidth maxWidth="md">
      <DialogTitle>{id ? t('Edit project') : t('New project')}</DialogTitle>
      <DialogContent dividers>
        <Grid container spacing={1.5}>
          <Grid item xs={12} sm={4}><TextField fullWidth size="small" required label={t('Project code')} value={form.code} error={!!f.code} helperText={f.code ?? t('Capital letters, digits and - _ /')} onChange={e => set({ code: e.target.value.toUpperCase() })} /></Grid>
          <Grid item xs={12} sm={8}><TextField fullWidth size="small" required label={t('Title')} value={form.title} error={!!f.title} helperText={f.title} onChange={e => set({ title: e.target.value })} /></Grid>
          <Grid item xs={12}><TextField fullWidth size="small" multiline minRows={2} label={t('Description')} value={form.description} onChange={e => set({ description: e.target.value })} /></Grid>
          <Grid item xs={6} sm={3}><Pick label={t('Status')} value={form.status} options={statuses} error={f.status} onChange={v => set({ status: v })} /></Grid>
          <Grid item xs={6} sm={3}><TextField fullWidth size="small" type="date" label={t('Start')} InputLabelProps={{ shrink: true }} value={form.start_date} onChange={e => set({ start_date: e.target.value })} /></Grid>
          <Grid item xs={6} sm={3}><TextField fullWidth size="small" type="date" label={t('End')} InputLabelProps={{ shrink: true }} value={form.end_date} error={!!f.end_date} helperText={f.end_date} onChange={e => set({ end_date: e.target.value })} /></Grid>
          <Grid item xs={6} sm={3}><TextField fullWidth size="small" type="number" label={t('Budget ({0})', [form.currency])} value={form.budget} onChange={e => set({ budget: e.target.value })} /></Grid>
          <Grid item xs={12} sm={8}><Pick label={t('Lead organisation')} value={form.lead_organization_id} options={(orgs?.organizations ?? []).map(o => [String(o.id), o.name] as [string, string])} empty="—" onChange={v => set({ lead_organization_id: v })} /></Grid>
          <Grid item xs={12} sm={4}><Pick label={t('Who may see it')} value={form.access_level} options={['public', 'internal', 'restricted', 'confidential']} onChange={v => set({ access_level: v })} /></Grid>
          <Grid item xs={6} sm={3}><TextField fullWidth size="small" type="number" label={t('People who benefit')} value={form.beneficiaries} onChange={e => set({ beneficiaries: e.target.value })} /></Grid>
          <Grid item xs={6} sm={9}><TextField fullWidth size="small" label={t('Who they are')} value={form.beneficiary_note} onChange={e => set({ beneficiary_note: e.target.value })} /></Grid>
        </Grid>

        {heading(t('Project design'))}
        <Grid container spacing={1.5}>
          {([['outputs', t('Outputs'), t('What is there when the work is finished, such as a repaired tank.')], ['outcomes', t('Outcomes'), t('The lasting change it brings, such as two harvests a year.')], ['capital_formation', t('Capital formation'), t('What it adds to the Eight Capitals of the village.')]] as [string, string, string][]).map(([k, title, help]) => (
            <Grid item xs={12} sm={4} key={k}><TextField fullWidth size="small" multiline minRows={2} label={title} value={form[k]} error={!!f[k]} helperText={f[k] ?? help} onChange={e => set({ [k]: e.target.value })} /></Grid>
          ))}
          <Grid item xs={12} sm={8}><TextField fullWidth size="small" label={t('Partners')} value={form.partners} error={!!f.partners} helperText={f.partners} onChange={e => set({ partners: e.target.value })} /></Grid>
          <Grid item xs={12} sm={4}><Pick label={t('Reports progress')} value={form.reporting_frequency} options={['monthly', 'quarterly', 'annual']} empty={t('Not agreed yet')} error={f.reporting_frequency} onChange={v => set({ reporting_frequency: v })} /></Grid>
        </Grid>

        {heading(t('Places'))}
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('Each division’s share of the project. Together the shares may not be more than 1, so no area counts the same money twice.')}</Typography>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }} sx={{ mb: 1 }}>
          <GeoPicker key={locs.length} onlyGn value={null} label={t('Add a GN division')} onChange={v => v && !locs.some(l => l.gn_code === v.code) && setLocs([...locs, { gn_code: v.code, name: name(v), coverage_share: locs.length ? '' : '1' }])} />
          <Button size="small" disabled={!locs.length} onClick={() => setLocs(locs.map(l => ({ ...l, coverage_share: String(Math.floor(100000 / locs.length) / 100000) })))}>{t('Split evenly')}</Button>
          <Typography variant="body2" color={share > 1.00001 ? 'error' : 'text.secondary'}>{t('Total share {0}', [num(share, 3)])}</Typography>
        </Stack>
        {f.locations && <Typography variant="caption" color="error" component="div">{f.locations}</Typography>}
        {locs.map((l, i) => (
          <Stack key={l.gn_code} direction="row" spacing={1} alignItems="center" sx={{ py: 0.5 }}>
            <Typography variant="body2" sx={{ flex: 1 }}>{l.name} <Typography component="span" variant="caption" color="text.secondary">{l.gn_code}</Typography></Typography>
            <TextField size="small" type="number" label={t('Share')} inputProps={{ min: 0, max: 1, step: 0.01 }} value={l.coverage_share} onChange={e => setLocs(patchAt(locs, i, { coverage_share: e.target.value }))} sx={{ width: 120 }} />
            <IconButton aria-label={t('Remove {0}', [l.name])} onClick={() => setLocs(locs.filter((_, j) => j !== i))}><DeleteOutline /></IconButton>
          </Stack>
        ))}

        {heading(t('Village Development Plan'))}
        <Grid container spacing={1.5}>
          <Grid item xs={12} sm={6}><Pick label={t('Plan')} value={form.plan_id} options={planOptions} empty={t('Not part of a plan')} error={f.plan_id} onChange={v => set({ plan_id: v, objective_id: '' })} /></Grid>
          <Grid item xs={12} sm={6}><Pick label={t('Objective in the plan')} disabled={!form.plan_id} value={objectives.some(([k]: [string, string]) => k === form.objective_id) ? form.objective_id : ''} options={objectives} empty="—" error={f.objective_id} onChange={v => set({ objective_id: v })} /></Grid>
          {form.plan_id && <Grid item xs={12} sm={6}><TextField fullWidth size="small" type="number" label={t('Priority in the plan')} inputProps={{ min: 1, max: 99 }} value={form.plan_priority} error={!!f.plan_priority} helperText={f.plan_priority ?? t('1 comes first.')} onChange={e => set({ plan_priority: e.target.value })} /></Grid>}
        </Grid>

        {heading(t('Administration factors'))}
        <FactorSearch label={t('Add a factor')} onPick={(ceycode, title) => !factors.some(x => x.ceycode === ceycode) && setFactors([...factors, { ceycode, name: title }])} />
        <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, mt: 1 }}>{factors.map(x => <Chip key={x.ceycode} label={[x.ceycode, x.name].filter(Boolean).join(' · ')} onDelete={() => setFactors(factors.filter(y => y !== x))} />)}</Stack>
        {f.factors && <Typography variant="caption" color="error">{f.factors}</Typography>}

        {heading(t('Capitals, Pillars and SDG targets'))}
        {links.map((l, i) => <TargetRow key={i} row={l} frameworks={frameworks} onChange={v => setLinks(links.map((x, j) => (j === i ? v : x)))} onRemove={() => setLinks(links.filter((_, j) => j !== i))} />)}
        <Button size="small" onClick={() => setLinks([...links, { target_type: 'pillar', target_id: '', goal: '', relation_type: 'direct' }])}>{t('Add a link')}</Button>

        {heading(t('Budget by year'))}
        {years.map((y, i) => (
          <Stack key={i} direction="row" spacing={1} sx={{ py: 0.5 }}>
            <TextField size="small" type="number" label={t('Year')} value={y.year} onChange={e => setYears(patchAt(years, i, { year: e.target.value }))} sx={{ width: 110 }} />
            <TextField size="small" type="number" label={amount} value={y.amount} onChange={e => setYears(patchAt(years, i, { amount: e.target.value }))} />
            <IconButton aria-label={t('Remove')} onClick={() => setYears(years.filter((_, j) => j !== i))}><DeleteOutline /></IconButton>
          </Stack>
        ))}
        {f.budget_years && <Typography variant="caption" color="error" component="div">{f.budget_years}</Typography>}
        <Button size="small" onClick={() => setYears([...years, { year: String((form.start_date ? Number(form.start_date.slice(0, 4)) : new Date().getFullYear()) + years.length), amount: '' }])}>{t('Add a year')}</Button>

        {heading(t('Expected results'))}
        {results.map((r, i) => (
          <Grid container spacing={1} key={i} alignItems="center" sx={{ py: 0.5 }}>
            <Grid item xs={12} md={4}><IndicatorPick list={indicators} value={r.indicator_id} onChange={v => setResults(patchAt(results, i, { indicator_id: v }))} /></Grid>
            {([['period', t('Period')], ['baseline', t('Baseline')], ['target_value', t('Target')], ['achieved_value', t('Achieved')]] as [keyof Result, string][]).map(([k, title]) => (
              <Grid item xs={6} sm={3} md={1.75} key={k}><TextField fullWidth size="small" label={title} value={r[k]} type={k === 'period' ? 'text' : 'number'} onChange={e => setResults(patchAt(results, i, { [k]: e.target.value } as Partial<Result>))} /></Grid>
            ))}
            <Grid item xs="auto"><IconButton aria-label={t('Remove')} onClick={() => setResults(results.filter((_, j) => j !== i))}><DeleteOutline /></IconButton></Grid>
          </Grid>
        ))}
        <Button size="small" onClick={() => setResults([...results, { indicator_id: '', period: String(new Date().getFullYear()), baseline: '', target_value: '', achieved_value: '' }])}>{t('Add an indicator')}</Button>
        {act.error && <Alert severity="error" sx={{ mt: 2 }}>{act.error}</Alert>}
      </DialogContent>
      <DialogActions><Button onClick={() => onClose(false)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || !form.code || !form.title.trim() || !locs.length || locs.some(l => !(Number(l.coverage_share) > 0)) || share > 1.00001} onClick={save}>{t('Save')}</Button></DialogActions>
    </Dialog>
  );
};
export default ProjectEditor;
