import React, { useState } from 'react';
import { Alert, Box, Button, Stack, TextField, Typography } from '@mui/material';
import { StatusChip, day } from '../ui';
import { label, t, today } from '../i18n';
import { CdcPart, PersonFields, line, noPerson, personBody } from './CdcMembers';
import { DateField, FormDialog } from './FormDialog';
import { Pick } from './Pick';

/** Putting somebody forward for the council, the committee's recommendation and the appointment (guideline 7.4–7.8). */
export const Nominations: React.FC<CdcPart> = ({ id, data, act, done }) => {
  const [form, setForm] = useState<any>(null);
  const [step, setStep] = useState<any>(null);
  const set = (patch: any) => setForm({ ...form, ...patch });
  const start = (n: any, what: 'recommend' | 'decide') => { act.clear(); setStep({ id: n.id, name: n.person_name, what, status: what === 'recommend' ? 'recommended' : 'appointed', note: '', appointed_on: today(), letter_on: '', letter_ref: '' }); };
  const no = step && ['not_recommended', 'declined'].includes(step.status);
  return (
    <>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5, maxWidth: '80ch' }}>{t('Anybody of the division may nominate a person, themselves included. The executive committee gives its recommendation, then the Divisional Coordinating Committee decides.')}</Typography>
      {data.can_nominate && <Button size="small" variant="outlined" sx={{ mb: 1.5 }} onClick={() => { act.clear(); setForm({ ...noPerson, member_group: 'community', person_name: '', resident: 'yes', reason: '' }); }}>{t('Nominate somebody')}</Button>}
      {!data.nominations.length && <Typography variant="body2" color="text.secondary">{data.can_edit || data.can_verify_roles ? t('No nominations have been received.') : t('You have not nominated anybody for this council.')}</Typography>}
      {data.nominations.map((n: any) => (
        <Box key={n.id} sx={line}>
          <Stack direction="row" alignItems="center" sx={{ gap: 1, flexWrap: 'wrap' }}>
            <Typography variant="body2" sx={{ fontWeight: 600, flex: 1, minWidth: 200 }}>{n.person_name}</Typography>
            <StatusChip status={n.status} group="nomination" />
            {n.can_recommend && <Button size="small" variant="outlined" onClick={() => start(n, 'recommend')}>{t('Give the recommendation')}</Button>}
            {n.can_decide && <Button size="small" variant="outlined" onClick={() => start(n, 'decide')}>{t('Decide')}</Button>}
          </Stack>
          <Typography variant="body2" color="text.secondary">{[n.member_group === 'community' ? t('Community representative') : t('Strategic member'), n.gender && label(n.gender), n.birth_year && t('born {0}', [n.birth_year]), n.village, n.represents.map((r: string) => label(r, 'represents')).join(', '), n.submitted_by_name && t('nominated by {0}', [n.submitted_by_name]), day(n.created_at)].filter(Boolean).join(' · ')}</Typography>
          <Typography variant="body2">{n.reason}</Typography>
          {n.committee_at && <Typography variant="body2" color="text.secondary">{n.status === 'not_recommended' ? t('Not recommended by the executive committee, {0}', [day(n.committee_at)]) : t('Executive committee, {0}', [day(n.committee_at)])}{n.committee_note ? `: ${n.committee_note}` : ''}</Typography>}
          {n.decided_at && <Typography variant="body2" color="text.secondary">{t('Divisional Coordinating Committee, {0}', [day(n.decided_at)])}{n.decision_note ? `: ${n.decision_note}` : ''}</Typography>}
        </Box>
      ))}
      {form && (
        <FormDialog title={t('Nominate somebody')} save={t('Send the nomination')} error={act.error} busy={act.busy} ready={!!form.person_name.trim() && form.reason.trim().length >= 10 && form.resident !== ''} onClose={() => setForm(null)}
          onSave={async () => { if (done(await act.run(`/cdcs/${id}/nominations`, 'POST', { ...personBody(form), member_group: form.member_group, person_name: form.person_name, reason: form.reason }))) setForm(null); }}>
          <Pick label={t('As')} value={form.member_group} options={[['community', t('Community representative')], ['strategic', t('Strategic member')]]} onChange={member_group => set({ member_group, represents: [] })} />
          <TextField size="small" required label={t('Name of the person')} value={form.person_name} error={!!act.fields.person_name} helperText={act.fields.person_name ?? t('Ask the person before you nominate them.')} onChange={e => set({ person_name: e.target.value })} />
          <PersonFields v={form} group={form.member_group} fields={act.fields} onChange={set} />
          <TextField size="small" required multiline minRows={2} label={t('Why this person')} value={form.reason} error={!!act.fields.reason} helperText={act.fields.reason} onChange={e => set({ reason: e.target.value })} />
        </FormDialog>
      )}
      {step && (
        <FormDialog title={step.name} error={act.error} busy={act.busy} ready={no ? !!step.note.trim() : step.what === 'recommend' || !!step.appointed_on} onClose={() => setStep(null)}
          onSave={async () => { if (done(await act.run(`/cdc-nominations/${step.id}/${step.what}`, 'POST', step.what === 'recommend' ? { status: step.status, note: step.note || null } : { status: step.status, note: step.note || null, ...(no ? {} : { appointed_on: step.appointed_on, letter_on: step.letter_on || null, letter_ref: step.letter_ref || null }) }))) setStep(null); }}>
          <Pick label={step.what === 'recommend' ? t('Recommendation') : t('Decision')} value={step.status} options={step.what === 'recommend' ? [['recommended', t('Recommend')], ['not_recommended', t('Do not recommend')]] : [['appointed', t('Appoint')], ['declined', t('Decline')]]} onChange={status => setStep({ ...step, status })} />
          {step.what === 'decide' && !no && (
            <>
              <DateField label={t('Appointed on')} max={today()} value={step.appointed_on} error={act.fields.appointed_on} onChange={appointed_on => setStep({ ...step, appointed_on })} />
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <DateField label={t('Letter of appointment dated')} max={today()} value={step.letter_on} error={act.fields.letter_on} onChange={letter_on => setStep({ ...step, letter_on })} />
                <TextField fullWidth size="small" label={t('Number of the letter')} value={step.letter_ref} onChange={e => setStep({ ...step, letter_ref: e.target.value })} />
              </Stack>
            </>
          )}
          <TextField size="small" multiline minRows={2} required={no} label={no ? t('Reason (needed)') : t('Note')} value={step.note} onChange={e => setStep({ ...step, note: e.target.value })} />
        </FormDialog>
      )}
    </>
  );
};

/** Complaints about the council, with or without a name (guideline 19). */
export const Complaints: React.FC<CdcPart> = ({ id, data, act, done }) => {
  const [form, setForm] = useState<{ body: string; named: string } | null>(null);
  const [sent, setSent] = useState('');
  const [step, setStep] = useState<any>(null);
  const open = step?.status === 'in_review';
  return (
    <>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5, maxWidth: '80ch' }}>{t('A complaint goes to the Divisional Coordinating Committee. The council learns only what was done about it. With your name you get an answer here; without it, nothing that points to you is kept.')}</Typography>
      {data.can_complain && <Button size="small" variant="outlined" sx={{ mb: 1.5 }} onClick={() => { act.clear(); setSent(''); setForm({ body: '', named: 'yes' }); }}>{t('Send a complaint')}</Button>}
      {sent && <Alert severity="success" sx={{ mb: 1.5 }}>{t('The complaint was sent. Its reference is {0}.', [sent])}</Alert>}
      {!data.complaints.length && <Typography variant="body2" color="text.secondary">{t('No complaints to show.')}</Typography>}
      {data.complaints.map((c: any) => (
        <Box key={c.id} sx={line}>
          <Stack direction="row" alignItems="center" sx={{ gap: 1, flexWrap: 'wrap' }}>
            <Typography variant="body2" sx={{ fontWeight: 600, flex: 1, minWidth: 200 }}>{c.reference} <Typography component="span" variant="body2" color="text.secondary">{[day(c.created_at), c.submitted_by_name ?? (c.named ? '' : t('without a name'))].filter(Boolean).join(' · ')}</Typography></Typography>
            <StatusChip status={c.status} />
            {c.can_handle && <Button size="small" variant="outlined" onClick={() => { act.clear(); setStep({ id: c.id, reference: c.reference, named: c.named, status: 'resolved', action_taken: c.action_taken ?? '', reply: c.reply ?? '' }); }}>{t('Deal with it')}</Button>}
          </Stack>
          {c.body && <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap' }}>{c.body}</Typography>}
          {([[t('What was done'), c.action_taken], [t('Answer'), c.reply]] as [string, string | null][]).map(([k, v]) => v && <Typography key={k} variant="body2"><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
        </Box>
      ))}
      {form && (
        <FormDialog title={t('Send a complaint')} save={t('Send')} error={act.error} busy={act.busy} ready={form.body.trim().length >= 10} onClose={() => setForm(null)}
          onSave={async () => { const r = await act.run<{ reference: string }>(`/cdcs/${id}/complaints`, 'POST', { body: form.body, anonymous: form.named === 'no' }); if (done(r)) { setSent(r!.reference); setForm(null); } }}>
          <Pick label={t('Your name')} value={form.named} options={[['yes', t('Send it with my name')], ['no', t('Send it without my name')]]} onChange={named => setForm({ ...form, named })} />
          <TextField size="small" required multiline minRows={4} label={t('What happened')} value={form.body} error={!!act.fields.body} helperText={act.fields.body} onChange={e => setForm({ ...form, body: e.target.value })} />
        </FormDialog>
      )}
      {step && (
        <FormDialog title={t('Complaint {0}', [step.reference])} error={act.error} busy={act.busy} ready={open || (!!step.action_taken.trim() && (!step.named || !!step.reply.trim()))} onClose={() => setStep(null)}
          onSave={async () => { if (done(await act.run(`/cdc-complaints/${step.id}/handle`, 'POST', { status: step.status, action_taken: step.action_taken || null, reply: step.reply || null }))) setStep(null); }}>
          <Pick label={t('Status')} value={step.status} options={['in_review', 'resolved', 'dismissed']} onChange={status => setStep({ ...step, status })} />
          <TextField size="small" multiline minRows={2} required={!open} label={t('What was done')} helperText={t('The council can read this.')} value={step.action_taken} onChange={e => setStep({ ...step, action_taken: e.target.value })} />
          {step.named && <TextField size="small" multiline minRows={2} required={!open} label={t('Answer to the person')} value={step.reply} error={!!act.fields.reply} helperText={act.fields.reply} onChange={e => setStep({ ...step, reply: e.target.value })} />}
        </FormDialog>
      )}
    </>
  );
};
