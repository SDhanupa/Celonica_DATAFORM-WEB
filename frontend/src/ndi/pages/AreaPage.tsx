import React, { useState } from 'react';
import { Link as RouterLink, useSearchParams } from 'react-router-dom';
import { Box, Button, ButtonBase, Grid, Link, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, Typography } from '@mui/material';
import { GeoUnit, LEVEL_LABEL, Option, SECTIONS, qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, GeoPicker, Kpi, Loading, PageHead, Section, SortCell, fmt, human, money, num, pct, shares, sorted, useName, useSorter } from '../ui';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { config, t } from '../i18n';
import Findings from '../components/Findings';

interface Figure {
  id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; unit: string | null; value_type: string; direction: string; profile_section: string | null; options: Option[] | null;
  category_en: string | null; category_si: string | null; category_ta: string | null; value: number | null; distribution: Record<string, number> | null; coverage_pct: number; verified_share: number | null;
  period: string; previous: { period: string; value: number } | null;
}
interface Area {
  unit: GeoUnit; period: string | null; figures: Figure[]; withheld: number; risk_period: string | null;
  services: { section: string; asset_type: string; assets: number; working: number; divisions: number; served: number }[];
  risks: { hazard_type: string; divisions: number; severe: number; households: string | null; without_action: number }[];
  organizations: { org_type: string; total: number; active: number; members: string | null; divisions: number }[];
  cdcs: Record<string, number>; plans: Record<string, number>; profiles: Record<string, number>;
}
interface Land { kind: string; records: number; ha: number; verified_ha: number; overlap_ha: number; not_drawn: number }
const right = { fontVariantNumeric: 'tabular-nums' as const };

/** Asks for the place first, so this page never opens on the same country figures as the home page. */
const ChooseArea: React.FC = () => {
  const scope = useScope();
  const name = useName();
  const geo = useNdiQuery<{ children: GeoUnit[] }>('/geo?level=national');
  const row = (key: string, text: string, note: string, go: () => void) => (
    <ButtonBase key={key} onClick={go} sx={{ display: 'flex', justifyContent: 'space-between', gap: 2, textAlign: 'left', py: 1.5, px: 0.5, borderTop: 1, borderColor: 'divider', '&:hover .t': { textDecoration: 'underline' } }}>
      <Typography className="t" sx={{ fontWeight: 600, color: 'primary.dark' }}>{text}</Typography><Typography variant="body2" color="text.secondary">{note}</Typography>
    </ButtonBase>
  );
  return (
    <Box>
      <PageHead title={t('Area profile')} note={t('Everything known about one place: its people, resources, risks, organisations, land, plans and projects.')} />
      <Section title={t('Which area do you want to see?')}>
        <Box sx={{ maxWidth: 480, mb: 3 }}><GeoPicker value={null} label={t('Type the name of a village, town or district')} onChange={v => v && scope.setArea(v.level, v.code)} /></Box>
        <Typography variant="h6" component="h3" sx={{ mb: 1 }}>{t('Or choose a province')}</Typography>
        <ErrorNote error={geo.error} />
        {geo.loading && !geo.data && <Loading />}
        <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' }, columnGap: 4 }}>
          {geo.data?.children.map(p => row(p.code, name(p), t('{0} GN divisions', [num(p.gn_count)]), () => scope.setArea(p.level, p.code)))}
          {row('LK', t('Whole country'), '', () => scope.setArea('national', 'LK'))}
        </Box>
      </Section>
    </Box>
  );
};

/** One area at any level, from a GN division to the country: the same layout everywhere, so levels can be compared (UI/UX §7). */
const Profile: React.FC = () => {
  const scope = useScope();
  const me = useMe();
  const name = useName();
  const { data, loading, error } = useNdiQuery<Area>(`/area/${scope.level}/${encodeURIComponent(scope.code)}${qs({ period: scope.period })}`);
  const money_ = useNdiQuery<any>(`/projects/portfolio${qs(scope.params)}`);
  const land = useNdiQuery<{ land: Land[]; risk_period: string | null; hazards: Land[] }>(`/map/land${qs({ ...scope.params, period: scope.period })}`);
  const [section, setSection] = useState('');
  const sorter = useSorter();
  if (loading && !data) return <Loading />;
  if (!data) return <ErrorNote error={error} />;
  const { unit } = data;
  const gn = unit.level === 'gn';
  const sections = Array.from(new Set(data.figures.map(f => f.profile_section ?? 'unassigned')));
  const order = Object.keys(SECTIONS);
  sections.sort((a, b) => (order.indexOf(a) + 1 || 99) - (order.indexOf(b) + 1 || 99));
  const current = sections.includes(section) ? section : sections[0];
  const rows = sorted(data.figures.filter(f => (f.profile_section ?? 'unassigned') === current), sorter, { name, value: f => f.value, change: f => (f.previous && f.value !== null ? f.value - f.previous.value : null), coverage: f => f.coverage_pct, verified: f => f.verified_share });
  const n = (map: Record<string, number>, ...keys: string[]) => keys.reduce((s, k) => s + Number(map[k] ?? 0), 0);
  const done = n(data.profiles, 'verified'), begun = n(data.profiles, 'draft', 'submitted', 'community_validated', 'verified', 'needs_correction');
  const total = money_.data?.total;
  const change = (f: Figure) => {
    if (!f.previous || f.value === null) return '—';
    const d = f.value - f.previous.value;
    return `${d > 0 ? '+' : ''}${num(d)} (${f.previous.period})`;
  };

  return (
    <Box>
      <PageHead title={t('Area profile: {0}', [name(unit)])} here={name(unit)} crumbs={[[t('Area profile')], ...scope.breadcrumb.filter(b => b.level !== 'national').map(b => [name(b), `/ndi/area?level=${b.level}&code=${b.code}`] as [string, string])]}
        note={gn ? `${LEVEL_LABEL.gn} · ${unit.code}` : `${LEVEL_LABEL[unit.level]} · ${t('{0} GN divisions', [num(unit.gn_count)])}`}>
        <Button variant="outlined" component={RouterLink} to={`/ndi/geography?level=${unit.level}&code=${unit.code}`}>{t('Open on the map')}</Button>
        {gn && <Button variant="outlined" component={RouterLink} to={`/ndi/reports?tab=build&kind=village&id=${unit.code}`}>{t('Village report')}</Button>}
        {gn && config().public_portal && <Button variant="outlined" href={`/village/${unit.code}`} target="_blank" rel="noopener">{t('Public page')}</Button>}
        {gn && can(me, 'submit') && <Button variant="contained" component={RouterLink} to={`/ndi/profile?level=gn&code=${unit.code}`}>{t('Enter data')}</Button>}
      </PageHead>
      <ErrorNote error={error} />

      <Section title={t('Figures')}>
        {!data.figures.length ? <Empty>{t('No figures for this area up to {0}.', [data.period])}</Empty> : (
          <>
            <Tabs value={current} onChange={(_, v) => setSection(v)} variant="scrollable" sx={{ mb: 1, borderBottom: 1, borderColor: 'divider' }}>{sections.map(s => <Tab key={s} value={s} label={human(s)} />)}</Tabs>
            <TableContainer>
              <Table size="small">
                <TableHead><TableRow><SortCell sorter={sorter} id="name">{t('Indicator')}</SortCell><SortCell sorter={sorter} id="value" align="right">{t('Value')}</SortCell><SortCell sorter={sorter} id="change" align="right">{t('Change since')}</SortCell>{!gn && <SortCell sorter={sorter} id="coverage" align="right">{t('Coverage')}</SortCell>}<SortCell sorter={sorter} id="verified" align="right">{t('Verified')}</SortCell></TableRow></TableHead>
                <TableBody>
                  {rows.map(f => (
                    <TableRow key={f.id} hover>
                      <TableCell><Link component={RouterLink} to={`/ndi/geography?indicator=${f.id}&level=${unit.level}&code=${unit.code}`} underline="hover" color="inherit">{name(f)}</Link>{f.category_en && <Typography variant="caption" color="text.secondary" component="div">{name({ name_en: f.category_en, name_si: f.category_si, name_ta: f.category_ta })}</Typography>}</TableCell>
                      <TableCell align="right" sx={right}>{f.distribution ? shares(f.distribution, f.options) : gn && f.value_type === 'boolean' ? human(f.value ? 'yes' : 'no') : fmt(f.value, f.unit, f.value_type)}{f.period !== data.period && <Typography variant="caption" color="warning.dark" component="div">{f.period}</Typography>}</TableCell>
                      <TableCell align="right" sx={right}>{change(f)}</TableCell>
                      {!gn && <TableCell align="right" sx={right}>{pct(f.coverage_pct)}</TableCell>}
                      <TableCell align="right" sx={right}>{gn ? human(f.verified_share ? 'yes' : 'no') : pct(f.verified_share)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </TableContainer>
          </>
        )}
        {data.withheld > 0 && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>{t('{0} more indicators have data here that is outside your access.', [num(data.withheld)])}</Typography>}
      </Section>

      <Grid container spacing={1.5} sx={{ mb: 2.5 }}>
        <Grid item xs={6} md={3}><Kpi label={gn ? t('Village profile, {0}', [data.period]) : t('Village profiles verified, {0}', [data.period])} value={gn ? human(Object.keys(data.profiles)[0] ?? 'not_collected') : `${num(done)} / ${num(unit.gn_count)}`} note={gn ? undefined : t('{0} started', [num(begun)])} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Active CDCs')} value={num(n(data.cdcs, 'active'))} note={gn ? undefined : t('one expected in each of {0} GN divisions', [num(unit.gn_count)])} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Village Development Plans')} value={num(n(data.plans, 'approved', 'active', 'closed'))} note={n(data.plans, 'draft', 'community_validated', 'submitted') ? t('{0} in preparation', [num(n(data.plans, 'draft', 'community_validated', 'submitted'))]) : t('approved')} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Projects')} value={num(total?.projects)} note={total && Number(total.projects) ? t('{0} budgeted here, {1} spent', [money(total.budget), money(total.spent)]) : undefined} /></Grid>
      </Grid>

      <Grid container spacing={2.5}>
        <Grid item xs={12} lg={6}>
          <Section title={t('Resources and services')}>
            {!data.services.length ? <Empty>{t('Nothing is registered here yet.')}</Empty> : (
              <TableContainer><Table size="small">
                <TableHead><TableRow><TableCell>{t('Type')}</TableCell><TableCell align="right">{t('Registered')}</TableCell><TableCell align="right">{t('Working')}</TableCell><TableCell align="right">{gn ? t('Serves this division') : t('Divisions served')}</TableCell></TableRow></TableHead>
                <TableBody>{data.services.map(s => (
                  <TableRow key={`${s.section}${s.asset_type}`}><TableCell>{human(s.asset_type, 'type')}<Typography variant="caption" color="text.secondary" component="div">{human(s.section)}</Typography></TableCell><TableCell align="right" sx={right}>{num(s.assets)}</TableCell><TableCell align="right" sx={right}>{num(s.working)}</TableCell>
                    <TableCell align="right" sx={right}>{gn ? human(s.served ? 'yes' : 'no') : `${num(s.served)} (${pct(unit.gn_count ? (100 * s.served) / unit.gn_count : null)})`}</TableCell></TableRow>
                ))}</TableBody>
              </Table></TableContainer>
            )}
          </Section>
        </Grid>
        <Grid item xs={12} lg={6}>
          <Section title={data.risk_period ? t('Risks, {0}', [data.risk_period]) : t('Risks')}>
            {!data.risks.length ? <Empty>{t('No hazards are recorded here yet.')}</Empty> : (
              <TableContainer><Table size="small">
                <TableHead><TableRow><TableCell>{t('Hazard')}</TableCell>{!gn && <TableCell align="right">{t('Divisions')}</TableCell>}<TableCell align="right">{t('High or critical')}</TableCell><TableCell align="right">{t('Households exposed')}</TableCell><TableCell align="right">{t('No action yet')}</TableCell></TableRow></TableHead>
                <TableBody>{data.risks.map(r => (
                  <TableRow key={r.hazard_type}><TableCell>{human(r.hazard_type)}</TableCell>{!gn && <TableCell align="right" sx={right}>{num(r.divisions)}</TableCell>}<TableCell align="right" sx={right}>{gn ? human(r.severe ? 'yes' : 'no') : num(r.severe)}</TableCell><TableCell align="right" sx={right}>{num(r.households)}</TableCell><TableCell align="right" sx={{ ...right, color: r.without_action ? 'warning.dark' : undefined }}>{num(r.without_action)}</TableCell></TableRow>
                ))}</TableBody>
              </Table></TableContainer>
            )}
          </Section>
          <Section title={t('Community organisations')}>
            {!data.organizations.length ? <Empty>{t('No organisations are registered here yet.')}</Empty> : (
              <TableContainer><Table size="small">
                <TableHead><TableRow><TableCell>{t('Type')}</TableCell><TableCell align="right">{t('Registered')}</TableCell><TableCell align="right">{t('Active')}</TableCell><TableCell align="right">{t('Members')}</TableCell></TableRow></TableHead>
                <TableBody>{data.organizations.map(o => <TableRow key={o.org_type}><TableCell>{human(o.org_type, 'org')}</TableCell><TableCell align="right" sx={right}>{num(o.total)}</TableCell><TableCell align="right" sx={right}>{num(o.active)}</TableCell><TableCell align="right" sx={right}>{num(o.members)}</TableCell></TableRow>)}</TableBody>
              </Table></TableContainer>
            )}
          </Section>
        </Grid>
      </Grid>
      <Section title={t('Measured land and hazard areas')}>
        <ErrorNote error={land.error} />
        {land.data && !land.data.land.length && !land.data.hazards.length && <Empty>{gn ? t('No area has been drawn here yet. Open a resource or a hazard of this division and choose "Draw its area on the map".') : t('No area has been drawn here yet. Farmland, water and hazard zones appear once they are drawn in a GN division.')}</Empty>}
        <Grid container spacing={3}>
          {([[t('Land'), land.data?.land ?? [], 'type'], [t('Hazard areas, {0}', [land.data?.risk_period ?? '—']), land.data?.hazards ?? [], undefined]] as [string, Land[], string | undefined][]).filter(([, list]) => list.length).map(([title, list, group]) => (
            <Grid item xs={12} lg={6} key={title}>
              <TableContainer><Table size="small">
                <TableHead><TableRow><TableCell>{title}</TableCell><TableCell align="right">{t('Hectares')}</TableCell><TableCell align="right">{t('Verified')}</TableCell><TableCell align="right">{t('Records')}</TableCell></TableRow></TableHead>
                <TableBody>{list.map(x => (
                  <TableRow key={x.kind}><TableCell>{human(x.kind, group)}{x.overlap_ha > 0 && <Typography variant="caption" color="warning.dark" component="div">{t('{0} ha claimed by more than one record, counted once', [num(x.overlap_ha)])}</Typography>}</TableCell>
                    <TableCell align="right" sx={right}>{num(x.ha)}</TableCell><TableCell align="right" sx={right}>{num(x.verified_ha)}</TableCell><TableCell align="right" sx={right}>{num(x.records)}{x.not_drawn > 0 && <Typography variant="caption" color="text.secondary" component="div">{t('{0} without an outline', [num(x.not_drawn)])}</Typography>}</TableCell></TableRow>
                ))}</TableBody>
              </Table></TableContainer>
            </Grid>
          ))}
        </Grid>
      </Section>
      <Findings compact />
    </Box>
  );
};

const AreaPage: React.FC = () => {
  const named = useSearchParams()[0].has('level');
  return useScope().level === 'national' && !named ? <ChooseArea /> : <Profile />;
};
export default AreaPage;
