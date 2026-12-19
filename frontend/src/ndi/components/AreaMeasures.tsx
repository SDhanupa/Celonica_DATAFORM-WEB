import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, ButtonBase, Grid, Typography } from '@mui/material';
import { AreaResult, GeoLevel, LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, Section, fmt, human, num, pct, useName } from '../ui';
import { t } from '../i18n';
import ChoroplethMap from './ChoroplethMap';

interface Figure { id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; unit: string | null; value_type: string; value: number | null; distribution: unknown; coverage_pct: number; period: string }
type Child = AreaResult & { level: GeoLevel; code: string; name_en: string; name_si: string | null; name_ta: string | null };
// What most people ask first about a place. Where these are missing, other figures of the area take their place.
const FIRST = ['POP_TOTAL', 'POP_AGE_0_14_SHARE', 'POP_AGE_65_PLUS_SHARE', 'POP_FEMALE_SHARE'];
const number = { fontVariantNumeric: 'tabular-nums' as const };
const valueOf = (c: Child) => (c.state === 'value' && typeof c.value === 'number' ? c.value : null);

/** The main figures of an area. The chosen one colours the map and ranks the areas inside: how much, where, and who has most. */
const AreaMeasures: React.FC<{ level: GeoLevel; code: string; period: string; onSelect: (level: GeoLevel, code: string) => void }> = ({ level, code, period, onSelect }) => {
  const name = useName();
  const area = useNdiQuery<{ figures: Figure[] }>(`/area/${level}/${encodeURIComponent(code)}${qs({ period })}`);
  const place = (f: Figure) => FIRST.indexOf(f.code) + 1 || 99;
  const measures = (area.data?.figures ?? []).filter(f => f.value !== null && !f.distribution).sort((a, b) => place(a) - place(b)).slice(0, 4);
  const [picked, setPicked] = useState('');
  const current = measures.find(f => f.code === picked) ?? measures[0];
  const within = level === 'national' ? {} : { level, code };
  const result = useNdiQuery<{ child_level: GeoLevel | null; children: Child[] }>(current ? `/analytics/indicators/${current.id}${qs({ ...within, period: current.period })}` : null);
  if (area.loading && !area.data) return <Loading />;
  if (!current) return area.error ? <ErrorNote error={area.error} /> : <Section title={t('Main figures')}><Empty>{t('No figure has been recorded for this area yet.')}</Empty></Section>;
  const below = result.data?.child_level;
  const children = result.data?.children ?? [];
  const ranked = [...children].sort((a, b) => (valueOf(b) ?? -Infinity) - (valueOf(a) ?? -Infinity));
  const max = Math.max(0, ...children.map(c => valueOf(c) ?? 0));
  const show = (v: number) => fmt(v, current.unit, current.value_type);

  return (
    <Box component="section" aria-label={t('Main figures')} sx={{ border: 1, borderColor: 'divider', bgcolor: 'background.paper', mb: 2.5 }}>
      <Box role="group" aria-label={t('Choose a figure to see on the map')} sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr 1fr', md: `repeat(${measures.length}, 1fr)` }, borderBottom: 1, borderColor: 'divider' }}>
        {measures.map(f => {
          const on = f.id === current.id;
          return (
            <ButtonBase key={f.id} aria-pressed={on} onClick={() => setPicked(f.code)} sx={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-start', justifyContent: 'flex-start', textAlign: 'left', p: { xs: 1.75, md: 2.5 }, borderBottom: 3, borderColor: on ? 'primary.main' : 'transparent', bgcolor: on ? 'primary.light' : undefined, transition: 'background-color 150ms', '&:hover': { bgcolor: on ? 'primary.light' : 'action.hover' } }}>
              <Typography variant="body2">{name(f)}</Typography>
              <Typography sx={{ ...number, fontSize: { xs: 18, md: 22 }, fontWeight: 600, lineHeight: 1.3, mt: 'auto', pt: 0.5 }}>{fmt(f.value, f.unit, f.value_type)}</Typography>
            </ButtonBase>
          );
        })}
      </Box>
      <Box sx={{ p: { xs: 2, md: 2.5 } }}>
        <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 1, justifyContent: 'space-between', alignItems: 'center', mb: 2 }}>
          <Box>
            <Typography variant="h5" component="h2">{below ? t('{0}, by {1}', [name(current), LEVEL_LABEL[below]]) : name(current)}</Typography>
            <Typography variant="body2" color="text.secondary">{t('{0} of the GN divisions reported, {1}.', [pct(current.coverage_pct), current.period])}</Typography>
          </Box>
          <Button component={RouterLink} to={`/ndi/geography${qs({ indicator: current.id, level, code })}`}>{t('See more figures')}</Button>
        </Box>
        <ErrorNote error={result.error} />
        {result.loading && !result.data && <Loading />}
        {below && (
          <Grid container spacing={3} sx={{ opacity: result.loading ? 0.6 : 1, transition: 'opacity 150ms' }}>
            <Grid item xs={12} lg={7}><ChoroplethMap plain level={level} code={code} childLevel={below} children={children} unit={current.unit} valueType={current.value_type} onSelect={onSelect} /></Grid>
            <Grid item xs={12} lg={5}>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('Highest first. Select an area to look inside it.')}</Typography>
              <Box component="ol" sx={{ m: 0, p: 0, listStyle: 'none', maxHeight: { xs: 400, md: 520 }, overflowY: 'auto' }}>
                {ranked.map(c => {
                  const v = valueOf(c);
                  return (
                    <Box component="li" key={c.code}>
                      <ButtonBase onClick={() => onSelect(below, c.code)} sx={{ display: 'block', width: '100%', textAlign: 'left', py: 1, px: 0.5, borderTop: 1, borderColor: 'divider', '&:hover': { bgcolor: 'action.hover' } }}>
                        <Box sx={{ display: 'flex', justifyContent: 'space-between', gap: 2 }}>
                          <Typography variant="body2" sx={{ fontWeight: 500 }}>{name(c)}</Typography>
                          <Typography variant="body2" sx={number} color={v === null ? 'text.secondary' : 'text.primary'}>{v === null ? human(c.state === 'value' ? 'no_data' : c.reason ?? c.state) : show(v)}</Typography>
                        </Box>
                        {v !== null && <Box aria-hidden sx={{ height: 6, mt: 0.75, bgcolor: 'primary.main', width: `${max ? Math.max(1, (100 * v) / max) : 0}%` }} />}
                      </ButtonBase>
                    </Box>
                  );
                })}
              </Box>
              {ranked.length > 12 && <Typography variant="caption" color="text.secondary">{t('{0} areas. Scroll the list to see them all.', [num(ranked.length)])}</Typography>}
            </Grid>
          </Grid>
        )}
      </Box>
    </Box>
  );
};
export default AreaMeasures;
