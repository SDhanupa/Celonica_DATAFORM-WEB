import React, { useState } from 'react';
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { AccessChip, Empty, ErrorNote, Loading, Pager, SortCell, StatusChip, human, num, useSorter } from '../ui';
import { labelled, t } from '../i18n';
import AreaDrawer, { Outline } from './AreaMap';
import { OverlapNote, Pick, RegisterRecord, RetireDialog, Shared, VerifyDialog } from './RegisterDialogs';
import { ACCESS, Source } from './ResourceRegister';

export const HAZARDS = ['drought', 'flood', 'landslide', 'cyclone', 'coastal_erosion', 'human_elephant_conflict', 'other_wildlife_conflict', 'price_fluctuation', 'input_shortage', 'disease_outbreak', 'fire', 'other'];
const SEVERITY = ['low', 'medium', 'high', 'critical'];
const LIKELIHOOD = ['rare', 'possible', 'likely', 'almost_certain'];
const ACTION = labelled(['none', 'planned', 'in_progress', 'in_place'], 'action');

const blank = (gn: string, period: string) => ({ gn_code: gn, period, hazard_type: 'drought', hazard_detail: '', micro_location: '', latitude: '', longitude: '', area: null as Outline | null, exposed_sectors: '',
  severity: 'medium', likelihood: 'possible', households_exposed: '', mitigation_infrastructure: '', response_capacity: '', action_status: 'none', ceycode: '', access_level: 'public', source_id: '' as number | '' });

/** Risk and resilience profile for one GN and period (Appendix 4 risk section). */
const RiskRegister: React.FC<{ gnCode: string; period: string; sources: Source[]; canAdd: boolean }> = ({ gnCode, period, sources, canAdd }) => {
  const [page, setPage] = useState(1);
  const api = useNdiApi();
  const sorter = useSorter(() => setPage(1));
  const [shared, setShared] = useState<Shared[]>([]);
  const list = useNdiQuery<Paged<any>>(`/risks${qs({ gn_code: gnCode, period, sort: sorter.sort, page })}`);
  const [form, setForm] = useState<ReturnType<typeof blank> & { id?: number } | null>(null);
  const [verify, setVerify] = useState<any>(null);
  const [retire, setRetire] = useState<any>(null);
  const [detail, setDetail] = useState<number | null>(null);
  const act = useAction();
  const f = act.fields;
  const set = (patch: Partial<ReturnType<typeof blank>>) => form && setForm({ ...form, ...patch });

  const save = async () => {
    if (!form) return;
    const { id, ...b } = form;
    const nul = (v: string | number) => (v === '' ? null : v);
    const body = { ...b, latitude: nul(b.latitude), longitude: nul(b.longitude), households_exposed: nul(b.households_exposed), ceycode: nul(b.ceycode), source_id: nul(b.source_id),
      exposed_sectors: b.exposed_sectors.split(',').map(s => s.trim()).filter(Boolean) };
    const saved = await act.run<{ overlaps: Shared[] }>(id ? `/risks/${id}` : '/risks', id ? 'PUT' : 'POST', body);
    if (saved) { setForm(null); setShared(saved.overlaps ?? []); list.reload(); }
  };
  const edit = async (id: number) => {
    act.clear();
    // The list leaves the outline out; the record has it.
    const r = (await api<any>(`/register/risk/${id}`)).record;
    const known = Object.keys(blank('', ''));
    setForm({ ...blank(gnCode, period), ...Object.fromEntries(Object.entries(r).filter(([k]) => known.includes(k)).map(([k, v]) => [k, v ?? ''])), exposed_sectors: (r.exposed_sectors || []).join(', '), area: r.area ?? null, id: r.id } as any);
  };

  return (
    <Box>
      <Stack direction="row" sx={{ mb: 1.5 }}>
        <Typography variant="body2" color="text.secondary" sx={{ flex: 1, alignSelf: 'center' }}>{t('Hazards recorded for {0}, most severe first.', [period])}</Typography>
        {canAdd && <Button variant="contained" onClick={() => { act.clear(); setForm(blank(gnCode, period)); }}>{t('Add a hazard')}</Button>}
      </Stack>
      <ErrorNote error={list.error} />
      <OverlapNote rows={shared} onClose={() => setShared([])} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{t('No hazards are recorded for this period.')}</Empty>}
      {!!list.data?.data.length && (
        <TableContainer>
          <Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="hazard">{t('Hazard')}</SortCell><SortCell sorter={sorter} id="severity">{t('Severity')}</SortCell><SortCell sorter={sorter} id="likelihood">{t('Likelihood')}</SortCell><SortCell sorter={sorter} id="households" align="right">{t('Households exposed')}</SortCell><TableCell align="right">{t('Hectares')}</TableCell><SortCell sorter={sorter} id="action">{t('Action')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><TableCell /></TableRow></TableHead>
            <TableBody>
              {list.data.data.map(r => (
                <TableRow key={r.id} hover>
                  <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => setDetail(r.id)}>{human(r.hazard_type)}</Link><Typography variant="caption" color="text.secondary" component="div">{[r.micro_location, (r.exposed_sectors || []).join(', ')].filter(Boolean).join(' · ') || '—'}</Typography></TableCell>
                  <TableCell>{human(r.severity)}</TableCell>
                  <TableCell>{human(r.likelihood)}</TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(r.households_exposed)}</TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(r.area_ha)}</TableCell>
                  <TableCell>{human(r.action_status, 'action')}</TableCell>
                  <TableCell><Stack direction="row" spacing={0.5}><StatusChip status={r.status} /><AccessChip level={r.access_level} /></Stack></TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                    {r.can_verify && <Button size="small" onClick={() => setVerify(r)}>{t('Verify')}</Button>}
                    {r.can_edit && <Button size="small" onClick={() => edit(r.id)}>{t('Edit')}</Button>}
                    {r.can_edit && <Button size="small" color="error" onClick={() => setRetire(r)}>{t('Retire')}</Button>}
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
          <DialogTitle>{form.id ? t('Edit hazard') : t('Add a hazard')}</DialogTitle>
          <DialogContent>
            {form.id && <Alert severity="info" sx={{ mb: 1.5 }}>{t('After a change the record has to be verified again.')}</Alert>}
            <Grid container spacing={1.5} sx={{ mt: 0 }}>
              <Grid item xs={12} md={4}><Pick label={t('Hazard')} required value={form.hazard_type} options={HAZARDS} onChange={v => set({ hazard_type: v })} /></Grid>
              <Grid item xs={6} md={4}><Pick label={t('Severity')} value={form.severity} options={SEVERITY} onChange={v => set({ severity: v })} /></Grid>
              <Grid item xs={6} md={4}><Pick label={t('Likelihood')} value={form.likelihood} options={LIKELIHOOD} onChange={v => set({ likelihood: v })} /></Grid>
              <Grid item xs={12}><TextField fullWidth size="small" multiline minRows={2} label={t('What happens')} value={form.hazard_detail} onChange={e => set({ hazard_detail: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" label={t('Where in the village')} value={form.micro_location} onChange={e => set({ micro_location: e.target.value })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" type="number" label={t('Latitude')} inputProps={{ step: 'any' }} disabled={!!form.area} value={form.area ? '' : form.latitude} error={!!f.latitude} helperText={f.latitude ?? (form.area ? t('Taken from the drawn area') : undefined)} onChange={e => set({ latitude: e.target.value })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" type="number" label={t('Longitude')} inputProps={{ step: 'any' }} disabled={!!form.area} value={form.area ? '' : form.longitude} error={!!f.longitude} helperText={f.longitude ?? (form.area ? t('Taken from the drawn area') : undefined)} onChange={e => set({ longitude: e.target.value })} /></Grid>
              <Grid item xs={12}><AreaDrawer gnCode={form.gn_code} value={form.area} error={f.area} color="#c62828" onChange={area => set({ area })} /></Grid>
              <Grid item xs={12} md={8}><TextField fullWidth size="small" label={t('Exposed sectors')} placeholder={t('paddy, fisheries, housing')} helperText={t('Separate with commas')} value={form.exposed_sectors} onChange={e => set({ exposed_sectors: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}><TextField fullWidth size="small" type="number" label={t('Households exposed')} inputProps={{ min: 0 }} value={form.households_exposed} error={!!f.households_exposed} helperText={f.households_exposed} onChange={e => set({ households_exposed: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" multiline minRows={2} label={t('Protection in place')} value={form.mitigation_infrastructure} onChange={e => set({ mitigation_infrastructure: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" multiline minRows={2} label={t('Ability to respond')} value={form.response_capacity} onChange={e => set({ response_capacity: e.target.value })} /></Grid>
              <Grid item xs={12} md={3}><Pick label={t('Action')} value={form.action_status} options={ACTION} onChange={v => set({ action_status: v })} /></Grid>
              <Grid item xs={12} md={3}><TextField fullWidth size="small" label={t('CEYCODE (optional)')} value={form.ceycode} error={!!f.ceycode} helperText={f.ceycode} onChange={e => set({ ceycode: e.target.value.toUpperCase() })} /></Grid>
              <Grid item xs={12} md={3}><Pick label={t('Who may see it')} value={form.access_level} options={ACCESS} onChange={v => set({ access_level: v })} /></Grid>
              <Grid item xs={12} md={3}><Pick label={t('Source')} value={String(form.source_id)} options={Object.fromEntries(sources.map(s => [String(s.id), s.name]))} empty="—" error={f.source_id} onChange={v => set({ source_id: v ? Number(v) : '' })} /></Grid>
            </Grid>
            {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy} onClick={save}>{t('Save')}</Button></DialogActions>
        </Dialog>
      )}
      {verify && <VerifyDialog kind="risk" row={verify} title={human(verify.hazard_type)} onClose={c => { setVerify(null); if (c) list.reload(); }} />}
      {retire && <RetireDialog kind="risk" id={retire.id} title={human(retire.hazard_type)} onClose={c => { setRetire(null); if (c) list.reload(); }} />}
      {detail && <RegisterRecord kind="risk" id={detail} onClose={() => { setDetail(null); list.reload(); }} />}
    </Box>
  );
};
export default RiskRegister;
