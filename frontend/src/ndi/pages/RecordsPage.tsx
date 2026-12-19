import React, { useState } from 'react';
import { Link as RouterLink, useSearchParams } from 'react-router-dom';
import { Autocomplete, Box, Button, Chip, FormControlLabel, Link, Paper, Stack, Switch, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TablePagination, TableRow, Tabs, TextField, Typography, useMediaQuery, useTheme } from '@mui/material';
import { Indicator, qs, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { AccessChip, Empty, ErrorNote, Loading, PageHead, Section, SortCell, StatusChip, num, useName, useSorter } from '../ui';
import { label, t } from '../i18n';
import { useScope } from '../Scope';
import ImportPanel from '../components/ImportPanel';
import ObservationDialog from '../components/ObservationDialog';
import { answerText } from '../components/answerText';
import { Pick } from '../components/Pick';

/** Item facts (Data Item Detail) waiting for this verifier: inside their scope, not their own, with a source or file to check. */
const ItemFactQueue: React.FC = () => {
  const name = useName();
  const q = useNdiQuery<{ data: any[]; total: number }>('/item-facts/queue');
  if (q.loading && !q.data) return <Loading />;
  if (!q.data) return <ErrorNote error={q.error} />;
  if (!q.data.total) return <Empty>{t('No item details are waiting for you.')}</Empty>;
  return (
    <Section title={t('Item details to review ({0})', [num(q.data.total)])}>
      <TableContainer>
        <Table size="small">
          <TableHead><TableRow><TableCell>{t('Item')}</TableCell><TableCell>{t('Field')}</TableCell><TableCell>{t('Answer')}</TableCell><TableCell>{t('GN division')}</TableCell><TableCell>{t('Entered by')}</TableCell></TableRow></TableHead>
          <TableBody>
            {q.data.data.map(r => (
              <TableRow key={r.id} hover>
                <TableCell><Link component={RouterLink} underline="hover" color="inherit" to={`/ndi/explorer/${encodeURIComponent(r.ceycode)}/gn/${encodeURIComponent(r.gn_code)}?field=${r.field_key}`}>{name({ name_en: r.item_name_en, name_si: r.item_name_si, name_ta: r.item_name_ta })}</Link><Typography variant="caption" color="text.secondary" component="div">{r.ceycode}</Typography></TableCell>
                <TableCell>{r.field_label}</TableCell>
                <TableCell sx={{ maxWidth: 280 }}><Typography variant="body2" noWrap>{r.latitude !== null ? `${r.latitude}, ${r.longitude}` : answerText(r, { unit: r.unit })}</Typography></TableCell>
                <TableCell>{name({ name_en: r.gn_name_en, name_si: r.gn_name_si, name_ta: r.gn_name_ta })}</TableCell>
                <TableCell>{r.collected_by_name ?? '—'}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Section>
  );
};

const RecordList: React.FC = () => {
  const [params, setParams] = useSearchParams();
  const scope = useScope();
  const name = useName();
  const narrow = useMediaQuery(useTheme().breakpoints.down('md'));
  const indicators = useNdiQuery<Indicator[]>('/indicators');
  const status = params.get('status') ?? '';
  const indicator = params.get('indicator_id') ?? '';
  const [mine, setMine] = useState(false);
  const [page, setPage] = useState(0);
  const [open, setOpen] = useState<number | null>(null);
  const sorter = useSorter(() => setPage(0));
  const set = (patch: Record<string, string>) => { const p = new URLSearchParams(params); Object.entries(patch).forEach(([k, v]) => (v ? p.set(k, v) : p.delete(k))); setParams(p); setPage(0); };
  const [everyPeriod, setEveryPeriod] = useState(!params.get('period'));
  const list = useNdiQuery<any>(`/observations${qs({ ...scope.params, status, indicator_id: indicator, period: everyPeriod ? null : scope.period, mine: mine ? 1 : null, sort: sorter.sort, page: page + 1 })}`);
  const rows: any[] = list.data?.data ?? [];
  const question = (o: any) => name({ name_en: o.indicator_name_en, name_si: o.indicator_name_si, name_ta: o.indicator_name_ta });
  const place = (o: any) => name({ name_en: o.gn_name_en, name_si: o.gn_name_si, name_ta: o.gn_name_ta });

  return (
    <>
      <Paper variant="outlined" sx={{ p: 2, mb: 2 }}>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
          <Box sx={{ minWidth: 210 }}><Pick label={t('Status')} value={status} options={['unverified', 'community_verified', 'officially_verified', 'expert_verified', 'rejected', 'draft']} empty={t('All')} onChange={v => set({ status: v })} /></Box>
          <Autocomplete size="small" sx={{ flex: 1, minWidth: 240 }} options={indicators.data ?? []} value={indicators.data?.find(i => String(i.id) === indicator) ?? null} getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.id === b.id}
            renderOption={(props, i) => <li {...props} key={i.id}>{name(i)}</li>} onChange={(_, v) => set({ indicator_id: v ? String(v.id) : '' })} renderInput={p => <TextField {...p} label={t('Indicator')} />} />
          <FormControlLabel control={<Switch checked={!everyPeriod} onChange={e => { setEveryPeriod(!e.target.checked); setPage(0); }} />} label={t('Only {0}', [scope.period || '—'])} />
          <FormControlLabel control={<Switch checked={mine} onChange={e => { setMine(e.target.checked); setPage(0); }} />} label={t('Entered by me')} />
        </Stack>
      </Paper>
      <ErrorNote error={list.error} />
      <Paper variant="outlined">
        {list.loading && !list.data && <Loading />}
        {list.data && !rows.length && <Empty>{t('No records match. If you expected some, check the area at the top and the scope of your organisation.')}</Empty>}
        {narrow ? rows.map(o => (
          // On a phone each record is a short summary instead of a squeezed table row (UI/UX §3).
          <Box key={o.id} component="button" type="button" onClick={() => setOpen(o.id)} sx={{ display: 'block', width: '100%', textAlign: 'left', font: 'inherit', color: 'inherit', bgcolor: 'transparent', border: 0, borderTop: 1, borderColor: 'divider', p: 1.75, cursor: 'pointer' }}>
            <Typography variant="body2" sx={{ fontWeight: 500 }}>{question(o)}: {answerText(o, o)}</Typography>
            <Typography variant="caption" color="text.secondary" component="div" sx={{ mb: 0.5 }}>{[place(o), label(o.ds_en, 'area'), o.period].join(' · ')}</Typography>
            <StatusChip status={o.status} />
          </Box>
        )) : rows.length > 0 && (
          <TableContainer>
            <Table size="small">
              <TableHead><TableRow><SortCell sorter={sorter} id="indicator">{t('Indicator')}</SortCell><SortCell sorter={sorter} id="gn">{t('GN division')}</SortCell><SortCell sorter={sorter} id="period">{t('Period')}</SortCell><SortCell sorter={sorter} id="value">{t('Answer')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><SortCell sorter={sorter} id="by">{t('Entered by')}</SortCell></TableRow></TableHead>
              <TableBody>
                {rows.map(o => (
                  <TableRow key={o.id} hover>
                    <TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => setOpen(o.id)}>{question(o)}</Link></TableCell>
                    <TableCell>{place(o)}<Typography variant="caption" color="text.secondary" component="div">{label(o.ds_en, 'area')}</Typography></TableCell>
                    <TableCell>{o.period}</TableCell>
                    <TableCell>{answerText(o, o)}{o.evidence_count > 0 && <Typography variant="caption" color="text.secondary" component="div">{t('{0} files', [num(o.evidence_count)])}</Typography>}</TableCell>
                    <TableCell><Stack direction="row" spacing={0.5}><StatusChip status={o.status} /><AccessChip level={o.access_level} /></Stack></TableCell>
                    <TableCell>{o.collected_by_name ?? '—'}{o.organization_name && <Typography variant="caption" color="text.secondary" component="div">{o.organization_name}</Typography>}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableContainer>
        )}
        <TablePagination component="div" count={list.data?.total ?? 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, p) => setPage(p)} labelDisplayedRows={({ from, to, count }) => t('{0}–{1} of {2}', [from, to, num(count)])} />
      </Paper>
      {open && <ObservationDialog id={open} onClose={changed => { setOpen(null); if (changed) list.reload(); }} />}
    </>
  );
};

const RecordsPage: React.FC = () => {
  const me = useMe();
  const [params, setParams] = useSearchParams();
  const tab = params.get('view') ?? 'records';
  const [key, setKey] = useState(0);
  const facts = useNdiQuery<{ total: number }>(can(me, 'verify') ? '/item-facts/queue' : null);
  const go = (v: string) => { const p = new URLSearchParams(params); v === 'records' ? p.delete('view') : p.set('view', v); setParams(p); };
  return (
    <Box>
      <PageHead title={t('Records and verification')} note={t('The answers behind every figure, limited to the area and subjects of your organisation. Open one to see its history and files, and to verify it.')}>
        {can(me, 'export') && <Button variant="outlined" component={RouterLink} to="/ndi/reports?tab=exports">{t('Export')}</Button>}
      </PageHead>
      <Tabs value={tab} onChange={(_, v) => go(v)} variant="scrollable" sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="records" label={t('Records')} />
        {can(me, 'verify') && <Tab value="items" label={<Stack direction="row" spacing={0.75} alignItems="center"><span>{t('Item details')}</span>{!!facts.data?.total && <Chip size="small" label={num(facts.data.total)} />}</Stack>} />}
        {can(me, 'submit') && <Tab value="import" label={t('Import a file')} />}
      </Tabs>
      {tab === 'records' && <RecordList key={key} />}
      {tab === 'items' && <ItemFactQueue />}
      {tab === 'import' && <ImportPanel onImported={() => setKey(k => k + 1)} />}
    </Box>
  );
};
export default RecordsPage;
