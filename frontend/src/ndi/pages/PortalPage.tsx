import React, { useState } from 'react';
import { Link as RouterLink, useNavigate, useSearchParams } from 'react-router-dom';
import { Alert, Box, Button, Chip, Grid, Link, Paper, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, Typography } from '@mui/material';
import { GeoLevel, Indicator, LEVEL_LABEL, Paged, qs, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { AccessChip, Empty, ErrorNote, Kpi, Loading, PageHead, Pager, Section, StatusChip, day, fmt, human, money, num, pct, shares, useName } from '../ui';
import { config, label, t } from '../i18n';
import { useScope } from '../Scope';
import { CoordinationBodies, Requests } from '../components/Coordination';
import { Pick } from '../components/Pick';
import Portfolio from '../components/Portfolio';
import ProjectDetail from '../components/ProjectDetail';
import WorkTasks from '../components/WorkTasks';
import RegionCoverage, { Region } from '../components/RegionCoverage';

interface Names { name_en: string; name_si: string | null; name_ta: string | null }
interface Mandate {
  organization_id: number | null; organization: string; org_type: string; roles: string[]; geo_level: GeoLevel; geo_code: string; subject_prefix: string | null; indicator_group: string | null; indicator_ids: number[] | null; max_access_level: string; valid_to: string | null;
  area: (Names & { gn_count: number }) | null; subject: (Names & { ceycode: string; section: string }) | null;
}
interface Portal {
  scopes: Mandate[]; queues: { observations_awaiting: number; quality_flags: number; profiles_to_review: number; open_feedback: number; requests_incoming: number; tasks: number; tasks_overdue: number };
  indicators: Indicator[]; values: { indicator_id: number; geo_level: string; geo_code: string; state: string; period: string | null; value: number | null; coverage_pct: number | null }[];
  projects: { status: string; count: number; budget: string }[]; can_export: boolean;
}
interface Figure { id: number; value: number | null; distribution: Record<string, number> | null; period: string; coverage_pct: number; verified_share: number | null }
const right = { fontVariantNumeric: 'tabular-nums' as const };
const distinct = <T,>(rows: T[], key: (r: T) => string) => Array.from(new Map(rows.map(r => [key(r), r])).values());
const place = (s: Mandate, name: (r: any) => string) => (s.area ? name(s.area) : s.geo_code);

/** The assigned geography: sub-areas on a map with their coverage, verification and open work. */
const AssignedArea: React.FC<{ areas: Mandate[] }> = ({ areas }) => {
  const name = useName();
  const scope = useScope();
  const navigate = useNavigate();
  const [i, setI] = useState('0');
  const area = areas[Number(i)] ?? areas[0];
  const national = area.geo_level === 'national';
  const d = useNdiQuery<{ child_level: GeoLevel | null; regions: Region[]; period: string | null }>(area.geo_level === 'gn' ? null : `/analytics/overview${qs({ level: national ? null : area.geo_level, code: national ? null : area.geo_code, period: scope.period })}`);
  const open = (level: GeoLevel, code: string) => navigate(`/ndi?level=${level}&code=${code}`);
  return (
    <>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
        {areas.length > 1 && <Box sx={{ minWidth: 260 }}><Pick label={t('Area')} value={i} options={Object.fromEntries(areas.map((a, n) => [String(n), `${place(a, name)} (${LEVEL_LABEL[a.geo_level]})`]))} onChange={setI} /></Box>}
        <Typography variant="body2" sx={{ flex: 1 }}>{[`${place(area, name)} · ${LEVEL_LABEL[area.geo_level]}`, area.area && area.geo_level !== 'gn' ? t('{0} GN divisions', [num(area.area.gn_count)]) : ''].filter(Boolean).join(' · ')}</Typography>
        <Button variant="outlined" onClick={() => open(area.geo_level, area.geo_code)}>{t('Work in this area')}</Button>
      </Stack>
      <ErrorNote error={d.error} />
      {d.loading && !d.data && <Loading />}
      {d.data?.child_level && <RegionCoverage level={area.geo_level} code={area.geo_code} childLevel={d.data.child_level} regions={d.data.regions} period={d.data.period} onSelect={open} />}
    </>
  );
};

const Dashboard: React.FC<{ d: Portal; areas: Mandate[]; go: (tab: string) => void }> = ({ d, areas, go }) => {
  const name = useName();
  const navigate = useNavigate();
  const q = d.queues;
  const waiting = useNdiQuery<Paged<any>>('/requests?box=incoming');
  const open = (waiting.data?.data ?? []).filter(r => ['open', 'accepted', 'in_progress'].includes(r.status)).slice(0, 5);
  return (
    <>
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr 1fr', md: 'repeat(3, 1fr)' }, gap: 1.5, mb: 2.5 }}>
        <Kpi label={t('Tasks to finish')} value={num(q.tasks)} note={q.tasks_overdue ? t('{0} overdue', [num(q.tasks_overdue)]) : undefined} onClick={() => go('tasks')} />
        <Kpi label={t('Records to verify')} value={num(q.observations_awaiting)} onClick={() => navigate('/ndi/records?status=unverified')} />
        <Kpi label={t('Profiles to review')} value={num(q.profiles_to_review)} onClick={() => navigate('/ndi/profile')} />
        <Kpi label={t('Quality flags')} value={num(q.quality_flags)} onClick={() => navigate('/ndi/admin?tab=flags')} />
        <Kpi label={t('Open feedback')} value={num(q.open_feedback)} onClick={() => navigate('/ndi/profile')} />
        <Kpi label={t('Requests to answer')} value={num(q.requests_incoming)} onClick={() => go('requests')} />
      </Box>
      <Section title={t('Assigned geography')}><AssignedArea areas={areas} /></Section>
      <Section title={t('Key indicators within your mandate')} action={<Button size="small" onClick={() => go('subjects')}>{t('All indicators')}</Button>}>
        {!d.indicators.length ? <Empty>{t('No indicator is defined for your subjects yet.')}</Empty> : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell>{areas.slice(0, 4).map(s => <TableCell key={`${s.geo_level}${s.geo_code}`} align="right">{place(s, name)}</TableCell>)}</TableRow></TableHead>
            <TableBody>{d.indicators.map(ind => (
              <TableRow key={ind.id} hover>
                <TableCell><Link component={RouterLink} underline="hover" color="inherit" to={`/ndi/geography?indicator=${ind.id}`}>{name(ind)}</Link></TableCell>
                {areas.slice(0, 4).map(s => {
                  const v = d.values.find(x => x.indicator_id === ind.id && x.geo_level === s.geo_level && x.geo_code === s.geo_code);
                  return <TableCell key={`${s.geo_level}${s.geo_code}`} align="right" sx={right}>{v?.state === 'value' ? <>{fmt(v.value, ind.unit, ind.value_type)}<Typography variant="caption" color="text.secondary" component="div">{v.period} · {t('{0} coverage', [pct(v.coverage_pct)])}</Typography></> : <Typography variant="body2" color="text.secondary">{human(v?.state === 'restricted' ? 'restricted' : 'no_data')}</Typography>}</TableCell>;
                })}
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </Section>
      <Grid container spacing={2.5}>
        <Grid item xs={12} md={6}>
          <Section title={t('Projects and programmes')} action={<Button size="small" onClick={() => go('projects')}>{t('Open')}</Button>}>
            {!d.projects.length ? <Typography variant="body2" color="text.secondary">{t('No projects in your area yet.')}</Typography> : d.projects.map(p => (
              <Stack key={p.status} direction="row" spacing={2} alignItems="center" sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}><Box sx={{ flex: 1 }}><StatusChip status={p.status} /></Box><Typography variant="body2" sx={right}>{num(p.count)}</Typography><Typography variant="body2" sx={{ ...right, minWidth: 120, textAlign: 'right' }}>{money(p.budget)}</Typography></Stack>
            ))}
          </Section>
        </Grid>
        <Grid item xs={12} md={6}>
          <Section title={t('Requests waiting for an answer')} action={<Button size="small" onClick={() => go('requests')}>{t('Open')}</Button>}>
            {!open.length ? <Typography variant="body2" color="text.secondary">{t('None.')}</Typography> : open.map(r => (
              <Box key={r.id} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}><Typography variant="body2">{r.title}</Typography><Typography variant="caption" color="text.secondary">{[r.from_organization, human(r.status), r.due_date && t('needed by {0}', [day(r.due_date)])].filter(Boolean).join(' · ')}</Typography></Box>
            ))}
          </Section>
        </Grid>
      </Grid>
    </>
  );
};

/** Every indicator of the subjects this organisation is responsible for, with the gaps shown as gaps. */
const Subjects: React.FC<{ d: Portal; areas: Mandate[] }> = ({ d, areas }) => {
  const name = useName();
  const scope = useScope();
  const [i, setI] = useState('0');
  const area = areas[Number(i)] ?? areas[0];
  const all = useNdiQuery<Indicator[]>('/indicators');
  const figures = useNdiQuery<{ figures: Figure[]; period: string | null }>(`/area/${area.geo_level}/${encodeURIComponent(area.geo_code)}${qs({ period: scope.period })}`);
  const topics = distinct(d.scopes, s => `${s.subject_prefix ?? ''}|${s.indicator_group ?? ''}`);
  const byId = new Map((figures.data?.figures ?? []).map(f => [f.id, f]));
  if (!all.data || !figures.data) return all.error || figures.error ? <ErrorNote error={all.error || figures.error} /> : <Loading />;
  return (
    <>
      {areas.length > 1 && <Box sx={{ maxWidth: 320, mb: 2 }}><Pick label={t('Area')} value={i} options={Object.fromEntries(areas.map((a, n) => [String(n), `${place(a, name)} (${LEVEL_LABEL[a.geo_level]})`]))} onChange={setI} /></Box>}
      {topics.map(topic => {
        const rows = all.data!.filter(ind => ind.active && (!topic.indicator_ids || topic.indicator_ids.includes(ind.id)));
        const known = rows.filter(r => byId.has(r.id)).length;
        return (
          <Section key={`${topic.subject_prefix}|${topic.indicator_group}`} title={topic.subject ? name(topic.subject) : topic.indicator_group ? human(topic.indicator_group) : topic.subject_prefix ?? t('All subjects')}
            action={topic.subject_prefix && <Button size="small" component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(topic.subject_prefix)}`}>{t('Open in the Explorer')}</Button>}>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('{0} of {1} indicators have a figure for {2}.', [num(known), num(rows.length), place(area, name)])}</Typography>
            {rows.length > 0 && (
              <TableContainer sx={{ maxHeight: 520 }}><Table size="small" stickyHeader>
                <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Section')}</TableCell><TableCell align="right">{t('Value')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell><TableCell align="right">{t('Verified')}</TableCell></TableRow></TableHead>
                <TableBody>{rows.map(ind => {
                  const f = byId.get(ind.id);
                  return (
                    <TableRow key={ind.id} hover>
                      <TableCell><Link component={RouterLink} underline="hover" color="inherit" to={`/ndi/geography?indicator=${ind.id}&level=${area.geo_level}&code=${area.geo_code}`}>{name(ind)}</Link></TableCell><TableCell>{human(ind.profile_section ?? 'unassigned')}</TableCell>
                      <TableCell align="right" sx={right}>{f ? <>{f.distribution ? shares(f.distribution, ind.options) : fmt(f.value, ind.unit, ind.value_type)}{f.period !== figures.data!.period && <Typography variant="caption" color="warning.dark" component="div">{f.period}</Typography>}</> : <Typography variant="body2" color="text.secondary">{human('no_data')}</Typography>}</TableCell>
                      <TableCell align="right" sx={right}>{pct(f?.coverage_pct)}</TableCell><TableCell align="right" sx={right}>{pct(f?.verified_share)}</TableCell>
                    </TableRow>
                  );
                })}</TableBody>
              </Table></TableContainer>
            )}
          </Section>
        );
      })}
    </>
  );
};

const Projects: React.FC<{ organizations: [string, string][]; areas: Mandate[] }> = ({ organizations, areas }) => {
  const name = useName();
  const [org, setOrg] = useState(organizations[0]?.[0] ?? '');
  const [i, setI] = useState('0');
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState<number | null>(null);
  const area = areas[Number(i)] ?? areas[0];
  const led = useNdiQuery<Paged<any>>(org ? `/projects${qs({ organization_id: org, page })}` : null);
  return (
    <>
      {org && (
        <Section title={t('Projects led by your organisation')} action={organizations.length > 1 && <Box sx={{ minWidth: 260 }}><Pick label={t('Organisation')} value={org} options={Object.fromEntries(organizations)} onChange={v => { setOrg(v); setPage(1); }} /></Box>}>
          <ErrorNote error={led.error} />
          {led.data && !led.data.data.length ? <Empty>{t('Your organisation leads no projects yet.')}</Empty> : (
            <TableContainer><Table size="small">
              <TableHead><TableRow><TableCell>{t('Project')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell align="right">{t('Activities finished')}</TableCell><TableCell align="right">{t('Budget')}</TableCell><TableCell align="right">{t('Spent')}</TableCell></TableRow></TableHead>
              <TableBody>{led.data?.data.map(p => (
                <TableRow key={p.id} hover><TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => setOpen(p.id)}>{p.title}</Link><Typography variant="caption" color="text.secondary" component="div">{p.code}</Typography></TableCell><TableCell><StatusChip status={p.status} /></TableCell>
                  <TableCell align="right" sx={right}>{t('{0} of {1}', [num(p.activities_done), num(p.activities)])}</TableCell><TableCell align="right" sx={right}>{money(p.budget, p.currency)}</TableCell><TableCell align="right" sx={right}>{money(p.spent, p.currency)}</TableCell></TableRow>
              ))}</TableBody>
            </Table></TableContainer>
          )}
          <Pager page={led.data} onPage={setPage} />
        </Section>
      )}
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
        <Typography variant="h5" component="h2" sx={{ flex: 1 }}>{t('All projects in {0}', [place(area, name)])}</Typography>
        {areas.length > 1 && <Box sx={{ minWidth: 260 }}><Pick label={t('Area')} value={i} options={Object.fromEntries(areas.map((a, n) => [String(n), `${place(a, name)} (${LEVEL_LABEL[a.geo_level]})`]))} onChange={setI} /></Box>}
      </Stack>
      <Portfolio params={{ level: area.geo_level === 'national' ? null : area.geo_level, code: area.geo_level === 'national' ? null : area.geo_code }} onOpen={setOpen} />
      {open && <ProjectDetail id={open} onClose={() => setOpen(null)} />}
    </>
  );
};

const Reports: React.FC<{ organizations: [string, string][]; areas: Mandate[]; subjects: string[] }> = ({ organizations, areas, subjects }) => {
  const me = useMe();
  const name = useName();
  const links: [string, string, string][] = [
    ...organizations.map(([id, title]) => [label('organization', 'report'), title, `/ndi/reports?tab=build&kind=organization&id=${id}`] as [string, string, string]),
    ...areas.map(a => [label('quality', 'report'), place(a, name), `/ndi/reports?tab=build&kind=quality&level=${a.geo_level}&code=${a.geo_code}`] as [string, string, string]),
    ...areas.map(a => [t('Coverage'), place(a, name), `/ndi/reports?tab=coverage&level=${a.geo_level}&code=${a.geo_code}`] as [string, string, string]),
    ...subjects.map(s => [label('factor', 'report'), s, `/ndi/reports?tab=build&kind=factor&id=${encodeURIComponent(s)}`] as [string, string, string]),
    ...(can(me, 'export') ? [[t('Records as an Excel file'), t('within what your organisation may see'), '/ndi/reports?tab=exports'] as [string, string, string]] : []),
  ];
  return (
    <Section title={t('Reports for your organisation')}>
      {links.map(([title, about, to]) => (
        <Stack key={to} component={RouterLink} to={to} direction={{ xs: 'column', sm: 'row' }} spacing={{ sm: 2 }} alignItems="baseline" sx={{ py: 1.25, borderTop: 1, borderColor: 'divider', color: 'inherit', textDecoration: 'none', '&:hover .t': { textDecoration: 'underline' } }}>
          <Typography className="t" variant="body2" sx={{ fontWeight: 600, minWidth: 240 }}>{title}</Typography><Typography variant="body2" color="text.secondary">{about}</Typography>
        </Stack>
      ))}
    </Section>
  );
};

/** What the signed-in person may do, where, on what and until when (UI/UX §8 access dimensions). */
const Account: React.FC<{ scopes: Mandate[] }> = ({ scopes }) => {
  const me = useMe();
  const name = useName();
  const roles = config().roles ?? [];
  return (
    <>
      <Section title={me?.name ?? t('Account')}>
        <Typography variant="body2" sx={{ mb: 1 }}>{t('You may')}:</Typography>
        <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1 }}>{(me?.actions ?? []).map(a => <Chip key={a} variant="outlined" label={label(a, 'permission')} />)}</Stack>
        <Typography variant="body2" color="text.secondary" sx={{ mt: 2 }}>{t('Your organisation’s administrator or the national data steward changes roles and areas. Your name, password and email address are kept in your CEYSTEM account.')}</Typography>
      </Section>
      {scopes.map((s, i) => (
        <Section key={i} title={s.org_type === 'steward' ? label('steward') : s.organization} action={<AccessChip level={s.max_access_level} />}>
          <Grid container spacing={2}>
            <Grid item xs={12} md={6}>
              {s.roles.map(r => { const role = roles.find(x => x.code === r); return <Box key={r} sx={{ mb: 1 }}><Typography sx={{ fontWeight: 600 }}>{label(r, 'role')}</Typography>{role?.description && <Typography variant="body2" color="text.secondary">{role.description}</Typography>}</Box>; })}
            </Grid>
            <Grid item xs={12} md={6}>
              {([[t('Type'), human(s.org_type)], [t('Area'), `${place(s, name)} · ${LEVEL_LABEL[s.geo_level]}`], [t('Subjects'), s.subject ? `${name(s.subject)} (${s.subject.ceycode})` : s.indicator_group ? human(s.indicator_group) : s.subject_prefix ?? t('All subjects')], [t('Highest data class'), human(s.max_access_level)], [t('Valid until'), s.valid_to ? day(s.valid_to) : t('No end date')]] as [string, string][]).map(([k, v]) => (
                <Stack key={k} direction="row" spacing={2} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}><Typography variant="body2" color="text.secondary" sx={{ width: 160, flexShrink: 0 }}>{k}</Typography><Typography variant="body2">{v}</Typography></Stack>
              ))}
            </Grid>
          </Grid>
        </Section>
      ))}
    </>
  );
};

/** Tasks given to the signed-in person, and to the organisations they belong to. */
const Tasks: React.FC<{ organizations: [string, string][] }> = ({ organizations }) => {
  const [whose, setWhose] = useState('mine');
  const [params, setParams] = useSearchParams();
  const open = (id: number | null) => setParams(p => { if (id) p.set('open', String(id)); else p.delete('open'); return p; });
  return (
    <Section title={t('Tasks')} action={organizations.length > 0 && <Box sx={{ minWidth: 260 }}><Pick label={t('Given to')} value={whose} options={[['mine', t('Me')], ...organizations]} onChange={setWhose} /></Box>}>
      <WorkTasks key={whose} mine={whose === 'mine'} params={whose === 'mine' ? {} : { organization_id: whose }} opened={Number(params.get('open')) || null} open={open} />
    </Section>
  );
};

/** Government Portal (UI/UX §8): the same NDI data, limited to what one organisation is responsible for. */
const PortalPage: React.FC = () => {
  const name = useName();
  const [params, setParams] = useSearchParams();
  const { data: d, loading, error } = useNdiQuery<Portal>('/portal');
  const tab = params.get('tab') ?? 'dashboard';
  const go = (v: string) => { const p = new URLSearchParams(params); p.set('tab', v); setParams(p); };
  if (loading && !d) return <Loading />;
  if (!d) return <Box><PageHead title={t('Government Portal')} /><Alert severity="info">{error}</Alert></Box>;
  const areas = distinct(d.scopes, s => `${s.geo_level}|${s.geo_code}`);
  const organizations = distinct(d.scopes.filter(s => s.organization_id), s => String(s.organization_id)).map(s => [String(s.organization_id), s.organization] as [string, string]);
  const roles = Array.from(new Set(d.scopes.flatMap(s => s.roles)));
  return (
    <Box>
      <PageHead title={t('Government Portal')} note={t('The work, areas and subjects your organisation is responsible for.')} />
      <Paper variant="outlined" sx={{ px: 2.5, py: 1.5, mb: 2, display: 'flex', flexWrap: 'wrap', columnGap: 4, rowGap: 0.5 }}>
        {([[t('Organisation'), distinct(d.scopes, s => s.organization).map(s => (s.org_type === 'steward' ? label('steward') : s.organization)).join(', ')], [t('My role'), roles.map(r => label(r, 'role')).join(', ')], [t('Geographic scope'), areas.map(a => place(a, name)).join(', ')]] as [string, string][]).map(([k, v]) => (
          <Typography key={k} variant="body2"><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box><b>{v}</b></Typography>
        ))}
      </Paper>
      <Tabs value={tab} onChange={(_, v) => go(v)} variant="scrollable" sx={{ mb: 2.5, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="dashboard" label={t('My dashboard')} /><Tab value="tasks" label={t('Tasks')} /><Tab value="subjects" label={t('Subject areas')} /><Tab value="geography" label={t('Geographic scope')} /><Tab value="requests" label={t('Data requests')} />
        <Tab value="reports" label={t('Reports')} /><Tab value="projects" label={t('Projects')} /><Tab value="coordination" label={t('Coordination')} /><Tab value="account" label={t('Account')} />
      </Tabs>
      {tab === 'dashboard' && <Dashboard d={d} areas={areas} go={go} />}
      {tab === 'tasks' && <Tasks organizations={organizations} />}
      {tab === 'subjects' && <Subjects d={d} areas={areas} />}
      {tab === 'geography' && <Section title={t('Geographic scope')}><AssignedArea areas={areas} /></Section>}
      {tab === 'requests' && <Section title={t('Data requests and referrals')}><Requests /></Section>}
      {tab === 'reports' && <Reports organizations={organizations} areas={areas} subjects={Array.from(new Set(d.scopes.map(s => s.subject_prefix).filter((s): s is string => !!s)))} />}
      {tab === 'projects' && <Projects organizations={organizations} areas={areas} />}
      {tab === 'coordination' && <Section title={t('Coordination bodies')}><CoordinationBodies /></Section>}
      {tab === 'account' && <Account scopes={d.scopes} />}
    </Box>
  );
};
export default PortalPage;
