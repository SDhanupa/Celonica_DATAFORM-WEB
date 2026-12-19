import React, { useState } from 'react';
import { Box, Button, Chip, Grid, Stack, TextField, Typography, MenuItem } from '@mui/material';
import { Link as RouterLink } from 'react-router-dom';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { StatusChip, day, human, money, num } from '../ui';
import { label, t, texts, today } from '../i18n';
import EvidencePanel from './EvidencePanel';
import { CdcPart } from './CdcMembers';
import { Pick } from './Pick';

const DECISION = ['open', 'in_progress', 'done', 'dropped'];
const PROPOSAL = texts({ approved: 'Approve', rejected: 'Reject', converted: 'It became a project' });
const row = { py: 0.75, borderTop: 1, borderColor: 'divider' };
const Head: React.FC<{ children: React.ReactNode }> = ({ children }) => <Typography variant="h5" component="h3" sx={{ mb: 0.5 }}>{children}</Typography>;
const None: React.FC<{ children: React.ReactNode }> = ({ children }) => <Typography variant="body2" color="text.secondary">{children}</Typography>;

/** Decides a council's proposal; "became a project" offers only projects that cover this division. */
const ProposalDecision: React.FC<{ proposal: any; gnCode: string; act: ReturnType<typeof useAction>; onDone: (ok: unknown) => boolean; onClose: () => void }> = ({ proposal, gnCode, act, onDone, onClose }) => {
  const approved = proposal.status === 'approved';
  const [d, setD] = useState({ status: approved ? 'converted' : 'approved', note: '', project: '' });
  const projects = useNdiQuery<Paged<any>>(approved ? `/projects?level=gn&code=${encodeURIComponent(gnCode)}` : null).data;
  const options = projects?.data.map(p => [String(p.id), `${p.code} · ${p.title}`] as [string, string]) ?? [];
  return (
    <Stack spacing={1} sx={{ mt: 1 }}>
      <Pick label={t('Decision')} value={d.status} options={Object.fromEntries((approved ? ['converted', 'rejected'] as const : ['approved', 'rejected'] as const).map(s => [s, PROPOSAL[s]]))} onChange={v => setD({ ...d, status: v })} />
      {d.status === 'converted' && (options.length ? <Pick label={t('Project')} value={d.project} options={options} onChange={v => setD({ ...d, project: v })} /> : <None>{t('No project covers this division yet. Create the project first.')}</None>)}
      <TextField size="small" label={d.status === 'rejected' ? t('Reason (needed)') : t('Note')} value={d.note} onChange={e => setD({ ...d, note: e.target.value })} />
      <Stack direction="row" spacing={1}>
        <Button size="small" variant="contained" disabled={act.busy || (d.status === 'rejected' && !d.note.trim()) || (d.status === 'converted' && !d.project)} onClick={async () => { if (onDone(await act.run(`/cdc-proposals/${proposal.id}/decide`, 'POST', { status: d.status, decision_note: d.note || null, project_id: d.project ? Number(d.project) : null }))) onClose(); }}>{t('Save')}</Button>
        <Button size="small" onClick={onClose}>{t('Cancel')}</Button>
      </Stack>
    </Stack>
  );
};

/** How a council works (Praja Shakthi): subcommittees, decisions and their follow-up, proposals, social audits, and what is linked to it. */
const CdcExtras: React.FC<CdcPart & { part: 'subcommittees' | 'decisions' | 'work' | 'links' }> = ({ id, data, act, reload, part }) => {
  const [sub, setSub] = useState({ name: '', scope: '', reporting: '', member_ids: [] as number[] });
  const [decision, setDecision] = useState({ meeting: '', decision: '', responsible: '', due_date: '' });
  const [proposal, setProposal] = useState({ title: '', description: '', submitted_on: '' });
  const [deciding, setDeciding] = useState<number | null>(null);
  const [closing, setClosing] = useState<{ id: number; note: string } | null>(null);
  const [audit, setAudit] = useState({ audit_date: '', participants: '', findings: '', recommendations: '', rating: 'satisfactory', project_id: '', stage: '', satisfaction_pct: '' });
  const projects = useNdiQuery<Paged<any>>(part === 'work' ? `/projects${qs({ level: 'gn', code: data.cdc.gn_code })}` : null).data?.data ?? [];
  const ok = (r: unknown) => { if (r) reload(); return !!r; };
  const person = (mid: number) => data.members.find((m: any) => m.id === mid)?.member_name ?? `#${mid}`;
  const gnCode = data.cdc.gn_code;
  // Only a meeting that was held, and not without a quorum, decides.
  const quorate = data.meetings.filter((m: any) => m.status === 'held' && m.quorate !== false);

  return (
    <Grid container spacing={3}>
      {part === 'subcommittees' && <Grid item xs={12} md={7}>
        <Head>{t('Subcommittees')}</Head>
        {!data.subcommittees.length && <None>{t('None formed yet.')}</None>}
        {data.subcommittees.map((s: any) => {
          const ids: number[] = Array.isArray(s.member_ids) ? s.member_ids : String(s.member_ids).replace(/[{}]/g, '').split(',').filter(Boolean).map(Number);
          return (
            <Stack key={s.id} direction="row" spacing={1} alignItems="center" sx={row}>
              <Box sx={{ flex: 1 }}><Typography variant="body2">{s.name}</Typography><Typography variant="caption" color="text.secondary">{[s.scope, s.reporting && t('reports to {0}', [s.reporting]), data.members_visible && ids.length ? ids.map(person).join(', ') : ids.length ? t('{0} members', [num(ids.length)]) : ''].filter(Boolean).join(' · ')}</Typography></Box>
              <StatusChip status={s.status} />
              {data.can_verify_roles && s.status !== 'verified' && <Button size="small" onClick={async () => ok(await act.run(`/cdc-subcommittees/${s.id}/verify`, 'POST'))}>{t('Confirm')}</Button>}
            </Stack>
          );
        })}
        {data.can_edit && (
          <Stack spacing={1} sx={{ mt: 1.5 }}>
            <TextField size="small" label={t('Name of the subcommittee')} value={sub.name} onChange={e => setSub({ ...sub, name: e.target.value })} />
            <TextField size="small" label={t('What it works on')} value={sub.scope} onChange={e => setSub({ ...sub, scope: e.target.value })} />
            <TextField size="small" label={t('Reports to whom, how often')} value={sub.reporting} onChange={e => setSub({ ...sub, reporting: e.target.value })} />
            {data.members_visible && data.members.length > 0 && (
              <TextField select size="small" label={t('Members')} SelectProps={{ multiple: true }} value={sub.member_ids} onChange={e => setSub({ ...sub, member_ids: e.target.value as unknown as number[] })}>
                {data.members.filter((m: any) => !m.ended_on).map((m: any) => <MenuItem key={m.id} value={m.id}>{m.member_name} · {m.role}</MenuItem>)}
              </TextField>
            )}
            <Box><Button size="small" variant="outlined" disabled={act.busy || !sub.name.trim()} onClick={async () => { if (ok(await act.run(`/cdcs/${id}/subcommittees`, 'POST', { ...sub, scope: sub.scope || null, reporting: sub.reporting || null }))) setSub({ name: '', scope: '', reporting: '', member_ids: [] }); }}>{t('Add the subcommittee')}</Button></Box>
          </Stack>
        )}
      </Grid>}

      {part === 'decisions' && <Grid item xs={12} md={8}>
        <Head>{t('Decisions and follow-up')}</Head>
        {!data.decisions.length && <None>{t('No decisions are being followed up.')}</None>}
        {data.decisions.map((x: any) => {
          const late = x.due_date && x.due_date < today() && ['open', 'in_progress'].includes(x.status);
          return (
            <Stack key={x.id} direction="row" spacing={1} alignItems="center" sx={row}>
              <Box sx={{ flex: 1 }}><Typography variant="body2">{x.decision}</Typography>
                <Typography variant="caption" color={late ? 'error' : 'text.secondary'}>{[t('meeting of {0}', [day(x.meeting_date)]), x.responsible, x.due_date && t('due {0}', [day(x.due_date)]), x.completed_on && t('done {0}', [day(x.completed_on)]), late && t('overdue')].filter(Boolean).join(' · ')}</Typography></Box>
              {data.can_record ? <Box sx={{ width: 150 }}><Pick label={t('Status')} value={x.status} options={DECISION} onChange={async v => ok(await act.run(`/cdc-decisions/${x.id}`, 'PATCH', { status: v }))} /></Box> : <StatusChip status={x.status} />}
            </Stack>
          );
        })}
        {data.can_record && quorate.length > 0 && (
          <Stack spacing={1} sx={{ mt: 1.5 }}>
            <Pick label={t('Meeting')} value={decision.meeting} options={quorate.map((m: any) => [String(m.id), day(m.meeting_date)] as [string, string])} onChange={v => setDecision({ ...decision, meeting: v })} />
            <TextField size="small" label={t('Decision')} value={decision.decision} onChange={e => setDecision({ ...decision, decision: e.target.value })} />
            <Stack direction="row" spacing={1}>
              <TextField fullWidth size="small" label={t('Responsible')} value={decision.responsible} onChange={e => setDecision({ ...decision, responsible: e.target.value })} />
              <TextField fullWidth size="small" type="date" label={t('Due')} InputLabelProps={{ shrink: true }} value={decision.due_date} onChange={e => setDecision({ ...decision, due_date: e.target.value })} />
            </Stack>
            <Box><Button size="small" variant="outlined" disabled={act.busy || !decision.meeting || !decision.decision.trim()} onClick={async () => { if (ok(await act.run(`/cdc-meetings/${decision.meeting}/decisions`, 'POST', { decision: decision.decision, responsible: decision.responsible || null, due_date: decision.due_date || null }))) setDecision({ meeting: decision.meeting, decision: '', responsible: '', due_date: '' }); }}>{t('Follow this decision up')}</Button></Box>
          </Stack>
        )}
      </Grid>}

      {part === 'work' && <><Grid item xs={12} md={5}>
        <Head>{t('Project proposals')}</Head>
        {!data.proposals.length && <None>{t('No proposals yet.')}</None>}
        {data.proposals.map((x: any) => (
          <Box key={x.id} sx={row}>
            <Stack direction="row" spacing={1} alignItems="center">
              <Box sx={{ flex: 1 }}><Typography variant="body2">{x.title}</Typography><Typography variant="caption" color="text.secondary">{[x.submitted_on && day(x.submitted_on), x.project_code && t('project {0}', [x.project_code]), x.decision_note].filter(Boolean).join(' · ')}</Typography></Box>
              <StatusChip status={x.status} group="proposal" />
              {data.can_decide && ['submitted', 'approved'].includes(x.status) && deciding !== x.id && <Button size="small" onClick={() => { act.clear(); setDeciding(x.id); }}>{t('Decide')}</Button>}
            </Stack>
            {deciding === x.id && <ProposalDecision proposal={x} gnCode={gnCode} act={act} onDone={ok} onClose={() => setDeciding(null)} />}
          </Box>
        ))}
        {data.can_record && (
          <Stack spacing={1} sx={{ mt: 1.5 }}>
            <TextField size="small" label={t('Title')} value={proposal.title} onChange={e => setProposal({ ...proposal, title: e.target.value })} />
            <TextField size="small" multiline label={t('Description')} value={proposal.description} onChange={e => setProposal({ ...proposal, description: e.target.value })} />
            <TextField size="small" type="date" label={t('Submitted on')} InputLabelProps={{ shrink: true }} inputProps={{ max: today() }} value={proposal.submitted_on} onChange={e => setProposal({ ...proposal, submitted_on: e.target.value })} />
            <Box><Button size="small" variant="outlined" disabled={act.busy || !proposal.title.trim()} onClick={async () => { if (ok(await act.run(`/cdcs/${id}/proposals`, 'POST', { ...proposal, description: proposal.description || null, submitted_on: proposal.submitted_on || null }))) setProposal({ title: '', description: '', submitted_on: '' }); }}>{t('Submit the proposal')}</Button></Box>
          </Stack>
        )}
      </Grid>

      <Grid item xs={12} md={7}>
        <Head>{t('Social audits')}</Head>
        {data.audits_due.map((x: any) => (
          <Stack key={`${x.id}${x.stage}`} direction="row" alignItems="center" sx={{ ...row, gap: 1, flexWrap: 'wrap' }}>
            <Box sx={{ flex: 1, minWidth: 220 }}><Typography variant="body2">{x.code} · {x.title}</Typography><Typography variant="caption" color="text.secondary">{x.stage === 'after' ? t('completed, final audit still to do') : t('running, audit still to do')} · {t('estimate {0}, spent {1}', [money(x.budget, x.currency), money(x.spent, x.currency)])}</Typography></Box>
            {(data.can_record || data.can_close_audit) && <Button size="small" variant="outlined" onClick={() => setAudit({ ...audit, project_id: String(x.id), stage: x.stage, audit_date: audit.audit_date || today() })}>{t('Enter the audit')}</Button>}
          </Stack>
        ))}
        {!data.audits.length && <None>{t('No social audits are recorded.')}</None>}
        {data.audits.map((a: any) => (
          <Box key={a.id} sx={row}>
            <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
              <Typography variant="body2" sx={{ flex: 1 }}>{[day(a.audit_date), a.project_code, a.stage && label(a.stage), a.participants && t('{0} people took part', [num(a.participants)]), a.satisfaction_pct !== null && t('{0}% satisfied', [num(a.satisfaction_pct)])].filter(Boolean).join(' · ')}</Typography><StatusChip status={a.rating} />
              <Chip size="small" variant="outlined" label={a.follow_up_status === 'open' ? t('Follow-up open') : t('Follow-up closed')} />
              {data.can_close_audit && a.follow_up_status === 'open' && closing?.id !== a.id && <Button size="small" onClick={() => { act.clear(); setClosing({ id: a.id, note: '' }); }}>{t('Close follow-up')}</Button>}
            </Stack>
            <Typography variant="body2">{a.findings}</Typography>
            {a.recommendations && <Typography variant="body2" color="text.secondary">{t('Recommendations')}: {a.recommendations}</Typography>}
            {closing?.id === a.id && (
              <Stack direction="row" spacing={1} sx={{ mt: 1 }}>
                <TextField size="small" fullWidth autoFocus label={t('What was done')} value={closing!.note} onChange={e => setClosing({ id: a.id, note: e.target.value })} />
                <Button size="small" variant="contained" disabled={act.busy || closing!.note.trim().length < 5} onClick={async () => { if (ok(await act.run(`/social-audits/${a.id}/close`, 'POST', { note: closing!.note }))) setClosing(null); }}>{t('Save')}</Button>
              </Stack>
            )}
            <EvidencePanel owner="social_audit" id={a.id} items={a.evidence ?? []} canAdd={data.can_record || data.can_close_audit} gnCode={gnCode} onChange={reload} />
          </Box>
        ))}
        {(data.can_record || data.can_close_audit) && (
          <Stack spacing={1} sx={{ mt: 1.5 }}>
            <Stack direction="row" spacing={1}>
              <TextField fullWidth size="small" type="date" label={t('Date')} InputLabelProps={{ shrink: true }} inputProps={{ max: today() }} value={audit.audit_date} onChange={e => setAudit({ ...audit, audit_date: e.target.value })} />
              <TextField fullWidth size="small" type="number" label={t('People who took part')} value={audit.participants} onChange={e => setAudit({ ...audit, participants: e.target.value })} />
            </Stack>
            <Pick label={t('Project')} value={projects.some(p => String(p.id) === audit.project_id) ? audit.project_id : ''} options={projects.map(p => [String(p.id), `${p.code} · ${p.title}`] as [string, string])} empty={t('The council itself')} onChange={v => setAudit({ ...audit, project_id: v, stage: v ? audit.stage || 'during' : '' })} />
            <Stack direction="row" spacing={1}>
              {audit.project_id && <Pick label={t('Stage')} value={audit.stage} options={['during', 'after']} error={act.fields.stage} onChange={v => setAudit({ ...audit, stage: v })} />}
              <TextField fullWidth size="small" type="number" label={t('Satisfied people, %')} inputProps={{ min: 0, max: 100 }} value={audit.satisfaction_pct} error={!!act.fields.satisfaction_pct} helperText={act.fields.satisfaction_pct} onChange={e => setAudit({ ...audit, satisfaction_pct: e.target.value })} />
            </Stack>
            <Pick label={t('Result')} value={audit.rating} options={['satisfactory', 'needs_improvement', 'unsatisfactory']} onChange={v => setAudit({ ...audit, rating: v })} />
            <TextField size="small" multiline label={t('Findings')} value={audit.findings} onChange={e => setAudit({ ...audit, findings: e.target.value })} />
            <TextField size="small" multiline label={t('Recommendations')} value={audit.recommendations} onChange={e => setAudit({ ...audit, recommendations: e.target.value })} />
            <Box><Button size="small" variant="outlined" disabled={act.busy || !audit.audit_date || !audit.findings.trim()} onClick={async () => {
              if (ok(await act.run('/social-audits', 'POST', { cdc_id: id, project_id: audit.project_id ? Number(audit.project_id) : null, stage: audit.project_id ? audit.stage || null : null, satisfaction_pct: audit.satisfaction_pct === '' ? null : Number(audit.satisfaction_pct), audit_date: audit.audit_date, participants: audit.participants ? Number(audit.participants) : null, findings: audit.findings, recommendations: audit.recommendations || null, rating: audit.rating, follow_up_status: audit.recommendations ? 'open' : 'closed' })))
                setAudit({ audit_date: '', participants: '', findings: '', recommendations: '', rating: 'satisfactory', project_id: '', stage: '', satisfaction_pct: '' });
            }}>{t('Record a social audit')}</Button></Box>
          </Stack>
        )}
      </Grid></>}

      {part === 'links' && <><Grid item xs={12} md={6}>
        <Head>{t('Village Development Plans')}</Head>
        {data.plans.length ? data.plans.map((p: any) => <Stack key={p.id} direction="row" spacing={1} alignItems="center" sx={row}><Button size="small" component={RouterLink} to={`/ndi/plans?tab=plans&open=${p.id}`} sx={{ px: 0, textAlign: 'left' }}>{p.title}</Button><Typography variant="caption" color="text.secondary" sx={{ flex: 1 }}>{p.period_start}–{p.period_end}</Typography><StatusChip status={p.status} /></Stack>) : <None>{t('No plan has been prepared with this council yet.')}</None>}
      </Grid>
      <Grid item xs={12} md={6}>
        <Head>{t('Community organisations linked to it')}</Head>
        {data.organizations.length ? data.organizations.map((o: any) => <Stack key={o.id} direction="row" spacing={1} alignItems="center" sx={row}><Typography variant="body2" sx={{ flex: 1 }}>{o.name} <Typography component="span" variant="caption" color="text.secondary">{label(o.org_type, 'org')} · {human(o.activity_status)}</Typography></Typography><StatusChip status={o.status} /></Stack>) : <None>{t('None. An organisation is linked to its council in the Village Resource Profile.')}</None>}
      </Grid></>}
    </Grid>
  );
};
export default CdcExtras;
