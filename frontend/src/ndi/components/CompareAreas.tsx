import React, { useEffect, useState } from 'react';
import { Box, Chip, Stack, Table, TableBody, TableCell, TableHead, TableRow, Typography } from '@mui/material';
import { AreaResult, qs, useNdiApi } from '../api';
import { DataState, GeoOption, GeoPicker, pct, useName } from '../ui';
import { useScope } from '../Scope';
import { t } from '../i18n';
import TrendChart from './TrendChart';

type Point = AreaResult & { period: string };

/** One indicator for up to four areas of any level side by side (UI/UX §5 "Compare"). Starts with the area in view. */
const CompareAreas: React.FC<{ indicatorId: string; basis: string; unit?: string | null; valueType?: string }> = ({ indicatorId, basis, unit, valueType }) => {
  const api = useNdiApi();
  const name = useName();
  const scope = useScope();
  const [areas, setAreas] = useState<GeoOption[]>(() => (scope.unit ? [scope.unit] : []));
  const [series, setSeries] = useState<Record<string, Point[] | string>>({});
  useEffect(() => {
    let live = true;
    areas.forEach(a => {
      const key = `${a.level}:${a.code}`;
      api<any>(`/analytics/indicators/${indicatorId}${qs({ level: a.level, code: a.code, basis })}`)
        .then(d => live && setSeries(s => ({ ...s, [key]: d.series })))
        .catch(e => live && setSeries(s => ({ ...s, [key]: e.message })));
    });
    return () => { live = false; };
  }, [api, areas, indicatorId, basis]);
  const of = (a: GeoOption) => series[`${a.level}:${a.code}`];
  const periods = Array.from(new Set(areas.flatMap(a => { const s = of(a); return Array.isArray(s) ? s.map(x => x.period) : []; }))).sort();
  const value = (a: GeoOption, p: string) => { const s = of(a); return Array.isArray(s) ? s.find(x => x.period === p) : undefined; };

  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} sx={{ mb: 1.5, flexWrap: 'wrap', gap: 1 }}>
        {areas.length < 4 && <GeoPicker value={null} label={t('Add an area to compare')} onChange={v => v && !areas.some(a => a.level === v.level && a.code === v.code) && setAreas([...areas, v])} />}
        {areas.map(a => <Chip key={`${a.level}${a.code}`} label={name(a)} onDelete={() => setAreas(areas.filter(x => x !== a))} />)}
      </Stack>
      {areas.length < 2 && <Typography variant="body2" color="text.secondary">{t('Add one or more areas of any level to see them side by side.')}</Typography>}
      {areas.length > 0 && periods.length > 1 && (
        <TrendChart title={t('Comparison over time')} periods={periods} unit={unit} valueType={valueType}
          series={areas.map(a => ({ id: `${a.level}:${a.code}`, name: name(a), values: periods.map(p => { const v = value(a, p); return v?.state === 'value' ? v.value ?? null : null; }) }))} />
      )}
      {areas.length > 0 && (
        <Box sx={{ overflowX: 'auto' }}>
          <Table size="small">
            <TableHead><TableRow><TableCell>{t('Period')}</TableCell>{areas.map(a => <TableCell key={`${a.level}${a.code}`}>{name(a)}</TableCell>)}</TableRow></TableHead>
            <TableBody>
              {periods.map(p => (
                <TableRow key={p}>
                  <TableCell>{p}</TableCell>
                  {areas.map(a => {
                    const s = of(a);
                    if (typeof s === 'string') return <TableCell key={a.code}><Typography variant="body2" color="error">{s}</Typography></TableCell>;
                    const v = value(a, p);
                    return <TableCell key={a.code}><DataState dense result={v} unit={unit} valueType={valueType} />{v?.state === 'value' && <Typography variant="caption" color="text.secondary">{t('{0} coverage', [pct(v.coverage_pct)])}</Typography>}</TableCell>;
                  })}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Box>
      )}
    </Box>
  );
};
export default CompareAreas;
