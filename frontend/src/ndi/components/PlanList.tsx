import React, { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Box, Button, Link, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, Pager, SortCell, StatusChip, money, num, useName, useSorter } from '../ui';
import { label, t, texts } from '../i18n';
import { FormDialog } from './FormDialog';
import { Pick } from './Pick';
import PlanEditor from './PlanEditor';

const STATUSES = ['draft', 'community_validated', 'submitted', 'approved', 'active', 'closed'];
const ACCESS = texts({ public: 'Everybody, once it is approved', internal: 'Internal', restricted: 'Restricted', confidential: 'Confidential' });

/** Village Development Plans: one for each GN division and plan period. `?open=` opens one directly. */
const PlanList: React.FC = () => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const [params, setParams] = useSearchParams();
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState<{ gn: GeoOption | null; title: string; period_start: string; period_end: string; access_level: string; cdc_id: string } | null>(null);
  const sorter = useSorter(() => setPage(1));
  const list = useNdiQuery<Paged<any>>(`/plans${qs({ ...scope.params, status, sort: sorter.sort, page })}`);
  const cdcs = useNdiQuery<Paged<any>>(creating?.gn ? `/cdcs${qs({ level: 'gn', code: creating.gn.code })}` : null).data;
  const act = useAction();
  const f = act.fields;
  const opened = Number(params.get('open')) || null;
  const open = (id: number | null) => setParams(p => { if (id) p.set('open', String(id)); else p.delete('open'); return p; });

  const create = async () => {
    if (!creating?.gn) return;
    const r = await act.run<{ id: number }>('/plans', 'POST', { gn_code: creating.gn.code, title: creating.title, period_start: Number(creating.period_start), period_end: Number(creating.period_end), access_level: creating.access_level, cdc_id: creating.cdc_id ? Number(creating.cdc_id) : null });
    if (r) { setCreating(null); list.reload(); open(r.id); }
  };

  return (
    <>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} justifyContent="space-between">
        <Box sx={{ minWidth: 220 }}><Pick label={t('Status')} value={status} options={STATUSES} empty={t('All')} onChange={v => { setStatus(v); setPage(1); }} /></Box>
        {can(me, 'submit') && <Button variant="contained" onClick={() => { act.clear(); setCreating({ gn: scope.level === 'gn' ? scope.unit : null, title: '', period_start: '2027', period_end: '2031', access_level: 'public', cdc_id: '' }); }}>{t('New plan')}</Button>}
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && (
        <Paper variant="outlined">
          <TableContainer><Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="title">{t('Plan')}</SortCell><SortCell sorter={sorter} id="gn">{t('GN division')}</SortCell><SortCell sorter={sorter} id="years">{t('Years')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><TableCell align="right">{t('Objectives')}</TableCell><TableCell align="right">{t('Projects')}</TableCell><TableCell align="right">{t('Budget')}</TableCell></TableRow></TableHead>
            <TableBody>{list.data.data.map(p => (
              <TableRow key={p.id} hover>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => open(p.id)}>{p.title}</Link></TableCell>
                <TableCell>{name({ name_en: p.gn_name_en, name_si: p.gn_name_si, name_ta: p.gn_name_ta })}<Typography variant="caption" color="text.secondary" component="div">{label(p.ds_en, 'area')}, {label(p.dis_en, 'area')}</Typography></TableCell>
                <TableCell sx={{ whiteSpace: 'nowrap' }}>{p.period_start}–{p.period_end}</TableCell>
                <TableCell><StatusChip status={p.status} /></TableCell>
                <TableCell align="right">{num(p.objectives)}</TableCell><TableCell align="right">{num(p.projects)}</TableCell><TableCell align="right">{money(p.budget)}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
          {!list.data.data.length && <Empty>{status ? t('No plan in this area has this status.') : t('No Village Development Plan has been written in this area yet.')}</Empty>}
        </Paper>
      )}
      <Pager page={list.data} onPage={setPage} />
      {opened && <PlanEditor id={opened} onClose={changed => { open(null); if (changed) list.reload(); }} />}
      {creating && (
        <FormDialog title={t('New Village Development Plan')} save={t('Create the draft')} error={act.error} busy={act.busy} ready={!!creating.gn && !!creating.title.trim()} onClose={() => setCreating(null)} onSave={create}>
          <GeoPicker onlyGn value={creating.gn} onChange={gn => setCreating({ ...creating, gn, cdc_id: '' })} label={t('GN division')} />
          <TextField size="small" label={t('Title')} value={creating.title} error={!!f.title} helperText={f.title} onChange={e => setCreating({ ...creating, title: e.target.value })} />
          <Stack direction="row" spacing={1.5}>
            <TextField fullWidth size="small" type="number" label={t('From year')} value={creating.period_start} error={!!f.period_start} helperText={f.period_start} onChange={e => setCreating({ ...creating, period_start: e.target.value })} />
            <TextField fullWidth size="small" type="number" label={t('To year')} value={creating.period_end} error={!!f.period_end} helperText={f.period_end} onChange={e => setCreating({ ...creating, period_end: e.target.value })} />
          </Stack>
          <Pick label={t('Prepared with the council')} value={cdcs ? creating.cdc_id : ''} disabled={!cdcs?.data.length} options={(cdcs?.data ?? []).map(c => [String(c.id), c.name] as [string, string])} empty={!creating.gn ? t('Choose the GN division first') : cdcs && !cdcs.data.length ? t('No council is registered in this division') : '—'} onChange={v => setCreating({ ...creating, cdc_id: v })} />
          <Pick label={t('Who may see it')} value={creating.access_level} options={ACCESS} onChange={v => setCreating({ ...creating, access_level: v })} />
        </FormDialog>
      )}
    </>
  );
};
export default PlanList;
