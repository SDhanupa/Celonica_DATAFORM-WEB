import React, { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Alert, Autocomplete, Box, Button, Chip, FormControlLabel, Grid, LinearProgress, Link, Paper, Stack, Switch, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { GeoLevel, Indicator, LEVEL_LABEL, Paged, SECTIONS, download, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { DataState, Empty, ErrorNote, GeoPicker, Kpi, Loading, PageHead, Section, SortCell, day, human, num, pct, sorted, useName, useSorter, when } from '../ui';
import { frameworkName, label, labelled, stored, t } from '../i18n';
import { useScope } from '../Scope';
import FactorSearch from '../components/FactorSearch';
import { FormDialog } from '../components/FormDialog';
import { Pick } from '../components/Pick';
import ReportView from '../components/ReportView';
import SuccessMeasures, { Pairs } from '../components/SuccessMeasures';
import VillageReport from '../components/VillageReport';

const right = { fontVariantNumeric: 'tabular-nums' as const };
const Bar: React.FC<{ value: string | number | null; label: string }> = ({ value, label }) => value === null ? <Typography variant="body2" color="text.secondary">—</Typography> : (
  <Stack direction="row" spacing={1} alignItems="center"><LinearProgress variant="determinate" value={Math.min(100, Number(value))} sx={{ flex: 1, minWidth: 48, height: 6 }} aria-label={label} /><Typography variant="caption" sx={{ ...right, width: 48, textAlign: 'right' }}>{pct(value)}</Typography></Stack>
);

const KINDS = ['village', 'factor', 'capital', 'sdg', 'pillar', 'organization', 'quality', 'plan'] as const;
const KIND_LABEL = labelled(KINDS, 'report');

/** The seven reports of UI/UX §11 and the plan document, each for the area and period at the top of the screen. */
const Build: React.FC = () => {
  const [params, setParams] = useSearchParams();
  const scope = useScope();
  const name = useName();
  const me = useMe();
  const kind = (KINDS as readonly string[]).includes(params.get('kind') ?? '') ? params.get('kind')! : 'village';
  const id = params.get('id') ?? '';
  const set = (patch: Record<string, string>) => { const p = new URLSearchParams(params); Object.entries(patch).forEach(([k, v]) => (v ? p.set(k, v) : p.delete(k))); setParams(p); };
  const fw = useNdiQuery<any>(['capital', 'pillar', 'sdg'].includes(kind) ? '/frameworks' : null);
  const orgs = useNdiQuery<{ organizations: { id: number; name: string }[]; mine: number[] }>(kind === 'organization' && me && (me.steward || me.grants.length > 0) ? '/organizations' : null);
  const plans = useNdiQuery<Paged<any>>(kind === 'plan' ? `/plans${qs(scope.params)}` : null);
  const village = kind === 'village' ? (scope.level === 'gn' ? scope.code : '') : '';
  const options: Record<string, string> = kind === 'capital' ? Object.fromEntries((fw.data?.capitals ?? []).map((c: any) => [String(c.id), frameworkName(c, 'capital')]))
    : kind === 'pillar' ? Object.fromEntries((fw.data?.pillars ?? []).map((c: any) => [String(c.id), frameworkName(c, 'pillar')]))
      : kind === 'sdg' ? Object.fromEntries((fw.data?.sdg_goals ?? []).map((g: any) => [String(g.id), `${g.id}. ${name(g)}`]))
        : kind === 'organization' ? Object.fromEntries((orgs.data?.organizations ?? []).filter(o => me?.steward || orgs.data?.mine.includes(o.id)).map(o => [String(o.id), o.name]))
          : kind === 'plan' ? Object.fromEntries((plans.data?.data ?? []).map(p => [String(p.id), `${p.title} (${name({ name_en: p.gn_name_en, name_si: p.gn_name_si, name_ta: p.gn_name_ta })})`])) : {};
  // A plan or organisation opened from a link may not be in the list that is loaded; keep its id selected.
  const listed = id && kind !== 'factor' && kind !== 'village' && !options[id] ? { ...options, [id]: `#${id}` } : options;
  const area = { level: scope.level, code: scope.level === 'national' ? null : scope.code, period: scope.period };

  return (
    <Box>
      <Paper variant="outlined" className="ndi-noprint" sx={{ p: 2, mb: 2.5 }}>
        <Grid container spacing={1.5} alignItems="center">
          <Grid item xs={12} md={4}><Pick label={t('Report')} value={kind} options={KIND_LABEL} onChange={v => set({ kind: v, id: '' })} /></Grid>
          <Grid item xs={12} md={8}>
            {kind === 'village' && <GeoPicker onlyGn value={scope.level === 'gn' && scope.unit ? scope.unit : null} label={t('GN division')} onChange={v => v && scope.setArea('gn', v.code)} />}
            {kind === 'factor' && <FactorSearch label={id ? t('Administration factor: {0}', [id]) : t('Administration factor')} onPick={c => set({ id: c })} />}
            {['capital', 'pillar', 'sdg', 'organization', 'plan'].includes(kind) && <Pick label={t('About')} value={id} options={listed} empty={t('Choose one')} onChange={v => set({ id: v })} />}
          </Grid>
        </Grid>
      </Paper>
      {kind === 'village' ? (village ? <VillageReport gnCode={village} period={scope.period} /> : <Empty>{t('Choose a GN division.')}</Empty>)
        : kind === 'quality' ? <ReportView kind="quality" params={area} />
          : id ? <ReportView key={`${kind}${id}`} kind={kind} params={{ id, ...area }} /> : <Empty>{t('Choose what the report is about.')}</Empty>}
    </Box>
  );
};

const Coverage: React.FC = () => {
  const name = useName();
  const scope = useScope();
  const [section, setSection] = useState('');
  const sorter = useSorter();
  const r = useNdiQuery<any>(`/reports/coverage${qs({ ...scope.params, period: scope.period, section })}`);
  if (r.loading && !r.data) return <Loading />;
  if (r.error) return <ErrorNote error={r.error} />;
  const d = r.data;
  return (
    <Box>
      <Box sx={{ maxWidth: 320, mb: 2 }}><Pick label={t('Section')} value={section} options={SECTIONS} empty={t('All sections')} onChange={setSection} /></Box>
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        {['draft', 'submitted', 'community_validated', 'verified', 'needs_correction'].map(s => <Grid item xs={6} md={2.4} key={s}><Kpi label={t('Profiles: {0}', [human(s)])} value={num(d.profiles?.[s] ?? 0)} /></Grid>)}
      </Grid>
      <Section title={t('By section')}>
        <TableContainer><Table size="small"><TableHead><TableRow><TableCell>{t('Section')}</TableCell><TableCell align="right">{t('Indicators')}</TableCell><TableCell sx={{ width: '30%' }}>{t('Average coverage')}</TableCell><TableCell sx={{ width: '30%' }}>{t('Average verified')}</TableCell></TableRow></TableHead>
          <TableBody>{d.sections.map((s: any) => <TableRow key={s.section}><TableCell>{human(s.section)}</TableCell><TableCell align="right" sx={right}>{num(s.indicators)}</TableCell><TableCell><Bar value={s.avg_coverage_pct} label={t('Average coverage')} /></TableCell><TableCell><Bar value={s.avg_verified_share} label={t('Average verified')} /></TableCell></TableRow>)}</TableBody></Table></TableContainer>
      </Section>
      {d.child_level && (
        <Section title={t('By {0}', [LEVEL_LABEL[d.child_level as GeoLevel]])}>
          <TableContainer>
            <Table size="small"><TableHead><TableRow><SortCell sorter={sorter} id="name">{t('Area')}</SortCell><SortCell sorter={sorter} id="gns" align="right">{t('GN divisions')}</SortCell><SortCell sorter={sorter} id="data" align="right">{t('Indicators with data')}</SortCell><SortCell sorter={sorter} id="coverage" sx={{ width: '25%' }}>{t('Average coverage')}</SortCell><SortCell sorter={sorter} id="verified" sx={{ width: '25%' }}>{t('Average verified')}</SortCell></TableRow></TableHead>
              <TableBody>{sorted<any>(d.rows, sorter, { name, gns: x => Number(x.gn_count), data: x => Number(x.indicators_with_data), coverage: x => x.avg_coverage_pct === null ? null : Number(x.avg_coverage_pct), verified: x => x.avg_verified_share === null ? null : Number(x.avg_verified_share) }).map((x: any) => (
                <TableRow key={x.code} hover>
                  <TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => scope.setArea(d.child_level, x.code)}>{name(x)}</Link></TableCell><TableCell align="right" sx={right}>{num(x.gn_count)}</TableCell><TableCell align="right" sx={right}>{num(x.indicators_with_data)}</TableCell>
                  <TableCell><Bar value={x.avg_coverage_pct} label={t('Average coverage')} /></TableCell><TableCell><Bar value={x.avg_verified_share} label={t('Average verified')} /></TableCell>
                </TableRow>
              ))}</TableBody></Table>
          </TableContainer>
        </Section>
      )}
    </Box>
  );
};

const Quality: React.FC = () => {
  const me = useMe();
  const act = useAction();
  const [pair, setPair] = useState<any>(null);
  const scope = useScope();
  const r = useNdiQuery<any>(`/reports/quality${qs(scope.params)}`);
  if (r.loading && !r.data) return <Loading />;
  if (r.error) return <ErrorNote error={r.error} />;
  const d = r.data; const totals = d.totals; const g = d.geography;
  return (
    <Box>
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        <Grid item xs={6} md={3}><Kpi label={t('Published records')} value={num(totals.published_observations)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('With a registered source')} value={pct(totals.source_completeness_pct)} note={t('{0} records', [num(totals.with_source_registry)])} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Flagged records')} value={num(totals.flagged_observations)} note={pct(totals.flag_rate_pct)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('GN boundaries on the map')} value={`${num(g.gn_with_boundary)} / ${num(g.gn_units)}`} note={t('{0} missing, {1} CCODEs used twice', [num(g.gn_without_boundary), num(g.shared_ccodes)])} /></Grid>
      </Grid>
      <Grid container spacing={2}>
        <Grid item xs={12} md={4}><Section title={t('Verification')}><Pairs rows={d.status.map((s: any) => [human(s.status), num(s.n)])} /></Section></Grid>
        <Grid item xs={12} md={4}><Section title={t('Values and why they are missing')}><Pairs rows={d.missing.map((s: any) => [s.reason === 'has_value' ? t('Has a value') : human(s.reason), num(s.n)])} /></Section></Grid>
        <Grid item xs={12} md={4}><Section title={t('Quality flags')}>{d.flags.length ? <Pairs rows={d.flags.map((s: any) => [`${human(s.flag_type)} · ${human(s.status)}`, num(s.n)])} /> : <Typography variant="body2" color="text.secondary">{t('None.')}</Typography>}</Section></Grid>
      </Grid>
      <Section title={t('Indicators out of date')}>
        {!d.stale.length ? <Typography variant="body2" color="text.secondary">{t('Every indicator has data recent enough for its frequency.')}</Typography> : (
          <TableContainer><Table size="small"><TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Frequency')}</TableCell><TableCell>{t('Latest period')}</TableCell><TableCell align="right">{t('GN divisions')}</TableCell></TableRow></TableHead>
            <TableBody>{d.stale.map((s: any) => <TableRow key={s.id}><TableCell>{s.name_en}</TableCell><TableCell>{human(s.frequency)}</TableCell><TableCell>{s.latest_period}</TableCell><TableCell align="right" sx={right}>{num(s.gns)}</TableCell></TableRow>)}</TableBody></Table></TableContainer>
        )}
      </Section>
      <Section title={t('GN boundaries that cover the same ground ({0})', [num(g.overlaps)])}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('Figures are counted by GN code, so they stay correct. The map, and finding the division at a point, can be wrong where boundaries overlap. The steward can decide which division keeps the shared ground on this map; the official boundary data itself stays as it is.')}</Typography>
        {g.overlap_list.length > 0 && (
          <TableContainer sx={{ maxHeight: 420 }}><Table size="small" stickyHeader><TableHead><TableRow><TableCell>{t('GN division')}</TableCell><TableCell>{t('Overlaps with')}</TableCell><TableCell align="right">{t('Share of the smaller one')}</TableCell>{me?.steward && <TableCell />}</TableRow></TableHead>
            <TableBody>{g.overlap_list.map((o: any) => <TableRow key={`${o.gn_a}${o.gn_b}`}><TableCell>{o.name_a} <Typography component="span" variant="caption" color="text.secondary">{o.gn_a} · {label(o.ds_a, 'area')}</Typography></TableCell><TableCell>{o.name_b} <Typography component="span" variant="caption" color="text.secondary">{o.gn_b} · {label(o.ds_b, 'area')}</Typography></TableCell><TableCell align="right" sx={right}>{pct(100 * Number(o.share))}</TableCell>{me?.steward && <TableCell align="right"><Button size="small" onClick={() => { act.clear(); setPair({ ...o, keeps: '', note: '' }); }}>{t('Decide')}</Button></TableCell>}</TableRow>)}</TableBody></Table></TableContainer>
        )}
        {g.decisions.length > 0 && <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Decided by the steward')}</Typography>}
        {g.decisions.map((x: any) => (
          <Stack key={`${x.gn_a}${x.gn_b}`} direction="row" alignItems="center" spacing={1.5} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
            <Box sx={{ flex: 1 }}><Typography variant="body2">{t('{0} keeps the ground it shares with {1}', x.keeps === x.gn_a ? [x.name_a, x.name_b] : [x.name_b, x.name_a])}</Typography><Typography variant="caption" color="text.secondary">{[x.note, x.decided_by_name, day(x.decided_at)].filter(Boolean).join(' · ')}</Typography></Box>
            {me?.steward && <Button size="small" disabled={act.busy} onClick={async () => { if (await act.run(`/boundary-decisions/${x.gn_a}/${x.gn_b}`, 'DELETE')) r.reload(); }}>{t('Take back')}</Button>}
          </Stack>
        ))}
        {pair && (
          <FormDialog title={t('Who keeps the shared ground?')} error={act.error} busy={act.busy} ready={!!pair.keeps && pair.note.trim().length >= 10} onClose={() => setPair(null)} onSave={async () => { if (await act.run('/boundary-decisions', 'POST', { gn_a: pair.gn_a, gn_b: pair.gn_b, keeps: pair.keeps, note: pair.note })) { setPair(null); r.reload(); } }}>
            <Pick label={t('GN division')} value={pair.keeps} options={[[pair.gn_a, `${pair.name_a} (${pair.gn_a})`], [pair.gn_b, `${pair.name_b} (${pair.gn_b})`]]} onChange={keeps => setPair({ ...pair, keeps })} />
            <TextField size="small" multiline minRows={2} required label={t('What the decision rests on')} helperText={t('For example the survey plan or the gazette.')} value={pair.note} onChange={e => setPair({ ...pair, note: e.target.value })} />
          </FormDialog>
        )}
      </Section>
    </Box>
  );
};

const Reconciliation: React.FC<{ d: any; missing: { section: string; n: number }[]; onSynced: () => void }> = ({ d, missing, onSynced }) => {
  const me = useMe();
  const api = useNdiApi();
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const sync = async () => {
    setBusy(true); setMsg(null);
    try {
      const res = await api<any>('/admin/admin-refs/sync', { method: 'POST', body: '{}' });
      setMsg({ ok: true, text: t('Up to date: {0} added, {1} changed, {2} removed, {3} restored.', [num(res.added), num(res.changed), num(res.removed), num(res.restored)]) });
      onSynced();
    } catch (e) { setMsg({ ok: false, text: (e as Error).message }); } finally { setBusy(false); }
  };
  const pending = Number(d.changed_or_new) + Number(d.removed);
  return (
    <Section title={t('Links to the Administration master')} action={me?.steward && <Button variant={pending ? 'contained' : 'outlined'} disabled={busy} onClick={sync}>{busy ? t('Checking…') : t('Check for changes now')}</Button>}>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('NDI refers to the master by CEYCODE and keeps every version it has seen, so a change in the master never silently moves a link, indicator or project to another item.')}</Typography>
      {msg && <Alert severity={msg.ok ? 'success' : 'error'} sx={{ mb: 1 }}>{msg.text}</Alert>}
      <Grid container spacing={3}>
        <Grid item xs={12} md={6}>
          <Pairs rows={[
            [t('Changed or new since the last check'), num(d.changed_or_new), Number(d.changed_or_new) > 0], [t('Removed since the last check'), num(d.removed), Number(d.removed) > 0],
            [t('Items referred to'), num(d.references)], [t('Items with older versions'), num(d.versioned_rows)],
            [t('Links to a CEYCODE that is no longer used'), num(d.links_to_retired_codes), Number(d.links_to_retired_codes) > 0], [t('Last check'), when(d.last_sync)],
          ]} />
        </Grid>
        <Grid item xs={12} md={6}>
          <Typography variant="body2" sx={{ mb: 0.5 }}>{t('Items without a parent in the master')}</Typography>
          <Pairs rows={missing.map(m => [human(m.section.toLowerCase()), num(m.n), true] as [string, React.ReactNode, boolean])} />
          <Typography variant="caption" color="text.secondary">{t('They are listed apart in the Explorer. Only the owner of the master can give them a parent.')}</Typography>
        </Grid>
      </Grid>
    </Section>
  );
};

const Integrity: React.FC = () => {
  const r = useNdiQuery<any>('/reports/integrity');
  if (r.loading && !r.data) return <Loading />;
  if (r.error) return <ErrorNote error={r.error} />;
  const d = r.data;
  const dangling: Record<string, string> = { mappings: t('Links'), indicators: t('Indicators'), project_factors: t('Projects') };
  return (
    <Box>
      {d.total === 0 && <Alert severity="warning" sx={{ mb: 2 }}>{t('The Administration master is empty. Import it before reading this report.')}</Alert>}
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        <Grid item xs={6} md={3}><Kpi label={t('Items in the master')} value={num(d.total)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Parent not found')} value={num(d.orphan_count)} note={t('the parent CEYCODE does not exist')} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Level skipped')} value={num(d.level_breaks)} note={t('not one level below the parent')} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Items with approved links')} value={num(d.mapped_factors)} note={t('to a Capital, Pillar or SDG target')} /></Grid>
      </Grid>
      <Section title={t('The nine components')}>
        <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1 }}>{d.components.map((c: any) => <Chip key={c.component} variant="outlined" color={c.present ? 'success' : 'warning'} label={`${human(c.component === 'Organization' ? 'organisation' : c.component.toLowerCase())}: ${c.present ? t('present') : t('missing')}`} />)}</Stack>
      </Section>
      <Section title={t('Names and codes')}>
        <TableContainer>
          <Table size="small"><TableHead><TableRow><TableCell>{t('Component')}</TableCell><TableCell align="right">{t('Items')}</TableCell><TableCell align="right">{t('Levels')}</TableCell><TableCell align="right">{t('No English name')}</TableCell><TableCell align="right">{t('No Sinhala name')}</TableCell><TableCell align="right">{t('No Tamil name')}</TableCell><TableCell align="right">{t('No CEYCODE')}</TableCell></TableRow></TableHead>
            <TableBody>{d.sections.map((s: any) => <TableRow key={s.section}><TableCell>{human(String(s.section).toLowerCase())}</TableCell><TableCell align="right" sx={right}>{num(s.items)}</TableCell><TableCell align="right" sx={right}>{s.min_level}–{s.max_level}</TableCell><TableCell align="right" sx={right}>{num(s.missing_en)}</TableCell><TableCell align="right" sx={right}>{num(s.missing_si)}</TableCell><TableCell align="right" sx={right}>{num(s.missing_ta)}</TableCell><TableCell align="right" sx={right}>{num(s.missing_ceycode)}</TableCell></TableRow>)}</TableBody></Table>
        </TableContainer>
      </Section>
      <Grid container spacing={2}>
        <Grid item xs={12} md={6}><Section title={t('State of the codes')}><Pairs rows={[...d.code_status.map((x: any) => [t('Code: {0}', [human(String(x.code_status).toLowerCase())]), num(x.n)]), ...d.verification.map((x: any) => [t('Checked: {0}', [stored(x.status)]), num(x.n)]), [t('With a note'), num(d.with_notes)]]} /></Section></Grid>
        <Grid item xs={12} md={6}><Section title={t('NDI records that name a missing CEYCODE')}><Pairs rows={Object.entries(d.dangling_references).map(([k, v]) => [dangling[k] ?? k, num(v as number), Number(v) > 0])} /></Section></Grid>
      </Grid>
      <Reconciliation d={d.reconciliation} missing={d.missing_parent_links ?? []} onSynced={r.reload} />
      {d.orphans.length > 0 && <Section title={t('Items whose parent is missing (first {0})', [d.orphans.length])}>{d.orphans.map((o: any) => <Typography key={o.ceycode} variant="body2">{o.ceycode} · {o.name_en} → {o.parent_ceycode}</Typography>)}</Section>}
    </Box>
  );
};

const Custom: React.FC = () => {
  const me = useMe();
  const api = useNdiApi();
  const name = useName();
  const scope = useScope();
  const indicators = useNdiQuery<Indicator[]>('/indicators');
  const [chosen, setChosen] = useState<Indicator[]>([]);
  const [basis, setBasis] = useState('all');
  const [children, setChildren] = useState(true);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const base = `${qs({ ...scope.params, period: scope.period, basis, children: children ? 1 : 0 })}`.replace(/^\?/, '') + chosen.map(i => `&indicators[]=${i.id}`).join('');
  const report = useNdiQuery<any>(chosen.length ? `/reports/custom?${base}` : null);
  const xlsx = async () => {
    setBusy(true); setError('');
    try { await download(await api<Response>(`/reports/custom?${base}&format=xlsx`), 'ndi_report.xlsx'); } catch (e) { setError((e as Error).message); } finally { setBusy(false); }
  };
  return (
    <Box>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
        <Autocomplete multiple size="small" sx={{ flex: 1, minWidth: 280 }} options={indicators.data ?? []} value={chosen} onChange={(_, v) => setChosen(v.slice(0, 20))} groupBy={i => SECTIONS[i.profile_section ?? ''] ?? human('unassigned')}
          renderOption={(props, i) => <li {...props} key={i.id}>{name(i)}</li>} getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.id === b.id} renderInput={p => <TextField {...p} label={t('Indicators (up to 20)')} />} />
        <ToggleButtonGroup size="small" exclusive value={basis} onChange={(_, v) => v && setBasis(v)} aria-label={t('Which records count')}><ToggleButton value="all">{t('All data')}</ToggleButton><ToggleButton value="verified">{t('Verified only')}</ToggleButton></ToggleButtonGroup>
        <FormControlLabel control={<Switch checked={children} onChange={e => setChildren(e.target.checked)} />} label={t('Split by the areas below')} />
      </Stack>
      {!chosen.length && <Empty>{t('Choose one or more indicators.')}</Empty>}
      <ErrorNote error={report.error || error} />
      {report.loading && !report.data && <Loading />}
      {report.data && (
        <Paper variant="outlined" sx={{ p: 2 }}>
          <Stack direction="row" alignItems="center" sx={{ mb: 1 }}>
            <Typography variant="body2" color="text.secondary" sx={{ flex: 1 }}>{t('Period {0} · {1} areas', [report.data.period, num(report.data.rows.length)])}</Typography>
            {can(me, 'export') && <Button variant="outlined" disabled={busy} onClick={xlsx}>{t('Excel')}</Button>}
          </Stack>
          <TableContainer>
            <Table size="small">
              <TableHead><TableRow><TableCell>{t('Area')}</TableCell>{report.data.indicators.map((i: any) => <TableCell key={i.id}>{name(i)}</TableCell>)}</TableRow></TableHead>
              <TableBody>{report.data.rows.map((row: any) => (
                <TableRow key={row.area.code}><TableCell>{name(row.area)}</TableCell>
                  {report.data.indicators.map((i: any) => { const c = row.cells[i.id]; return <TableCell key={i.id}><DataState dense result={c} unit={i.unit} valueType={i.value_type} options={i.options} />{c.state === 'value' && <Typography variant="caption" color="text.secondary">{t('{0} coverage', [pct(c.coverage_pct)])}</Typography>}</TableCell>; })}
                </TableRow>
              ))}</TableBody>
            </Table>
          </TableContainer>
        </Paper>
      )}
    </Box>
  );
};

const Exports: React.FC = () => {
  const api = useNdiApi();
  const name = useName();
  const scope = useScope();
  const indicators = useNdiQuery<Indicator[]>('/indicators');
  const [f, setF] = useState({ indicator_id: '', period: '', status: '', section: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const run = async () => {
    setBusy(true); setError('');
    try { await download(await api<Response>(`/exports/observations${qs({ ...scope.params, ...f })}`), 'ndi_observations.xlsx'); } catch (e) { setError((e as Error).message); } finally { setBusy(false); }
  };
  return (
    <Section title={t('Records as an Excel file')}>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('The answers of GN divisions with their status, source and collector, limited to what your organisation may see. Every export is recorded.')}</Typography>
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        <Grid item xs={12} md={4}><Autocomplete size="small" options={indicators.data ?? []} value={indicators.data?.find(i => String(i.id) === f.indicator_id) ?? null} getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.id === b.id} renderOption={(props, i) => <li {...props} key={i.id}>{name(i)}</li>} onChange={(_, v) => setF({ ...f, indicator_id: v ? String(v.id) : '' })} renderInput={p => <TextField {...p} label={t('Indicator')} />} /></Grid>
        <Grid item xs={12} md={3}><Pick label={t('Section')} value={f.section} options={SECTIONS} empty={t('All')} onChange={v => setF({ ...f, section: v })} /></Grid>
        <Grid item xs={6} md={2}><TextField fullWidth size="small" label={t('Period')} placeholder={t('All')} value={f.period} onChange={e => setF({ ...f, period: e.target.value })} /></Grid>
        <Grid item xs={6} md={3}><Pick label={t('Status')} value={f.status} options={['unverified', 'community_verified', 'officially_verified', 'expert_verified', 'rejected']} empty={t('All')} onChange={v => setF({ ...f, status: v })} /></Grid>
      </Grid>
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      <Button variant="contained" disabled={busy} onClick={run}>{busy ? t('Preparing…') : t('Download')}</Button>
    </Section>
  );
};

/** Reports and analytics (UI/UX §11), for the area and period at the top of the screen. */
const ReportsPage: React.FC = () => {
  const me = useMe();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') ?? 'build';
  const go = (v: string) => { const p = new URLSearchParams(params); p.set('tab', v); setParams(p); };
  return (
    <Box>
      <PageHead title={t('Reports')} note={t('Read on screen, print or save as PDF. People with the export permission can also download Excel.')} />
      <Tabs value={tab} onChange={(_, v) => go(v)} variant="scrollable" className="ndi-noprint" sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="build" label={t('Reports')} /><Tab value="kpis" label={t('Success measures')} /><Tab value="coverage" label={t('Coverage')} /><Tab value="quality" label={t('Data quality')} /><Tab value="integrity" label={t('Codes and master')} /><Tab value="custom" label={t('Your own table')} />
        {can(me, 'export') && <Tab value="exports" label={t('Export')} />}
      </Tabs>
      {tab === 'build' && <Build />}
      {tab === 'kpis' && <SuccessMeasures />}
      {tab === 'coverage' && <Coverage />}
      {tab === 'quality' && <Quality />}
      {tab === 'integrity' && <Integrity />}
      {tab === 'custom' && <Custom />}
      {tab === 'exports' && can(me, 'export') && <Exports />}
    </Box>
  );
};
export default ReportsPage;
