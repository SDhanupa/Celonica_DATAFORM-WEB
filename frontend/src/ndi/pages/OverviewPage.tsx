import React, { useState } from 'react';
import { Link as RouterLink, useNavigate } from 'react-router-dom';
import { Box, Button, ButtonBase, Collapse, Grid, LinearProgress, Paper, Stack, Tab, Tabs, Typography } from '@mui/material';
import { ArrowForward, ExpandLess, ExpandMore } from '@mui/icons-material';
import { GeoLevel, GeoUnit, qs, useNdiQuery } from '../api';
import { ErrorNote, human, Kpi, Loading, money, num, PageHead, pct, Section, useName, when } from '../ui';
import { frameworkName, t } from '../i18n';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import AreaMeasures from '../components/AreaMeasures';
import Findings from '../components/Findings';
import RegionCoverage, { Region, share } from '../components/RegionCoverage';
import { WorthKnowing } from '../components/Signals';
import { SEARCH_ID } from '../components/SiteSearch';

interface FrameworkRow { id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; description: string | null; indicators: number; factors: number; projects: number }
interface Overview {
  period: string | null; periods: string[];
  kpi: { indicators: number; gn_total: number; gn_with_data: number; observations: number; verified_observations: number; awaiting_verification: number; mappings_approved: number; mappings_pending: number; projects_active: number; projects_budget: string; plans_active: number; cdcs_active: number };
  capitals: FrameworkRow[]; pillars: FrameworkRow[];
  sdg: { id: number; title_en: string; title_si: string | null; title_ta: string | null; targets: number; mapped_targets: number; indicators: number; projects: number }[];
  gaps: { id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; coverage_pct: string; verified_share: string | null }[];
  area: GeoUnit; child_level: GeoLevel | null;
  regions: Region[];
  alerts: { open_flags: { flag_type: string; n: number }[]; stale_indicators: number; awaiting_verification: number; pending_mappings: number };
  recent: { from_status: string | null; to_status: string | null; actor_name: string | null; created_at: string; indicator_code: string | null; indicator_name: string | null; gn_code: string | null; gn_name: string | null }[];
}
const tab = { fontVariantNumeric: 'tabular-nums' as const };

const FrameworkGrid: React.FC<{ rows: FrameworkRow[]; type: 'capital' | 'pillar' }> = ({ rows, type }) => (
  <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' }, columnGap: 4 }}>
    {rows.map(r => (
      <ButtonBase key={r.id} component={RouterLink} to={`/ndi/frameworks/${type}/${r.id}`} sx={{ display: 'block', textAlign: 'left', py: 1.25, borderTop: 1, borderColor: 'divider', '&:hover .t': { textDecoration: 'underline' } }}>
        <Typography className="t" sx={{ fontWeight: 600 }}>{frameworkName(r, type)}</Typography>
        <Typography variant="body2" color="text.secondary">{t('{0} indicators · {1} linked factors · {2} projects', [num(r.indicators), num(r.factors), num(r.projects)])}</Typography>
      </ButtonBase>
    ))}
  </Box>
);

/** Where people go from here, in their own words; what a role may not do is left out. */
const Tasks: React.FC = () => {
  const me = useMe();
  const tasks: { title: string; about: string; to?: string; show?: boolean }[] = [
    { title: t('Find a village or town'), about: t('Type its name in the search box.') },
    { title: t('Compare areas on the map'), about: t('See which areas are higher or lower.'), to: '/ndi/geography' },
    { title: t('See what is unusual'), about: t('Areas that differ, changes and risks.'), to: '/ndi/findings' },
    { title: t('Get a report'), about: t('Read it, print it or save it.'), to: '/ndi/reports' },
    { title: t('Fill in a village profile'), about: t('Answer the questions for one GN division.'), to: '/ndi/profile', show: can(me, 'submit') },
    { title: t('Check new records'), about: t('Confirm them or send them back.'), to: '/ndi/records?status=unverified', show: can(me, 'verify') },
  ];
  return (
    <Box component="section" sx={{ mb: 3 }}>
      <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('What would you like to do?')}</Typography>
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '1fr 1fr', lg: 'repeat(3, 1fr)' }, columnGap: 4 }}>
        {tasks.filter(x => x.show !== false).map(x => (
          <ButtonBase key={x.title} {...(x.to ? { component: RouterLink, to: x.to } : { onClick: () => document.getElementById(SEARCH_ID)?.focus() })}
            sx={{ display: 'flex', gap: 2, justifyContent: 'space-between', textAlign: 'left', py: 1.25, borderTop: 1, borderColor: '#d5dcd6', '&:hover .t': { textDecoration: 'underline' } }}>
            <Box><Typography className="t" sx={{ fontWeight: 600, color: 'primary.dark' }}>{x.title}</Typography><Typography variant="body2" color="text.secondary">{x.about}</Typography></Box>
            <ArrowForward fontSize="small" sx={{ color: 'primary.main' }} />
          </ButtonBase>
        ))}
      </Box>
    </Box>
  );
};

/** Where to go and what needs attention in the chosen area. Everything known about one place is on its area profile. */
const OverviewPage: React.FC = () => {
  const scope = useScope();
  const me = useMe();
  const { data, loading, error } = useNdiQuery<Overview>(`/analytics/overview${qs({ ...scope.params, period: scope.period })}`);
  const [theme, setTheme] = useState('capital');
  const [about, setAbout] = useState(false);
  const navigate = useNavigate();
  const name = useName();
  if (loading && !data) return <Loading />;
  if (!data) return <ErrorNote error={error} />;
  const k = data.kpi;
  const flagged = data.alerts.open_flags.reduce((n, f) => n + Number(f.n), 0);
  const waiting = ([
    [t('Quality flags to check'), flagged, '/ndi/admin?tab=flags'],
    [t('Records awaiting verification'), data.alerts.awaiting_verification, '/ndi/records?status=unverified'],
    [t('Indicators out of date'), data.alerts.stale_indicators, '/ndi/reports?tab=quality'],
    [t('Proposed links awaiting the steward'), data.alerts.pending_mappings, '/ndi/admin?tab=mappings'],
  ] as [string, number, string][]).filter(([, n]) => Number(n) > 0);

  return (
    <Box>
      <PageHead title={t('Home')} here={name(data.area)} crumbs={scope.breadcrumb.map(b => [name(b), `/ndi?level=${b.level}&code=${b.code}`] as [string, string])}
        note={data.area.level === 'gn' ? t('You are looking at {0}, a GN division.', [name(data.area)]) : t('You are looking at {0}, with {1} GN divisions. These are the smallest areas with their own figures.', [name(data.area), num(data.area.gn_count)])}>
        {data.area.level !== 'national' && <Button variant="contained" component={RouterLink} to={`/ndi/area?level=${data.area.level}&code=${data.area.code}`}>{t('Open the full profile')}</Button>}
      </PageHead>
      <ErrorNote error={error} />

      <Tasks />
      <AreaMeasures level={data.area.level} code={data.area.code} period={scope.period} onSelect={(l, c) => scope.setArea(l, c)} />
      <WorthKnowing />

      {can(me, 'view') && (
        <Grid container spacing={2.5} sx={{ mb: 2.5 }}>
          <Grid item xs={12} md={6}>
            <Paper variant="outlined" sx={{ p: { xs: 2, md: 2.5 }, height: '100%' }}>
              <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('Waiting to be checked')}</Typography>
              {!waiting.length && <Typography variant="body2" color="text.secondary">{t('Nothing is waiting in this area.')}</Typography>}
              {waiting.map(([text, n, to]) => (
                <Stack key={text} component={RouterLink} to={to} direction="row" spacing={2} alignItems="baseline" sx={{ py: 1, borderTop: 1, borderColor: 'divider', color: 'inherit', textDecoration: 'none', '&:hover .t': { textDecoration: 'underline' } }}>
                  <Typography className="t" variant="body2" sx={{ flex: 1 }}>{text}</Typography>
                  <Typography variant="body2" sx={{ ...tab, fontWeight: 600 }}>{num(n)}</Typography>
                </Stack>
              ))}
            </Paper>
          </Grid>
          <Grid item xs={12} md={6}>
            <Paper variant="outlined" sx={{ p: { xs: 2, md: 2.5 }, height: '100%' }}>
              <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('Recent updates')}</Typography>
              {data.recent.length === 0 && <Typography variant="body2" color="text.secondary">{t('Nobody has entered or verified data here yet. Bulk imports are not listed.')}</Typography>}
              {data.recent.map((r, i) => (
                <Box key={i} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
                  <Typography variant="body2">{[r.indicator_name ?? r.indicator_code, r.gn_name].filter(Boolean).join(' · ')}: {r.from_status ? `${human(r.from_status)} → ` : ''}{human(r.to_status)}</Typography>
                  <Typography variant="caption" color="text.secondary">{[r.actor_name, when(r.created_at)].filter(Boolean).join(' · ')}</Typography>
                </Box>
              ))}
            </Paper>
          </Grid>
        </Grid>
      )}

      <Findings compact />

      <Section title={t('Browse by theme')}>
        <Tabs value={theme} onChange={(_, v) => setTheme(v)} variant="scrollable" sx={{ mb: 1.5 }}>
          <Tab value="capital" label={t('Eight Capitals')} /><Tab value="pillar" label={t('Six Development Pillars')} /><Tab value="sdg" label={t('Sustainable Development Goals')} />
        </Tabs>
        {theme === 'capital' && <FrameworkGrid rows={data.capitals} type="capital" />}
        {theme === 'pillar' && <FrameworkGrid rows={data.pillars} type="pillar" />}
        {theme === 'sdg' && (
          <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' }, columnGap: 4 }}>
            {data.sdg.map(g => (
              <ButtonBase key={g.id} component={RouterLink} to={`/ndi/frameworks/sdg/${g.id}`} sx={{ display: 'grid', gridTemplateColumns: '1fr 120px', gap: 2, alignItems: 'center', textAlign: 'left', py: 1, borderTop: 1, borderColor: 'divider', '&:hover .t': { textDecoration: 'underline' } }}>
                <Box><Typography className="t" variant="body2" sx={{ fontWeight: 600 }}>{g.id}. {name(g)}</Typography><Typography variant="caption" color="text.secondary">{t('{0} indicators · {1} projects', [num(g.indicators), num(g.projects)])}</Typography></Box>
                <Box><LinearProgress variant="determinate" value={share(g.mapped_targets, g.targets)} sx={{ height: 6 }} aria-label={t('Targets with linked factors')} /><Typography variant="caption" color="text.secondary">{t('{0} of {1} targets', [num(g.mapped_targets), num(g.targets)])}</Typography></Box>
              </ButtonBase>
            ))}
          </Box>
        )}
      </Section>

      <Section title={t('How complete is the data?')} action={<Button aria-expanded={about} aria-controls="ndi-about-data" endIcon={about ? <ExpandLess /> : <ExpandMore />} onClick={() => setAbout(!about)}>{about ? t('Hide') : t('Show')}</Button>}>
        <Typography variant="body2" color="text.secondary">{t('{0} of {1} divisions have data for {2}', [num(k.gn_with_data), num(k.gn_total), data.period])}</Typography>
        <Collapse in={about} unmountOnExit id="ndi-about-data">
          <Box sx={{ pt: 2.5 }}>
            <Grid container spacing={1.5} sx={{ mb: 2.5 }}>
              <Grid item xs={6} md={3}><Kpi label={t('Indicators')} value={num(k.indicators)} note={t('{0} links to Capitals, Pillars and SDG targets', [num(k.mappings_approved)])} onClick={() => navigate(`/ndi/area?level=${data.area.level}&code=${data.area.code}`)} /></Grid>
              <Grid item xs={6} md={3}><Kpi label={t('GN coverage')} value={pct(share(k.gn_with_data, k.gn_total))} note={t('{0} of {1} divisions have data for {2}', [num(k.gn_with_data), num(k.gn_total), data.period])} onClick={() => navigate('/ndi/geography')} /></Grid>
              <Grid item xs={6} md={3}><Kpi label={t('Active plans')} value={num(k.plans_active)} note={t('{0} projects, {1} · {2} active CDCs', [num(k.projects_active), money(k.projects_budget), num(k.cdcs_active)])} onClick={() => navigate('/ndi/plans')} /></Grid>
              <Grid item xs={6} md={3}><Kpi label={t('Verified records')} value={pct(share(k.verified_observations, k.observations))} note={t('{0} of {1}', [num(k.verified_observations), num(k.observations)])} onClick={() => navigate('/ndi/records?status=unverified')} /></Grid>
            </Grid>
            {data.child_level && <RegionCoverage level={data.area.level} code={data.area.code} childLevel={data.child_level} regions={data.regions} period={data.period} onSelect={(l, c) => scope.setArea(l, c)} />}
            <Box sx={{ mt: 3 }}>
              <Typography component="h3" sx={{ fontWeight: 600 }}>{t('Largest data gaps')}</Typography>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('Indicators with the lowest national coverage for {0}. Missing data is kept apart from performance.', [data.period])}</Typography>
              {data.gaps.map(gap => (
                <Stack key={gap.id} component={RouterLink} to={`/ndi/geography?indicator=${gap.id}`} direction="row" alignItems="center" spacing={2} sx={{ py: 1, borderTop: 1, borderColor: 'divider', color: 'inherit', textDecoration: 'none', '&:hover .t': { textDecoration: 'underline' } }}>
                  <Typography className="t" variant="body2" sx={{ flex: 1 }}>{name(gap)}</Typography>
                  <Box sx={{ width: { xs: 80, sm: 160 } }}><LinearProgress variant="determinate" value={Number(gap.coverage_pct)} aria-label={t('Coverage')} /></Box>
                  <Typography variant="body2" sx={{ ...tab, width: 64, textAlign: 'right' }}>{pct(gap.coverage_pct)}</Typography>
                </Stack>
              ))}
            </Box>
          </Box>
        </Collapse>
      </Section>
    </Box>
  );
};
export default OverviewPage;
