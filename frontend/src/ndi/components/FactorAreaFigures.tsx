import React from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';
import { GeoUnit, LEVEL_LABEL, Option, SECTIONS, qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, day, fmt, num, pct, shares, useName } from '../ui';
import { t } from '../i18n';
import { useScope } from '../Scope';

interface Figure { id: number; name_en: string; name_si: string | null; name_ta: string | null; unit: string | null; value_type: string; options: Option[] | null; profile_section: string | null; value: number | null; distribution: Record<string, number> | null; coverage_pct: number; verified_share: number | null; period: string }
interface Status { period: string | null; records: number; updated_at: string | null; verified_pct: number | null; coverage_pct: number | null; sources: string[] }

/** Says which place a Location item stands for, since everything below it is counted by place and not by CEYCODE. */
export const AreaNote: React.FC<{ area: GeoUnit }> = ({ area }) => {
  const name = useName();
  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 2 }}>
      <Typography variant="body2" color="text.secondary">{t('Everything recorded in {0} ({1}).', [name(area), LEVEL_LABEL[area.level]])}</Typography>
      <Button size="small" variant="outlined" sx={{ flexShrink: 0 }} component={RouterLink} to={`/ndi/area?level=${area.level}&code=${area.code}`}>{t('Area profile')}</Button>
    </Stack>
  );
};

/** The figures NDI holds for the place a Location item stands for. */
export const AreaIndicators: React.FC<{ area: GeoUnit }> = ({ area }) => {
  const name = useName();
  const { period } = useScope();
  const { data, error } = useNdiQuery<{ figures: Figure[]; withheld: number }>(`/area/${area.level}/${encodeURIComponent(area.code)}${qs({ period })}`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  return (
    <Box>
      <AreaNote area={area} />
      {!data.figures.length ? <Empty>{t('No figure has been recorded for this area yet.')}</Empty> : (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Section')}</TableCell><TableCell align="right">{t('Value')}</TableCell><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell><TableCell align="right">{t('Verified')}</TableCell></TableRow></TableHead>
          <TableBody>{data.figures.map(f => (
            <TableRow key={f.id} hover>
              <TableCell><Link component={RouterLink} color="inherit" underline="hover" to={`/ndi/geography${qs({ indicator: f.id, level: area.level, code: area.code })}`}>{name(f)}</Link></TableCell>
              <TableCell>{SECTIONS[f.profile_section as keyof typeof SECTIONS] ?? '—'}</TableCell>
              <TableCell align="right">{f.distribution ? shares(f.distribution, f.options) : fmt(f.value, f.unit, f.value_type)}</TableCell>
              <TableCell>{f.period}</TableCell><TableCell align="right">{pct(f.coverage_pct)}</TableCell><TableCell align="right">{pct(f.verified_share)}</TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      )}
      {data.withheld > 0 && <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>{t('{0} figures are outside your access.', [num(data.withheld)])}</Typography>}
    </Box>
  );
};

/** How complete, how checked and from where the records of that place are. */
export const AreaQuality: React.FC<{ area: GeoUnit; render: (rows: [string, React.ReactNode][]) => React.ReactNode }> = ({ area, render }) => {
  const { period } = useScope();
  const { data, error } = useNdiQuery<Status>(`/area-status${qs({ level: area.level, code: area.code, period })}`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  return <>{render([[t('Period'), data.period], [t('Records'), num(data.records)], [t('Data coverage'), pct(data.coverage_pct)], [t('Verified'), pct(data.verified_pct)], [t('Sources'), data.sources.join(', ') || '—'], [t('Updated'), data.updated_at && day(data.updated_at)]])}</>;
};
