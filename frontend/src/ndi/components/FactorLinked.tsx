import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Link, Stack, Typography } from '@mui/material';
import { GeoUnit, Paged, qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, Pager, StatusChip, day, human, money, num, useName } from '../ui';
import { label, t, texts } from '../i18n';

const EMPTY = texts({ assets: 'No resource has been recorded for {0} in {1}.', risks: 'No risk has been recorded for {0} in {1}.', projects: 'No project has been recorded for {0} in {1}.' });

/** Resources, risks or projects of an item and everything below it, in one area only. An item that is itself a place holds all that is recorded there. */
const FactorLinked: React.FC<{ ceycode: string; title: string; area: GeoUnit; isPlace: boolean; kind: 'assets' | 'risks' | 'projects' }> = ({ ceycode, title, area, isPlace, kind }) => {
  const name = useName();
  const [page, setPage] = useState(1);
  const national = area.level === 'national';
  const list = useNdiQuery<Paged<any>>(`/${kind}${qs({ ceycode: isPlace ? null : ceycode, level: national ? null : area.level, code: national ? null : area.code, page })}`);
  if (list.error) return <ErrorNote error={list.error} />;
  if (!list.data) return <Loading />;
  const rows = list.data.data;
  if (!rows.length) return <Empty>{EMPTY[kind].replace('{0}', title).replace('{1}', name(area))}</Empty>;
  const place = (r: any) => [name({ name_en: r.gn_name_en, name_si: r.gn_name_si, name_ta: r.gn_name_ta }), r.ds_en && label(r.ds_en, 'area')].filter(Boolean).join(', ');
  const detail = (r: any) => (kind === 'projects' ? [r.code, r.lead_organization ? t('led by {0}', [r.lead_organization]) : t('No lead organisation named'), r.start_date || r.end_date ? `${day(r.start_date)} – ${day(r.end_date)}` : t('No dates given'), t('{0} GN divisions', [num(r.location_count)]), money(r.budget, r.currency)]
    : kind === 'assets' ? [place(r), human(r.condition)] : [place(r), human(r.severity), r.period]);
  return (
    <Box>
      {rows.map(r => (
        <Stack key={r.id} direction="row" spacing={1.5} alignItems="center" sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
          <Box sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="body2">{kind === 'assets' ? r.name : kind === 'risks' ? human(r.hazard_type) : <Link component={RouterLink} to={`/ndi/plans?tab=projects&open=${r.id}`} underline="hover" color="inherit">{r.title}</Link>}</Typography>
            <Typography variant="caption" color="text.secondary">{[...detail(r), r.ceycode !== ceycode && r.ceycode].filter(Boolean).join(' · ')}</Typography>
          </Box>
          <StatusChip status={r.status} />
        </Stack>
      ))}
      <Pager page={list.data} onPage={setPage} />
    </Box>
  );
};
export default FactorLinked;
