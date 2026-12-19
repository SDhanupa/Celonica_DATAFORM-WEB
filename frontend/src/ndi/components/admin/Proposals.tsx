import React, { useState } from 'react';
import { Alert, Box, Button, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Paged, download, qs, useAction, useNdiApi, useNdiQuery } from '../../api';
import { Empty, ErrorNote, Loading, Pager, StatusChip, day, human, num, useName } from '../../ui';
import { label, t } from '../../i18n';
import FactorSearch from '../FactorSearch';
import { FormDialog } from '../FormDialog';
import { Pick } from '../Pick';

const COMPONENTS = ['Location', 'Person', 'Organisation', 'Goods', 'Services', 'Knowledge', 'Process', 'Time', 'Management'];
const STATUSES = ['pending', 'approved', 'rejected', 'added'];
const component = (s: string) => human(s.toLowerCase());
const TEXT = ['name_en', 'name_si', 'name_ta', 'definition', 'rationale', 'evidence'] as const;
interface Answer { page: Paged<any>; counts: { section: string; status: string; n: number }[]; in_master: Record<string, number>; can_review: boolean; sub: string | null }

/** Items the Administration master lacks. NDI only proposes: the master's maintainers add approved ones and give them their codes (Proposal §4). */
const Proposals: React.FC = () => {
  const name = useName();
  const api = useNdiApi();
  const [filter, setFilter] = useState({ status: 'pending', section: '' });
  const [page, setPage] = useState(1);
  const q = useNdiQuery<Answer>(`/classification-proposals${qs({ ...filter, page })}`);
  const act = useAction();
  const [form, setForm] = useState<Record<string, any> | null>(null);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [error, setError] = useState('');
  const others = useNdiQuery<Answer>(form ? `/classification-proposals${qs({ section: form.section })}` : null).data?.page.data.filter(p => p.status !== 'rejected' && p.id !== form?.id) ?? [];
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const { counts, in_master, can_review, sub } = q.data;
  const count = (s: string, status: string) => Number(counts.find(c => c.section === s && c.status === status)?.n ?? 0);
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  const parentName = (p: any) => name({ name_en: p.parent_en, name_si: p.parent_si, name_ta: p.parent_ta });
  const open = (p?: any) => { act.clear(); setForm({ id: p?.id, section: p?.section ?? (filter.section || 'Process'), parent_ceycode: p?.parent_ceycode ?? '', parent_proposal_id: p?.parent_proposal_id ? String(p.parent_proposal_id) : '', parent: p ? parentName(p) : '', ...Object.fromEntries(TEXT.map(k => [k, p?.[k] ?? ''])) }); };
  const save = async () => {
    const body = { section: form!.section, parent_ceycode: form!.parent_ceycode || null, parent_proposal_id: form!.parent_proposal_id || null, ...Object.fromEntries(TEXT.map(k => [k, form![k] || null])) };
    if (await act.run(form!.id ? `/classification-proposals/${form!.id}` : '/classification-proposals', form!.id ? 'PUT' : 'POST', body)) { setForm(null); q.reload(); }
  };
  const decide = async (path: string, body: unknown) => { if (await act.run(path, 'POST', body)) q.reload(); };
  const exportFile = async () => { setError(''); try { await download(await api<Response>('/classification-proposals/export'), 'administration_additions.xlsx'); q.reload(); } catch (e) { setError((e as Error).message); } };
  const field = (k: string, title: string, more: object = {}) => <TextField size="small" fullWidth label={title} value={form![k]} error={!!f[k]} helperText={f[k]} onChange={e => setForm({ ...form, [k]: e.target.value })} {...more} />;
  return (
    <Box>
      <Typography color="text.secondary" sx={{ mb: 2 }}>{t('The Administration master is never changed from here. Approved items are exported in its own layout; its maintainers add them and give them their codes.')}</Typography>
      <TableContainer sx={{ mb: 2.5 }}><Table size="small">
        <TableHead><TableRow><TableCell>{t('Component')}</TableCell><TableCell align="right">{t('In the master')}</TableCell>{STATUSES.map(s => <TableCell key={s} align="right">{label(s)}</TableCell>)}</TableRow></TableHead>
        <TableBody>{COMPONENTS.map(s => <TableRow key={s}><TableCell>{component(s)}</TableCell><TableCell align="right">{num(in_master[s] ?? 0)}</TableCell>{STATUSES.map(x => <TableCell key={x} align="right">{num(count(s, x))}</TableCell>)}</TableRow>)}</TableBody>
      </Table></TableContainer>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 190 }}><Pick label={t('Status')} value={filter.status} options={STATUSES} empty={t('All')} onChange={v => set({ status: v })} /></Box>
        <Box sx={{ minWidth: 210 }}><Pick label={t('Component')} value={filter.section} options={COMPONENTS.map(s => [s, component(s)] as [string, string])} empty={t('All')} onChange={v => set({ section: v })} /></Box>
        <Box sx={{ flex: 1 }} />
        {can_review && <Button variant="outlined" disabled={!counts.some(c => c.status === 'approved')} onClick={exportFile}>{t('Export approved items')}</Button>}
        <Button variant="contained" onClick={() => open()}>{t('Propose an item')}</Button>
      </Stack>
      <ErrorNote error={error || (form ? '' : act.error)} />
      {!q.data.page.data.length && <Empty>{t('Nothing found')}</Empty>}
      {q.data.page.data.map(p => {
        const note = notes[p.id] ?? '';
        return (
          <Box key={p.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
            <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}><Typography sx={{ fontWeight: 600 }}>{name(p)}</Typography><StatusChip status={p.status} />{p.added_ceycode && <Typography variant="body2">{p.added_ceycode}</Typography>}</Stack>
            <Typography variant="body2" color="text.secondary">{[component(p.section), t('level {0}', [num(p.cey_level)]), parentName(p) ? t('under {0}', [parentName(p)]) : t('top level')].join(' · ')}</Typography>
            {p.definition && <Typography variant="body2" sx={{ mt: 0.5 }}>{p.definition}</Typography>}
            <Typography variant="body2" sx={{ mt: 0.5 }}>{p.rationale}</Typography>
            {p.evidence && <Typography variant="body2" color="text.secondary">{t('Evidence')}: {p.evidence}</Typography>}
            <Typography variant="caption" color="text.secondary" component="div">{[t('Proposed by {0}', [p.proposed_by_name ?? '—']), p.reviewed_by_name && t('reviewed by {0}', [p.reviewed_by_name]), p.review_note, p.exported_at && t('exported {0}', [day(p.exported_at)])].filter(Boolean).join(' · ')}</Typography>
            {p.master_match && p.status !== 'added' && p.status !== 'rejected' && <Alert severity="info" sx={{ mt: 1 }}>{t('The master has an item with this name at the same level: {0}.', [p.master_match])}</Alert>}
            {p.status === 'pending' && (
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
                {can_review && <><TextField size="small" fullWidth label={t('Note (needed to reject)')} value={note} onChange={e => setNotes({ ...notes, [p.id]: e.target.value })} />
                  <Button variant="contained" disabled={act.busy} onClick={() => decide(`/classification-proposals/${p.id}/review`, { status: 'approved', note: note || null })}>{t('Approve')}</Button>
                  <Button color="error" disabled={act.busy || !note.trim()} onClick={() => decide(`/classification-proposals/${p.id}/review`, { status: 'rejected', note })}>{t('Reject')}</Button></>}
                {(can_review || p.proposed_by_sub === sub) && <Button onClick={() => open(p)}>{t('Change')}</Button>}
              </Stack>
            )}
            {p.status === 'approved' && can_review && (
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
                <TextField size="small" label={t('CEYCODE it received in the master')} value={note || p.master_match || ''} inputProps={{ maxLength: 6 }} onChange={e => setNotes({ ...notes, [p.id]: e.target.value.toUpperCase() })} sx={{ minWidth: 280 }} />
                <Button variant="outlined" disabled={act.busy || !(note || p.master_match)} onClick={() => decide(`/classification-proposals/${p.id}/added`, { ceycode: note || p.master_match })}>{t('It is in the master now')}</Button>
              </Stack>
            )}
          </Box>
        );
      })}
      <Pager page={q.data.page} onPage={setPage} />
      {form && (
        <FormDialog title={form.id ? t('Change the proposed item') : t('Propose an item')} error={act.error} busy={act.busy} ready={form.name_en.trim().length >= 2 && form.rationale.trim().length >= 10} onClose={() => setForm(null)} onSave={save}>
          <Pick label={t('Component')} value={form.section} options={COMPONENTS.map(s => [s, component(s)] as [string, string])} error={f.section} onChange={v => setForm({ ...form, section: v, parent_ceycode: '', parent_proposal_id: '', parent: '' })} />
          {!!in_master[form.section] && <FactorSearch label={form.parent_ceycode ? t('Under: {0}', [form.parent || form.parent_ceycode]) : t('Under which item of the master')} onPick={(code, title) => setForm({ ...form, parent_ceycode: code, parent: title, parent_proposal_id: '' })} />}
          {others.length > 0 && <Pick label={t('Or under another proposed item')} value={form.parent_proposal_id} options={others.map(p => [String(p.id), name(p)] as [string, string])} empty={t('None')} onChange={v => setForm({ ...form, parent_proposal_id: v, parent_ceycode: '', parent: '' })} />}
          <Typography variant="caption" color={f.parent_ceycode ? 'error' : 'text.secondary'}>{f.parent_ceycode ?? (form.parent_ceycode || form.parent_proposal_id ? '' : t('Without a parent it becomes a top-level item of the component.'))}</Typography>
          {(form.parent_ceycode || form.parent_proposal_id) && <Box><Button size="small" onClick={() => setForm({ ...form, parent_ceycode: '', parent_proposal_id: '', parent: '' })}>{t('Make it a top-level item')}</Button></Box>}
          {field('name_en', t('Name in English'))}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>{field('name_si', t('Name in Sinhala'))}{field('name_ta', t('Name in Tamil'))}</Stack>
          {field('definition', t('Definition'), { multiline: true, minRows: 2 })}
          {field('rationale', t('Why the master needs it'), { multiline: true, minRows: 2, helperText: f.rationale ?? t('At least 10 characters') })}
          {field('evidence', t('Evidence'))}
        </FormDialog>
      )}
    </Box>
  );
};
export default Proposals;
