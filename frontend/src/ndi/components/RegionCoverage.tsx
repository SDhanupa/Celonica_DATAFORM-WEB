import React from 'react';
import { Box, Grid, Link, Table, TableBody, TableCell, TableHead, TableRow, Typography } from '@mui/material';
import { GeoLevel, LEVEL_LABEL } from '../api';
import { num, pct, useName } from '../ui';
import { t } from '../i18n';
import ChoroplethMap from './ChoroplethMap';

export interface Region { code: string; name_en: string; name_si: string | null; name_ta: string | null; gn_count: number; gn_with_data: number; observations: number; verified: number; open_flags: number; projects: number; cdcs: number }
export const share = (a: number, b: number) => (b ? (100 * a) / b : 0);
const right = { fontVariantNumeric: 'tabular-nums' as const };

/** The areas below one area: a map shaded by how many divisions have data, and the same areas in a table. */
const RegionCoverage: React.FC<{ level: GeoLevel; code: string; childLevel: GeoLevel; regions: Region[]; period: string | null; onSelect: (level: GeoLevel, code: string) => void }> = ({ level, code, childLevel, regions, period, onSelect }) => {
  const name = useName();
  return (
    <Grid container spacing={2.5}>
      <Grid item xs={12} lg={6}>
        <ChoroplethMap plain level={level} code={code} childLevel={childLevel} unit="%" valueType="percent" onSelect={onSelect}
          children={regions.map(r => ({ level: childLevel, code: r.code, name_en: r.name_en, name_si: r.name_si, name_ta: r.name_ta, state: r.gn_with_data ? 'value' as const : 'no_data' as const, reason: 'not_collected', value: r.gn_count ? share(r.gn_with_data, r.gn_count) : null }))} />
        <Typography variant="caption" color="text.secondary">{t('Shaded by the share of GN divisions with data for {0}. Choose an area to open it.', [period ?? '—'])}</Typography>
      </Grid>
      <Grid item xs={12} lg={6}>
        <Box sx={{ maxHeight: 560, overflow: 'auto' }}>
          <Table size="small" stickyHeader>
            <TableHead><TableRow><TableCell>{LEVEL_LABEL[childLevel]}</TableCell><TableCell align="right">{t('Coverage')}</TableCell><TableCell align="right">{t('Verified')}</TableCell><TableCell align="right">{t('Flags')}</TableCell><TableCell align="right">{t('Projects')}</TableCell><TableCell align="right">{t('CDCs')}</TableCell></TableRow></TableHead>
            <TableBody>
              {regions.map(r => (
                <TableRow key={r.code} hover>
                  <TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => onSelect(childLevel, r.code)}>{name(r)}</Link><Typography variant="caption" color="text.secondary" component="div">{t('{0} GN divisions', [num(r.gn_count)])}</Typography></TableCell>
                  <TableCell align="right" sx={right}>{r.gn_count ? pct(share(r.gn_with_data, r.gn_count)) : '—'}</TableCell>
                  <TableCell align="right" sx={right}>{Number(r.observations) ? pct(share(r.verified, r.observations)) : '—'}</TableCell>
                  <TableCell align="right" sx={{ ...right, color: Number(r.open_flags) ? 'warning.dark' : undefined }}>{num(r.open_flags)}</TableCell>
                  <TableCell align="right" sx={right}>{num(r.projects)}</TableCell>
                  <TableCell align="right" sx={right}>{num(r.cdcs)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Box>
      </Grid>
    </Grid>
  );
};
export default RegionCoverage;
