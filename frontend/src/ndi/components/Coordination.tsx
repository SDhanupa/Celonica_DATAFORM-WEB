import React, { useState } from 'react';
import { Alert, Autocomplete, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { GeoLevel, Indicator, LEVEL_LABEL, Paged, qs, useAction, useNdiQuery } from '../api';
import { useMe } from '../NdiApp';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, Pager, StatusChip, day, human, useName } from '../ui';
import { labelled, stored, t, texts, today } from '../i18n';
import FactorSearch from './FactorSearch';
import { Pick } from './Pick';

const KINDS = labelled(['data', 'referral', 'correction'], 'request');
const ANSWER = texts({ accepted: 'Accept', in_progress: 'Mark as in progress', fulfilled: 'Mark as fulfilled', declined: 'Decline', withdrawn: 'Withdraw' });
type Answer = keyof typeof ANSWER;
interface Organisations { organizations: { id: number; name: string; org_type: string }[]; mine: number[] }
const blank = { kind: 'data', from: '', to: '', area: null as GeoOption | null, ceycode: '', indicator_id: '', title: '', description: '', due_date: '' };

/** Data requests, referrals and corrections between organisations, each with its answer (UI/UX §8). */
export const Requests: React.FC = () => {
  const name = useName();
  const [box, setBox] = useState<'incoming' | 'outgoing'>('incoming');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<any>>(`/requests${qs({ box, status, page })}`);
  const orgs = useNdiQuery<Organisations>('/organizations').data;
  const indicators = useNdiQuery<Indicator[]>('/indicators').data ?? [];
  const act = useAction();
  const [form, setForm] = useState<typeof blank | null>(null);
  const [answer, setAnswer] = useState<{ id: number; status: Answer; response: string } | null>(null);
  const mine = (orgs?.organizations ?? []).filter(o => orgs?.mine.includes(o.id));
  const set = (patch: Partial<typeof blank>) => form && setForm({ ...form, ...patch });

  const send = async () => {
    if (!form) return;
    const body = { kind: form.kind, from_organization_id: Number(form.from), to_organization_id: form.to ? Number(form.to) : null, geo_level: form.area?.level ?? 'national', geo_code: form.area?.code ?? 'LK',
      subject_ceycode: form.ceycode || null, indicator_id: form.indicator_id ? Number(form.indicator_id) : null, title: form.title, description: form.description, due_date: form.due_date || null };
    if (await act.run('/requests', 'POST', body)) { setForm(null); setBox('outgoing'); setPage(1); list.reload(); }
  };
  const reply = async () => { if (answer && await act.run(`/requests/${answer.id}/respond`, 'POST', { status: answer.status, response: answer.response || null })) { setAnswer(null); list.reload(); } };
  const needsText = !!answer && ['fulfilled', 'declined'].includes(answer.status);

  return (
    <Box>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ mb: 1.5 }}>
        <ToggleButtonGroup size="small" exclusive value={box} onChange={(_, v) => { if (v) { setBox(v); setPage(1); } }} aria-label={t('Requests')}>
          <ToggleButton value="incoming">{t('Received')}</ToggleButton><ToggleButton value="outgoing">{t('Sent')}</ToggleButton>
        </ToggleButtonGroup>
        <Box sx={{ minWidth: 190 }}><Pick label={t('Status')} value={status} options={['open', 'accepted', 'in_progress', 'fulfilled', 'declined', 'withdrawn']} empty={t('All')} onChange={v => { setStatus(v); setPage(1); }} /></Box>
        <Box sx={{ flex: 1 }} />
        <Button variant="contained" disabled={!mine.length} onClick={() => { act.clear(); setForm({ ...blank, from: String(mine[0].id) }); }}>{t('New request')}</Button>
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{box === 'incoming' ? t('No requests have been sent to your organisation.') : t('Your organisation has not sent any requests.')}</Empty>}
      {list.data?.data.map(r => (
        <Box key={r.id} sx={{ py: 1.25, borderTop: 1, borderColor: 'divider' }}>
          <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
            <Typography sx={{ fontWeight: 600, flex: 1 }}>{r.title}</Typography>
            <Typography variant="caption" color="text.secondary">{KINDS[r.kind as keyof typeof KINDS]}</Typography>
            <StatusChip status={r.status} />
          </Stack>
          <Typography variant="caption" color="text.secondary" component="div">
            {[`${r.from_organization} → ${r.to_organization ?? human('steward')}`, name({ name_en: r.area_name, name_si: r.area_name_si, name_ta: r.area_name_ta }) || r.geo_code, r.indicator_name && name({ name_en: r.indicator_name, name_si: r.indicator_name_si, name_ta: r.indicator_name_ta }), r.subject_ceycode, r.due_date && t('needed by {0}', [day(r.due_date)])].filter(Boolean).join(' · ')}
          </Typography>
          <Typography variant="body2" sx={{ mt: 0.5, whiteSpace: 'pre-wrap' }}>{r.description}</Typography>
          {r.response && <Typography variant="body2" sx={{ mt: 0.5 }}>{t('Answer from {0}', [r.responded_by_name ?? '—'])}: {r.response}</Typography>}
          <Stack direction="row" sx={{ mt: 0.5, flexWrap: 'wrap', gap: 0.5 }}>
            {r.can_respond && (['accepted', 'in_progress', 'fulfilled', 'declined'] as Answer[]).filter(s => s !== r.status).map(s => <Button key={s} size="small" onClick={() => { act.clear(); setAnswer({ id: r.id, status: s, response: '' }); }}>{ANSWER[s]}</Button>)}
            {r.can_withdraw && <Button size="small" color="error" onClick={() => { act.clear(); setAnswer({ id: r.id, status: 'withdrawn', response: '' }); }}>{ANSWER.withdrawn}</Button>}
          </Stack>
        </Box>
      ))}
      <Pager page={list.data} onPage={setPage} />

      {form && (
        <Dialog open onClose={() => setForm(null)} fullWidth maxWidth="sm">
          <DialogTitle>{t('New request')}</DialogTitle>
          <DialogContent>
            <Stack spacing={1.5} sx={{ mt: 1 }}>
              <Grid container spacing={1.5}>
                <Grid item xs={12} sm={5}><Pick label={t('Kind')} value={form.kind} options={KINDS} onChange={v => set({ kind: v })} /></Grid>
                <Grid item xs={12} sm={7}><Pick label={t('From')} value={form.from} options={Object.fromEntries(mine.map(o => [String(o.id), o.name]))} onChange={v => set({ from: v })} /></Grid>
              </Grid>
              <Pick label={t('To')} value={form.to} options={Object.fromEntries((orgs?.organizations ?? []).filter(o => String(o.id) !== form.from).map(o => [String(o.id), `${o.name} (${human(o.org_type)})`]))} empty={human('steward')} error={act.fields.to_organization_id} onChange={v => set({ to: v })} />
              <GeoPicker value={form.area} onChange={v => set({ area: v })} label={t('Area (empty for the whole country)')} />
              {act.fields.geo_code && <Typography variant="caption" color="error">{act.fields.geo_code}</Typography>}
              <Autocomplete size="small" options={indicators} value={indicators.find(i => String(i.id) === form.indicator_id) ?? null} getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.id === b.id} renderOption={(props, i) => <li {...props} key={i.id}>{name(i)}</li>}
                onChange={(_, v) => set({ indicator_id: v ? String(v.id) : '' })} renderInput={p => <TextField {...p} label={t('Indicator')} />} />
              {form.ceycode ? <Box><Chip label={t('Administration factor: {0}', [form.ceycode])} onDelete={() => set({ ceycode: '' })} /></Box> : <FactorSearch label={t('Administration factor')} onPick={c => set({ ceycode: c })} />}
              <TextField size="small" label={t('Title')} value={form.title} error={!!act.fields.title} helperText={act.fields.title ?? t('At least 5 characters')} onChange={e => set({ title: e.target.value })} />
              <TextField size="small" multiline minRows={3} label={t('What you need and why')} value={form.description} error={!!act.fields.description} helperText={act.fields.description ?? t('At least 10 characters')} onChange={e => set({ description: e.target.value })} />
              <TextField size="small" type="date" label={t('Needed by')} InputLabelProps={{ shrink: true }} inputProps={{ min: today() }} value={form.due_date} error={!!act.fields.due_date} helperText={act.fields.due_date} onChange={e => set({ due_date: e.target.value })} />
              {act.error && !Object.keys(act.fields).length && <Alert severity="error">{act.error}</Alert>}
            </Stack>
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || form.title.trim().length < 5 || form.description.trim().length < 10 || !form.from} onClick={send}>{t('Send')}</Button></DialogActions>
        </Dialog>
      )}
      {answer && (
        <Dialog open onClose={() => setAnswer(null)} fullWidth maxWidth="sm">
          <DialogTitle>{ANSWER[answer.status]}</DialogTitle>
          <DialogContent>
            <TextField fullWidth multiline minRows={3} sx={{ mt: 1 }} label={needsText ? t('Your answer (needed)') : t('Your answer')} value={answer.response} onChange={e => setAnswer({ ...answer, response: e.target.value })} />
            {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setAnswer(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || (needsText && !answer.response.trim())} onClick={reply}>{t('Confirm')}</Button></DialogActions>
        </Dialog>
      )}
    </Box>
  );
};

const emptyBody = { id: 0, name: '', body_type: 'committee', area: null as GeoOption | null, organization_id: '', mandate: '', reports_to_id: '', source_reference: '', status: 'proposed' };

/** Committees and coordination units from the national level to the GN, and who reports to whom (Praja Shakthi circular). */
export const CoordinationBodies: React.FC = () => {
  const me = useMe();
  const name = useName();
  const list = useNdiQuery<any[]>('/coordination-bodies');
  const orgs = useNdiQuery<Organisations>('/organizations').data;
  const act = useAction();
  const [form, setForm] = useState<typeof emptyBody | null>(null);
  const manages = !!me && (me.steward || me.actions.includes('manage'));
  const set = (patch: Partial<typeof emptyBody>) => form && setForm({ ...form, ...patch });
  const save = async () => {
    if (!form) return;
    const body = { name: form.name, body_type: form.body_type, status: form.status, geo_level: form.area?.level ?? 'national', geo_code: form.area?.code ?? 'LK', organization_id: form.organization_id ? Number(form.organization_id) : null,
      reports_to_id: form.reports_to_id ? Number(form.reports_to_id) : null, mandate: form.mandate || null, source_reference: form.source_reference || null };
    if (await act.run(form.id ? `/coordination-bodies/${form.id}` : '/coordination-bodies', form.id ? 'PUT' : 'POST', body)) { setForm(null); list.reload(); }
  };
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 1.5 }}>
        <Typography variant="body2" color="text.secondary" sx={{ flex: 1 }}>{t('Committees and coordination units from the national level to the GN division, and who reports to whom. Only the national data steward confirms a body against the official circular.')}</Typography>
        {manages && <Box><Button variant="outlined" onClick={() => { act.clear(); setForm({ ...emptyBody }); }}>{t('Add a body')}</Button></Box>}
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.length && <Empty>{t('No coordination bodies are recorded yet.')}</Empty>}
      {!!list.data?.length && (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Body')}</TableCell><TableCell>{t('Level')}</TableCell><TableCell>{t('Reports to')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell /></TableRow></TableHead>
          <TableBody>
            {list.data.map(b => (
              <TableRow key={b.id}>
                <TableCell><Typography variant="body2">{stored(b.name)}</Typography><Typography variant="caption" color="text.secondary">{[human(b.body_type), b.organization, stored(b.mandate)].filter(Boolean).join(' · ')}</Typography></TableCell>
                <TableCell>{LEVEL_LABEL[b.geo_level as GeoLevel]}{b.geo_level !== 'national' && ` · ${name({ name_en: b.area_name, name_si: b.area_name_si, name_ta: b.area_name_ta }) || b.geo_code}`}</TableCell>
                <TableCell>{stored(b.reports_to) || '—'}</TableCell>
                <TableCell><StatusChip status={b.status} /></TableCell>
                <TableCell align="right">{manages && <Button size="small" onClick={() => { act.clear(); setForm({ id: b.id, name: b.name, body_type: b.body_type, status: b.status, area: b.geo_level === 'national' ? null : { level: b.geo_level, code: b.geo_code, name_en: b.area_name ?? b.geo_code, name_si: b.area_name_si, name_ta: b.area_name_ta }, organization_id: b.organization_id ? String(b.organization_id) : '', reports_to_id: b.reports_to_id ? String(b.reports_to_id) : '', mandate: b.mandate ?? '', source_reference: b.source_reference ?? '' }); }}>{t('Edit')}</Button>}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table></TableContainer>
      )}
      {form && (
        <Dialog open onClose={() => setForm(null)} fullWidth maxWidth="sm">
          <DialogTitle>{form.id ? t('Edit coordination body') : t('Add a coordination body')}</DialogTitle>
          <DialogContent>
            <Stack spacing={1.5} sx={{ mt: 1 }}>
              <TextField size="small" label={t('Name')} value={form.name} onChange={e => set({ name: e.target.value })} />
              <Stack direction="row" spacing={1}><Pick label={t('Type')} value={form.body_type} options={['committee', 'coordination_unit', 'task_force', 'council', 'secretariat', 'other']} onChange={v => set({ body_type: v })} /><Pick label={t('Status')} value={form.status} options={me?.steward ? ['proposed', 'verified', 'inactive'] : ['proposed', 'inactive']} onChange={v => set({ status: v })} /></Stack>
              <GeoPicker value={form.area} onChange={v => set({ area: v })} label={t('Area (empty for the whole country)')} />
              {act.fields.geo_code && <Typography variant="caption" color="error">{act.fields.geo_code}</Typography>}
              <Pick label={t('Host organisation')} value={form.organization_id} options={Object.fromEntries((orgs?.organizations ?? []).map(o => [String(o.id), o.name]))} empty="—" onChange={v => set({ organization_id: v })} />
              <Pick label={t('Reports to')} value={form.reports_to_id} options={Object.fromEntries((list.data ?? []).filter(b => b.id !== form.id).map(b => [String(b.id), b.name]))} empty="—" error={act.fields.reports_to_id} onChange={v => set({ reports_to_id: v })} />
              <TextField size="small" multiline minRows={2} label={t('Mandate')} value={form.mandate} onChange={e => set({ mandate: e.target.value })} />
              <TextField size="small" label={t('Source (circular, gazette, minutes)')} value={form.source_reference} onChange={e => set({ source_reference: e.target.value })} />
              {act.error && <Alert severity="error">{act.error}</Alert>}
            </Stack>
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || !form.name.trim()} onClick={save}>{t('Save')}</Button></DialogActions>
        </Dialog>
      )}
    </Box>
  );
};
