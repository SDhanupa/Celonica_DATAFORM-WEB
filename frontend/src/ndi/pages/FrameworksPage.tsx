import React from 'react';
import { Link as RouterLink, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { Box, Button, Grid, Link, Paper, Stack, Tab, Tabs, Typography } from '@mui/material';
import { useNdiQuery } from '../api';
import { ErrorNote, Loading, MappingBadge, PageHead, Section, StatusChip, fmt, money, num, pct, useName } from '../ui';
import { frameworkName, label, stored, t } from '../i18n';
import SdgMonitoring from '../components/SdgMonitoring';

type Kind = 'capital' | 'pillar' | 'sdg';
const line = { py: 1.25, borderTop: 1, borderColor: 'divider' };

/** One Capital, Pillar or goal: the indicators, factors and projects linked to it (UI/UX §6). */
const FrameworkDetail: React.FC<{ type: Kind; id: string }> = ({ type, id }) => {
  const navigate = useNavigate();
  const name = useName();
  const { data, loading, error } = useNdiQuery<any>(`/analytics/frameworks/${type}/${id}`);
  const targets = useNdiQuery<any[]>(type === 'sdg' ? `/frameworks/sdg/${id}/targets` : null);
  if (loading && !data) return <Loading />;
  if (!data) return <ErrorNote error={error} />;
  return (
    <Box>
      <PageHead title={type === 'sdg' ? `${id}. ${name(data.item)}` : frameworkName(data.item, type)} note={stored(data.item.description)} crumbs={[[t('Capitals, Pillars and SDGs'), `/ndi/frameworks?tab=${type}`]]}>
        <Button variant="outlined" component={RouterLink} to={`/ndi/reports?kind=${type}&id=${id}`}>{t('Report')}</Button>
      </PageHead>
      <Section title={t('Indicators')}>
        {data.period && <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('Whole country, {0}', [data.period])}</Typography>}
        {!data.indicators.length && <Typography color="text.secondary">{t('No indicator belongs here yet.')}</Typography>}
        {data.indicators.map((i: any) => (
          <Stack key={i.id} direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={line} alignItems={{ sm: 'center' }}>
            <Link component={RouterLink} color="inherit" underline="hover" to={`/ndi/geography?indicator=${i.id}`} sx={{ flex: 1 }}>{name(i)}</Link>
            <Box sx={{ minWidth: 220, textAlign: { sm: 'right' } }}>
              {i.restricted ? <Typography variant="body2" color="text.secondary">{label('restricted')}</Typography>
                : i.sample_size === null ? <Typography variant="body2" color="text.secondary">{label('no_data')}</Typography>
                  : <><Typography sx={{ fontWeight: 600 }}>{fmt(i.value_numeric === null ? null : Number(i.value_numeric), i.unit, i.value_type)}</Typography>
                    <Typography variant="caption" color="text.secondary">{[t('{0} coverage', [pct(i.coverage_pct)]), i.verified_share !== null && t('{0} verified', [pct(i.verified_share)])].filter(Boolean).join(' · ')}</Typography></>}
            </Box>
          </Stack>
        ))}
      </Section>
      {type === 'sdg' && (
        <Section title={t('Targets')}>
          <ErrorNote error={targets.error} />
          {(targets.data ?? []).map(x => (
            <Box key={x.id} sx={line}>
              <Typography variant="body2"><b>{x.code}</b> {x.description_en}</Typography>
              {(x.indicators ?? []).map((si: any) => <Typography key={si.id} variant="caption" color="text.secondary" component="div">{si.code} {si.description_en}</Typography>)}
            </Box>
          ))}
        </Section>
      )}
      <Grid container spacing={2.5}>
        <Grid item xs={12} lg={7}>
          <Section title={t('Administration factors')}>
            {!data.factors.length && <Typography color="text.secondary">{t('No link has been approved yet.')}</Typography>}
            {data.factors.map((f: any) => (
              <Box key={f.id} sx={line}>
                <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
                  <Link component={RouterLink} underline="hover" to={`/ndi/explorer/${encodeURIComponent(f.ceycode)}`} sx={{ fontWeight: 600 }}>{name(f) || f.ceycode}</Link>
                  <Typography variant="caption" color="text.secondary">{[f.ceycode, f.sdg_target_code].filter(Boolean).join(' · ')}</Typography>
                  <MappingBadge relation={f.relation_type} status="approved" relevance={f.relevance} />
                </Stack>
                <Typography variant="body2" color="text.secondary">{f.rationale}</Typography>
              </Box>
            ))}
          </Section>
        </Grid>
        <Grid item xs={12} lg={5}>
          <Section title={t('Projects')}>
            {!data.projects.length && <Typography color="text.secondary">{t('No project is linked yet.')}</Typography>}
            {data.projects.map((p: any) => (
              <Stack key={p.id} direction="row" spacing={1} sx={line} alignItems="center">
                <Box sx={{ flex: 1 }}><Link component="button" underline="hover" sx={{ textAlign: 'left' }} onClick={() => navigate(`/ndi/plans?tab=projects&open=${p.id}`)}>{p.title}</Link><Typography variant="caption" color="text.secondary" component="div">{[p.code, p.budget && money(p.budget, p.currency)].filter(Boolean).join(' · ')}</Typography></Box>
                <StatusChip status={p.status} />
              </Stack>
            ))}
          </Section>
        </Grid>
      </Grid>
    </Box>
  );
};

const FrameworksPage: React.FC = () => {
  const { type, id } = useParams();
  const name = useName();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') ?? 'capital';
  const { data, error } = useNdiQuery<{ capitals: any[]; pillars: any[]; sdg_goals: any[] }>(type ? null : '/frameworks');
  if (type && id) return <FrameworkDetail key={`${type}${id}`} type={type as Kind} id={id} />;
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  const rows = tab === 'sdg' ? data.sdg_goals : tab === 'pillar' ? data.pillars : data.capitals;
  return (
    <Box>
      <PageHead title={t('Capitals, Pillars and SDGs')} note={t('The frameworks that factors, indicators, plans and projects are linked to.')} />
      <Tabs value={tab} onChange={(_, v) => setParams({ tab: v })} variant="scrollable" allowScrollButtonsMobile sx={{ mb: 2.5, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="capital" label={t('Eight Capitals')} /><Tab value="pillar" label={t('Six Pillars')} /><Tab value="sdg" label={t('17 goals')} /><Tab value="monitoring" label={t('SDG progress')} />
      </Tabs>
      {tab === 'monitoring' ? <SdgMonitoring goals={data.sdg_goals} /> : (
        <Grid container spacing={1.5}>{rows.map((r: any) => (
          <Grid item xs={12} sm={6} md={4} key={r.id}>
            <Paper variant="outlined" component={RouterLink} to={`/ndi/frameworks/${tab}/${r.id}`} sx={{ p: 2, height: '100%', display: 'block', color: 'inherit', textDecoration: 'none', '&:hover': { borderColor: 'primary.main' } }}>
              {tab !== 'sdg' && <Typography variant="caption" color="text.secondary">{[r.ref_code, stored(r.framework_version)].filter(Boolean).join(' · ')}</Typography>}
              <Typography sx={{ fontWeight: 600 }}>{tab === 'sdg' ? `${r.id}. ${name(r)}` : frameworkName(r, tab as Kind)}</Typography>
              <Typography variant="body2" color="text.secondary">{tab === 'sdg' ? t('{0} targets', [num(r.target_count)]) : stored(r.description)}</Typography>
              {tab !== 'sdg' && !r.active && <Typography variant="caption" color="text.secondary">{t('switched off')}</Typography>}
            </Paper>
          </Grid>
        ))}</Grid>
      )}
    </Box>
  );
};
export default FrameworksPage;
