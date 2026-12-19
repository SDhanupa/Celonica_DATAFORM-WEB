import React, { useState } from 'react';
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, LinearProgress, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { Empty, ErrorNote, fmt, Kpi, Loading, StatusChip, day, human, money, num, pct, useName } from '../ui';
import { frameworkName, label, t, today } from '../i18n';
import { can, useMe } from '../NdiApp';
import EvidencePanel from './EvidencePanel';
import FeedbackPanel from './FeedbackPanel';
import { DateField, FormDialog } from './FormDialog';
import { Pick } from './Pick';
import ProjectEditor from './ProjectEditor';

const ACTIVITY = ['planned', 'in_progress', 'completed', 'delayed', 'cancelled'];
const SOURCES = ['central_government', 'provincial_council', 'local_authority', 'community', 'donor', 'private', 'ngo', 'other'];
const row = { py: 0.75, borderTop: 1, borderColor: 'divider' };

/** One project (UI/UX §10): delivery, money, periodic reports with their review, social audits, files and what residents say. */
const ProjectDetail: React.FC<{ id: number; onClose: () => void }> = ({ id, onClose }) => {
  const name = useName();
  const q = useNdiQuery<any>(`/projects/${id}`);
  const act = useAction();
  const me = useMe();
  const canAudit = can(me, 'submit') || can(me, 'verify');
  const [tab, setTab] = useState('overview');
  const [editing, setEditing] = useState(false);
  const [open, setOpen] = useState<{ kind: 'activity' | 'funding' | 'spend' | 'report' | 'audit'; v: any } | null>(null);
  const [deciding, setDeciding] = useState<{ id: number; what: 'audit' | 'accepted' | 'returned'; note: string } | null>(null);
  const d = q.data;
  const cur = d?.project.currency ?? 'LKR';
  const v = open?.v;
  const set = (patch: Record<string, unknown>) => open && setOpen({ ...open, v: { ...open.v, ...patch } });
  const start = (kind: NonNullable<typeof open>['kind'], value: any) => { act.clear(); setOpen({ kind, v: value }); };
  const send = async (path: string, method: string, body: unknown) => { if (await act.run(path, method, body)) { setOpen(null); q.reload(); } };
  const decide = async () => {
    if (!deciding) return;
    const ok = deciding.what === 'audit' ? await act.run(`/social-audits/${deciding.id}/close`, 'POST', { note: deciding.note }) : await act.run(`/project-reports/${deciding.id}/review`, 'POST', { status: deciding.what, note: deciding.note || null });
    if (ok) { setDeciding(null); q.reload(); }
  };
  if (editing) return <ProjectEditor id={id} onClose={saved => { setEditing(false); if (saved) q.reload(); }} />;

  const noteForm = deciding && (
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
      <TextField size="small" fullWidth autoFocus label={deciding.what === 'audit' ? t('What was done') : deciding.what === 'returned' ? t('What has to change') : t('Note')} value={deciding.note} onChange={e => setDeciding({ ...deciding, note: e.target.value })} />
      <Button variant="contained" disabled={act.busy || (deciding.what !== 'accepted' && deciding.note.trim().length < 5)} onClick={decide}>{t('Save')}</Button><Button onClick={() => setDeciding(null)}>{t('Cancel')}</Button>
    </Stack>
  );

  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="lg">
      <DialogTitle>{d?.project.title ?? t('Project')}</DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={q.error} />
        {!d ? !q.error && <Loading /> : (
          <>
            <Stack direction="row" sx={{ mb: 2, flexWrap: 'wrap', gap: 1, alignItems: 'center' }}>
              <StatusChip status={d.project.status} />
              <Typography variant="body2" color="text.secondary">{[d.project.code, d.project.start_date && `${day(d.project.start_date)} – ${day(d.project.end_date)}`, d.project.lead_organization, d.project.plan_title && t('Plan: {0}', [d.project.plan_title])].filter(Boolean).join(' · ')}</Typography>
            </Stack>
            <Grid container spacing={1.5} sx={{ mb: 2 }}>
              <Grid item xs={12} sm={6} md={3}><Kpi label={t('Budget')} value={money(d.progress.budget, cur)} note={d.budget_years.map((y: any) => `${y.year}: ${money(y.amount, cur)}`).join(' · ') || undefined} /></Grid>
              <Grid item xs={12} sm={6} md={3}><Kpi label={t('Spent')} value={money(d.progress.spent, cur)} note={d.progress.execution_pct === null ? t('no budget set') : t('{0} of the budget', [pct(d.progress.execution_pct)])} /></Grid>
              <Grid item xs={12} sm={6} md={3}><Kpi label={t('Funding gap')} value={money(d.progress.funding_gap, cur)} note={t('{0} committed or received', [money(d.progress.secured, cur)])} /></Grid>
              <Grid item xs={12} sm={6} md={3}><Kpi label={t('Activities finished')} value={t('{0} of {1}', [num(d.progress.activities_done), num(d.progress.activities)])} note={d.progress.activities_due ? t('{0} of {1} due finished on time', [num(d.progress.activities_on_time), num(d.progress.activities_due)]) : t('none due yet')} /></Grid>
            </Grid>
            {d.progress.weighted_progress_pct !== null && <Box sx={{ mb: 2 }}><Typography variant="body2" sx={{ mb: 0.5 }}>{t('Average progress of the activities: {0}', [pct(d.progress.weighted_progress_pct)])}</Typography><LinearProgress variant="determinate" value={d.progress.weighted_progress_pct} sx={{ height: 6 }} aria-label={t('Average progress of the activities')} /></Box>}
            {act.error && !open && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
            {d.report_due && <Alert severity="warning" sx={{ mb: 2 }}>{t('The progress report for {0} – {1} has not been written yet.', [day(d.report_due.period_from), day(d.report_due.period_to)])}</Alert>}
            <Tabs value={tab} onChange={(_, x) => setTab(x)} variant="scrollable" sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
              <Tab value="overview" label={t('Overview')} /><Tab value="activities" label={t('Activities ({0})', [d.activities.length])} /><Tab value="money" label={t('Funding and spending')} /><Tab value="reports" label={t('Progress reports ({0})', [d.reports.length])} />
              <Tab value="audits" label={t('Social audits ({0})', [d.audits.length])} /><Tab value="files" label={t('Evidence ({0})', [d.evidence.length])} /><Tab value="feedback" label={t('Community feedback')} />
            </Tabs>

            {tab === 'overview' && (
              <Grid container spacing={3}>
                <Grid item xs={12} md={6}>
                  {d.project.description && <Typography sx={{ mb: 2, whiteSpace: 'pre-wrap' }}>{d.project.description}</Typography>}
                  {d.project.strategic_objective && <Typography variant="body2" sx={{ mb: 1 }}>{t('Objective in the plan')}: {d.project.strategic_objective}</Typography>}
                  {d.project.beneficiaries !== null && <Typography variant="body2" sx={{ mb: 2 }}>{t('People who benefit')}: {num(d.project.beneficiaries)}{d.project.beneficiary_note ? ` (${d.project.beneficiary_note})` : ''}</Typography>}
                  {([[t('Outputs'), d.project.outputs], [t('Outcomes'), d.project.outcomes], [t('Capital formation'), d.project.capital_formation], [t('Partners'), d.project.partners], [t('Reports progress'), d.project.reporting_frequency && label(d.project.reporting_frequency)], [t('Priority in the plan'), d.project.plan_priority]] as [string, string | null][]).map(([k, v]) => v && <Typography key={k} variant="body2" sx={{ mb: 1, whiteSpace: 'pre-wrap' }}><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
                  <Typography variant="h6" component="h3">{t('Places ({0})', [d.locations.length])}</Typography>
                  {d.locations.map((l: any) => <Stack key={l.gn_code} direction="row" spacing={2} sx={row}><Typography variant="body2" sx={{ flex: 1 }}>{name(l) || l.gn_code} <Typography component="span" variant="caption" color="text.secondary">{label(l.ds_en, 'area')}</Typography></Typography><Typography variant="body2">{pct(100 * Number(l.coverage_share))}</Typography><Typography variant="body2" sx={{ minWidth: 110, textAlign: 'right' }}>{money(d.project.budget ? d.project.budget * l.coverage_share : null, cur)}</Typography></Stack>)}
                  <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Administration factors')}</Typography>
                  {d.factors.length ? d.factors.map((f: any) => <Typography key={f.ceycode} variant="body2" sx={row}>{name(f) || t('not in the Administration master')} <Typography component="span" variant="caption" color="text.secondary">{f.ceycode}</Typography></Typography>) : <Typography variant="body2" color="text.secondary">{t('None linked.')}</Typography>}
                </Grid>
                <Grid item xs={12} md={6}>
                  <Typography variant="h6" component="h3">{t('Capitals, Pillars and SDG targets')}</Typography>
                  {d.links.length ? d.links.map((l: any) => <Stack key={l.id} direction="row" spacing={2} sx={row}><Typography variant="body2" sx={{ flex: 1 }}>{l.target_type === 'sdg_target' ? `${l.sdg_target_code} ${l.sdg_target_description ?? ''}` : `${label(l.target_type)}: ${frameworkName(l, l.target_type)}`}</Typography><Typography variant="caption" color="text.secondary">{human(l.relation_type)}</Typography></Stack>) : <Typography variant="body2" color="text.secondary">{t('None linked.')}</Typography>}
                  <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Expected results')}</Typography>
                  {!d.indicators.length ? <Typography variant="body2" color="text.secondary">{t('No results indicators.')}</Typography> : (
                    <TableContainer><Table size="small">
                      <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell align="right">{t('Baseline')}</TableCell><TableCell align="right">{t('Target')}</TableCell><TableCell align="right">{t('Achieved')}</TableCell></TableRow></TableHead>
                      <TableBody>{d.indicators.map((r: any) => <TableRow key={r.id}><TableCell>{name(r)}<Typography variant="caption" color="text.secondary" component="div">{r.period}</Typography></TableCell>{['baseline', 'target_value', 'achieved_value'].map(k => <TableCell key={k} align="right">{fmt(r[k] === null ? null : Number(r[k]), r.unit, r.value_type)}</TableCell>)}</TableRow>)}</TableBody>
                    </Table></TableContainer>
                  )}
                  <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 2 }}>{t('This is the progress of the project itself. Progress towards an SDG target is measured separately, from its own indicators.')}</Typography>
                </Grid>
              </Grid>
            )}

            {tab === 'activities' && (
              <Box>
                {d.can_edit && <Button size="small" variant="outlined" sx={{ mb: 1 }} onClick={() => start('activity', { title: '', responsible: '', start_date: '', end_date: '', status: 'planned', progress_pct: 0, completed_on: '' })}>{t('Add an activity')}</Button>}
                {!d.activities.length ? <Empty>{t('No activities are planned yet.')}</Empty> : (
                  <TableContainer><Table size="small">
                    <TableHead><TableRow><TableCell>{t('Activity')}</TableCell><TableCell>{t('Dates')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell sx={{ width: 160 }}>{t('Progress')}</TableCell><TableCell /></TableRow></TableHead>
                    <TableBody>{d.activities.map((a: any) => {
                      const late = a.end_date && a.end_date < today() && !['completed', 'cancelled'].includes(a.status);
                      return (
                        <TableRow key={a.id}>
                          <TableCell>{a.title}<Typography variant="caption" color="text.secondary" component="div">{a.responsible}</Typography></TableCell>
                          <TableCell>{day(a.start_date)} – {day(a.end_date)}{late && <Typography variant="caption" color="error" component="div">{t('Overdue')}</Typography>}</TableCell>
                          <TableCell><StatusChip status={a.status} /></TableCell>
                          <TableCell><Stack direction="row" spacing={1} alignItems="center"><LinearProgress variant="determinate" value={a.progress_pct} sx={{ flex: 1, height: 6 }} aria-label={t('Progress of {0}', [a.title])} /><Typography variant="caption">{pct(a.progress_pct)}</Typography></Stack></TableCell>
                          <TableCell align="right">{d.can_edit && <Button size="small" onClick={() => start('activity', { ...a, responsible: a.responsible ?? '', start_date: a.start_date ?? '', end_date: a.end_date ?? '', completed_on: a.completed_on ?? '' })}>{t('Update')}</Button>}</TableCell>
                        </TableRow>
                      );
                    })}</TableBody>
                  </Table></TableContainer>
                )}
              </Box>
            )}

            {tab === 'money' && (
              <Grid container spacing={3}>
                <Grid item xs={12} md={6}>
                  <Stack direction="row" alignItems="center"><Typography variant="h6" component="h3" sx={{ flex: 1 }}>{t('Funding')}</Typography>{d.can_edit && <Button size="small" onClick={() => start('funding', { source_type: 'central_government', funder: '', contribution_type: 'cash', amount: '', status: 'pledged', received_on: '' })}>{t('Add funding')}</Button>}</Stack>
                  {d.funding.map((f: any) => (
                    <Stack key={f.id} direction="row" spacing={1} alignItems="center" sx={{ ...row, flexWrap: 'wrap' }}>
                      <Box sx={{ flex: 1, minWidth: 160 }}><Typography variant="body2">{f.funder}</Typography><Typography variant="caption" color="text.secondary">{[human(f.source_type), human(f.contribution_type), f.received_on && t('received {0}', [day(f.received_on)])].filter(Boolean).join(' · ')}</Typography></Box>
                      <StatusChip status={f.status} /><Typography variant="body2">{money(f.amount, cur)}</Typography>
                      {d.can_edit && <Button size="small" onClick={() => start('funding', { ...f, received_on: f.received_on ?? '' })}>{t('Edit')}</Button>}
                    </Stack>
                  ))}
                  {!d.funding.length && <Typography variant="body2" color="text.secondary">{t('No funding is recorded.')}</Typography>}
                </Grid>
                <Grid item xs={12} md={6}>
                  <Stack direction="row" alignItems="center"><Typography variant="h6" component="h3" sx={{ flex: 1 }}>{t('Spending')}</Typography>{d.can_edit && !['proposed', 'cancelled'].includes(d.project.status) && <Button size="small" onClick={() => start('spend', { spent_on: today(), amount: '', description: '', reference: '', activity_id: '' })}>{t('Record spending')}</Button>}</Stack>
                  {d.expenditures.map((e: any) => (
                    <Stack key={e.id} direction="row" spacing={1} sx={row}>
                      <Box sx={{ flex: 1 }}><Typography variant="body2">{e.description}</Typography><Typography variant="caption" color="text.secondary">{[day(e.spent_on), e.activity_title, e.reference, e.recorded_by_name].filter(Boolean).join(' · ')}</Typography></Box>
                      <Typography variant="body2">{money(e.amount, cur)}</Typography>
                    </Stack>
                  ))}
                  {!d.expenditures.length && <Typography variant="body2" color="text.secondary">{t('No spending is recorded.')}</Typography>}
                </Grid>
              </Grid>
            )}

            {tab === 'reports' && (
              <Box>
                {d.can_edit && ['active', 'paused', 'completed'].includes(d.project.status) && <Button size="small" variant="outlined" sx={{ mb: 1 }} onClick={() => start('report', { period_from: '', period_to: today(), physical_progress_pct: d.progress.weighted_progress_pct === null ? '' : Math.round(d.progress.weighted_progress_pct), spent_to_date: String(d.progress.spent), achievements: '', issues: '', next_steps: '' })}>{t('Write a progress report')}</Button>}
                {!d.reports.length && <Empty>{['active', 'paused', 'completed'].includes(d.project.status) ? t('No progress reports yet.') : t('Progress is reported once the project has started.')}</Empty>}
                {d.reports.map((r: any) => (
                  <Box key={r.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
                    <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
                      <Typography variant="body2" sx={{ fontWeight: 600, flex: 1 }}>{day(r.period_from)} – {day(r.period_to)}: {t('{0} done, {1} spent', [pct(r.physical_progress_pct), money(r.spent_to_date, cur)])}</Typography><StatusChip status={r.status} />
                      {d.can_review_reports && r.status === 'submitted' && deciding?.id !== r.id && <><Button size="small" onClick={() => { act.clear(); setDeciding({ id: r.id, what: 'returned', note: '' }); }}>{t('Return for changes')}</Button><Button size="small" variant="outlined" onClick={() => { act.clear(); setDeciding({ id: r.id, what: 'accepted', note: '' }); }}>{t('Accept')}</Button></>}
                    </Stack>
                    {([[t('Achieved'), r.achievements], [t('Problems'), r.issues], [t('Next steps'), r.next_steps], [t('Note from the reviewer'), r.review_note]] as [string, string | null][]).map(([k, text]) => text && <Typography key={k} variant="body2" sx={{ mt: 0.5, whiteSpace: 'pre-wrap' }}><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{text}</Typography>)}
                    <Typography variant="caption" color="text.secondary" component="div" sx={{ my: 0.5 }}>{[t('Reported by {0}', [r.submitted_by_name ?? '—']), r.reviewed_by_name && t('reviewed by {0}', [r.reviewed_by_name])].filter(Boolean).join(' · ')}</Typography>
                    {deciding?.id === r.id && deciding?.what !== 'audit' && noteForm}
                    <EvidencePanel owner="project_report" id={r.id} items={r.evidence} canAdd={d.can_edit} gnCode={d.locations[0]?.gn_code} onChange={q.reload} />
                  </Box>
                ))}
              </Box>
            )}

            {tab === 'audits' && (
              <Box>
                {canAudit && <Button size="small" variant="outlined" sx={{ mb: 1 }} onClick={() => start('audit', { audit_date: today(), participants: '', findings: '', recommendations: '', rating: 'satisfactory', evidence_note: '', stage: d.project.status === 'completed' ? 'after' : 'during', satisfaction_pct: '' })}>{t('Record a social audit')}</Button>}
                {!d.audits.length && <Empty>{t('No social audits are recorded.')}</Empty>}
                {d.audits.map((a: any) => (
                  <Box key={a.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
                    <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
                      <Typography variant="body2" sx={{ fontWeight: 600, flex: 1 }}>{[day(a.audit_date), a.stage && label(a.stage), a.participants && t('{0} people took part', [num(a.participants)]), a.satisfaction_pct !== null && t('{0}% satisfied', [num(a.satisfaction_pct)])].filter(Boolean).join(' · ')}</Typography><StatusChip status={a.rating} />
                      <Chip size="small" variant="outlined" label={a.follow_up_status === 'open' ? t('Follow-up open') : t('Follow-up closed')} />
                      {canAudit && a.follow_up_status === 'open' && deciding?.id !== a.id && <Button size="small" onClick={() => { act.clear(); setDeciding({ id: a.id, what: 'audit', note: '' }); }}>{t('Close follow-up')}</Button>}
                    </Stack>
                    <Typography variant="body2">{t('Findings')}: {a.findings}</Typography>
                    {a.recommendations && <Typography variant="body2">{t('Recommendations')}: {a.recommendations}</Typography>}
                    {a.evidence_note && <Typography variant="caption" color="text.secondary" component="div">{a.evidence_note}</Typography>}
                    {deciding?.id === a.id && deciding?.what === 'audit' && noteForm}
                    <EvidencePanel owner="social_audit" id={a.id} items={a.evidence} canAdd={canAudit} gnCode={d.locations[0]?.gn_code} onChange={q.reload} />
                  </Box>
                ))}
              </Box>
            )}
            {tab === 'files' && <EvidencePanel owner="project" id={id} items={d.evidence} canAdd={d.can_edit} gnCode={d.locations[0]?.gn_code} onChange={q.reload} />}
            {tab === 'feedback' && <FeedbackPanel target="project" id={id} />}
          </>
        )}
      </DialogContent>
      <DialogActions>{d?.can_edit && <Button onClick={() => setEditing(true)}>{t('Edit project')}</Button>}<Button onClick={onClose}>{t('Close')}</Button></DialogActions>

      {open?.kind === 'activity' && (
        <FormDialog title={v.id ? t('Update the activity') : t('Add an activity')} error={act.error} busy={act.busy} ready={!!v.title.trim()} onClose={() => setOpen(null)}
          onSave={() => send(v.id ? `/projects/${id}/activities/${v.id}` : `/projects/${id}/activities`, v.id ? 'PUT' : 'POST', { title: v.title, responsible: v.responsible || null, start_date: v.start_date || null, end_date: v.end_date || null, status: v.status, progress_pct: Number(v.progress_pct) || 0, completed_on: v.status === 'completed' ? v.completed_on || null : null, sort_order: v.sort_order ?? null })}>
          <TextField size="small" label={t('Activity')} value={v.title} onChange={e => set({ title: e.target.value })} />
          <TextField size="small" label={t('Responsible')} value={v.responsible} onChange={e => set({ responsible: e.target.value })} />
          <Stack direction="row" spacing={1}><DateField label={t('Start')} value={v.start_date} onChange={x => set({ start_date: x })} /><DateField label={t('End')} value={v.end_date} error={act.fields.end_date} onChange={x => set({ end_date: x })} /></Stack>
          <Stack direction="row" spacing={1}>
            <Pick label={t('Status')} value={v.status} options={ACTIVITY} onChange={x => set({ status: x, progress_pct: x === 'completed' ? 100 : v.progress_pct, completed_on: x === 'completed' && !v.completed_on ? today() : v.completed_on })} />
            <TextField size="small" type="number" label={t('Progress %')} inputProps={{ min: 0, max: 100 }} value={v.progress_pct} error={!!act.fields.progress_pct} helperText={act.fields.progress_pct} onChange={e => set({ progress_pct: e.target.value })} sx={{ width: 150 }} />
          </Stack>
          {v.status === 'completed' && <DateField label={t('Finished on')} max={today()} value={v.completed_on} error={act.fields.completed_on} onChange={x => set({ completed_on: x })} />}
        </FormDialog>
      )}
      {open?.kind === 'funding' && (
        <FormDialog title={v.id ? t('Edit funding') : t('Add funding')} error={act.error} busy={act.busy} ready={!!v.funder.trim() && v.amount !== ''} onClose={() => setOpen(null)}
          onSave={() => send(v.id ? `/projects/${id}/funding/${v.id}` : `/projects/${id}/funding`, v.id ? 'PUT' : 'POST', { source_type: v.source_type, funder: v.funder, contribution_type: v.contribution_type, amount: Number(v.amount), status: v.status, received_on: v.status === 'received' ? v.received_on || null : null })}>
          <TextField size="small" label={t('Who gives it')} value={v.funder} onChange={e => set({ funder: e.target.value })} />
          <Stack direction="row" spacing={1}><Pick label={t('Source')} value={v.source_type} options={SOURCES} onChange={x => set({ source_type: x })} /><Pick label={t('Form')} value={v.contribution_type} options={['cash', 'in_kind', 'labour']} onChange={x => set({ contribution_type: x })} /></Stack>
          <Stack direction="row" spacing={1}><TextField fullWidth size="small" type="number" label={t('Amount ({0})', [cur])} value={v.amount} error={!!act.fields.amount} helperText={act.fields.amount} onChange={e => set({ amount: e.target.value })} /><Pick label={t('Status')} value={v.status} options={['pledged', 'committed', 'received']} onChange={x => set({ status: x })} /></Stack>
          {v.status === 'received' && <DateField label={t('Received on')} max={today()} value={v.received_on} error={act.fields.received_on} onChange={x => set({ received_on: x })} />}
        </FormDialog>
      )}
      {open?.kind === 'spend' && (
        <FormDialog title={t('Record spending')} error={act.error} busy={act.busy} ready={!!v.description.trim() && Number(v.amount) > 0} onClose={() => setOpen(null)}
          onSave={() => send(`/projects/${id}/expenditures`, 'POST', { spent_on: v.spent_on, amount: Number(v.amount), description: v.description, reference: v.reference || null, activity_id: v.activity_id ? Number(v.activity_id) : null })}>
          <Stack direction="row" spacing={1}><DateField label={t('Spent on')} max={today()} value={v.spent_on} error={act.fields.spent_on} onChange={x => set({ spent_on: x })} /><TextField fullWidth size="small" type="number" label={t('Amount ({0})', [cur])} value={v.amount} error={!!act.fields.amount} helperText={act.fields.amount} onChange={e => set({ amount: e.target.value })} /></Stack>
          <TextField size="small" label={t('What it paid for')} value={v.description} onChange={e => set({ description: e.target.value })} />
          <Stack direction="row" spacing={1}><TextField fullWidth size="small" label={t('Voucher or reference')} value={v.reference} onChange={e => set({ reference: e.target.value })} /><Pick label={t('Activity')} value={String(v.activity_id)} options={d.activities.map((a: any) => [String(a.id), a.title] as [string, string])} empty="—" onChange={x => set({ activity_id: x })} /></Stack>
          <Alert severity="info">{t('A spending entry cannot be changed or removed once it is saved.')}</Alert>
        </FormDialog>
      )}
      {open?.kind === 'report' && (
        <FormDialog title={t('Progress report')} error={act.error} busy={act.busy} ready={!!v.period_from && !!v.period_to && v.physical_progress_pct !== '' && !!v.achievements.trim()} onClose={() => setOpen(null)}
          onSave={() => send(`/projects/${id}/reports`, 'POST', { ...v, physical_progress_pct: Number(v.physical_progress_pct), spent_to_date: v.spent_to_date === '' ? null : Number(v.spent_to_date), issues: v.issues || null, next_steps: v.next_steps || null })}>
          <Stack direction="row" spacing={1}><DateField label={t('From')} max={today()} value={v.period_from} error={act.fields.period_from} onChange={x => set({ period_from: x })} /><DateField label={t('To')} max={today()} value={v.period_to} error={act.fields.period_to} onChange={x => set({ period_to: x })} /></Stack>
          <Stack direction="row" spacing={1}>
            <TextField fullWidth size="small" type="number" label={t('Physical progress %')} inputProps={{ min: 0, max: 100 }} value={v.physical_progress_pct} error={!!act.fields.physical_progress_pct} helperText={act.fields.physical_progress_pct} onChange={e => set({ physical_progress_pct: e.target.value })} />
            <TextField fullWidth size="small" type="number" label={t('Spent so far ({0})', [cur])} value={v.spent_to_date} helperText={t('Empty: the spending recorded up to the end date')} onChange={e => set({ spent_to_date: e.target.value })} />
          </Stack>
          {([['achievements', t('What was achieved')], ['issues', t('Problems')], ['next_steps', t('Next steps')]] as [string, string][]).map(([k, title]) => <TextField key={k} size="small" multiline minRows={2} label={title} value={v[k]} onChange={e => set({ [k]: e.target.value })} />)}
        </FormDialog>
      )}
      {open?.kind === 'audit' && (
        <FormDialog title={t('Social audit')} error={act.error} busy={act.busy} ready={!!v.findings.trim() && !!v.audit_date} onClose={() => setOpen(null)}
          onSave={() => send('/social-audits', 'POST', { project_id: id, stage: v.stage, satisfaction_pct: v.satisfaction_pct === '' ? null : Number(v.satisfaction_pct), audit_date: v.audit_date, participants: v.participants === '' ? null : Number(v.participants), findings: v.findings, recommendations: v.recommendations || null, rating: v.rating, follow_up_status: v.recommendations ? 'open' : 'closed', evidence_note: v.evidence_note || null })}>
          <Stack direction="row" spacing={1}><DateField label={t('Date')} max={today()} value={v.audit_date} error={act.fields.audit_date} onChange={x => set({ audit_date: x })} /><TextField fullWidth size="small" type="number" label={t('People who took part')} value={v.participants} onChange={e => set({ participants: e.target.value })} /></Stack>
          <Stack direction="row" spacing={1}><Pick label={t('Stage')} value={v.stage} options={['during', 'after']} error={act.fields.stage} onChange={x => set({ stage: x })} /><TextField fullWidth size="small" type="number" label={t('Satisfied people, %')} inputProps={{ min: 0, max: 100 }} value={v.satisfaction_pct} error={!!act.fields.satisfaction_pct} helperText={act.fields.satisfaction_pct} onChange={e => set({ satisfaction_pct: e.target.value })} /></Stack>
          <Pick label={t('Result')} value={v.rating} options={['satisfactory', 'needs_improvement', 'unsatisfactory']} onChange={x => set({ rating: x })} />
          <TextField size="small" multiline minRows={2} label={t('Findings')} value={v.findings} onChange={e => set({ findings: e.target.value })} />
          <TextField size="small" multiline minRows={2} label={t('Recommendations')} helperText={t('With a recommendation the audit stays open until somebody records what was done.')} value={v.recommendations} onChange={e => set({ recommendations: e.target.value })} />
          <TextField size="small" label={t('Where the minutes and photographs are kept')} value={v.evidence_note} onChange={e => set({ evidence_note: e.target.value })} />
        </FormDialog>
      )}
    </Dialog>
  );
};
export default ProjectDetail;
