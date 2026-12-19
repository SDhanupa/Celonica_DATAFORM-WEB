import React, { useState } from 'react';
import { Box, Button, Stack, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { StatusChip, day, useName } from '../ui';
import { label, stored, t, today } from '../i18n';
import { DateField, FormDialog } from './FormDialog';
import { Pick, YesNo } from './Pick';

export interface CdcPart { id: number; data: any; act: ReturnType<typeof useAction>; done: (ok: unknown) => boolean; reload: () => void }
interface Role { id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; responsibility: string; member_group: string | null; status: string; active: boolean }

export const line = { py: 1, borderTop: 1, borderColor: 'divider' };
export const GENDERS = ['female', 'male', 'other'];
const REPRESENTS: Record<string, string[]> = {
  community: ['very_poor', 'well_off', 'religious_group', 'ethnic_group', 'special_group', 'economic_activity'],
  strategic: ['academic', 'senior_management', 'business', 'employee', 'retired', 'overseas'],
};
const END_REASONS = ['term_ended', 'resigned', 'death', 'transferred', 'moved_away', 'absent', 'convicted', 'collective_responsibility'];
/** Reasons that the Divisional Coordinating Committee decides on (guideline 18). */
const BY_COMMITTEE = END_REASONS.slice(4);

/** Who the person is, as far as the guideline's rules need it. */
export const PersonFields: React.FC<{ v: any; group: string | null | undefined; fields: Record<string, string>; onChange: (patch: any) => void }> = ({ v, group, fields, onChange }) => (
  <>
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
      <Pick label={t('Gender')} value={v.gender} options={GENDERS} empty={t('Not stated')} onChange={gender => onChange({ gender })} />
      <TextField fullWidth size="small" type="number" label={t('Year of birth')} value={v.birth_year} error={!!fields.birth_year} helperText={fields.birth_year} onChange={e => onChange({ birth_year: e.target.value })} />
    </Stack>
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
      <YesNo label={t('Lives in this GN division')} value={v.resident} error={fields.resident} onChange={resident => onChange({ resident })} />
      <TextField fullWidth size="small" label={t('Village or hamlet')} value={v.village} onChange={e => onChange({ village: e.target.value })} />
    </Stack>
    {group && REPRESENTS[group] && (
      <Box role="group" aria-label={group === 'community' ? t('Represents') : t('Comes from')}>
        <Typography variant="body2" sx={{ mb: 0.5 }}>{group === 'community' ? t('Represents') : t('Comes from')}</Typography>
        <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 0.75 }}>
          {REPRESENTS[group].map(k => { const on = v.represents.includes(k); return <Button key={k} size="small" variant={on ? 'contained' : 'outlined'} aria-pressed={on} onClick={() => onChange({ represents: on ? v.represents.filter((x: string) => x !== k) : [...v.represents, k] })}>{label(k, 'represents')}</Button>; })}
        </Stack>
        {fields.represents && <Typography variant="caption" color="error">{fields.represents}</Typography>}
      </Box>
    )}
  </>
);
export const noPerson = { gender: '', birth_year: '', resident: '', village: '', represents: [] as string[] };
export const personBody = (v: any) => ({ gender: v.gender || null, birth_year: v.birth_year === '' ? null : Number(v.birth_year), resident: v.resident === '' ? null : v.resident === 'yes', village: v.village || null, represents: v.represents });

/** The members by group, with what the rules need to know about each, and how a membership starts and ends. */
const CdcMembers: React.FC<CdcPart> = ({ id, data, act, done }) => {
  const name = useName();
  const roles = (useNdiQuery<Role[]>('/cdc-roles').data ?? []).filter(r => r.active);
  const [form, setForm] = useState<any>(null);
  const [ending, setEnding] = useState<{ id: number; name: string; ended_on: string; end_reason: string; end_note: string } | null>(null);
  const [past, setPast] = useState(false);
  const chosen = roles.find(r => String(r.id) === form?.role_id);
  const group = form?.id ? form.member_group : chosen?.member_group;
  const now = data.members.filter((m: any) => !m.ended_on);
  const before = data.members.filter((m: any) => m.ended_on);
  const set = (patch: any) => setForm({ ...form, ...patch });
  const start = (v: any) => { act.clear(); setForm(v); };
  const patch = async (memberId: number, body: unknown) => done(await act.run(`/cdc-members/${memberId}`, 'PATCH', body));
  const reasons = END_REASONS.filter(r => (BY_COMMITTEE.includes(r) ? data.can_verify_roles : data.can_edit) && (r !== 'moved_away' || data.members.find((m: any) => m.id === ending?.id)?.member_group === 'community'));

  const save = async () => {
    const rest = { ...personBody(form), person_ref: form.person_ref || null, letter_on: form.letter_on || null, letter_ref: form.letter_ref || null };
    const ok = form.id ? await patch(form.id, rest)
      : done(await act.run(`/cdcs/${id}/members`, 'POST', { ...rest, member_name: form.member_name, role_id: form.role_id ? Number(form.role_id) : null, role: form.role || null, appointed_on: form.appointed_on || null }));
    if (ok) setForm(null);
  };

  const Person = (m: any) => {
    const over = !m.ended_on && m.term_ends_on && m.term_ends_on < today();
    return (
      <Box key={m.id} sx={line}>
        <Stack direction="row" alignItems="center" sx={{ gap: 1, flexWrap: 'wrap' }}>
          <Box sx={{ flex: 1, minWidth: 220 }}>
            <Typography variant="body2" sx={{ fontWeight: 600 }}>{m.member_name}</Typography>
            <Typography variant="body2" color={over ? 'error' : 'text.secondary'}>{[name({ name_en: m.role, name_si: m.role_si, name_ta: m.role_ta }), m.appointed_on && t('since {0}', [day(m.appointed_on)]), m.ended_on ? t('ended {0}', [day(m.ended_on)]) : m.term_ends_on && (over ? t('term ended {0}', [day(m.term_ends_on)]) : t('term until {0}', [day(m.term_ends_on)])), m.end_reason && label(m.end_reason, 'end')].filter(Boolean).join(' · ')}</Typography>
            <Typography variant="caption" color="text.secondary" component="div">{[m.gender && label(m.gender), m.birth_year && t('born {0}', [m.birth_year]), m.village, m.represents.map((r: string) => label(r, 'represents')).join(', '), m.letter_on ? t('letter of {0}', [day(m.letter_on)]) : !m.ended_on && t('no letter of appointment yet'), m.person_ref && t('number {0} in the council’s register', [m.person_ref])].filter(Boolean).join(' · ')}</Typography>
            {m.missed_in_a_row && !m.ended_on && <Typography variant="caption" color="error" component="div">{t('Missed the last three meetings without notice.')}</Typography>}
          </Box>
          <StatusChip status={m.role_status} />
          {!m.ended_on && data.can_verify_roles && m.role_status === 'proposed' && <Button size="small" disabled={act.busy} onClick={() => patch(m.id, { role_status: 'verified' })}>{t('Confirm the position')}</Button>}
          {!m.ended_on && data.can_edit && <Button size="small" onClick={() => start({ id: m.id, member_name: m.member_name, member_group: m.member_group, gender: m.gender ?? '', birth_year: m.birth_year ?? '', resident: m.resident === null ? '' : m.resident ? 'yes' : 'no', village: m.village ?? '', represents: m.represents, person_ref: m.person_ref ?? '', letter_on: m.letter_on ?? '', letter_ref: m.letter_ref ?? '' })}>{t('Edit')}</Button>}
          {!m.ended_on && (data.can_edit || data.can_verify_roles) && <Button size="small" onClick={() => { act.clear(); setEnding({ id: m.id, name: m.member_name, ended_on: today(), end_reason: m.missed_in_a_row && data.can_verify_roles ? 'absent' : '', end_note: '' }); }}>{t('End the membership')}</Button>}
        </Stack>
      </Box>
    );
  };

  if (!data.members_visible) return <Typography variant="body2" color="text.secondary">{t('Names are personal data, outside your access.')}</Typography>;
  const groups = ['executive', 'community', 'strategic', null].map(g => [g, now.filter((m: any) => (m.member_group ?? null) === g)] as const).filter(([, list]) => list.length);
  return (
    <>
      {data.can_edit && <Button size="small" variant="outlined" sx={{ mb: 1.5 }} onClick={() => start({ ...noPerson, member_name: '', role_id: '', role: '', person_ref: '', appointed_on: '', letter_on: '', letter_ref: '' })}>{t('Add a member')}</Button>}
      {!now.length && <Typography variant="body2" color="text.secondary">{t('No members are registered yet.')}</Typography>}
      {groups.map(([g, list]) => (
        <Box key={g ?? 'other'} sx={{ mb: 2.5 }}>
          <Typography variant="h6" component="h3" sx={{ mb: 0.5 }}>{g === 'executive' ? t('Executive committee') : g === 'community' ? t('Community representatives') : g === 'strategic' ? t('Strategic members') : t('Other positions')} ({list.length})</Typography>
          {list.map(Person)}
        </Box>
      ))}
      {before.length > 0 && <Button size="small" onClick={() => setPast(!past)}>{past ? t('Hide former members') : t('Show former members ({0})', [before.length])}</Button>}
      {past && before.map(Person)}

      {form && (
        <FormDialog title={form.id ? form.member_name : t('Add a member')} save={form.id ? undefined : t('Add')} error={act.error} busy={act.busy} ready={!!form.member_name.trim() && (!!form.id || !!form.role_id || !!form.role.trim())} onClose={() => setForm(null)} onSave={save}>
          {!form.id && (
            <>
              <TextField size="small" required label={t('Name of the member')} value={form.member_name} onChange={e => set({ member_name: e.target.value })} />
              <Pick label={t('Position')} value={form.role_id} options={roles.map(r => [String(r.id), name(r)] as [string, string])} empty={t('Another position')} error={act.fields.role_id} onChange={v => set({ role_id: v, role: '', represents: [] })} />
              {chosen && <Typography variant="caption" color="text.secondary">{[stored(chosen.responsibility), chosen.status === 'proposed' && t('This position is a proposal until the official guideline confirms it.')].filter(Boolean).join(' ')}</Typography>}
              {!form.role_id && <TextField size="small" label={t('Name of the position')} value={form.role} onChange={e => set({ role: e.target.value })} />}
              <DateField label={t('Appointed on')} max={today()} value={form.appointed_on} error={act.fields.appointed_on} onChange={appointed_on => set({ appointed_on })} />
            </>
          )}
          <PersonFields v={form} group={group} fields={act.fields} onChange={set} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <DateField label={t('Letter of appointment dated')} max={today()} value={form.letter_on} error={act.fields.letter_on} onChange={letter_on => set({ letter_on })} />
            <TextField fullWidth size="small" label={t('Number of the letter')} value={form.letter_ref} onChange={e => set({ letter_ref: e.target.value })} />
          </Stack>
          <TextField fullWidth size="small" label={t('Number in the council’s register')} value={form.person_ref} error={!!act.fields.person_ref} helperText={act.fields.person_ref ?? t('Not the national identity number')} onChange={e => set({ person_ref: e.target.value.toUpperCase() })} />
          {!form.id && <Typography variant="caption" color="text.secondary">{t('A new position stays proposed until a verifier confirms it.')}</Typography>}
        </FormDialog>
      )}
      {ending && (
        <FormDialog title={t('End the membership of {0}', [ending.name])} save={t('End the membership')} error={act.error} busy={act.busy} ready={!!ending.end_reason && !!ending.ended_on} onClose={() => setEnding(null)} onSave={async () => { if (await patch(ending.id, { ended_on: ending.ended_on, end_reason: ending.end_reason, end_note: ending.end_note || null })) setEnding(null); }}>
          <Pick label={t('Reason')} required value={ending.end_reason} options={reasons} group="end" error={act.fields.end_reason} onChange={end_reason => setEnding({ ...ending, end_reason })} />
          <DateField label={t('Last day')} max={today()} value={ending.ended_on} error={act.fields.ended_on} onChange={ended_on => setEnding({ ...ending, ended_on })} />
          <TextField size="small" multiline minRows={2} label={t('Note')} value={ending.end_note} onChange={e => setEnding({ ...ending, end_note: e.target.value })} />
        </FormDialog>
      )}
    </>
  );
};
export default CdcMembers;
