import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, Rating, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { Indicator, Paged, qs, useAction, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, StatusChip, day, fmt, human, money, num, useName } from '../ui';
import { frameworkName, label, t, texts, today } from '../i18n';
import FactorSearch from './FactorSearch';
import FeedbackPanel from './FeedbackPanel';
import { DateField, FormDialog } from './FormDialog';
import { IndicatorPick, Pick } from './Pick';
import PlanProfile from './PlanProfile';
import PlanReports from './PlanReports';
import PlanSteps from './PlanSteps';
import ProjectDetail from './ProjectDetail';
import ProjectEditor, { ProjectStart } from './ProjectEditor';

/** The written parts of the plan, in the order of the VDP template (Proposal §6.1). */
const TEXTS = texts({
  vision: 'Vision', baseline_summary: 'Situation today', context_history: 'History and culture', participation_process: 'How residents took part',
  resource_mobilisation: 'Mobilising resources', implementation_arrangements: 'Implementation arrangements', mel_framework: 'Monitoring, evaluation and learning', risk_sustainability: 'Risks and sustainability',
});
const ASSESSMENT = texts({ strengths: 'Strengths', gaps: 'Gaps', needs: 'Needs', evidence: 'Evidence' });
const STEP = texts({ community_validated: 'Record the community’s validation', submitted: 'Submit for approval', draft: 'Return to draft', reopen: 'Update after the annual review', approved: 'Approve the plan', active: 'Start implementation', closed: 'Close the plan' });
const row = { py: 1, borderTop: 1, borderColor: 'divider' };
const or = <T,>(v: T | null | undefined) => v ?? '';
const POVERTY = ['living_standard', 'education', 'health'];
/** Where each section of the template is written. */
const AT: Record<string, string> = { basics: 'plan', capitals: 'capitals', issues: 'issues', objectives: 'objectives', projects: 'investment' };
const n = (v: unknown) => (v === '' || v === null || v === undefined ? null : Number(v));

/** One Village Development Plan: the profile's findings, the Eight Capitals, problems and opportunities, objectives by Pillar, projects and money. */
const PlanEditor: React.FC<{ id: number; version?: number; onClose: (changed: boolean) => void }> = ({ id, version, onClose }) => {
  const name = useName();
  const q = useNdiQuery<any>(version ? `/plans/${id}/versions/${version}` : `/plans/${id}`);
  const pillars: any[] = useNdiQuery<any>('/frameworks').data?.pillars ?? [];
  const indicators = useNdiQuery<Indicator[]>('/indicators').data;
  const act = useAction();
  const [chosen, setTab] = useState('plan');
  const [header, setHeader] = useState<any>(null);
  const [capital, setCapital] = useState<any>(null);
  const [issue, setIssue] = useState<any>(null);
  const [objective, setObjective] = useState<any>(null);
  const [note, setNote] = useState('');
  const [changed, setChanged] = useState(false);
  const [project, setProject] = useState<number | null>(null);
  const [earlier, setEarlier] = useState<number | null>(null);
  const [newProject, setNewProject] = useState<ProjectStart | null>(null);
  const d = q.data;
  const p = d?.plan;
  const cdcs = useNdiQuery<Paged<any>>(header && p ? `/cdcs${qs({ level: 'gn', code: p.gn_code })}` : null).data;
  const orgs = useNdiQuery<{ organizations: { id: number; name: string }[] }>(objective ? '/organizations' : null).data;

  const done = (ok: unknown) => { if (ok) { setChanged(true); q.reload(); } return !!ok; };
  const edit = !!d?.can_edit;
  const capitals: any[] = d?.capitals ?? [];
  const issues: any[] = d?.issues ?? [];
  const capitalName = (cid: number | null) => { const c = capitals.find(x => x.id === cid); return c ? frameworkName(c, 'capital') : ''; };
  const indicatorName = (iid: number | null) => name(indicators?.find(i => i.id === iid) ?? null);
  const capitalOptions = capitals.map(c => [String(c.id), frameworkName(c, 'capital')] as [string, string]);
  const matrix = (pillar: number, cap: number) => Number(d?.matrix.find((m: any) => m.pillar_id === pillar && m.capital_id === cap)?.objectives ?? 0);
  const ofKind = (kind: string) => issues.filter(i => i.kind === kind);
  const place = p ? name({ name_en: p.gn_name_en, name_si: p.gn_name_si, name_ta: p.gn_name_ta }) : '';
  const open = (set: (v: any) => void, value: any) => { act.clear(); set(value); };
  const ready: any[] = d?.readiness ?? [];
  const lacking = ready.filter(r => r.required && !r.met);
  const editing = !!d && ['draft', 'community_validated'].includes(p.status);
  // The checklist goes away once the plan is handed in; a version kept for reading has no steps of its own.
  const tab = (chosen === 'ready' && !editing) || (chosen === 'steps' && d?.earlier) ? 'plan' : chosen;
  const inForce = !!p?.first_approved_at;
  // One box for each year of the plan before the year of the final target.
  const yearly: { year: number; value: string }[] = objective && p ? Array.from({ length: Math.max(0, Math.min(p.period_end + 1, Number(objective.target_year) || p.period_end + 1) - p.period_start) }, (_, i) => ({ year: p.period_start + i, value: String(objective.yearly_targets.find((y: any) => y.year === p.period_start + i)?.target_value ?? '') })) : [];
  const form = header || capital || issue || objective;
  const addIssue = (value: Record<string, unknown>) => open(setIssue, { description: '', root_causes: '', affected_groups: '', poverty_dimension: '', affected_households: '', capital_id: '', ceycode: '', evidence: '', title: '', priority: ofKind(String(value.kind)).length + 1, ...value });
  const addObjective = (value: Record<string, unknown> = {}) => open(setObjective, { pillar_id: '', issue_id: '', baseline: '', strategic_objective: '', expected_outcome: '', indicator_id: '', target_value: '', target_year: p.period_end ?? '', baseline_value: '', baseline_year: '', yearly_targets: [], responsible_organization_id: '', responsible_text: '', approach: '', capital_ids: [], ...value });

  return (
    <Dialog open onClose={() => onClose(changed)} fullWidth maxWidth="lg">
      <DialogTitle>
        {p?.title ?? t('Village Development Plan')}
        {p && <Typography variant="body2" color="text.secondary">{[place, label(p.ds_en, 'area'), label(p.dis_en, 'area'), `${p.period_start}–${p.period_end}`, p.cdc_name].filter(Boolean).join(' · ')}</Typography>}
      </DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={q.error} />
        {!d ? !q.error && <Loading /> : (
          <>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
              <Box><StatusChip status={p.status} /></Box>
              {p.approved_by_name && <Typography variant="caption" color="text.secondary">{t('Approved by {0} on {1}', [p.approved_by_name, day(p.approved_at)])}</Typography>}
              <Box sx={{ flex: 1 }} />
              {d.transitions.length > 0 && <TextField size="small" label={inForce && !editing && d.transitions.includes('draft') ? t('Note (needed to update the plan)') : t('Note (optional)')} value={note} onChange={e => setNote(e.target.value)} sx={{ minWidth: { sm: inForce ? 310 : 220 } }} />}
              {d.transitions.map((to: keyof typeof STEP) => (
                <Button key={to} variant={to === 'draft' ? 'text' : 'contained'} disabled={act.busy || (to === 'draft' && ['approved', 'active'].includes(p.status) && note.trim().length < 5) || (lacking.length > 0 && ['community_validated', 'submitted'].includes(to))} onClick={async () => { if (done(await act.run(`/plans/${id}/status`, 'POST', { status: to, note: note || null }))) setNote(''); }}>{to === 'draft' && ['approved', 'active'].includes(p.status) ? STEP.reopen : STEP[to] ?? human(to)}</Button>
              ))}
            </Stack>
            {d.earlier && <Alert severity="info" sx={{ mb: 2 }}>{version ? t('This is an earlier version of the plan, as it was approved on {0}.', [day(p.approved_at)]) : t('This plan is being updated after its annual review. You are reading the version approved on {0}.', [day(p.approved_at)])}</Alert>}
            {!d.earlier && editing && p.version > 1 && <Alert severity="info" sx={{ mb: 2 }}>{t('This plan is being updated. The public reads version {0} until this one is approved.', [p.version - 1])}</Alert>}
            {lacking.length > 0 && editing && d.transitions.length > 0 && <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('The plan can go on once the checklist has nothing left to do.')}</Typography>}
            {p.status === 'community_validated' && edit && <Alert severity="info" sx={{ mb: 2 }}>{t('Changing the plan now returns it to draft, so that what the community validated is what gets approved.')}</Alert>}
            {act.error && !form && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
            <Tabs value={tab} onChange={(_, v) => setTab(v)} variant="scrollable" sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
              {!d.earlier && <Tab value="steps" label={t('Step by step')} />}{editing && <Tab value="ready" label={lacking.length ? t('Checklist ({0} to do)', [num(lacking.length)]) : t('Checklist')} />}<Tab value="plan" label={t('Plan')} /><Tab value="profile" label={t('From the village profile')} /><Tab value="capitals" label={t('Eight Capitals')} /><Tab value="issues" label={t('Problems, risks and opportunities')} />
              <Tab value="objectives" label={t('Objectives')} /><Tab value="matrix" label={t('Pillars and Capitals')} /><Tab value="investment" label={t('Projects and money')} />{inForce && <Tab value="reports" label={t('Progress reports')} />}<Tab value="feedback" label={t('Community feedback')} />
            </Tabs>

            {tab === 'ready' && ([[true, t('Needed before the community validates the plan')], [false, t('Makes the plan stronger')]] as const).map(([required, title]) => (
              <Box key={String(required)} sx={{ mb: 3 }}>
                <Typography variant="h6" component="h3" sx={{ mb: 0.5 }}>{title}</Typography>
                {ready.filter(r => r.required === required).map(r => (
                  <Stack key={r.code} direction="row" alignItems="center" spacing={1.5} sx={row}>
                    <Typography variant="body2" sx={{ flex: 1 }}>{label(r.code, 'ready')}{r.of > 1 ? ` (${t('{0} of {1}', [num(r.done), num(r.of)])})` : ''}</Typography>
                    <Typography variant="body2" sx={{ fontWeight: 600, color: r.met ? 'success.dark' : required ? 'error.main' : 'text.secondary' }}>{r.met ? t('Done') : t('To do')}</Typography>
                    <Button size="small" onClick={() => setTab(AT[r.section])}>{t('Open')}</Button>
                  </Stack>
                ))}
              </Box>
            ))}
            {tab === 'steps' && <PlanSteps plan={p} place={{ level: 'gn', code: p.gn_code, name_en: p.gn_name_en, name_si: p.gn_name_si, name_ta: p.gn_name_ta }} canReport={inForce} onOpen={setTab} />}
            {tab === 'reports' && inForce && <PlanReports id={id} data={d} act={act} done={done} />}

            {tab === 'plan' && (
              <Box>
                {edit && <Button variant="outlined" size="small" sx={{ mb: 1.5 }} onClick={() => open(setHeader, { title: p.title, access_level: p.access_level, cdc_id: p.cdc_id ? String(p.cdc_id) : '', ...Object.fromEntries(Object.keys(TEXTS).map(k => [k, or(p[k])])) })}>{t('Edit the text')}</Button>}
                {(Object.keys(TEXTS) as (keyof typeof TEXTS)[]).map(k => (
                  <Box key={k} sx={{ mb: 2 }}>
                    <Typography variant="h6" component="h3">{TEXTS[k]}</Typography>
                    <Typography variant="body2" color={p[k] ? 'text.primary' : 'text.secondary'} sx={{ whiteSpace: 'pre-wrap', maxWidth: '85ch' }}>{p[k] || t('Not written yet.')}</Typography>
                  </Box>
                ))}
                {d.versions.length > 0 && <>
                  <Typography variant="h6" component="h3">{t('Earlier versions')}</Typography>
                  {d.versions.map((x: any) => (
                    <Stack key={x.version} direction="row" spacing={1} alignItems="center" sx={row}>
                      <Box sx={{ flex: 1 }}><Typography variant="body2">{t('Version {0}, approved by {1} on {2}', [x.version, x.approved_by_name ?? '—', day(x.approved_at)])}</Typography><Typography variant="caption" color="text.secondary">{t('Why it was updated: {0}', [x.reason])}</Typography></Box>
                      {x.version !== version && <Button size="small" onClick={() => setEarlier(x.version)}>{t('Open')}</Button>}
                    </Stack>
                  ))}
                </>}
              </Box>
            )}

            {tab === 'profile' && <PlanProfile planId={id} gnCode={p.gn_code} issues={issues} onAdd={edit ? addIssue : null} />}

            {tab === 'capitals' && (
              <Grid container columnSpacing={3}>
                {capitals.map(c => (
                  <Grid item xs={12} md={6} key={c.id} sx={{ py: 1.5 }}>
                    <Stack direction="row" alignItems="center" spacing={1} sx={{ borderTop: 1, borderColor: 'divider', pt: 1.5 }}>
                      <Typography variant="h6" component="h3" sx={{ flex: 1 }}>{frameworkName(c, 'capital')}</Typography>
                      {c.score ? <><Rating size="small" readOnly value={c.score} max={5} /><Typography variant="body2">{t('{0} of {1}', [c.score, 5])}</Typography></> : <Typography variant="body2" color="text.secondary">{t('Not scored')}</Typography>}
                      {edit && <Button size="small" onClick={() => open(setCapital, { id: c.id, title: frameworkName(c, 'capital'), score: c.score ?? null, strengths: or(c.strengths), gaps: or(c.gaps), needs: or(c.needs), evidence: or(c.evidence), assessed_on: or(c.assessed_on) })}>{t('Assess')}</Button>}
                    </Stack>
                    {(Object.keys(ASSESSMENT) as (keyof typeof ASSESSMENT)[]).map(k => c[k] && <Typography key={k} variant="body2" sx={{ mt: 0.5, whiteSpace: 'pre-wrap' }}><Box component="span" sx={{ color: 'text.secondary' }}>{ASSESSMENT[k]}: </Box>{c[k]}</Typography>)}
                    {c.assessed_on && <Typography variant="caption" color="text.secondary">{t('assessed {0}', [day(c.assessed_on)])}</Typography>}
                  </Grid>
                ))}
              </Grid>
            )}

            {tab === 'issues' && (
              <Grid container spacing={3}>
                {(['problem', 'risk', 'opportunity'] as const).map(kind => (
                  <Grid item xs={12} md={6} key={kind}>
                    <Stack direction="row" alignItems="center" sx={{ mb: 0.5 }}>
                      <Typography variant="h6" component="h3" sx={{ flex: 1 }}>{kind === 'problem' ? t('Problems') : kind === 'risk' ? t('Risks') : t('Opportunities')}</Typography>
                      {edit && <Button size="small" onClick={() => addIssue({ kind })}>{t('Add')}</Button>}
                    </Stack>
                    {!ofKind(kind).length && <Empty>{edit ? t('None yet. Start from the findings of the village profile.') : t('None recorded.')}</Empty>}
                    {ofKind(kind).map(i => (
                      <Box key={i.id} sx={row}>
                        <Stack direction="row" spacing={0.5} alignItems="center">
                          <Typography variant="body2" sx={{ fontWeight: 600, flex: 1 }}>{i.priority}. {i.title}</Typography>
                          {edit && <><Button size="small" onClick={() => open(setIssue, { ...i, poverty_dimension: or(i.poverty_dimension), affected_households: or(i.affected_households), capital_id: or(i.capital_id), ceycode: or(i.ceycode), description: or(i.description), evidence: or(i.evidence), root_causes: or(i.root_causes), affected_groups: or(i.affected_groups) })}>{t('Edit')}</Button>
                            <Button size="small" onClick={() => { setTab('objectives'); addObjective({ issue_id: i.id, capital_ids: i.capital_id ? [i.capital_id] : [] }); }}>{t('Set an objective')}</Button>
                            <Button size="small" color="error" disabled={act.busy} onClick={async () => done(await act.run(`/plan-items/issues/${i.id}`, 'DELETE'))}>{t('Remove')}</Button></>}
                        </Stack>
                        {i.description && <Typography variant="body2">{i.description}</Typography>}
                        {([[t('Root causes'), i.root_causes], [t('Groups affected'), i.affected_groups]] as [string, string | null][]).map(([k, v]) => v && <Typography key={k} variant="body2"><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
                        <Typography variant="caption" color="text.secondary">{[capitalName(i.capital_id), i.poverty_dimension && t('poverty: {0}', [label(i.poverty_dimension)]), i.affected_households !== null && t('{0} households', [num(i.affected_households)]), i.ceycode, i.evidence, i.source_kind && t('from the village profile')].filter(Boolean).join(' · ')}</Typography>
                      </Box>
                    ))}
                  </Grid>
                ))}
              </Grid>
            )}

            {tab === 'objectives' && (
              <Box>
                {edit && <Button size="small" variant="outlined" sx={{ mb: 1.5 }} onClick={() => addObjective()}>{t('Add an objective')}</Button>}
                {pillars.map(pl => {
                  const list = d.objectives.filter((o: any) => o.pillar_id === pl.id);
                  return (
                    <Box key={pl.id} sx={{ mb: 2 }}>
                      <Typography variant="h6" component="h3">{frameworkName(pl, 'pillar')}</Typography>
                      {!list.length && <Typography variant="body2" color="text.secondary">{t('No objectives under this Pillar.')}</Typography>}
                      {list.map((o: any) => (
                        <Box key={o.id} sx={row}>
                          <Stack direction="row" spacing={0.5} alignItems="center">
                            <Typography variant="body2" sx={{ fontWeight: 600, flex: 1 }}>{o.strategic_objective}</Typography>
                            {edit && <><Button size="small" onClick={() => addObjective(Object.fromEntries(Object.entries(o).map(([k, v]) => [k, v ?? ''])))}>{t('Edit')}</Button>
                              <Button size="small" color="error" disabled={act.busy || o.projects > 0} onClick={async () => done(await act.run(`/plan-items/objectives/${o.id}`, 'DELETE'))}>{t('Remove')}</Button></>}
                          </Stack>
                          {([[t('Approach'), o.approach && label(o.approach)], [t('Baseline'), [o.baseline, o.baseline_value !== null && o.baseline_value !== undefined && `${fmt(Number(o.baseline_value), o.indicator_unit)} (${o.baseline_year})`].filter(Boolean).join(' · ')], [t('Expected outcome'), o.expected_outcome], [t('Measured by'), o.indicator_id && [indicatorName(o.indicator_id), o.target_value !== null && t('target {0}', [fmt(Number(o.target_value), o.indicator_unit)]), o.target_year && t('by {0}', [o.target_year])].filter(Boolean).join(', ')], [t('Yearly targets'), (o.yearly_targets ?? []).map((y: any) => `${y.year}: ${fmt(Number(y.target_value), o.indicator_unit)}`).join(' · ')],
                            [t('Responsible'), [o.responsible_organization, o.responsible_text].filter(Boolean).join(', ')], [t('Capitals'), o.capital_ids.map(capitalName).join(', ')], [t('Answers'), issues.find(i => i.id === o.issue_id)?.title]] as [string, string | null][])
                            .map(([k, v]) => v && <Typography key={k} variant="body2"><Box component="span" sx={{ color: 'text.secondary' }}>{k}: </Box>{v}</Typography>)}
                          <Typography variant="caption" color="text.secondary">{t('{0} projects', [num(o.projects)])}</Typography>
                        </Box>
                      ))}
                    </Box>
                  );
                })}
              </Box>
            )}

            {tab === 'matrix' && (
              <Box>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('How many objectives under each Pillar draw on each Capital. An empty cell is a Capital the plan does not use there.')}</Typography>
                <TableContainer><Table size="small">
                  <TableHead><TableRow><TableCell>{t('Pillar')}</TableCell>{capitals.map(c => <TableCell key={c.id} align="center">{frameworkName(c, 'capital')}</TableCell>)}</TableRow></TableHead>
                  <TableBody>{pillars.map(pl => (
                    <TableRow key={pl.id}>
                      <TableCell component="th" scope="row">{frameworkName(pl, 'pillar')}</TableCell>
                      {capitals.map(c => { const v = matrix(pl.id, c.id); return <TableCell key={c.id} align="center" sx={{ bgcolor: v ? `rgba(8,127,91,${Math.min(0.08 + v * 0.08, 0.32)})` : undefined }}>{v || ''}</TableCell>; })}
                    </TableRow>
                  ))}</TableBody>
                </Table></TableContainer>
              </Box>
            )}

            {tab === 'investment' && (
              <Grid container spacing={3}>
                <Grid item xs={12} md={7}>
                  <Stack direction="row" alignItems="center" sx={{ mb: 0.5 }}>
                    <Typography variant="h6" component="h3" sx={{ flex: 1 }}>{t('Projects')}</Typography>
                    {d.can_add_project && <Button size="small" variant="outlined" onClick={() => setNewProject({ plan_id: id, gn: { code: p.gn_code, name: place } })}>{t('Add a project')}</Button>}
                  </Stack>
                  {!d.projects.length && <Empty>{t('No projects carry out this plan yet.')}</Empty>}
                  {d.projects.map((x: any) => (
                    <Stack key={x.id} direction="row" spacing={1} alignItems="center" sx={row}>
                      <Box sx={{ flex: 1 }}><Typography variant="body2">{x.title}</Typography><Typography variant="caption" color="text.secondary">{[x.plan_priority && t('priority {0}', [x.plan_priority]), x.code, d.objectives.find((o: any) => o.id === x.objective_id)?.strategic_objective].filter(Boolean).join(' · ')}</Typography></Box>
                      <StatusChip status={x.status} /><Typography variant="body2">{money(x.budget, x.currency)}</Typography>
                      <Button size="small" onClick={() => setProject(x.id)}>{t('Open')}</Button>
                    </Stack>
                  ))}
                </Grid>
                <Grid item xs={12} md={5}>
                  <Typography variant="h6" component="h3">{t('Investment by year')}</Typography>
                  {!d.investment.length && <Typography variant="body2" color="text.secondary">{t('No yearly budgets are entered on the projects.')}</Typography>}
                  {d.investment.map((y: any) => <Stack key={y.year} direction="row" justifyContent="space-between" sx={{ py: 0.5 }}><Typography variant="body2">{y.year}</Typography><Typography variant="body2">{money(y.amount)}</Typography></Stack>)}
                  <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Where the money comes from')}</Typography>
                  {!d.funding.length && <Typography variant="body2" color="text.secondary">{t('No funding is recorded.')}</Typography>}
                  {d.funding.map((f: any) => <Stack key={`${f.source_type}${f.status}`} direction="row" justifyContent="space-between" sx={{ py: 0.5 }}><Typography variant="body2">{human(f.source_type)}, {human(f.status)}</Typography><Typography variant="body2">{money(f.amount)}</Typography></Stack>)}
                </Grid>
              </Grid>
            )}

            {tab === 'feedback' && <FeedbackPanel target="plan" id={id} />}
          </>
        )}
      </DialogContent>
      <DialogActions>{d && !version && <Button component={RouterLink} to={`/ndi/reports${qs({ tab: 'build', kind: 'plan', id })}`}>{t('Report and print')}</Button>}<Button onClick={() => onClose(changed)}>{t('Close')}</Button></DialogActions>

      {header && (
        <FormDialog wide title={t('Edit the text')} error={act.error} busy={act.busy} ready={!!header.title.trim()} onClose={() => setHeader(null)} onSave={async () => { if (done(await act.run(`/plans/${id}`, 'PUT', { ...header, cdc_id: n(header.cdc_id) }))) setHeader(null); }}>
          <TextField size="small" label={t('Title')} value={header.title} onChange={e => setHeader({ ...header, title: e.target.value })} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Prepared with the council')} value={cdcs ? header.cdc_id : ''} options={(cdcs?.data ?? []).map(c => [String(c.id), c.name] as [string, string])} empty="—" onChange={v => setHeader({ ...header, cdc_id: v })} />
            <Pick label={t('Who may see it')} value={header.access_level} options={['public', 'internal', 'restricted', 'confidential']} onChange={v => setHeader({ ...header, access_level: v })} />
          </Stack>
          {(Object.keys(TEXTS) as (keyof typeof TEXTS)[]).map(k => <TextField key={k} size="small" multiline minRows={2} label={TEXTS[k]} value={header[k]} error={!!act.fields[k]} helperText={act.fields[k]} onChange={e => setHeader({ ...header, [k]: e.target.value })} />)}
        </FormDialog>
      )}

      {capital && (
        <FormDialog title={capital.title} error={act.error} busy={act.busy} ready onClose={() => setCapital(null)} onSave={async () => {
          const { id: cid, title, ...b } = capital; void title;
          if (done(await act.run(`/plans/${id}/capitals/${cid}`, 'PUT', { ...b, assessed_on: b.assessed_on || null }))) setCapital(null);
        }}>
          <Stack direction="row" spacing={1} alignItems="center"><Typography variant="body2" id="capital-score">{t('Score')}</Typography><Rating aria-labelledby="capital-score" value={capital.score} max={5} onChange={(_, v) => setCapital({ ...capital, score: v })} /><Typography variant="caption" color="text.secondary">{t('1 is very weak, 5 is very strong')}</Typography></Stack>
          {(Object.keys(ASSESSMENT) as (keyof typeof ASSESSMENT)[]).map(k => <TextField key={k} size="small" multiline minRows={2} label={ASSESSMENT[k]} value={capital[k]} onChange={e => setCapital({ ...capital, [k]: e.target.value })} />)}
          <DateField label={t('Assessed on')} max={today()} value={capital.assessed_on} error={act.fields.assessed_on} onChange={v => setCapital({ ...capital, assessed_on: v })} />
        </FormDialog>
      )}

      {issue && (
        <FormDialog title={issue.id ? t('Edit') : issue.kind === 'problem' ? t('Add a problem') : issue.kind === 'risk' ? t('Add a risk') : t('Add an opportunity')} error={act.error} busy={act.busy} ready={!!issue.title.trim()} onClose={() => setIssue(null)} onSave={async () => {
          const body = { kind: issue.kind, title: issue.title, description: issue.description || null, capital_id: n(issue.capital_id), ceycode: issue.ceycode || null, priority: Number(issue.priority) || 1, evidence: issue.evidence || null, poverty_dimension: issue.poverty_dimension || null, affected_households: n(issue.affected_households), root_causes: issue.root_causes || null, affected_groups: issue.affected_groups || null, source_kind: issue.source_kind ?? null, source_id: issue.source_id ?? null };
          if (done(await act.run(issue.id ? `/plans/${id}/issues/${issue.id}` : `/plans/${id}/issues`, issue.id ? 'PUT' : 'POST', body))) setIssue(null);
        }}>
          <Stack direction="row" spacing={1.5}>
            <Pick label={t('Kind')} value={issue.kind} group="issue" options={['problem', 'risk', 'opportunity']} onChange={v => setIssue({ ...issue, kind: v })} />
            <TextField size="small" type="number" label={t('Priority')} inputProps={{ min: 1, max: 99 }} value={issue.priority} onChange={e => setIssue({ ...issue, priority: e.target.value })} sx={{ width: 140 }} />
          </Stack>
          <TextField size="small" label={t('Title')} value={issue.title} error={!!act.fields.title} helperText={act.fields.title} onChange={e => setIssue({ ...issue, title: e.target.value })} />
          <TextField size="small" multiline minRows={2} label={t('Description')} value={issue.description} onChange={e => setIssue({ ...issue, description: e.target.value })} />
          {issue.kind !== 'opportunity' && <TextField size="small" multiline minRows={2} label={t('Root causes')} value={issue.root_causes} error={!!act.fields.root_causes} helperText={act.fields.root_causes} onChange={e => setIssue({ ...issue, root_causes: e.target.value })} />}
          {issue.kind !== 'opportunity' && <TextField size="small" label={t('Groups affected')} value={issue.affected_groups} error={!!act.fields.affected_groups} helperText={act.fields.affected_groups} onChange={e => setIssue({ ...issue, affected_groups: e.target.value })} />}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Poverty it touches')} value={issue.poverty_dimension} options={POVERTY} empty={t('None of the three')} onChange={v => setIssue({ ...issue, poverty_dimension: v })} />
            <TextField fullWidth size="small" type="number" label={t('Households affected')} inputProps={{ min: 0 }} value={issue.affected_households} error={!!act.fields.affected_households} helperText={act.fields.affected_households} onChange={e => setIssue({ ...issue, affected_households: e.target.value })} />
          </Stack>
          <Pick label={t('Capital')} value={String(issue.capital_id)} options={capitalOptions} empty="—" onChange={v => setIssue({ ...issue, capital_id: v })} />
          <FactorSearch label={t('Administration factor')} onPick={code => setIssue({ ...issue, ceycode: code })} />
          {issue.ceycode && <Box><Chip label={issue.ceycode} onDelete={() => setIssue({ ...issue, ceycode: '' })} /></Box>}
          <TextField size="small" multiline label={t('Evidence')} value={issue.evidence} onChange={e => setIssue({ ...issue, evidence: e.target.value })} />
        </FormDialog>
      )}

      {objective && (
        <FormDialog wide title={objective.id ? t('Edit the objective') : t('Add an objective')} error={act.error} busy={act.busy} ready={!!String(objective.strategic_objective).trim() && !!objective.pillar_id} onClose={() => setObjective(null)} onSave={async () => {
          const body = { pillar_id: Number(objective.pillar_id), issue_id: n(objective.issue_id), baseline: objective.baseline || null, strategic_objective: objective.strategic_objective, expected_outcome: objective.expected_outcome || null, indicator_id: n(objective.indicator_id),
            target_value: n(objective.target_value), target_year: n(objective.target_year), baseline_value: n(objective.baseline_value), baseline_year: objective.baseline_value === '' ? null : n(objective.baseline_year), yearly_targets: yearly.filter(y => y.value !== '').map(y => ({ year: y.year, target_value: Number(y.value) })), responsible_organization_id: n(objective.responsible_organization_id), responsible_text: objective.responsible_text || null, approach: objective.approach || null, capital_ids: objective.capital_ids };
          if (done(await act.run(objective.id ? `/plans/${id}/objectives/${objective.id}` : `/plans/${id}/objectives`, objective.id ? 'PUT' : 'POST', body))) setObjective(null);
        }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Development Pillar')} required value={String(objective.pillar_id)} options={pillars.map(x => [String(x.id), frameworkName(x, 'pillar')] as [string, string])} onChange={v => setObjective({ ...objective, pillar_id: v })} />
            <Pick label={t('Problem or opportunity it answers')} value={String(objective.issue_id)} options={issues.map(i => [String(i.id), i.title] as [string, string])} empty="—" error={act.fields.issue_id} onChange={v => setObjective({ ...objective, issue_id: v })} />
          </Stack>
          <TextField size="small" multiline required label={t('Objective')} value={objective.strategic_objective} error={!!act.fields.strategic_objective} helperText={act.fields.strategic_objective} onChange={e => setObjective({ ...objective, strategic_objective: e.target.value })} />
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <TextField fullWidth size="small" multiline label={t('Baseline')} value={objective.baseline} onChange={e => setObjective({ ...objective, baseline: e.target.value })} />
            <TextField fullWidth size="small" multiline label={t('Expected outcome')} value={objective.expected_outcome} onChange={e => setObjective({ ...objective, expected_outcome: e.target.value })} />
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <IndicatorPick list={indicators} label={t('Measured by')} value={String(objective.indicator_id)} error={act.fields.indicator_id} onChange={v => setObjective({ ...objective, indicator_id: v })} />
            <TextField size="small" type="number" label={t('Final target')} value={objective.target_value} onChange={e => setObjective({ ...objective, target_value: e.target.value })} sx={{ minWidth: 130 }} />
            <TextField size="small" type="number" label={t('Target year')} value={objective.target_year} error={!!act.fields.target_year} helperText={act.fields.target_year} onChange={e => setObjective({ ...objective, target_year: e.target.value })} sx={{ minWidth: 130 }} />
          </Stack>
          {objective.indicator_id !== '' && (
            <Box>
              <Typography variant="body2" sx={{ mb: 1 }}>{t('Measured baseline and yearly targets')}</Typography>
              <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(120px, 1fr))', gap: 1.5 }}>
                <TextField size="small" type="number" label={t('Baseline')} value={objective.baseline_value} error={!!act.fields.baseline_value} onChange={e => setObjective({ ...objective, baseline_value: e.target.value })} />
                <TextField size="small" type="number" label={t('Baseline year')} value={objective.baseline_year} error={!!act.fields.baseline_year} helperText={act.fields.baseline_year} onChange={e => setObjective({ ...objective, baseline_year: e.target.value })} />
                {yearly.map(y => <TextField key={y.year} size="small" type="number" label={t('Target {0}', [y.year])} value={y.value} onChange={e => setObjective({ ...objective, yearly_targets: [...objective.yearly_targets.filter((x: any) => x.year !== y.year), { year: y.year, target_value: e.target.value }] })} />)}
              </Box>
              {act.fields.yearly_targets && <Typography variant="caption" color="error">{act.fields.yearly_targets}</Typography>}
            </Box>
          )}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Pick label={t('Responsible organisation')} value={orgs ? String(objective.responsible_organization_id) : ''} options={(orgs?.organizations ?? []).map(o => [String(o.id), o.name] as [string, string])} empty="—" onChange={v => setObjective({ ...objective, responsible_organization_id: v })} />
            <TextField fullWidth size="small" label={t('Who else is responsible')} value={objective.responsible_text} onChange={e => setObjective({ ...objective, responsible_text: e.target.value })} />
          </Stack>
          <Pick label={t('Approach')} value={objective.approach} options={['empowerment', 'protection']} empty="—" onChange={v => setObjective({ ...objective, approach: v })} />
          <Box>
            <Typography variant="body2" sx={{ mb: 0.5 }}>{t('Capitals it draws on')}</Typography>
            <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 0.75 }}>
              {capitals.map(c => { const on = objective.capital_ids.includes(c.id); return <Button key={c.id} size="small" variant={on ? 'contained' : 'outlined'} aria-pressed={on} onClick={() => setObjective({ ...objective, capital_ids: on ? objective.capital_ids.filter((x: number) => x !== c.id) : [...objective.capital_ids, c.id] })}>{frameworkName(c, 'capital')}</Button>; })}
            </Stack>
          </Box>
        </FormDialog>
      )}
      {earlier && <PlanEditor id={id} version={earlier} onClose={() => setEarlier(null)} />}
      {project && <ProjectDetail id={project} onClose={() => { setProject(null); q.reload(); }} />}
      {newProject && <ProjectEditor id={null} start={newProject} onClose={saved => { setNewProject(null); done(saved); }} />}
    </Dialog>
  );
};
export default PlanEditor;
