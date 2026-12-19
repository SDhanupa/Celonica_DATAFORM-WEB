import React, { useState } from 'react';
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, IconButton, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { DeleteOutline } from '@mui/icons-material';
import { Paged, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { AccessChip, Empty, ErrorNote, Loading, Pager, SortCell, StatusChip, human, num, useSorter } from '../ui';
import { labelled, t, today } from '../i18n';
import { Pick, RegisterRecord, RetireDialog, Served, ServedDivisions, VerifyDialog } from './RegisterDialogs';
import { ACCESS, Source } from './ResourceRegister';

const TYPES = labelled(['village_development', 'farmer', 'women', 'youth', 'funeral_aid', 'elders', 'water_user', 'producer', 'cooperative', 'savings_credit', 'disaster_response', 'volunteer', 'religious', 'disability', 'dispute_resolution', 'other'], 'org');
const ACTIVITY = ['active', 'partly_active', 'inactive', 'unknown'];
interface Holder { role: string; holder_name: string; started_on: string; ended_on: string }
const blank = (gn: string) => ({ gn_code: gn, org_type: 'village_development', name: '', description: '', registration_no: '', registered_with: '', established_on: '', members_total: '', members_female: '', members_youth: '', activity_status: 'unknown',
  last_meeting_on: '', services: '', cdc_id: '', linkage: '', ceycode: '', access_level: 'public', source_id: '', source_note: '', collected_on: '', covers: [] as Served[], roles: [] as Holder[], roles_visible: true });
type Form = ReturnType<typeof blank> & { id?: number };

/** Village organisations: funeral aid, farmers', women's, youth and other societies, with membership, activity and who they serve (A4.6). */
const OrganizationRegister: React.FC<{ gnCode: string; sources: Source[]; canAdd: boolean }> = ({ gnCode, sources, canAdd }) => {
  const api = useNdiApi();
  const [page, setPage] = useState(1);
  const [type, setType] = useState('');
  const sorter = useSorter(() => setPage(1));
  const list = useNdiQuery<Paged<any>>(`/community-organizations${qs({ gn_code: gnCode, org_type: type, sort: sorter.sort, page })}`);
  const cdcs = useNdiQuery<Paged<any>>(canAdd ? `/cdcs${qs({ level: 'gn', code: gnCode })}` : null);
  const [form, setForm] = useState<Form | null>(null);
  const [verify, setVerify] = useState<any>(null);
  const [retire, setRetire] = useState<any>(null);
  const [detail, setDetail] = useState<number | null>(null);
  const act = useAction();
  const f = act.fields;
  const set = (patch: Partial<Form>) => form && setForm({ ...form, ...patch });

  const edit = async (id: number) => {
    act.clear();
    const d = await api<any>(`/register/organization/${id}`);
    const known = Object.keys(blank(''));
    setForm({ ...blank(gnCode), ...Object.fromEntries(Object.entries(d.record).filter(([k]) => known.includes(k)).map(([k, v]) => [k, v === null ? '' : String(v)])), covers: d.covers, id, roles_visible: d.roles_visible,
      roles: d.roles.map((r: any) => ({ role: r.role, holder_name: r.holder_name, started_on: r.started_on ?? '', ended_on: r.ended_on ?? '' })) } as Form);
  };
  const save = async () => {
    if (!form) return;
    const { id, covers, roles, roles_visible, ...b } = form;
    const body: Record<string, unknown> = Object.fromEntries(Object.entries(b).map(([k, v]) => [k, v === '' ? null : v]));
    body.covers = covers.map(c => c.gn_code);
    // Left out when the names are hidden from this person, so saving can never clear them.
    if (roles_visible && (roles.length > 0 || id)) body.roles = roles.filter(r => r.role.trim() && r.holder_name.trim()).map(r => ({ ...r, started_on: r.started_on || null, ended_on: r.ended_on || null }));
    if (await act.run(id ? `/community-organizations/${id}` : '/community-organizations', id ? 'PUT' : 'POST', body)) { setForm(null); list.reload(); }
  };
  const text = (k: keyof Form, title: string, more: object = {}) => <TextField fullWidth size="small" label={title} value={form?.[k] ?? ''} error={!!f[k]} helperText={f[k]} onChange={e => set({ [k]: e.target.value } as Partial<Form>)} {...more} />;
  const holder = (i: number, patch: Partial<Holder>) => form && set({ roles: form.roles.map((x, j) => (j === i ? { ...x, ...patch } : x)) });
  const date = { type: 'date', InputLabelProps: { shrink: true }, inputProps: { max: today() } };

  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mb: 1.5 }}>
        <Box sx={{ minWidth: 260 }}><Pick label={t('Type')} value={type} options={TYPES} empty={t('All types')} onChange={v => { setType(v); setPage(1); }} /></Box>
        <Box sx={{ flex: 1 }} />
        {canAdd && <Button variant="contained" onClick={() => { act.clear(); setForm(blank(gnCode)); }}>{t('Add an organisation')}</Button>}
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{t('No organisations are registered yet.')}</Empty>}
      {!!list.data?.data.length && (
        <TableContainer>
          <Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="name">{t('Organisation')}</SortCell><SortCell sorter={sorter} id="members" align="right">{t('Members')}</SortCell><SortCell sorter={sorter} id="women" align="right">{t('Women')}</SortCell><SortCell sorter={sorter} id="activity">{t('Activity')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><TableCell /></TableRow></TableHead>
            <TableBody>
              {list.data.data.map(o => (
                <TableRow key={o.id} hover>
                  <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => setDetail(o.id)}>{o.name}</Link><Typography variant="caption" color="text.secondary" component="div">{[human(o.org_type, 'org'), o.registration_no].filter(Boolean).join(' · ')}</Typography></TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(o.members_total)}</TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(o.members_female)}</TableCell>
                  <TableCell>{human(o.activity_status)}</TableCell>
                  <TableCell><Stack direction="row" spacing={0.5}><StatusChip status={o.status} /><AccessChip level={o.access_level} /></Stack></TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                    {o.can_verify && <Button size="small" onClick={() => setVerify(o)}>{t('Verify')}</Button>}
                    {o.can_edit && <Button size="small" onClick={() => edit(o.id)}>{t('Edit')}</Button>}
                    {o.can_edit && <Button size="small" color="error" onClick={() => setRetire(o)}>{t('Retire')}</Button>}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </TableContainer>
      )}
      <Pager page={list.data} onPage={setPage} />

      {form && (
        <Dialog open onClose={() => setForm(null)} fullWidth maxWidth="md">
          <DialogTitle>{form.id ? t('Edit organisation') : t('Add an organisation')}</DialogTitle>
          <DialogContent>
            {form.id && <Alert severity="info" sx={{ mb: 1.5 }}>{t('After a change the record has to be verified again.')}</Alert>}
            <Grid container spacing={1.5} sx={{ mt: 0 }}>
              <Grid item xs={12} md={7}>{text('name', t('Name'), { required: true })}</Grid>
              <Grid item xs={12} md={5}><Pick label={t('Type')} required value={form.org_type} options={TYPES} onChange={v => set({ org_type: v })} /></Grid>
              <Grid item xs={12} md={3}>{text('registration_no', t('Registration number'))}</Grid>
              <Grid item xs={12} md={6}>{text('registered_with', t('Registered with'))}</Grid>
              <Grid item xs={12} md={3}>{text('established_on', t('Founded'), date)}</Grid>
              <Grid item xs={4} md={2}>{text('members_total', t('Members'), { type: 'number' })}</Grid>
              <Grid item xs={4} md={2}>{text('members_female', t('Women'), { type: 'number' })}</Grid>
              <Grid item xs={4} md={2}>{text('members_youth', t('Youth'), { type: 'number' })}</Grid>
              <Grid item xs={6} md={3}><Pick label={t('Activity')} value={form.activity_status} options={ACTIVITY} onChange={v => set({ activity_status: v })} /></Grid>
              <Grid item xs={6} md={3}>{text('last_meeting_on', t('Last meeting'), date)}</Grid>
              <Grid item xs={12}>{text('services', t('What it does for its members and the village'), { multiline: true, minRows: 2 })}</Grid>
              <Grid item xs={12} md={6}><Pick label={t('Community Development Council')} value={form.cdc_id} options={Object.fromEntries((cdcs.data?.data ?? []).map(c => [String(c.id), c.name]))} empty="—" error={f.cdc_id} onChange={v => set({ cdc_id: v })} /></Grid>
              <Grid item xs={12} md={6}>{text('linkage', t('Works with'))}</Grid>
              <Grid item xs={12}><ServedDivisions value={form.covers} own={gnCode} error={f.covers ?? f['covers.0']} onChange={v => set({ covers: v })} /></Grid>
              <Grid item xs={12} md={4}><Pick label={t('Who may see it')} value={form.access_level} options={ACCESS} onChange={v => set({ access_level: v })} /></Grid>
              <Grid item xs={12} md={4}><Pick label={t('Source')} value={form.source_id} options={Object.fromEntries(sources.map(s => [String(s.id), s.name]))} empty="—" error={f.source_id} onChange={v => set({ source_id: v })} /></Grid>
              <Grid item xs={12} md={4}>{text('collected_on', t('Collected on'), date)}</Grid>
              <Grid item xs={12}>
                <Typography variant="body2" sx={{ mb: 1 }}>{t('Office holders')}</Typography>
                {!form.roles_visible && <Typography variant="body2" color="text.secondary">{t('Names are personal data, outside your access. Saving does not change them.')}</Typography>}
                {form.roles_visible && form.roles.map((r, i) => (
                  <Stack key={i} direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mb: 1 }}>
                    <TextField size="small" label={t('Position')} value={r.role} onChange={e => holder(i, { role: e.target.value })} />
                    <TextField size="small" label={t('Name')} sx={{ flex: 1 }} value={r.holder_name} onChange={e => holder(i, { holder_name: e.target.value })} />
                    <TextField size="small" type="date" label={t('From')} InputLabelProps={{ shrink: true }} value={r.started_on} onChange={e => holder(i, { started_on: e.target.value })} />
                    <TextField size="small" type="date" label={t('Until')} InputLabelProps={{ shrink: true }} value={r.ended_on} onChange={e => holder(i, { ended_on: e.target.value })} />
                    <IconButton aria-label={t('Remove')} onClick={() => set({ roles: form.roles.filter((_, j) => j !== i) })}><DeleteOutline /></IconButton>
                  </Stack>
                ))}
                {form.roles_visible && <Button size="small" onClick={() => set({ roles: [...form.roles, { role: '', holder_name: '', started_on: '', ended_on: '' }] })}>{t('Add an office holder')}</Button>}
              </Grid>
            </Grid>
            {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || !form.name.trim()} onClick={save}>{t('Save')}</Button></DialogActions>
        </Dialog>
      )}
      {verify && <VerifyDialog kind="organization" row={verify} title={verify.name} onClose={c => { setVerify(null); if (c) list.reload(); }} />}
      {retire && <RetireDialog kind="organization" id={retire.id} title={retire.name} onClose={c => { setRetire(null); if (c) list.reload(); }} />}
      {detail && <RegisterRecord kind="organization" id={detail} onClose={() => { setDetail(null); list.reload(); }} />}
    </Box>
  );
};
export default OrganizationRegister;
