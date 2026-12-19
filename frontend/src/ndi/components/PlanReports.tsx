import React, { useState } from 'react';
import { Box, Button, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { useAction } from '../api';
import { Empty, StatusChip, day, fmt, money, num, useName } from '../ui';
import { label, t, today } from '../i18n';
import { DateField, FormDialog } from './FormDialog';
import { Pick } from './Pick';

/** Monthly, quarterly and annual reports on a plan in force (council guideline 10.8). The figures are those of the day the report was written. */
const PlanReports: React.FC<{ id: number; data: any; act: ReturnType<typeof useAction>; done: (ok: unknown) => boolean }> = ({ id, data, act, done }) => {
  const name = useName();
  const [form, setForm] = useState<any>(null);
  const start = (v: any = {}) => { act.clear(); setForm({ kind: 'monthly', period_from: '', achievements: '', missed_targets: '', lessons: '', issues: '', next_steps: '', ...v }); };
  return (
    <>
      {data.reports_due.map((x: any) => (
        <Stack key={x.kind} direction="row" alignItems="center" sx={{ py: 1, borderTop: 1, borderColor: 'divider', gap: 1, flexWrap: 'wrap' }}>
          <Typography variant="body2" sx={{ flex: 1 }}>{t('{0} report is due', [label(x.kind)])} · {day(x.period_from)} – {day(x.period_to)}</Typography>
          {data.can_report && <Button size="small" variant="contained" onClick={() => start({ kind: x.kind, period_from: x.period_from })}>{t('Write it')}</Button>}
        </Stack>
      ))}
      {data.can_report && <Button size="small" variant="outlined" sx={{ my: 1.5 }} onClick={() => start()}>{t('Report on another period')}</Button>}
      {!data.reports.length && <Empty>{t('No progress reports yet.')}</Empty>}
      {data.reports.map((r: any) => (
        <Box key={r.id} sx={{ py: 2, borderTop: 1, borderColor: 'divider' }}>
          <Typography variant="h6" component="h3">{label(r.kind)} · {day(r.period_from)} – {day(r.period_to)}</Typography>
          <Typography variant="body2" color="text.secondary">{[t('budget {0}', [money(r.figures.budget)]), t('spent {0}, of it {1} in this period', [money(r.figures.spent_total), money(r.figures.spent_period)]), t('{0} meetings', [num(r.figures.meetings)]), t('{0} social audits', [num(r.figures.audits)])].join(' · ')}</Typography>
          {r.figures.projects.length > 0 && <Stack direction="row" sx={{ gap: 1, flexWrap: 'wrap', my: 1 }}>{r.figures.projects.map((p: any) => <Stack key={p.status} direction="row" spacing={0.5} alignItems="center"><Typography variant="body2">{num(p.count)}</Typography><StatusChip status={p.status} /></Stack>)}</Stack>}
          {([[t('Achievements'), r.achievements], [t('Missed targets'), r.missed_targets], [t('Lessons'), r.lessons], [t('Problems'), r.issues], [t('Next steps'), r.next_steps]] as [string, string | null][]).map(([k, v]) => v && <Typography key={k} variant="body2" sx={{ whiteSpace: 'pre-wrap', maxWidth: '85ch', mt: 0.5 }}><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
          {r.figures.objectives.length > 0 && (
            <TableContainer sx={{ mt: 1 }}><Table size="small">
              <TableHead><TableRow><TableCell>{t('Objective')}</TableCell><TableCell>{t('Measured by')}</TableCell><TableCell align="right">{t('Value then')}</TableCell><TableCell align="right">{t('Target of the year')}</TableCell><TableCell align="right">{t('Target')}</TableCell></TableRow></TableHead>
              <TableBody>{r.figures.objectives.map((o: any, i: number) => (
                <TableRow key={i}><TableCell>{o.objective}</TableCell><TableCell>{name(o) || '—'}</TableCell><TableCell align="right">{o.value === null ? '—' : `${fmt(o.value, o.unit)} (${o.period})`}</TableCell><TableCell align="right">{o.year_target === null || o.year_target === undefined ? '—' : fmt(o.year_target, o.unit)}{typeof o.met === 'boolean' && <Typography variant="caption" component="div" color={o.met ? 'success.dark' : 'error'}>{o.met ? t('reached') : t('missed')}</Typography>}</TableCell><TableCell align="right">{o.target === null ? '—' : `${fmt(o.target, o.unit)}${o.target_year ? ` (${o.target_year})` : ''}`}</TableCell></TableRow>
              ))}</TableBody>
            </Table></TableContainer>
          )}
          <Typography variant="caption" color="text.secondary">{[r.submitted_by_name, day(r.created_at)].filter(Boolean).join(' · ')}</Typography>
        </Box>
      ))}
      {data.reports.some((r: any) => r.kind === 'annual') && data.plan.status === 'active' && data.transitions.includes('draft') && <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>{t('The annual review is written. If the plan has to change, write a note at the top and choose Update after the annual review.')}</Typography>}
      {form && (
        <FormDialog wide title={t('Progress report')} save={t('Submit')} error={act.error} busy={act.busy} ready={!!form.period_from && !!form.achievements.trim() && (form.kind !== 'annual' || (!!form.missed_targets.trim() && !!form.lessons.trim()))} onClose={() => setForm(null)}
          onSave={async () => { if (done(await act.run(`/plans/${id}/reports`, 'POST', { ...form, missed_targets: form.missed_targets || null, lessons: form.lessons || null, issues: form.issues || null, next_steps: form.next_steps || null }))) setForm(null); }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Kind')} value={form.kind} options={['monthly', 'quarterly', 'annual']} onChange={kind => setForm({ ...form, kind })} />
            <DateField label={t('A day in the period')} max={today()} value={form.period_from} error={act.fields.period_from} onChange={period_from => setForm({ ...form, period_from })} />
          </Stack>
          <Typography variant="caption" color="text.secondary">{t('Projects, spending, meetings, audits and indicator values are filled in from the records when you submit.')}</Typography>
          <TextField size="small" required multiline minRows={3} label={t('Achievements')} value={form.achievements} onChange={e => setForm({ ...form, achievements: e.target.value })} />
          {form.kind === 'annual' && <TextField size="small" required multiline minRows={2} label={t('Missed targets')} value={form.missed_targets} error={!!act.fields.missed_targets} helperText={act.fields.missed_targets ?? t('Which targets of the year were not reached, and why. Write "none" if all were.')} onChange={e => setForm({ ...form, missed_targets: e.target.value })} />}
          {form.kind === 'annual' && <TextField size="small" required multiline minRows={2} label={t('Lessons')} value={form.lessons} error={!!act.fields.lessons} helperText={act.fields.lessons ?? t('What the council would do differently.')} onChange={e => setForm({ ...form, lessons: e.target.value })} />}
          <TextField size="small" multiline minRows={2} label={t('Problems')} value={form.issues} onChange={e => setForm({ ...form, issues: e.target.value })} />
          <TextField size="small" multiline minRows={2} label={t('Next steps')} value={form.next_steps} onChange={e => setForm({ ...form, next_steps: e.target.value })} />
        </FormDialog>
      )}
    </>
  );
};
export default PlanReports;
