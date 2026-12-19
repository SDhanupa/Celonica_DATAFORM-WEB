import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { AreaResult, GeoLevel, LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { DataState, ErrorNote, Loading, MappingBadge, Quality, pct, shares, useName } from '../ui';
import { t } from '../i18n';
import { useScope } from '../Scope';
import CompareAreas from './CompareAreas';
import { Pick } from './Pick';

export interface LinkedIndicator { id: number; name_en: string; name_si: string | null; name_ta: string | null; unit: string | null; value_type: string; aggregation: string; relation_type: string; rationale: string | null; link_status: string }
type Child = AreaResult & { level: GeoLevel; code: string; name_en: string; name_si: string | null; name_ta: string | null };
interface Figures { indicator: { options?: any }; period: string | null; area: AreaResult; child_level: GeoLevel | null; children: Child[] }

/** What the indicators of a factor say about the area in view, area by area, or side by side (UI/UX §5: by level, distribution, compare). */
const FactorFigures: React.FC<{ rows: LinkedIndicator[]; onPropose?: () => void }> = ({ rows, onPropose }) => {
  const name = useName();
  const scope = useScope();
  const usable = rows.filter(r => r.aggregation !== 'none');
  const [chosen, setChosen] = useState('');
  const [view, setView] = useState('areas');
  const id = chosen || String(usable[0]?.id ?? '');
  const row = rows.find(r => String(r.id) === id);
  const { data, loading, error } = useNdiQuery<Figures>(id ? `/analytics/indicators/${id}${qs({ ...scope.params, period: scope.period })}` : null);
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ mb: 2 }}>
        {rows.length ? <Box sx={{ minWidth: 0, flex: 1, maxWidth: 520 }}><Pick label={t('Indicator')} value={id} options={rows.map(r => [String(r.id), name(r)] as [string, string])} onChange={setChosen} /></Box>
          : <Typography color="text.secondary">{t('No indicator measures this factor yet.')}</Typography>}
        {onPropose && <Button variant="outlined" onClick={onPropose}>{t('Link an indicator')}</Button>}
      </Stack>
      {row && <Stack direction="row" useFlexGap sx={{ mb: 1.5, flexWrap: 'wrap', gap: 1, alignItems: 'center' }}><MappingBadge relation={row.relation_type} status={row.link_status} />{row.rationale && <Typography variant="body2" color="text.secondary">{row.rationale}</Typography>}</Stack>}
      {row?.link_status === 'pending' && <Alert severity="info" sx={{ mb: 1.5 }}>{t('This link waits for approval, so reports do not use it yet.')}</Alert>}
      <ErrorNote error={error} />
      {loading && !data && <Loading />}
      {data && row && <>
        <Typography variant="body2" color="text.secondary">{[scope.unit && name(scope.unit), data.period].filter(Boolean).join(' · ')}</Typography>
        <Box sx={{ my: 1 }}><DataState result={data.area} unit={row.unit} valueType={row.value_type} options={data.indicator.options} /></Box>
        <Quality result={data.area} />
        <Stack direction="row" alignItems="center" justifyContent="space-between" useFlexGap sx={{ mt: 2.5, mb: 1, flexWrap: 'wrap', gap: 1 }}>
          <ToggleButtonGroup size="small" exclusive value={view} onChange={(_, v) => v && setView(v)} aria-label={t('View')}><ToggleButton value="areas">{t('By area')}</ToggleButton><ToggleButton value="compare">{t('Compare')}</ToggleButton></ToggleButtonGroup>
          <Button size="small" component={RouterLink} to={`/ndi/geography${qs({ indicator: id, ...scope.params })}`}>{t('Show on the map')}</Button>
        </Stack>
        {view === 'compare' ? <CompareAreas key={id} indicatorId={id} basis="all" unit={row.unit} valueType={row.value_type} /> : !data.child_level ? <Typography variant="body2" color="text.secondary">{t('A GN division is the smallest area.')}</Typography> : (
          <TableContainer sx={{ maxHeight: 480 }}><Table size="small" stickyHeader>
            <TableHead><TableRow><TableCell>{LEVEL_LABEL[data.child_level]}</TableCell><TableCell>{t('Value')}</TableCell><TableCell>{t('How the answers divide')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell></TableRow></TableHead>
            <TableBody>{data.children.map(c => (
              <TableRow key={c.code} hover>
                <TableCell><Link component={c.level === 'gn' ? RouterLink : 'button'} {...(c.level === 'gn' ? { to: `/ndi/area?level=gn&code=${c.code}` } : { onClick: () => scope.setArea(c.level, c.code) })} underline="hover" color="inherit" sx={{ textAlign: 'left' }}>{name(c)}</Link></TableCell>
                <TableCell><DataState dense result={c} unit={row.unit} valueType={row.value_type} options={data.indicator.options} /></TableCell>
                <TableCell>{c.distribution ? shares(c.distribution, data.indicator.options) : '—'}</TableCell>
                <TableCell align="right">{pct(c.coverage_pct)}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </>}
    </Box>
  );
};
export default FactorFigures;
