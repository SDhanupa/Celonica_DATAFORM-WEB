import React, { useState } from 'react';
import { Alert, Box, Button, Checkbox, FormControlLabel, Link, Stack, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { LEVEL_LABEL, Paged, qs, useAction, useNdiQuery } from '../../api';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, Pager, StatusChip, day, human, num, pct, useName } from '../../ui';
import { label, nameOf, t, today } from '../../i18n';
import { DateField, FormDialog } from '../FormDialog';
import { Pick } from '../Pick';

const METHODS = ['sum', 'count_true', 'mean', 'median', 'weighted_mean', 'ratio', 'distribution', 'none'];
const parts = (r: any, k: string) => nameOf({ name_en: r[`${k}_en`], name_si: r[`${k}_si`], name_ta: r[`${k}_ta`] });
/** The rule as a sentence: how the answers of GN divisions become one figure. */
const inWords = (r: any) => [label(r.method, 'rule'), r.method === 'ratio' && `${parts(r, 'numerator')} ÷ ${parts(r, 'denominator')}`, r.method === 'weighted_mean' && t('weighted by {0}', [parts(r, 'weight')]), r.min_sample > 1 && t('published from {0} divisions', [num(r.min_sample)])].filter(Boolean).join(' · ');

/** Earlier versions of one rule; kept, so an old report can still be explained. */
const Versions: React.FC<{ id: number }> = ({ id }) => {
  const q = useNdiQuery<any[]>(`/aggregation-rules?indicator_id=${id}`);
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  return <>{q.data.map(r => (
    <Typography key={r.id} variant="body2" sx={{ py: 0.5 }}>{t('Version {0}', [r.version])} · {inWords(r)} · {t('from {0}', [day(r.valid_from)])}{r.valid_to ? ` ${t('until {0}', [day(r.valid_to)])}` : ''} · {r.approval_status === 'approved' ? t('approved by {0}: {1}', [r.approved_by_name ?? '—', r.approval_note ?? '']) : human('proposed')}</Typography>
  ))}</>;
};

/** Approval of the calculation rules (Architecture §5). A changed rule becomes a new version that has to be approved again. */
export const CalculationRules: React.FC = () => {
  const name = useName();
  const [f, setF] = useState({ status: 'proposed', method: '', q: '' });
  const [page, setPage] = useState(1);
  const [picked, setPicked] = useState<number[]>([]);
  const [note, setNote] = useState<string | null>(null);
  const [shown, setShown] = useState<number | null>(null);
  const list = useNdiQuery<Paged<any> & { counts: { proposed: number; approved: number } }>(`/aggregation-rules${qs({ ...f, q: f.q.trim(), page })}`);
  const act = useAction();
  const set = (patch: Partial<typeof f>) => { setF({ ...f, ...patch }); setPage(1); setPicked([]); };
  const rows = list.data?.data ?? [];
  const open = rows.filter(r => r.approval_status === 'proposed').map(r => r.id as number);
  const total = (list.data?.counts.proposed ?? 0) + (list.data?.counts.approved ?? 0);
  const approve = async () => { if (await act.run('/admin/aggregation-rules/approve', 'POST', { ids: picked, note })) { setNote(null); setPicked([]); setPage(1); list.reload(); } };
  return (
    <Box>
      <Typography color="text.secondary" sx={{ mb: 2, maxWidth: '75ch' }}>{t('A rule says how the answers of GN divisions become the figure of a DS division, a district and the country. Read each one and approve it with the decision it rests on. Until then its figures are shown as "not approved yet".')} {list.data && t('{0} of {1} approved.', [num(list.data.counts.approved), num(total)])}</Typography>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <TextField size="small" label={t('Search by name or code')} value={f.q} onChange={e => set({ q: e.target.value })} sx={{ minWidth: 220 }} />
        <Box sx={{ minWidth: 170 }}><Pick label={t('Status')} value={f.status} options={['proposed', 'approved']} empty={t('All')} onChange={v => set({ status: v })} /></Box>
        <Box sx={{ minWidth: 200 }}><Pick label={t('How divisions add up')} group="rule" value={f.method} options={METHODS} empty={t('All')} onChange={v => set({ method: v })} /></Box>
        <Box sx={{ flex: 1 }} />
        <Button variant="contained" disabled={!picked.length} onClick={() => { act.clear(); setNote(''); }}>{t('Approve {0} rules', [num(picked.length)])}</Button>
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !rows.length && <Empty>{f.status === 'proposed' && !f.q && !f.method ? t('Every rule is approved.') : t('Nothing found')}</Empty>}
      {rows.length > 0 && (
        <TableContainer><Table size="small">
          <TableHead><TableRow>
            <TableCell padding="checkbox"><Checkbox size="small" disabled={!open.length} checked={open.length > 0 && open.every(id => picked.includes(id))} indeterminate={picked.length > 0 && !open.every(id => picked.includes(id))} onChange={e => setPicked(e.target.checked ? open : [])} inputProps={{ 'aria-label': t('Choose every rule on this page') }} /></TableCell>
            <TableCell>{t('Indicator')}</TableCell><TableCell>{t('Rule')}</TableCell><TableCell>{t('Version')}</TableCell><TableCell>{t('Status')}</TableCell>
          </TableRow></TableHead>
          <TableBody>{rows.map(r => (
            <React.Fragment key={r.id}>
              <TableRow hover>
                <TableCell padding="checkbox"><Checkbox size="small" disabled={r.approval_status !== 'proposed'} checked={picked.includes(r.id)} onChange={e => setPicked(e.target.checked ? [...picked, r.id] : picked.filter(x => x !== r.id))} inputProps={{ 'aria-label': name(r) }} /></TableCell>
                <TableCell><Typography variant="body2" sx={{ fontWeight: 500 }}>{name(r)}</Typography><Typography variant="caption" color="text.secondary">{r.code}</Typography></TableCell>
                <TableCell>{inWords(r)}</TableCell>
                <TableCell><Link component="button" underline="hover" aria-expanded={shown === r.indicator_id} onClick={() => setShown(shown === r.indicator_id ? null : r.indicator_id)}>{num(r.version)}</Link></TableCell>
                <TableCell><StatusChip status={r.approval_status} />{r.approved_by_name && <Typography variant="caption" color="text.secondary" component="div">{r.approved_by_name}, {day(r.approved_at)}</Typography>}</TableCell>
              </TableRow>
              {shown === r.indicator_id && <TableRow><TableCell /><TableCell colSpan={4}><Versions id={r.indicator_id} /></TableCell></TableRow>}
            </React.Fragment>
          ))}</TableBody>
        </Table></TableContainer>
      )}
      <Pager page={list.data} onPage={p => { setPage(p); setPicked([]); }} />
      {note !== null && (
        <FormDialog title={t('Approve {0} rules', [num(picked.length)])} save={t('Approve')} error={act.error} busy={act.busy} ready={note.trim().length >= 5} onClose={() => setNote(null)} onSave={approve}>
          <Typography variant="body2" sx={{ maxHeight: 180, overflowY: 'auto' }}>{rows.filter(r => picked.includes(r.id)).map(name).join(', ')}</Typography>
          <TextField size="small" autoFocus multiline minRows={2} label={t('What the decision rests on')} helperText={t('For example the meeting and its date, or the official handbook.')} value={note} onChange={e => setNote(e.target.value)} />
        </FormDialog>
      )}
    </Box>
  );
};

/** The areas the work starts in (Proposal §21), each with how ready its divisions are. */
export const PilotAreas: React.FC = () => {
  const name = useName();
  const q = useNdiQuery<any[]>('/pilot-areas');
  const act = useAction();
  const [add, setAdd] = useState<{ area: GeoOption | null; started_on: string; decision: string } | null>(null);
  const [end, setEnd] = useState<{ id: number; title: string; ended_on: string; reason: string; from: string } | null>(null);
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const part = (n: number, all: number) => `${num(n)} (${pct(all ? (100 * n) / all : null)})`;
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('Reports can show every success measure for these areas alone. An area that has ended stays in the list.')}</Typography>
        <Button variant="contained" onClick={() => { act.clear(); setAdd({ area: null, started_on: today(), decision: '' }); }}>{t('Add a pilot area')}</Button>
      </Stack>
      {!q.data.length && <Empty>{t('No pilot area has been chosen yet. Add the province, district, DS division or GN division where the work starts.')}</Empty>}
      {q.data.length > 0 && (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Area')}</TableCell><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Village profiles')}</TableCell><TableCell align="right">{t('Verified')}</TableCell><TableCell align="right">{t('Active CDCs')}</TableCell><TableCell align="right">{t('Village plans')}</TableCell><TableCell /></TableRow></TableHead>
          <TableBody>{q.data.map(p => (
            <TableRow key={p.id} hover sx={{ opacity: p.ended ? 0.65 : 1 }}>
              <TableCell><Typography variant="body2" sx={{ fontWeight: 600 }}>{name(p)}</Typography><Typography variant="caption" color="text.secondary">{[LEVEL_LABEL[p.geo_level as keyof typeof LEVEL_LABEL], t('{0} GN divisions', [num(p.gn_count)]), p.decision].join(' · ')}</Typography></TableCell>
              <TableCell sx={{ whiteSpace: 'nowrap' }}>{day(p.started_on)}{p.ended_on ? ` – ${day(p.ended_on)}` : ''}</TableCell>
              <TableCell align="right">{part(p.with_profile, p.gn_count)}</TableCell><TableCell align="right">{part(p.profiles_verified, p.gn_count)}</TableCell><TableCell align="right">{part(p.with_cdc, p.gn_count)}</TableCell><TableCell align="right">{part(p.with_plan, p.gn_count)}</TableCell>
              <TableCell align="right">{!p.ended_on && <Button size="small" onClick={() => { act.clear(); setEnd({ id: p.id, title: name(p), ended_on: today(), reason: '', from: p.started_on }); }}>{t('End')}</Button>}</TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      )}
      {add && (
        <FormDialog title={t('Add a pilot area')} error={act.error} busy={act.busy} ready={!!add.area && add.area.level !== 'national' && add.decision.trim().length >= 5} onClose={() => setAdd(null)}
          onSave={async () => { if (await act.run('/admin/pilot-areas', 'POST', { geo_level: add.area!.level, geo_code: add.area!.code, started_on: add.started_on, decision: add.decision })) { setAdd(null); q.reload(); } }}>
          <GeoPicker value={add.area} onChange={area => setAdd({ ...add, area })} />
          <DateField label={t('Starts on')} value={add.started_on} error={f.started_on} onChange={v => setAdd({ ...add, started_on: v })} />
          <TextField size="small" multiline minRows={2} label={t('Who decided this, and where')} value={add.decision} error={!!f.decision} helperText={f.decision} onChange={e => setAdd({ ...add, decision: e.target.value })} />
        </FormDialog>
      )}
      {end && (
        <FormDialog title={t('End the pilot in {0}', [end.title])} save={t('End the pilot')} error={act.error} busy={act.busy} ready={end.reason.trim().length >= 5} onClose={() => setEnd(null)}
          onSave={async () => { if (await act.run(`/admin/pilot-areas/${end.id}/end`, 'POST', { ended_on: end.ended_on, reason: end.reason })) { setEnd(null); q.reload(); } }}>
          <DateField label={t('Ends on')} min={end.from} value={end.ended_on} error={f.ended_on} onChange={v => setEnd({ ...end, ended_on: v })} />
          <TextField size="small" autoFocus multiline minRows={2} label={t('Reason')} value={end.reason} error={!!f.reason} helperText={f.reason ?? t('At least 5 characters')} onChange={e => setEnd({ ...end, reason: e.target.value })} />
        </FormDialog>
      )}
    </Box>
  );
};

const AGREEMENT = ['reference', 'title', 'source_id', 'organization_id', 'document_id', 'provider', 'recipient', 'purpose', 'data_covered', 'legal_basis', 'max_access_level', 'frequency', 'starts_on', 'ends_on', 'status'];

/** Data-sharing agreements (Proposal §19): who gives which data to whom, why, on which legal basis and until when. */
export const Agreements: React.FC = () => {
  const q = useNdiQuery<any[]>('/agreements');
  const sources = useNdiQuery<any[]>('/sources').data;
  const orgs = useNdiQuery<{ organizations: { id: number; name: string }[] }>('/organizations').data?.organizations;
  const docs = useNdiQuery<{ documents: any[] }>('/governance-documents').data?.documents;
  const act = useAction();
  const [form, setForm] = useState<Record<string, any> | null>(null);
  const f = act.fields;
  const set = (patch: Record<string, unknown>) => setForm({ ...form, ...patch });
  const open = (a: any = { status: 'draft', frequency: 'annual', max_access_level: 'internal', starts_on: today() }) => { act.clear(); setForm({ id: a.id, personal_data: !!a.personal_data, ...Object.fromEntries(AGREEMENT.map(k => [k, a[k] === null || a[k] === undefined ? '' : String(a[k])])) }); };
  const save = async () => {
    const { id, personal_data, ...rest } = form!;
    if (await act.run(id ? `/admin/agreements/${id}` : '/admin/agreements', id ? 'PUT' : 'POST', { ...Object.fromEntries(Object.entries(rest).map(([k, v]) => [k, v === '' ? null : v])), personal_data })) { setForm(null); q.reload(); }
  };
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const text = (k: string, title: string, more: object = {}) => <TextField size="small" fullWidth label={title} value={form![k]} error={!!f[k]} helperText={f[k]} onChange={e => set({ [k]: e.target.value })} {...more} />;
  const choose = (rows: any[] | null | undefined, title: (r: any) => string) => (rows ?? []).map(r => [String(r.id), title(r)] as [string, string]);
  const row = { direction: { xs: 'column', sm: 'row' } as const, spacing: 1.5 };
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('A source marked as "needs an agreement" accepts no new records until an agreement for it is in force. An agreement is in force with its signed document, between its two dates.')}</Typography>
        <Button variant="contained" onClick={() => open()}>{t('Add an agreement')}</Button>
      </Stack>
      {!q.data.length && <Empty>{t('No agreement is registered yet. Add the signed document under Official documents first, then register the agreement here.')}</Empty>}
      {q.data.length > 0 && (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Agreement')}</TableCell><TableCell>{t('From and to')}</TableCell><TableCell>{t('Data source')}</TableCell><TableCell>{t('Period')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell /></TableRow></TableHead>
          <TableBody>{q.data.map(a => (
            <TableRow key={a.id} hover>
              <TableCell><Typography variant="body2" sx={{ fontWeight: 600 }}>{a.title}</Typography><Typography variant="caption" color="text.secondary">{[a.reference, a.personal_data && t('personal data'), human(a.frequency)].filter(Boolean).join(' · ')}</Typography></TableCell>
              <TableCell>{a.provider} → {a.recipient}</TableCell>
              <TableCell>{a.source_name ?? '—'}</TableCell>
              <TableCell sx={{ whiteSpace: 'nowrap' }}>{day(a.starts_on)} – {a.ends_on ? day(a.ends_on) : t('no end')}{a.ending_soon && <Typography variant="caption" color="warning.dark" component="div">{t('ends soon')}</Typography>}</TableCell>
              <TableCell>{a.in_force ? <Typography variant="body2" color="primary.dark" sx={{ fontWeight: 600 }}>{t('In force')}</Typography> : a.status === 'active' ? <Typography variant="body2" color="warning.dark">{t('Outside its dates')}</Typography> : <StatusChip status={a.status} />}</TableCell>
              <TableCell align="right"><Button size="small" onClick={() => open(a)}>{t('Change')}</Button></TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      )}
      {form && (
        <FormDialog wide title={form.id ? form.title : t('Add an agreement')} error={act.error} busy={act.busy} ready={['reference', 'title', 'provider', 'recipient', 'purpose', 'data_covered', 'starts_on'].every(k => String(form[k]).trim())} onClose={() => setForm(null)} onSave={save}>
          <Stack {...row}>{text('reference', t('Reference number'))}{text('title', t('Title'))}</Stack>
          <Stack {...row}>{text('provider', t('Who gives the data'))}{text('recipient', t('Who receives it'))}</Stack>
          {text('purpose', t('What it may be used for'), { multiline: true, minRows: 2 })}
          {text('data_covered', t('Which data it covers'), { multiline: true, minRows: 2 })}
          <Stack {...row}>
            <Pick label={t('Data source')} value={sources ? form.source_id : ''} options={choose(sources, s => s.name)} empty="—" error={f.source_id} onChange={v => set({ source_id: v })} />
            <Pick label={t('Organisation')} value={orgs ? form.organization_id : ''} options={choose(orgs, o => o.name)} empty="—" error={f.organization_id} onChange={v => set({ organization_id: v })} />
          </Stack>
          <FormControlLabel control={<Switch checked={form.personal_data} onChange={e => set({ personal_data: e.target.checked })} />} label={t('It includes personal data')} />
          {text('legal_basis', t('Legal basis'), { helperText: f.legal_basis ?? (form.personal_data ? t('Needed for personal data: the act, section or consent it rests on.') : undefined), required: form.personal_data })}
          <Stack {...row}>
            <Pick label={t('Highest data class')} value={form.max_access_level} options={['public', 'internal', 'restricted', 'confidential']} onChange={v => set({ max_access_level: v })} />
            <Pick label={t('How often')} value={form.frequency} options={['once', 'monthly', 'quarterly', 'annual', 'continuous']} onChange={v => set({ frequency: v })} />
          </Stack>
          <Stack {...row}><DateField label={t('Starts on')} value={form.starts_on} error={f.starts_on} onChange={v => set({ starts_on: v })} /><DateField label={t('Ends on (empty: no end)')} min={form.starts_on} value={form.ends_on} error={f.ends_on} onChange={v => set({ ends_on: v })} /></Stack>
          <Stack {...row}>
            <Pick label={t('Signed document')} value={docs ? form.document_id : ''} options={choose(docs, d => `${d.code}: ${d.title}`)} empty={t('None yet')} error={f.document_id} onChange={v => set({ document_id: v })} />
            <Pick label={t('Status')} value={form.status} options={['draft', 'active', 'suspended', 'ended']} error={f.status} onChange={v => set({ status: v })} />
          </Stack>
          {form.status === 'active' && !form.document_id && <Alert severity="info">{t('Choose the signed document before the agreement becomes active.')}</Alert>}
        </FormDialog>
      )}
    </Box>
  );
};
