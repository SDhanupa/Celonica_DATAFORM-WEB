import React, { useCallback, useEffect, useState } from 'react';
import { Link as RouterLink, useParams } from 'react-router-dom';
import { Alert, Box, Button, Grid, Link, MenuItem, Select, Stack, Table, TableBody, TableCell, TableContainer, TableRow, Typography } from '@mui/material';
import { getGuestToken } from '../api/apolloClient';
import { useLanguage } from '../context/LanguageContext';
import { NdiFrame, useWords } from './NdiApp';
import { SECTIONS } from './api';
import { Lang, day, label, money, nameOf, num, t, unitLabel } from './i18n';
import { Kpi, Loading, Section, StatusChip } from './ui';
import { answerText } from './components/answerText';

/** Public requests carry the site's guest token; the server answers them as a visitor, whatever the browser is signed in as. */
const visit = async <T,>(path: string): Promise<T> => {
  const r = await fetch(`/api/ndi${path}`, { headers: { Authorization: `Bearer ${await getGuestToken() ?? ''}`, Accept: 'application/json' } });
  const body = await r.json().catch(() => ({}));
  if (!r.ok) throw Object.assign(new Error(body.message || ''), { status: r.status });
  return body as T;
};

const line = { py: 1, borderTop: 1, borderColor: 'divider' };
const Rows: React.FC<{ title: string; rows: any[]; of: (r: any) => [React.ReactNode, (string | false | null | undefined)[], string?] }> = ({ title, rows, of }) => (rows.length === 0 ? null : (
  <Section title={title}>{rows.map(r => { const [head, facts, status] = of(r); return (
    <Stack key={r.id} direction="row" spacing={1.5} alignItems="center" sx={line}>
      <Box sx={{ flex: 1, minWidth: 0 }}><Typography variant="body2" sx={{ fontWeight: 500 }}>{head}</Typography><Typography variant="caption" color="text.secondary">{facts.filter(Boolean).join(' · ')}</Typography></Box>
      {status && <StatusChip status={status} />}
    </Stack>); })}</Section>
));

/** A village's public data without signing in (UI/UX §4 Community Portal, §14): what is known, how far it was checked, and where it comes from. */
const Village: React.FC<{ d: any }> = ({ d }) => {
  const g = d.gn;
  const place = [['ds', 'ds'], ['dis', 'district'], ['pro', 'province']].map(([k, level]) => `${nameOf({ name_en: g[`${k}_en`], name_si: g[`${k}_si`], name_ta: g[`${k}_ta`] })} (${label(level)})`).join(', ');
  const answers = (section: string) => d.answers.filter((a: any) => a.profile_section === section);
  return (
    <>
      <Typography variant="h4" component="h1" sx={{ fontWeight: 600 }}>{nameOf(g)}</Typography>
      <Typography color="text.secondary" sx={{ mt: 0.5, mb: 3 }}>{place}. {t('Figures for {0}.', [d.period])}</Typography>
      <Grid container spacing={2} sx={{ mb: 3 }}>
        <Grid item xs={6} md={3}><Kpi label={t('Public records')} value={num(d.total)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Verified')} value={num(d.verified)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Resources')} value={num(d.assets.length)} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Projects')} value={num(d.projects.length)} /></Grid>
      </Grid>
      {d.total === 0 && <Alert severity="info" sx={{ mb: 3 }}>{t('Nothing has been published about this village yet.')}</Alert>}
      {Object.keys(SECTIONS).filter(s => answers(s).length).map(s => (
        <Section key={s} title={SECTIONS[s]}>
          <TableContainer sx={{ '& .MuiChip-root': { height: 'auto' }, '& .MuiChip-label': { whiteSpace: 'normal' } }}><Table size="small"><TableBody>{answers(s).map((a: any) => (
            <TableRow key={a.id}><TableCell sx={{ width: '50%' }}>{nameOf(a)}</TableCell><TableCell sx={{ fontWeight: 500 }}>{answerText(a, a)}<Box sx={{ mt: 0.5 }}><StatusChip status={a.status} /></Box></TableCell></TableRow>
          ))}</TableBody></Table></TableContainer>
        </Section>
      ))}
      <Rows title={t('Resources')} rows={d.assets} of={a => [a.name, [label(a.asset_type, 'type'), a.quantity !== null && `${num(a.quantity)} ${unitLabel(a.unit)}`, a.condition && label(a.condition), a.operating_status && label(a.operating_status)], a.status]} />
      <Rows title={t('Risks')} rows={d.risks} of={r => [label(r.hazard_type), [label(r.severity), r.micro_location, r.households_exposed && t('{0} households', [num(r.households_exposed)]), r.mitigation_infrastructure], r.status]} />
      <Rows title={t('Community organisations')} rows={[...d.organizations, ...d.cdcs.map((c: any) => ({ ...c, id: `cdc${c.id}`, org_type: 'cdc' }))]} of={o => [o.name, [label(o.org_type, 'org'), o.members_total && t('{0} members', [num(o.members_total)]), o.services], o.status]} />
      <Rows title={t('Development plans')} rows={d.plans} of={p => [p.title, [p.period_start && `${day(p.period_start)} – ${day(p.period_end)}`], p.status]} />
      <Rows title={t('Projects')} rows={d.projects} of={p => [p.title, [p.code, Number(p.budget_share) > 0 && money(p.budget_share, p.currency)], p.status]} />
      <Section title={t('Where the figures come from')}>
        {d.sources.map((s: any) => <Typography key={s.source} variant="body2" sx={line}>{s.source} <Typography component="span" variant="caption" color="text.secondary">{[t('{0} records', [num(s.records)]), s.last_collected && t('collected {0}', [day(s.last_collected)])].filter(Boolean).join(' · ')}</Typography></Typography>)}
        <Typography variant="body2" color="text.secondary" sx={{ mt: 1.5 }}>{t('Records marked unverified have not been checked by an officer yet. Personal and restricted details are never shown here.')}</Typography>
      </Section>
    </>
  );
};

const VillagePage: React.FC = () => {
  const { gnCode = '' } = useParams();
  const { language, setLanguage } = useLanguage();
  const get = useCallback(visit, []);
  const ready = useWords(get);
  const [state, setState] = useState<{ data?: any; failed?: number }>({});
  useEffect(() => {
    let live = true;
    setState({});
    visit<any>(`/village/${encodeURIComponent(gnCode)}`).then(data => live && setState({ data })).catch(e => live && setState({ failed: e.status ?? 500 }));
    return () => { live = false; };
  }, [gnCode]);
  useEffect(() => { if (state.data && ready) document.title = `${nameOf(state.data.gn)} | CEYSTEM`; }, [state.data, ready, language]);
  return (
    <NdiFrame>
      {!ready ? <Loading /> : (
        <Box sx={{ minHeight: '100dvh', bgcolor: 'background.paper', color: 'text.primary' }}>
          <Box component="header" sx={{ borderBottom: 1, borderColor: 'divider' }}>
            <Stack direction="row" alignItems="center" spacing={2} sx={{ maxWidth: 960, mx: 'auto', px: 2, py: 1.5 }}>
              <Link component={RouterLink} to="/gnpage" color="inherit" underline="none" sx={{ fontWeight: 700, flex: 1 }}>CEYSTEM</Link>
              <Button size="small" className="ndi-noprint" component={RouterLink} to={`/ndi/area?level=gn&code=${encodeURIComponent(gnCode)}`}>{t('Sign in for more')}</Button>
              <Select size="small" value={language} onChange={e => setLanguage(e.target.value as Lang)} inputProps={{ 'aria-label': t('Language') }}><MenuItem value="en">English</MenuItem><MenuItem value="si">සිංහල</MenuItem><MenuItem value="ta">தமிழ்</MenuItem></Select>
            </Stack>
          </Box>
          <Box component="main" sx={{ maxWidth: 960, mx: 'auto', px: 2, py: { xs: 3, md: 5 } }}>
            {state.failed ? <Alert severity="info">{state.failed === 404 ? t('There is no GN division with this code.') : state.failed === 403 ? t('The public village pages are switched off.') : t('The page could not be loaded. Try again in a moment.')}</Alert>
              : state.data ? <Village d={state.data} /> : <Loading />}
          </Box>
        </Box>
      )}
    </NdiFrame>
  );
};
export default VillagePage;
