import React, { useEffect, useMemo, useState } from 'react';
import { Link as RouterLink, useNavigate, useSearchParams } from 'react-router-dom';
import { Autocomplete, Box, Button, Chip, Collapse, Grid, Link, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { TuneOutlined } from '@mui/icons-material';
import { AreaResult, GeoLevel, Indicator, LEVEL_LABEL, SECTIONS, qs, useNdiQuery } from '../api';
import { DataState, ErrorNote, Loading, PageHead, Quality, Section, SortCell, fmt, human, num, pct, sorted, useName, useSorter, when } from '../ui';
import { frameworkName, stored, t } from '../i18n';
import { useScope } from '../Scope';
import ChoroplethMap from '../components/ChoroplethMap';
import CompareAreas from '../components/CompareAreas';
import TrendChart from '../components/TrendChart';
import { Pick } from '../components/RegisterDialogs';

interface IndicatorResponse {
  indicator: Indicator; period: string | null; basis: string; stale: boolean;
  area: AreaResult & { level: GeoLevel; code: string };
  child_level: GeoLevel | null;
  children: (AreaResult & { level: GeoLevel; code: string; name_en: string; name_si: string | null; name_ta: string | null; gn_count: number })[];
  series: (AreaResult & { period: string })[];
  rule?: { version: number; approval_status: string; approved_by_name: string | null; approved_at: string | null } | null;
  sources: { source: string; method: string; records: number; verified: number; first_collected: string | null; last_collected: string | null; last_updated: string }[];
}

const GeographyPage: React.FC = () => {
  const [params, setParams] = useSearchParams();
  const scope = useScope();
  const navigate = useNavigate();
  const name = useName();
  // A GN division has nothing below it: choosing one opens its profile; a larger area opens on the map (UI/UX §7).
  const choose = (l: GeoLevel, c: string) => (l === 'gn' ? navigate(`/ndi/area?level=gn&code=${c}`) : scope.setArea(l, c));
  const set = (patch: Record<string, string | null>, replace = false) => {
    const next = new URLSearchParams(params);
    Object.entries(patch).forEach(([k, v]) => (v ? next.set(k, v) : next.delete(k)));
    setParams(next, { replace });
  };
  const basis = params.get('basis') || 'all';
  const sorter = useSorter();
  const indicators = useNdiQuery<Indicator[]>('/indicators');
  const frameworks = useNdiQuery<any>('/frameworks');
  const [filter, setFilter] = useState({ capital_id: '', pillar_id: '' });
  const list = (indicators.data ?? []).filter(i => i.aggregation !== 'none' && (!filter.capital_id || String(i.capital_id) === filter.capital_id) && (!filter.pillar_id || String(i.pillar_id) === filter.pillar_id))
    .sort((a, b) => Number(!!b.has_data) - Number(!!a.has_data));
  const indicatorId = params.get('indicator') || String((list.find(i => i.code === 'POP_TOTAL') ?? list[0])?.id ?? '');
  const [filters, setFilters] = useState(basis !== 'all');
  const active = [filter.capital_id, filter.pillar_id, basis !== 'all'].filter(Boolean).length;
  const result = useNdiQuery<IndicatorResponse>(indicatorId ? `/analytics/indicators/${indicatorId}${qs({ ...scope.params, period: scope.period, basis })}` : null);
  useEffect(() => { if (!params.get('indicator') && indicatorId) set({ indicator: indicatorId }, true); }, [indicatorId]); // eslint-disable-line react-hooks/exhaustive-deps
  const d = result.data;
  const indicator = d?.indicator;
  const [view, setView] = useState<'map' | 'table' | 'compare'>('map');
  const max = useMemo(() => Math.max(0, ...(d?.children ?? []).map(c => (c.state === 'value' ? c.value ?? 0 : 0))), [d]);
  const title = scope.unit ? name(scope.unit) : '';
  const drawn = (d?.series ?? []).filter(s => s.state === 'value' && typeof s.value === 'number');

  return (
    <Box>
      <PageHead title={t('Map and comparison')} note={t('Choose what to measure, then select an area to go inside it.')}>
        <Button variant="outlined" component={RouterLink} to={`/ndi/area?level=${scope.level}&code=${scope.code}`}>{t('Area profile')}</Button>
      </PageHead>
      <Paper variant="outlined" sx={{ p: 2, mb: 2.5 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }}>
          <Autocomplete size="small" options={list} loading={indicators.loading} value={indicators.data?.find(i => String(i.id) === indicatorId) ?? null} sx={{ flex: 1, maxWidth: { sm: 560 } }}
            getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.id === b.id} groupBy={i => (i.has_data ? SECTIONS[i.profile_section ?? ''] ?? human('unassigned') : t('No figures yet'))}
            renderOption={(props, i) => <li {...props} key={i.id}>{name(i)}</li>} onChange={(_, v) => set({ indicator: v ? String(v.id) : null })} renderInput={p => <TextField {...p} label={t('What to measure')} />} />
          <Button sx={{ alignSelf: { xs: 'flex-start', sm: 'center' } }} startIcon={<TuneOutlined />} aria-expanded={filters} aria-controls="ndi-map-filters" onClick={() => setFilters(!filters)}>{active ? t('Filters ({0})', [active]) : t('Filters')}</Button>
        </Stack>
        <Collapse in={filters} id="ndi-map-filters">
          <Grid container spacing={1.5} alignItems="center" sx={{ pt: 2 }}>
            <Grid item xs={12} sm={4}><Pick label={t('Capital')} value={filter.capital_id} empty={t('All')} options={Object.fromEntries((frameworks.data?.capitals ?? []).map((c: any) => [String(c.id), frameworkName(c, 'capital')]))} onChange={v => setFilter({ ...filter, capital_id: v })} /></Grid>
            <Grid item xs={12} sm={4}><Pick label={t('Pillar')} value={filter.pillar_id} empty={t('All')} options={Object.fromEntries((frameworks.data?.pillars ?? []).map((c: any) => [String(c.id), frameworkName(c, 'pillar')]))} onChange={v => setFilter({ ...filter, pillar_id: v })} /></Grid>
            <Grid item xs={12} sm={4}>
              <ToggleButtonGroup size="small" exclusive fullWidth value={basis} onChange={(_, v) => v && set({ basis: v })} aria-label={t('Which records count')}>
                <ToggleButton value="all">{t('All data')}</ToggleButton><ToggleButton value="verified">{t('Verified only')}</ToggleButton>
              </ToggleButtonGroup>
            </Grid>
          </Grid>
        </Collapse>
      </Paper>

      <ErrorNote error={indicators.error || result.error} />
      {indicators.data && !list.length && <Typography color="text.secondary">{t('No indicator matches. Clear the Capital or Pillar filter.')}</Typography>}
      {result.loading && !d && <Loading />}

      {d && indicator && (
        <>
          <Section title={view === 'compare' ? t('Compare areas') : d.child_level ? t('{0}: by {1}', [title, LEVEL_LABEL[d.child_level]]) : title} action={
            <ToggleButtonGroup size="small" exclusive value={view} onChange={(_, v) => v && setView(v)} aria-label={t('View')}>
              <ToggleButton value="map">{t('Map')}</ToggleButton><ToggleButton value="table">{t('Table')}</ToggleButton><ToggleButton value="compare">{t('Compare')}</ToggleButton>
            </ToggleButtonGroup>}>
            {view === 'map' && <ChoroplethMap layers level={scope.level} code={scope.code} childLevel={d.child_level} unit={indicator.unit} valueType={indicator.value_type} onSelect={choose} frameworks={frameworks.data} period={d.period}
              children={d.child_level ? d.children : [{ ...d.area, name_en: scope.unit?.name_en ?? '', name_si: scope.unit?.name_si ?? null, name_ta: scope.unit?.name_ta ?? null }]} />}
            {view === 'compare' && <CompareAreas indicatorId={indicatorId} basis={basis} unit={indicator.unit} valueType={indicator.value_type} />}
            {view === 'table' && (
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><SortCell sorter={sorter} id="name">{LEVEL_LABEL[d.child_level ?? scope.level]}</SortCell><SortCell sorter={sorter} id="value" sx={{ width: '38%' }}>{t('Value')}</SortCell><SortCell sorter={sorter} id="coverage" align="right">{t('Coverage')}</SortCell><SortCell sorter={sorter} id="verified" align="right">{t('Verified')}</SortCell></TableRow></TableHead>
                  <TableBody>
                    {sorted(d.child_level ? d.children : [], sorter, { name, value: c => (c.state === 'value' ? c.value : null), coverage: c => c.coverage_pct, verified: c => c.verified_share }).map(c => (
                      <TableRow key={c.code} hover>
                        <TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => choose(c.level, c.code)}>{name(c)}</Link></TableCell>
                        <TableCell>
                          {c.state === 'value' && typeof c.value === 'number' && !c.distribution ? (
                            <Stack direction="row" spacing={1} alignItems="center">
                              <Box sx={{ height: 8, bgcolor: 'primary.main', opacity: c.verified_share ? 1 : 0.45, width: `${max ? Math.max(2, (78 * c.value) / max) : 0}%` }} />
                              <Typography variant="body2" sx={{ whiteSpace: 'nowrap' }}>{fmt(c.value, indicator.unit, indicator.value_type)}</Typography>
                            </Stack>
                          ) : <DataState dense result={c} unit={indicator.unit} valueType={indicator.value_type} options={indicator.options} />}
                        </TableCell>
                        <TableCell align="right">{pct(c.coverage_pct)}</TableCell>
                        <TableCell align="right">{pct(c.verified_share)}</TableCell>
                      </TableRow>
                    ))}
                    {!d.child_level && <TableRow><TableCell>{title}</TableCell><TableCell><DataState dense result={d.area} unit={indicator.unit} valueType={indicator.value_type} options={indicator.options} /></TableCell><TableCell align="right">{pct(d.area.coverage_pct)}</TableCell><TableCell align="right">{pct(d.area.verified_share)}</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            )}
          </Section>
          <Grid container spacing={2} sx={{ mb: 2.5 }}>
            <Grid item xs={12} md={5}>
              <Paper variant="outlined" sx={{ p: 2.5, height: '100%' }}>
                <Typography variant="body2" color="text.secondary">{name(indicator)} · {title} · {d.period ?? '—'}</Typography>
                <Stack direction="row" spacing={1} alignItems="center" sx={{ my: 1 }}><DataState result={d.area} unit={indicator.unit} valueType={indicator.value_type} options={indicator.options} />{d.stale && <Chip size="small" color="warning" variant="outlined" label={human('stale')} />}</Stack>
                <Quality result={d.area} />
                {indicator.definition && <Typography variant="body2" sx={{ mt: 1.5 }}>{stored(indicator.definition)}</Typography>}
                {d.rule && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>{d.rule.approval_status === 'approved' ? t('Calculation rule {0}, approved by {1}', [d.rule.version, d.rule.approved_by_name ?? '—']) : t('Calculation rule {0}, not approved by the data steward yet', [d.rule.version])}</Typography>}
                {d.sources.length > 0 && <Typography variant="subtitle2" sx={{ mt: 2 }}>{t('Sources')}</Typography>}
                {d.sources.map((s, i) => <Typography key={i} variant="caption" color="text.secondary" component="div">{s.source}: {t('{0} records, {1} verified, updated {2}', [num(s.records), num(s.verified), when(s.last_updated)])}</Typography>)}
                <Button component={RouterLink} size="small" sx={{ mt: 1, px: 0 }} to={`/ndi/records${qs({ indicator_id: indicator.id, period: d.period, level: scope.level, code: scope.code })}`}>{t('Open the records behind this figure')}</Button>
              </Paper>
            </Grid>
            <Grid item xs={12} md={7}>
              <Paper variant="outlined" sx={{ p: 2.5, height: '100%' }}>
                <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('Change over time')}</Typography>
                {drawn.length > 1 && <TrendChart title={t('{0} over time', [name(indicator)])} periods={d.series.map(s => s.period)} series={[{ id: 'area', name: title, values: d.series.map(s => (s.state === 'value' ? s.value ?? null : null)) }]} unit={indicator.unit} valueType={indicator.value_type} />}
                <Table size="small">
                  <TableHead><TableRow><TableCell>{t('Period')}</TableCell><TableCell>{t('Value')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell></TableRow></TableHead>
                  <TableBody>{d.series.map(s => <TableRow key={s.period} selected={s.period === d.period}><TableCell>{s.period}</TableCell><TableCell><DataState dense result={s} unit={indicator.unit} valueType={indicator.value_type} options={indicator.options} /></TableCell><TableCell align="right">{pct(s.coverage_pct)}</TableCell></TableRow>)}</TableBody>
                </Table>
                {!d.series.length && <Typography variant="body2" color="text.secondary" sx={{ py: 2 }}>{t('No period has data yet.')}</Typography>}
                {d.series.length === 1 && <Typography variant="caption" color="text.secondary">{t('A line appears once a second period has data.')}</Typography>}
              </Paper>
            </Grid>
          </Grid>
        </>
      )}
    </Box>
  );
};
export default GeographyPage;
