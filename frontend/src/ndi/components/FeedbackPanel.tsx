import React, { useState } from 'react';
import { Alert, Box, Button, MenuItem, Stack, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { useMe } from '../NdiApp';
import { Empty, ErrorNote, Loading, StatusChip, day, human } from '../ui';
import { labelled, t, texts } from '../i18n';

type Target = 'observation' | 'item_fact' | 'asset' | 'risk' | 'organization' | 'profile' | 'plan' | 'project';
interface Feedback { id: number; kind: string; body: string; proposed_value: string | null; participant_role: string; author_name: string | null; status: string; resolution_note: string | null; created_at: string; can_resolve: boolean; gn_name_en?: string }

const KINDS = texts({ comment: 'Comment', confirm: 'Confirm it is correct', dispute: 'Dispute it', correction: 'Propose a correction' });
const ROLES = labelled(['resident', 'cdc_member', 'gn_officer', 'officer', 'other']);
const DECIDE = texts({ accepted: 'Accept', rejected: 'Reject', resolved: 'Mark as resolved' });

/** Community validation (UI/UX §9): residents and officers confirm, dispute or correct a record; a verifier closes each item with a note. */
const FeedbackPanel: React.FC<{ target: Target; id: number; dense?: boolean }> = ({ target, id, dense }) => {
  const me = useMe();
  const list = useNdiQuery<Paged<Feedback>>(`/feedback${qs({ target_type: target, target_id: id })}`);
  const act = useAction();
  const [form, setForm] = useState({ kind: 'comment', body: '', proposed_value: '', participant_role: 'resident' });
  const [closing, setClosing] = useState<{ id: number; status: keyof typeof DECIDE; note: string } | null>(null);

  const send = async () => {
    if (await act.run('/feedback', 'POST', { target_type: target, target_id: id, ...form, proposed_value: form.kind === 'correction' ? form.proposed_value : null })) {
      setForm({ ...form, body: '', proposed_value: '' }); list.reload();
    }
  };
  const close = async () => {
    if (closing && await act.run(`/feedback/${closing.id}/resolve`, 'POST', { status: closing.status, resolution_note: closing.note })) { setClosing(null); list.reload(); }
  };

  return (
    <Box>
      {list.loading && !list.data && <Loading />}
      <ErrorNote error={list.error} />
      {list.data && !list.data.data.length && (dense ? <Typography variant="body2" color="text.secondary">{t('No feedback yet.')}</Typography> : <Empty>{t('Nobody has commented on this record yet.')}</Empty>)}
      {list.data?.data.map(f => (
        <Box key={f.id} sx={{ py: 1.25, borderTop: 1, borderColor: 'divider' }}>
          <Stack direction="row" spacing={1} alignItems="center" sx={{ flexWrap: 'wrap', gap: 0.5 }}>
            <Typography variant="body2" sx={{ fontWeight: 600 }}>{human(f.kind)}</Typography>
            <Typography variant="caption" color="text.secondary">{[f.author_name, human(f.participant_role), day(f.created_at)].filter(Boolean).join(' · ')}</Typography>
            <StatusChip status={f.status} />
          </Stack>
          <Typography variant="body2" sx={{ mt: 0.5, whiteSpace: 'pre-wrap' }}>{f.body}</Typography>
          {f.proposed_value && <Typography variant="body2" sx={{ mt: 0.5 }}>{t('Proposed value')}: <b>{f.proposed_value}</b></Typography>}
          {f.resolution_note && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 0.5 }}>{t('Answer')}: {f.resolution_note}</Typography>}
          {f.can_resolve && closing?.id !== f.id && (
            <Stack direction="row" spacing={1} sx={{ mt: 1 }}>
              {(Object.keys(DECIDE) as (keyof typeof DECIDE)[]).map(s => <Button key={s} size="small" onClick={() => setClosing({ id: f.id, status: s, note: '' })}>{DECIDE[s]}</Button>)}
            </Stack>
          )}
          {closing?.id === f.id && (
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
              <TextField size="small" fullWidth autoFocus label={t('Your answer to the person who wrote this')} value={closing.note} onChange={e => setClosing({ ...closing, note: e.target.value })} />
              <Button variant="contained" disabled={act.busy || closing.note.trim().length < 3} onClick={close}>{DECIDE[closing.status]}</Button>
              <Button onClick={() => setClosing(null)}>{t('Cancel')}</Button>
            </Stack>
          )}
        </Box>
      ))}
      {me?.signed_in ? (
        <Stack spacing={1.25} sx={{ mt: 2 }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
            <TextField select size="small" label={t('Feedback')} value={form.kind} onChange={e => setForm({ ...form, kind: e.target.value })} sx={{ minWidth: 200 }}>
              {Object.entries(KINDS).map(([k, v]) => <MenuItem key={k} value={k}>{v}</MenuItem>)}
            </TextField>
            <TextField select size="small" label={t('I am a')} value={form.participant_role} onChange={e => setForm({ ...form, participant_role: e.target.value })} sx={{ minWidth: 160 }}>
              {Object.entries(ROLES).map(([k, v]) => <MenuItem key={k} value={k}>{v}</MenuItem>)}
            </TextField>
            {form.kind === 'correction' && <TextField size="small" label={t('Correct value')} value={form.proposed_value} error={!!act.fields.proposed_value} helperText={act.fields.proposed_value} onChange={e => setForm({ ...form, proposed_value: e.target.value })} />}
          </Stack>
          <TextField size="small" multiline minRows={2} label={t('What you know about this record')} value={form.body} error={!!act.fields.body} helperText={act.fields.body} onChange={e => setForm({ ...form, body: e.target.value })} />
          {act.error && !Object.keys(act.fields).length && <Alert severity="error">{act.error}</Alert>}
          <Box><Button variant="outlined" disabled={act.busy || form.body.trim().length < 3 || (form.kind === 'correction' && !form.proposed_value.trim())} onClick={send}>{t('Send feedback')}</Button></Box>
        </Stack>
      ) : <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>{t('Sign in to give feedback.')}</Typography>}
    </Box>
  );
};
export default FeedbackPanel;
