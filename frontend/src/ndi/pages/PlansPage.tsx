import React, { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Box, Button, Grid, Link, Paper, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, PageHead, Pager, StatusChip, day, money, num, useName, SortCell, useSorter } from '../ui';
import { label, t, today } from '../i18n';
import CdcDetail from '../components/CdcDetail';
import { DateField, FormDialog } from '../components/FormDialog';
import { frameworkOptions, Pick } from '../components/Pick';
import PlanList from '../components/PlanList';
import Portfolio from '../components/Portfolio';
import ProjectDetail from '../components/ProjectDetail';
import ProjectEditor, { PROJECT_FLOW } from '../components/ProjectEditor';
import WorkBreakdown from '../components/WorkBreakdown';
import WorkTasks from '../components/WorkTasks';

/** `?open=` names the record whose dialog is open, so a link can lead straight to it. */
const useOpened = (): [number | null, (id: number | null) => void] => {
  const [params, setParams] = useSearchParams();
  return [Number(params.get('open')) || null, id => setParams(p => { if (id) p.set('open', String(id)); else p.delete('open'); return p; })];
};

const Projects: React.FC = () => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const [filter, setFilter] = useState({ q: '', status: '' });
  const [page, setPage] = useState(1);
  const [opened, open] = useOpened();
  const [creating, setCreating] = useState(false);
  const sorter = useSorter(() => setPage(1));
  const list = useNdiQuery<Paged<any>>(`/projects${qs({ ...scope.params, ...filter, sort: sorter.sort, page })}`);
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  const area = scope.level !== 'national';
  return (
    <>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <TextField size="small" label={t('Search by code or title')} value={filter.q} onChange={e => set({ q: e.target.value })} sx={{ minWidth: 240 }} />
        <Box sx={{ minWidth: 180 }}><Pick label={t('Status')} value={filter.status} options={Object.keys(PROJECT_FLOW)} empty={t('All')} onChange={v => set({ status: v })} /></Box>
        <Box sx={{ flex: 1 }} />
        {can(me, 'submit') && <Button variant="contained" onClick={() => setCreating(true)}>{t('New project')}</Button>}
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && (
        <Paper variant="outlined">
          <TableContainer><Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="title">{t('Project')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><TableCell align="right">{t('GN divisions')}</TableCell><SortCell sorter={sorter} id="budget" align="right">{t('Budget')}</SortCell>{area && <TableCell align="right">{t('Share in {0}', [name(scope.unit)])}</TableCell>}</TableRow></TableHead>
            <TableBody>{list.data.data.map(p => (
              <TableRow key={p.id} hover>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => open(p.id)}>{p.title}</Link><Typography variant="caption" color="text.secondary" component="div">{[p.code, p.lead_organization].filter(Boolean).join(' · ')}</Typography></TableCell>
                <TableCell><StatusChip status={p.status} /></TableCell>
                <TableCell align="right">{num(p.location_count)}</TableCell>
                <TableCell align="right">{money(p.budget, p.currency)}</TableCell>
                {area && <TableCell align="right">{money(p.area_budget, p.currency)}</TableCell>}
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
          {!list.data.data.length && <Empty>{filter.q || filter.status ? t('No project matches.') : t('No projects are registered in this area yet.')}</Empty>}
        </Paper>
      )}
      <Pager page={list.data} onPage={setPage} />
      {opened && <ProjectDetail id={opened} onClose={() => { open(null); list.reload(); }} />}
      {creating && <ProjectEditor id={null} start={scope.level === 'gn' && scope.unit ? { gn: { code: scope.unit.code, name: name(scope.unit) } } : undefined} onClose={saved => { setCreating(false); if (saved) list.reload(); }} />}
    </>
  );
};

/** All projects of an area together, cut by Capital, Pillar or SDG goal (Proposal §13). */
const PortfolioTab: React.FC = () => {
  const scope = useScope();
  const [opened, open] = useOpened();
  const fw = useNdiQuery<any>('/frameworks').data;
  const [filter, setFilter] = useState({ capital_id: '', pillar_id: '', goal: '' });
  const pick = (key: keyof typeof filter, label: string, options: [string, string][]) => <Grid item xs={12} sm={4}><Pick label={label} value={filter[key]} options={options} empty={t('All')} onChange={v => setFilter({ ...filter, [key]: v })} /></Grid>;
  return (
    <>
      <Grid container spacing={1.5} sx={{ mb: 2 }}>
        {pick('capital_id', t('Capital'), frameworkOptions(fw?.capitals, 'capital'))}{pick('pillar_id', t('Pillar'), frameworkOptions(fw?.pillars, 'pillar'))}{pick('goal', t('SDG goal'), frameworkOptions(fw?.sdg_goals, 'sdg'))}
      </Grid>
      <Portfolio params={{ ...scope.params, ...filter }} onOpen={open} />
      {opened && <ProjectDetail id={opened} onClose={() => open(null)} />}
    </>
  );
};

const Cdcs: React.FC = () => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const act = useAction();
  const [page, setPage] = useState(1);
  const [opened, open] = useOpened();
  const [form, setForm] = useState<{ gn: GeoOption | null; name: string; established_on: string; status: string } | null>(null);
  const list = useNdiQuery<Paged<any>>(`/cdcs${qs({ ...scope.params, page })}`);
  const create = async () => {
    if (!form?.gn) return;
    const r = await act.run<{ id: number }>('/cdcs', 'POST', { gn_code: form.gn.code, name: form.name, established_on: form.established_on || null, status: form.status });
    if (r) { setForm(null); list.reload(); open(r.id); }
  };
  return (
    <>
      {can(me, 'submit') && <Stack direction="row" justifyContent="flex-end" sx={{ mb: 2 }}><Button variant="contained" onClick={() => { act.clear(); setForm({ gn: scope.level === 'gn' ? scope.unit : null, name: '', established_on: '', status: 'active' }); }}>{t('Register a council')}</Button></Stack>}
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && (
        <Paper variant="outlined">
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Community Development Council')}</TableCell><TableCell>{t('GN division')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell align="right">{t('Members')}</TableCell><TableCell align="right">{t('Rules not met')}</TableCell><TableCell>{t('Last meeting')}</TableCell></TableRow></TableHead>
            <TableBody>{list.data.data.map(c => (
              <TableRow key={c.id} hover>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => open(c.id)}>{c.name}</Link></TableCell>
                <TableCell>{name({ name_en: c.gn_name_en, name_si: c.gn_name_si, name_ta: c.gn_name_ta })}<Typography variant="caption" color="text.secondary" component="div">{label(c.ds_en, 'area')}</Typography></TableCell>
                <TableCell><StatusChip status={c.status} /></TableCell><TableCell align="right">{num(c.member_count)}</TableCell><TableCell align="right">{num(c.rules_not_met)}</TableCell><TableCell>{day(c.last_meeting)}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
          {!list.data.data.length && <Empty>{t('No Community Development Council is registered in this area yet.')}</Empty>}
        </Paper>
      )}
      <Pager page={list.data} onPage={setPage} />
      {opened && <CdcDetail id={opened} onClose={() => { open(null); list.reload(); }} />}
      {form && (
        <FormDialog title={t('Register a council')} save={t('Register')} error={act.error} busy={act.busy} ready={!!form.gn && !!form.name.trim()} onClose={() => setForm(null)} onSave={create}>
          <GeoPicker onlyGn value={form.gn} onChange={gn => setForm({ ...form, gn })} label={t('GN division')} />
          <TextField size="small" label={t('Name')} value={form.name} error={!!act.fields.name} helperText={act.fields.name} onChange={e => setForm({ ...form, name: e.target.value })} />
          <Stack direction="row" spacing={1.5}>
            <DateField label={t('Founded on')} max={today()} value={form.established_on} error={act.fields.established_on} onChange={v => setForm({ ...form, established_on: v })} />
            <Pick label={t('Status')} value={form.status} options={['proposed', 'active', 'inactive']} onChange={v => setForm({ ...form, status: v })} />
          </Stack>
        </FormDialog>
      )}
    </>
  );
};

const Tasks: React.FC = () => {
  const scope = useScope();
  const [opened, open] = useOpened();
  return <WorkTasks key={`${scope.level}${scope.unit?.code ?? ''}`} params={scope.params} gn={scope.level === 'gn' ? scope.unit : null} opened={opened} open={open} />;
};

const TABS = ['plans', 'projects', 'portfolio', 'cdcs', 'tasks', 'steps'];

const PlansPage: React.FC = () => {
  const [params, setParams] = useSearchParams();
  const me = useMe();
  const tab = TABS.includes(params.get('tab') ?? '') ? params.get('tab')! : 'plans';
  return (
    <Box>
      <PageHead title={t('Plans, projects and CDCs')} note={t('Village Development Plans built on the Eight Capitals and the Development Pillars, the projects that carry them out, and the councils that own them.')} />
      <Tabs value={tab} onChange={(_, v) => setParams(p => { p.set('tab', v); p.delete('open'); return p; })} variant="scrollable" sx={{ mb: 2.5, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="plans" label={t('Village plans')} /><Tab value="projects" label={t('Projects')} /><Tab value="portfolio" label={t('Portfolio')} /><Tab value="cdcs" label={t('Development Councils')} />{can(me, 'view') && <Tab value="tasks" label={t('Tasks')} />}<Tab value="steps" label={t('Work steps')} />
      </Tabs>
      {tab === 'plans' && <PlanList />}
      {tab === 'projects' && <Projects />}
      {tab === 'portfolio' && <PortfolioTab />}
      {tab === 'cdcs' && <Cdcs />}
      {tab === 'tasks' && <Tasks />}
      {tab === 'steps' && <WorkBreakdown />}
    </Box>
  );
};
export default PlansPage;
