import React, { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Alert, Box, Button, Link, Stack, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, Pager, StatusChip, human, num, when } from '../ui';
import { t } from '../i18n';
import { Pick } from './Pick';

const KINDS = ['question', 'problem', 'access', 'training', 'suggestion'];
interface Row { id: number; reference: string; kind: string; subject: string; status: string; submitted_by_name: string | null; organization_name: string | null; created_at: string; updated_at: string; replies: number; overdue: boolean }

/** One request with its answers, opened in place under its line. */
const Thread: React.FC<{ id: number; onChange: () => void }> = ({ id, onChange }) => {
  const q = useNdiQuery<{ request: any; mine: boolean; replies: { id: number; body: string; from_desk: boolean; author_name: string | null; created_at: string }[] }>(`/support/${id}`);
  const act = useAction();
  const [body, setBody] = useState('');
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const { request: r, replies, mine } = q.data;
  const done = () => { setBody(''); q.reload(); onChange(); };
  const words = (who: string, at: string, text: string, desk: boolean) => (
    <Box sx={{ p: 1.5, mb: 1, bgcolor: desk ? 'primary.light' : 'background.default', maxWidth: '75ch' }}>
      <Typography variant="caption" color="text.secondary">{who}, {when(at)}</Typography>
      <Typography variant="body2" sx={{ whiteSpace: 'pre-line', overflowWrap: 'anywhere' }}>{text}</Typography>
    </Box>
  );
  return (
    <Box sx={{ py: 1.5 }}>
      {words(r.submitted_by_name ?? '—', r.created_at, r.body, false)}
      {r.page && <Typography variant="caption" component="div" sx={{ mb: 1 }}>{t('Sent from')}: <Link href={r.page} underline="hover">{r.page}</Link></Typography>}
      {replies.map(x => <React.Fragment key={x.id}>{words(`${x.author_name ?? '—'}${x.from_desk ? ` (${t('help desk')})` : ''}`, x.created_at, x.body, x.from_desk)}</React.Fragment>)}
      {act.error && <Alert severity="error" sx={{ mb: 1 }}>{act.error}</Alert>}
      {r.status === 'closed' ? <Typography variant="body2" color="text.secondary">{t('This request is closed.')}</Typography> : (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'flex-start' }}>
          <TextField fullWidth size="small" multiline maxRows={8} label={mine ? t('Add something') : t('Your answer')} value={body} onChange={e => setBody(e.target.value)} />
          <Button variant="contained" disabled={act.busy || body.trim().length < 2} onClick={async () => { if (await act.run(`/support/${id}/replies`, 'POST', { body })) done(); }}>{t('Send')}</Button>
          <Button disabled={act.busy} onClick={async () => { if (await act.run(`/support/${id}/close`, 'POST', {})) done(); }}>{t('Close it')}</Button>
        </Stack>
      )}
    </Box>
  );
};

/** Requests for help: the person's own, or the desk of the steward and the organisation managers (Proposal §19). */
export const SupportList: React.FC<{ box: 'mine' | 'desk' }> = ({ box }) => {
  const [f, setF] = useState({ status: box === 'desk' ? 'open' : '', kind: '' });
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState<number | null>(null);
  const list = useNdiQuery<Paged<Row> & { answer_days: number }>(`/support${qs({ box, ...f, page })}`);
  const set = (patch: Partial<typeof f>) => { setF({ ...f, ...patch }); setPage(1); setOpen(null); };
  return (
    <Box>
      {box === 'desk' && (
        <>
          <Typography color="text.secondary" sx={{ mb: 2 }}>{t('The longest waiting comes first.')} {list.data && t('A request is late after {0} days without an answer.', [num(list.data.answer_days)])}</Typography>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
            <Box sx={{ minWidth: 190 }}><Pick label={t('Status')} value={f.status} options={['open', 'answered', 'closed']} empty={t('All')} onChange={v => set({ status: v })} /></Box>
            <Box sx={{ minWidth: 220 }}><Pick label={t('Kind')} group="support" value={f.kind} options={KINDS} empty={t('All')} onChange={v => set({ kind: v })} /></Box>
          </Stack>
        </>
      )}
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{box === 'desk' ? t('Nobody is waiting for help.') : t('You have not asked for help yet.')}</Empty>}
      {list.data?.data.map(r => (
        <Box key={r.id} sx={{ borderTop: 1, borderColor: 'divider' }}>
          <Box component="button" type="button" aria-expanded={open === r.id} onClick={() => setOpen(open === r.id ? null : r.id)} sx={{ display: 'flex', width: '100%', gap: 2, alignItems: 'center', textAlign: 'left', font: 'inherit', color: 'inherit', bgcolor: 'transparent', border: 0, py: 1.25, px: 0, cursor: 'pointer', '&:hover .subject': { textDecoration: 'underline' } }}>
            <Box sx={{ flex: 1, minWidth: 0 }}>
              <Typography className="subject" variant="body2" sx={{ fontWeight: 600, overflowWrap: 'anywhere' }}>{r.subject}</Typography>
              <Typography variant="caption" color="text.secondary">{[r.reference, human(r.kind, 'support'), box === 'desk' && r.submitted_by_name, box === 'desk' && r.organization_name, when(r.updated_at), Number(r.replies) > 0 && t('{0} answers', [num(r.replies)])].filter(Boolean).join(' · ')}</Typography>
            </Box>
            {r.overdue && <Typography variant="body2" color="warning.dark">{t('Late')}</Typography>}
            <StatusChip status={r.status} />
          </Box>
          {open === r.id && <Thread id={r.id} onChange={list.reload} />}
        </Box>
      ))}
      <Pager page={list.data} onPage={p => { setPage(p); setOpen(null); }} />
    </Box>
  );
};

/** The form on the Help page; the address somebody came from goes along, so the desk sees the same screen. */
export const AskForHelp: React.FC = () => {
  const from = useSearchParams()[0].get('from') ?? '';
  const blank = { kind: 'question', subject: '', body: '' };
  const [form, setForm] = useState(blank);
  const [sent, setSent] = useState<{ reference: string; answer_days: number; n: number } | null>(null);
  const act = useAction();
  const f = act.fields;
  const send = async () => {
    const r = await act.run<{ reference: string; answer_days: number }>('/support', 'POST', { ...form, page: /^\/ndi(\/|\?|$)/.test(from) ? from.slice(0, 300) : null });
    if (r) { setForm(blank); setSent({ ...r, n: (sent?.n ?? 0) + 1 }); }
  };
  return (
    <Box>
      {sent && <Alert severity="success" sx={{ mb: 2 }}>{t('Sent as {0}. You should have an answer within {1} days; it appears below.', [sent.reference, sent.answer_days])}</Alert>}
      <Stack spacing={1.5} sx={{ maxWidth: 560 }}>
        <Pick label={t('What is it about?')} group="support" value={form.kind} options={KINDS} onChange={v => setForm({ ...form, kind: v })} />
        <TextField size="small" label={t('In one line')} value={form.subject} error={!!f.subject} helperText={f.subject} inputProps={{ maxLength: 200 }} onChange={e => setForm({ ...form, subject: e.target.value })} />
        <TextField size="small" multiline minRows={4} label={t('What happened, or what do you need?')} value={form.body} error={!!f.body} helperText={f.body ?? t('Do not write identity card numbers or other private details here.')} inputProps={{ maxLength: 5000 }} onChange={e => setForm({ ...form, body: e.target.value })} />
        {act.error && !f.subject && !f.body && <Alert severity="error">{act.error}</Alert>}
        <Box><Button variant="contained" disabled={act.busy || form.subject.trim().length < 5 || form.body.trim().length < 10} onClick={send}>{t('Send the request')}</Button></Box>
      </Stack>
      <Typography variant="h6" component="h3" sx={{ mt: 4, mb: 1 }}>{t('Your requests')}</Typography>
      <SupportList key={sent?.n ?? 0} box="mine" />
    </Box>
  );
};
