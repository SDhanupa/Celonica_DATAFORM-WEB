import React, { useState } from 'react';
import { Alert, Autocomplete, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, IconButton, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { DeleteOutline } from '@mui/icons-material';
import { Paged, SECTIONS, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { AccessChip, Empty, ErrorNote, Loading, Pager, SortCell, StatusChip, human, num, useSorter } from '../ui';
import { config, label, labelled, t, today } from '../i18n';
import AreaDrawer, { Outline } from './AreaMap';
import { OverlapNote, Pick, RegisterRecord, RetireDialog, Shared, Served, ServedDivisions, VerifyDialog } from './RegisterDialogs';

export interface Source { id: number; code: string; name: string; source_type: string }
interface Asset {
  id: number; gn_code: string; ceycode: string | null; section: string; asset_type: string; name: string; description: string | null; quantity: string | null; unit: string | null;
  condition: string; ownership: string; capacity: string | null; operating_status: string; latitude: string | null; longitude: string | null; area_ha: string | null; location_name: string | null;
  location_verified: boolean; status: string; access_level: string; source_id: number | null; source_name?: string | null; source_note: string | null; collected_on: string | null;
  collected_by_name?: string | null; verified_by_name?: string | null; can_edit: boolean; can_verify: boolean; settable: string[]; open_feedback: number;
}
const CONDITION = ['good', 'fair', 'poor', 'unusable', 'unknown'];
const OWNERSHIP = ['public', 'community', 'private', 'religious', 'state_enterprise', 'cooperative', 'unknown'];
const OPERATING = ['operational', 'partly_operational', 'not_operational', 'under_construction', 'unused', 'unknown'];
export const ACCESS = labelled(['public', 'internal', 'restricted', 'confidential']);
const REGISTER_SECTIONS = labelled(Object.keys(SECTIONS).filter(k => k !== 'identification'));
/** The types with a name in all three languages; a new one can still be typed. */
const typeList = () => Object.keys(config().labels ?? {}).filter(k => k.startsWith('type.')).map(k => k.slice(5));

const blank = (gn: string) => ({ gn_code: gn, ceycode: '', section: 'physical', asset_type: '', name: '', description: '', quantity: '', unit: '', condition: 'unknown', ownership: 'unknown',
  capacity: '', operating_status: 'unknown', latitude: '', longitude: '', area: null as Outline | null, location_name: '', access_level: 'public', source_id: '' as number | '', source_note: '', collected_on: '', covers: [] as Served[], attributes: [] as { code: string; value: string; unit: string }[] });
const code = (s: string) => s.trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40);

/** Resource register for one GN (UI/UX §9 "Resource register"): every asset with condition, ownership, status, location and source. */
const ResourceRegister: React.FC<{ gnCode: string; sources: Source[]; canAdd: boolean }> = ({ gnCode, sources, canAdd }) => {
  const api = useNdiApi();
  const [page, setPage] = useState(1);
  const [section, setSection] = useState('');
  const [q, setQ] = useState('');
  const sorter = useSorter(() => setPage(1));
  const [shared, setShared] = useState<Shared[]>([]);
  const list = useNdiQuery<Paged<Asset>>(`/assets${qs({ gn_code: gnCode, section, q: q.trim().length > 1 ? q.trim() : '', sort: sorter.sort, page })}`);
  const [form, setForm] = useState<ReturnType<typeof blank> & { id?: number } | null>(null);
  const [verify, setVerify] = useState<Asset | null>(null);
  const [retire, setRetire] = useState<Asset | null>(null);
  const [detail, setDetail] = useState<number | null>(null);
  const act = useAction();

  const edit = async (a: Asset) => {
    const d = await api<any>(`/register/asset/${a.id}`);
    const x = d.record;
    setForm({ id: x.id, gn_code: x.gn_code, ceycode: x.ceycode ?? '', section: x.section, asset_type: x.asset_type, name: x.name, description: x.description ?? '', quantity: x.quantity ?? '', unit: x.unit ?? '',
      condition: x.condition, ownership: x.ownership, capacity: x.capacity ?? '', operating_status: x.operating_status, latitude: x.latitude ?? '', longitude: x.longitude ?? '', area: x.area ?? null, location_name: x.location_name ?? '',
      access_level: x.access_level, source_id: x.source_id ?? '', source_note: x.source_note ?? '', collected_on: x.collected_on ?? '', covers: d.covers, attributes: d.attributes.map((y: any) => ({ code: y.code, value: y.value, unit: y.unit ?? '' })) });
  };
  const save = async () => {
    if (!form) return;
    const { id, ...body } = form;
    const nul = (v: string | number) => (v === '' ? null : v);
    const payload = { ...body, ceycode: nul(body.ceycode), quantity: nul(body.quantity), latitude: nul(body.latitude), longitude: nul(body.longitude), source_id: nul(body.source_id), collected_on: nul(body.collected_on),
      covers: body.covers.map(c => c.gn_code), attributes: body.attributes.filter(a => a.code.trim() && a.value.trim()).map(a => ({ code: code(a.code), value: a.value, unit: a.unit || null })) };
    const saved = await act.run<{ overlaps: Shared[] }>(id ? `/assets/${id}` : '/assets', id ? 'PUT' : 'POST', payload);
    if (saved) { setForm(null); setShared(saved.overlaps ?? []); list.reload(); }
  };
  const set = (patch: Partial<ReturnType<typeof blank>>) => form && setForm({ ...form, ...patch });
  const f = act.fields;

  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mb: 1.5 }}>
        <Box sx={{ minWidth: 220 }}><Pick label={t('Section')} value={section} options={REGISTER_SECTIONS} empty={t('All sections')} onChange={v => { setSection(v); setPage(1); }} /></Box>
        <TextField size="small" label={t('Search by name or type')} value={q} onChange={e => { setQ(e.target.value); setPage(1); }} />
        <Box sx={{ flex: 1 }} />
        {canAdd && <Button variant="contained" onClick={() => { act.clear(); setForm(blank(gnCode)); }}>{t('Add a resource')}</Button>}
      </Stack>
      <ErrorNote error={list.error} />
      <OverlapNote rows={shared} onClose={() => setShared([])} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{section || q ? t('No resource matches.') : t('No resources are registered yet.')}</Empty>}
      {!!list.data?.data.length && (
        <TableContainer>
          <Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="name">{t('Resource')}</SortCell><SortCell sorter={sorter} id="quantity" align="right">{t('Quantity')}</SortCell><SortCell sorter={sorter} id="area" align="right">{t('Hectares')}</SortCell><SortCell sorter={sorter} id="condition">{t('Condition')}</SortCell><SortCell sorter={sorter} id="operating">{t('In use')}</SortCell><TableCell>{t('Location')}</TableCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><TableCell /></TableRow></TableHead>
            <TableBody>
              {list.data.data.map(a => (
                <TableRow key={a.id} hover>
                  <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => setDetail(a.id)}>{a.name}</Link><Typography variant="caption" color="text.secondary" component="div">{[human(a.asset_type, 'type'), human(a.section), human(a.ownership)].join(' · ')}</Typography></TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{a.quantity !== null ? `${num(a.quantity)} ${a.unit ?? ''}` : '—'}</TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(a.area_ha)}</TableCell>
                  <TableCell>{human(a.condition)}</TableCell>
                  <TableCell>{human(a.operating_status)}</TableCell>
                  <TableCell>{a.latitude ? (a.location_verified ? t('Checked') : t('Not checked')) : t('Not on the map')}</TableCell>
                  <TableCell><Stack direction="row" spacing={0.5}><StatusChip status={a.status} /><AccessChip level={a.access_level} /></Stack>{a.open_feedback > 0 && <Typography variant="caption" color="warning.dark">{t('{0} comments to answer', [num(a.open_feedback)])}</Typography>}</TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                    {a.can_verify && <Button size="small" onClick={() => setVerify(a)}>{t('Verify')}</Button>}
                    {a.can_edit && <Button size="small" onClick={() => { act.clear(); edit(a); }}>{t('Edit')}</Button>}
                    {a.can_edit && <Button size="small" color="error" onClick={() => setRetire(a)}>{t('Retire')}</Button>}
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
          <DialogTitle>{form.id ? t('Edit resource') : t('Add a resource')}</DialogTitle>
          <DialogContent>
            {form.id && <Alert severity="info" sx={{ mb: 1.5 }}>{t('After a change the record has to be verified again.')}</Alert>}
            <Grid container spacing={1.5} sx={{ mt: 0 }}>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" required label={t('Name')} value={form.name} error={!!f.name} helperText={f.name} onChange={e => set({ name: e.target.value })} /></Grid>
              <Grid item xs={12} md={3}>
                <Autocomplete freeSolo size="small" options={typeList()} value={form.asset_type} getOptionLabel={o => (typeList().includes(o) ? label(o, 'type') : o ? human(o) : '')} onChange={(_, v) => set({ asset_type: code(v ?? '') })}
                  onInputChange={(_, v, why) => why === 'input' && set({ asset_type: code(v) })} renderInput={p => <TextField {...p} required label={t('Type')} error={!!f.asset_type} helperText={f.asset_type} />} />
              </Grid>
              <Grid item xs={12} md={3}><Pick label={t('Section')} required value={form.section} options={REGISTER_SECTIONS} error={f.section} onChange={v => set({ section: v })} /></Grid>
              <Grid item xs={12}><TextField fullWidth size="small" multiline minRows={2} label={t('Description')} value={form.description} onChange={e => set({ description: e.target.value })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" type="number" label={t('Quantity')} inputProps={{ min: 0, step: 'any' }} value={form.quantity} error={!!f.quantity} helperText={f.quantity} onChange={e => set({ quantity: e.target.value })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" label={t('Unit')} placeholder={"ha, m³"} value={form.unit} onChange={e => set({ unit: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" label={t('Capacity')} placeholder={t('for example 120 pupils')} value={form.capacity} onChange={e => set({ capacity: e.target.value })} /></Grid>
              <Grid item xs={12} md={4}><Pick label={t('Condition')} value={form.condition} options={CONDITION} onChange={v => set({ condition: v })} /></Grid>
              <Grid item xs={12} md={4}><Pick label={t('Ownership')} value={form.ownership} options={OWNERSHIP} onChange={v => set({ ownership: v })} /></Grid>
              <Grid item xs={12} md={4}><Pick label={t('In use')} value={form.operating_status} options={OPERATING} onChange={v => set({ operating_status: v })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" type="number" label={t('Latitude')} inputProps={{ step: 'any', min: 5.8, max: 10 }} disabled={!!form.area} value={form.area ? '' : form.latitude} error={!!f.latitude} helperText={f.latitude ?? (form.area ? t('Taken from the drawn area') : '5.8 – 10')} onChange={e => set({ latitude: e.target.value })} /></Grid>
              <Grid item xs={6} md={3}><TextField fullWidth size="small" type="number" label={t('Longitude')} inputProps={{ step: 'any', min: 79.4, max: 82 }} disabled={!!form.area} value={form.area ? '' : form.longitude} error={!!f.longitude} helperText={f.longitude ?? (form.area ? t('Taken from the drawn area') : '79.4 – 82')} onChange={e => set({ longitude: e.target.value })} /></Grid>
              <Grid item xs={12} md={6}><TextField fullWidth size="small" label={t('Place')} value={form.location_name} onChange={e => set({ location_name: e.target.value })} /></Grid>
              <Grid item xs={12}><AreaDrawer gnCode={form.gn_code} value={form.area} error={f.area} onChange={area => set({ area })} /></Grid>
              <Grid item xs={12}><ServedDivisions value={form.covers} own={gnCode} error={f.covers ?? f['covers.0']} onChange={v => set({ covers: v })} /></Grid>
              <Grid item xs={12} md={3}><TextField fullWidth size="small" label={t('CEYCODE (optional)')} value={form.ceycode} error={!!f.ceycode} helperText={f.ceycode} onChange={e => set({ ceycode: e.target.value.toUpperCase() })} /></Grid>
              <Grid item xs={12} md={3}><Pick label={t('Who may see it')} value={form.access_level} options={ACCESS} onChange={v => set({ access_level: v })} /></Grid>
              <Grid item xs={12} md={3}><Pick label={t('Source')} value={String(form.source_id)} options={Object.fromEntries(sources.map(s => [String(s.id), s.name]))} empty="—" error={f.source_id} onChange={v => set({ source_id: v ? Number(v) : '' })} /></Grid>
              <Grid item xs={12} md={3}><TextField fullWidth size="small" type="date" label={t('Collected on')} InputLabelProps={{ shrink: true }} inputProps={{ max: today() }} value={form.collected_on} error={!!f.collected_on} helperText={f.collected_on} onChange={e => set({ collected_on: e.target.value })} /></Grid>
              <Grid item xs={12}><TextField fullWidth size="small" label={t('Note on the source')} value={form.source_note} onChange={e => set({ source_note: e.target.value })} /></Grid>
              <Grid item xs={12}>
                <Typography variant="body2" sx={{ mb: 1 }}>{t('More details')}</Typography>
                {form.attributes.map((a, i) => (
                  <Stack key={i} direction="row" spacing={1} sx={{ mb: 1 }}>
                    <TextField size="small" label={t('What')} value={a.code} error={!!f[`attributes.${i}.code`]} helperText={f[`attributes.${i}.code`]} onChange={e => set({ attributes: form.attributes.map((x, j) => j === i ? { ...x, code: e.target.value } : x) })} />
                    <TextField size="small" label={t('Value')} sx={{ flex: 1 }} value={a.value} onChange={e => set({ attributes: form.attributes.map((x, j) => j === i ? { ...x, value: e.target.value } : x) })} />
                    <TextField size="small" label={t('Unit')} sx={{ width: 110 }} value={a.unit} onChange={e => set({ attributes: form.attributes.map((x, j) => j === i ? { ...x, unit: e.target.value } : x) })} />
                    <IconButton aria-label={t('Remove')} onClick={() => set({ attributes: form.attributes.filter((_, j) => j !== i) })}><DeleteOutline /></IconButton>
                  </Stack>
                ))}
                <Button size="small" onClick={() => set({ attributes: [...form.attributes, { code: '', value: '', unit: '' }] })}>{t('Add a detail')}</Button>
              </Grid>
            </Grid>
            {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || !form.name.trim() || !form.asset_type} onClick={save}>{t('Save')}</Button></DialogActions>
        </Dialog>
      )}
      {verify && <VerifyDialog kind="asset" row={verify} title={verify.name} onClose={c => { setVerify(null); if (c) list.reload(); }} />}
      {retire && <RetireDialog kind="asset" id={retire.id} title={retire.name} onClose={c => { setRetire(null); if (c) list.reload(); }} />}
      {detail && <RegisterRecord kind="asset" id={detail} onClose={() => { setDetail(null); list.reload(); }} />}
    </Box>
  );
};
export default ResourceRegister;
