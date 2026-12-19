import React, { useState } from 'react';
import { Box, Button, Stack, TextField, Typography } from '@mui/material';
import { StatusChip, day, num } from '../ui';
import { label, t, today } from '../i18n';
import { CdcPart, line } from './CdcMembers';
import { DateField, FormDialog } from './FormDialog';
import { Pick } from './Pick';

const VENUES: [string, string][] = ['community_hall', 'school', 'society_hall', 'multipurpose', 'government', 'temporary', 'other'].map(v => [v, v]);
const ATTENDANCE = ['present', 'excused', 'absent'];
const blank = { id: null as number | null, status: 'held', meeting_date: '', kind: 'regular', start_time: '', venue_type: '', venue: '', others_present: '', agenda: '', decisions: '', responsible: '' };

/** The meetings of a council: planned ahead, then held with attendance and quorum (guideline 15–17). */
const CdcMeetings: React.FC<CdcPart> = ({ id, data, act, done }) => {
  const [form, setForm] = useState<typeof blank | null>(null);
  const [attendance, setAttendance] = useState<Record<string, string> | null>(null);
  const held = form?.status === 'held';
  // Who sat on the council on the day of the meeting; the server checks the same.
  const then = form?.meeting_date ? data.members.filter((m: any) => (!m.appointed_on || m.appointed_on <= form.meeting_date) && (!m.ended_on || m.ended_on > form.meeting_date)) : [];
  const set = (patch: Partial<typeof blank>) => setForm({ ...form!, ...patch });
  const open = (m: any, status: string) => {
    act.clear();
    const had = m ? data.attendance.filter((a: any) => a.meeting_id === m.id) : [];
    setAttendance(had.length ? Object.fromEntries(had.map((a: any) => [a.member_id, a.attendance])) : null);
    setForm(m ? { ...blank, ...Object.fromEntries(Object.keys(blank).map(k => [k, m[k] ?? ''])), id: m.id, status, start_time: m.start_time?.slice(0, 5) ?? '' } as typeof blank : { ...blank, status });
  };
  const save = async () => {
    const { id: mid, ...b } = form!;
    const body = { ...Object.fromEntries(Object.entries(b).map(([k, v]) => [k, v === '' ? null : v])), others_present: b.others_present === '' ? null : Number(b.others_present), ...(held && attendance && data.can_edit ? { attendance: Object.fromEntries(then.map((m: any) => [m.id, attendance[m.id] ?? 'present'])) } : {}) };
    if (done(await act.run(mid ? `/cdc-meetings/${mid}` : `/cdcs/${id}/meetings`, mid ? 'PUT' : 'POST', body))) setForm(null);
  };
  const venueLabel = (v: string) => label(v, 'venue');
  const ahead = data.meetings.filter((m: any) => m.status === 'planned').reverse();
  const past = data.meetings.filter((m: any) => m.status !== 'planned');
  const Meeting = (m: any) => (
    <Box key={m.id} sx={line}>
      <Stack direction="row" alignItems="center" sx={{ gap: 1, flexWrap: 'wrap' }}>
        <Typography variant="body2" sx={{ fontWeight: 600 }}>{[day(m.meeting_date), m.start_time?.slice(0, 5)].filter(Boolean).join(', ')}</Typography>
        {m.kind === 'special' && <Typography variant="body2">{t('Special meeting')}</Typography>}
        {m.status === 'cancelled' && <StatusChip status="cancelled" />}
        {m.quorate !== null && <Typography variant="body2" color={m.quorate ? 'success.dark' : 'error'} sx={{ fontWeight: 600 }}>{m.quorate ? t('Quorum') : t('No quorum')} · {t('{0} of {1} members', [num(m.members_present), num(m.members_total)])}</Typography>}
        <Box sx={{ flex: 1 }} />
        {data.can_record && m.status === 'planned' && <><Button size="small" variant="outlined" onClick={() => open({ ...m, meeting_date: m.meeting_date > today() ? today() : m.meeting_date }, 'held')}>{t('Record what happened')}</Button><Button size="small" onClick={() => open(m, 'planned')}>{t('Edit')}</Button><Button size="small" disabled={act.busy} onClick={async () => done(await act.run(`/cdc-meetings/${m.id}`, 'PUT', { meeting_date: m.meeting_date, kind: m.kind, status: 'cancelled' }))}>{t('Cancel the meeting')}</Button></>}
        {data.can_record && m.status === 'held' && <Button size="small" onClick={() => open(m, 'held')}>{t('Edit')}</Button>}
      </Stack>
      <Typography variant="body2" color="text.secondary">{[m.venue_type && venueLabel(m.venue_type), m.venue, m.others_present !== null && t('{0} other people attended', [num(m.others_present)])].filter(Boolean).join(' · ')}</Typography>
      {([[t('Agenda'), m.agenda], [t('Decisions'), m.decisions], [t('Responsible'), m.responsible]] as [string, string | null][]).map(([k, v]) => v && <Typography key={k} variant="body2" sx={{ whiteSpace: 'pre-wrap' }}><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
    </Box>
  );
  return (
    <>
      {data.can_record && <Stack direction="row" spacing={1} sx={{ mb: 1.5 }}><Button size="small" variant="outlined" onClick={() => open(null, 'planned')}>{t('Plan a meeting')}</Button><Button size="small" variant="outlined" onClick={() => open(null, 'held')}>{t('Record a meeting')}</Button></Stack>}
      <Typography variant="h6" component="h3">{t('Planned')}</Typography>
      {ahead.length ? ahead.map(Meeting) : <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('No meeting is planned. The guideline asks for a calendar for the whole year.')}</Typography>}
      <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Held or cancelled')}</Typography>
      {past.length ? past.map(Meeting) : <Typography variant="body2" color="text.secondary">{t('No meetings are recorded yet.')}</Typography>}

      {form && (
        <FormDialog wide title={held ? t('Record a meeting') : t('Plan a meeting')} error={act.error} busy={act.busy} ready={!!form.meeting_date} onClose={() => setForm(null)} onSave={save}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <DateField label={t('Date')} min={held ? undefined : today()} max={held ? today() : undefined} value={form.meeting_date} error={act.fields.meeting_date} onChange={meeting_date => set({ meeting_date })} />
            <TextField fullWidth size="small" type="time" label={t('Starts at')} InputLabelProps={{ shrink: true }} value={form.start_time} onChange={e => set({ start_time: e.target.value })} />
            <Pick label={t('Kind')} value={form.kind} options={['regular', 'special']} onChange={kind => set({ kind })} />
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Kind of place')} value={form.venue_type} options={VENUES.map(([k]) => [k, venueLabel(k)] as [string, string])} empty="—" onChange={venue_type => set({ venue_type })} />
            <TextField fullWidth size="small" label={t('Name of the place')} value={form.venue} onChange={e => set({ venue: e.target.value })} />
          </Stack>
          <TextField size="small" multiline minRows={2} label={t('Agenda')} value={form.agenda} onChange={e => set({ agenda: e.target.value })} />
          {held && (
            <>
              <TextField size="small" multiline minRows={2} label={t('Decisions')} value={form.decisions} onChange={e => set({ decisions: e.target.value })} />
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <TextField fullWidth size="small" label={t('Responsible')} value={form.responsible} onChange={e => set({ responsible: e.target.value })} />
                <TextField fullWidth size="small" type="number" label={t('Other people who attended')} value={form.others_present} error={!!act.fields.others_present} helperText={act.fields.others_present} onChange={e => set({ others_present: e.target.value })} />
              </Stack>
              {data.can_edit && data.members_visible && form.meeting_date && then.length > 0 && (attendance ? (
                <Box>
                  <Typography variant="h6" component="h3">{t('Attendance')}</Typography>
                  <Typography variant="caption" color="text.secondary">{t('A quorum needs half of the members, the chairperson and the secretary among them.')}</Typography>
                  {then.map((m: any) => (
                    <Stack key={m.id} direction="row" alignItems="center" spacing={1.5} sx={line}>
                      <Typography variant="body2" sx={{ flex: 1 }}>{m.member_name}</Typography>
                      <Box sx={{ width: 240 }}><Pick label={t('Attendance')} value={attendance[m.id] ?? 'present'} options={ATTENDANCE} group="attendance" onChange={v => setAttendance({ ...attendance, [m.id]: v })} /></Box>
                    </Stack>
                  ))}
                </Box>
              ) : <Box><Button size="small" variant="outlined" onClick={() => setAttendance({})}>{t('Record who attended')}</Button></Box>)}
            </>
          )}
        </FormDialog>
      )}
    </>
  );
};
export default CdcMeetings;
