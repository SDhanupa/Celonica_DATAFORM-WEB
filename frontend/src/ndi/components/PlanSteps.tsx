import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Accordion, AccordionDetails, AccordionSummary, Box, Button, LinearProgress, Link, Stack, Typography } from '@mui/material';
import { ExpandMore } from '@mui/icons-material';
import { useNdiQuery } from '../api';
import { ErrorNote, GeoOption, Loading, StatusChip, day, num, useName } from '../ui';
import { label, t, texts } from '../i18n';
import { TaskDetail, TaskForm, WorkItem } from './WorkTasks';

interface Step extends WorkItem { state: 'recorded' | 'partly' | 'none' | null; done: number | null; of: number | null; children: Step[]; tasks: any[] }

/** What is counted for each step, so that nobody has to guess why it says "not recorded". */
const COUNTED = texts({
  'ACN-001': 'A council meeting that other residents attended', 'ACT-002': 'A problem in this plan', 'ACN-002': 'A submitted village profile',
  'ACT-003': 'Membership rules met: number of members, office holders, community members', 'ACN-003': 'Members registered', 'ACT-004': 'A meeting with a quorum, and a recorded decision', 'ACN-004': 'Meetings with an agenda',
  'ACN-005': 'How residents took part, written in the plan', 'ACN-006': 'A resource placed on the map', 'ACN-007': 'Profile sections with answers: people, society, economy', 'ACN-008': 'Answers about land and natural resources',
  'ACN-009': 'Capitals assessed', 'ACT-008': 'Kinds listed: problems, risks, opportunities', 'ACN-010': 'Problems and risks with root causes and groups affected', 'ACT-009': 'The vision, and at least one objective',
  'ACT-010': 'Pillars with an objective', 'ACN-011': 'Projects linked to a Pillar and a Capital', 'ACN-012': 'Projects with outputs, outcomes and capital formation', 'ACT-012': 'Projects with dated activities', 'ACN-013': 'Years with a budget',
  'ACT-013': 'How resources are found, written in the plan', 'ACN-014': 'Projects with a source of funding', 'ACT-014': 'Implementation arrangements, written in the plan', 'ACN-015': 'Projects with a lead organisation, partners and reporting frequency',
  'ACT-015': 'Objectives with an indicator and a measured baseline', 'ACN-016': 'Objectives with yearly and final targets', 'ACT-016': 'Annual reports for the years that have ended', 'ACN-017': 'Annual reports with missed targets and lessons',
  'ACT-017': 'Hazards in the profile, risks in the plan, and how results will last', 'ACT-018': 'Projects with a priority',
});
/** The part of the plan where a step is recorded; the others are recorded elsewhere. */
const TAB: Record<string, string> = {
  'ACT-002': 'issues', 'ACN-005': 'plan', 'ACN-009': 'capitals', 'ACT-008': 'issues', 'ACN-010': 'issues', 'ACT-009': 'objectives', 'ACT-010': 'objectives', 'ACN-011': 'investment', 'ACN-012': 'investment', 'ACT-012': 'investment', 'ACN-013': 'investment',
  'ACT-013': 'plan', 'ACN-014': 'investment', 'ACT-014': 'plan', 'ACN-015': 'investment', 'ACT-015': 'objectives', 'ACN-016': 'objectives', 'ACT-016': 'reports', 'ACN-017': 'reports', 'ACT-017': 'issues', 'ACT-018': 'investment',
};
const COUNCIL = ['ACN-001', 'ACT-003', 'ACN-003', 'ACT-004', 'ACN-004'];
const INK = { recorded: 'success.dark', partly: 'warning.dark', none: 'text.secondary' };

/** Where the plan stands in the official work steps. The states are counted from the records; nobody types them. */
const PlanSteps: React.FC<{ plan: any; place: GeoOption; canReport: boolean; onOpen: (tab: string) => void }> = ({ plan, place, canReport, onOpen }) => {
  const name = useName();
  const q = useNdiQuery<{ processes: Step[]; can_assign: boolean }>(`/plans/${plan.id}/steps`);
  const [opened, setOpened] = useState<string | null>(null);
  const [task, setTask] = useState<number | null>(null);
  const [giving, setGiving] = useState<Step | null>(null);
  if (q.error) return <ErrorNote error={q.error} />;
  if (!q.data) return <Loading />;
  const { processes, can_assign } = q.data;
  // Open at the first process that still has something to do, until the reader chooses.
  const shown = opened ?? processes.find(p => p.state !== 'recorded')?.work_id ?? '';

  const where = (s: Step) => {
    if (TAB[s.work_id]) return TAB[s.work_id] === 'reports' && !canReport ? null : <Button size="small" onClick={() => onOpen(TAB[s.work_id])}>{t('Open')}</Button>;
    if (COUNCIL.includes(s.work_id)) return <Button size="small" component={RouterLink} to={plan.cdc_id ? `/ndi/plans?tab=cdcs&open=${plan.cdc_id}` : '/ndi/plans?tab=cdcs'}>{t('Open')}</Button>;
    return s.of === null ? null : <Button size="small" component={RouterLink} to={`/ndi/profile?level=gn&code=${encodeURIComponent(plan.gn_code)}`}>{t('Open')}</Button>;
  };
  const line = (s: Step, depth: number): React.ReactNode => {
    // A task the workbook suggests stays a suggestion until somebody is given it.
    if (s.work_type === 'task' && !s.tasks.length && !can_assign) return null;
    return (
      <React.Fragment key={s.work_id}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={{ sm: 1.5 }} alignItems={{ sm: 'center' }} sx={{ py: 1, pl: { xs: depth * 1.5, sm: depth * 3 }, borderTop: 1, borderColor: 'divider' }}>
          <Box sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="body2" sx={{ fontWeight: depth ? 400 : 600 }}>{s.work_type === 'task' ? t('Suggested task: {0}', [name(s)]) : name(s)}</Typography>
            {s.of !== null && <Typography variant="caption" color="text.secondary" component="div">{COUNTED[s.work_id as keyof typeof COUNTED]}{s.of > 1 ? `: ${t('{0} of {1}', [num(s.done), num(s.of)])}` : ''}</Typography>}
            {s.tasks.map(k => (
              <Stack key={k.id} direction="row" sx={{ flexWrap: 'wrap', columnGap: 1, rowGap: 0.5, alignItems: 'center', mt: 0.75 }}>
                <Link component="button" variant="body2" sx={{ textAlign: 'left' }} onClick={() => setTask(k.id)}>{k.title}</Link><StatusChip status={k.status} group="task" />
                <Typography variant="caption" color={k.overdue ? 'error' : 'text.secondary'}>{[k.responsible_name ?? k.organization, k.overdue ? t('overdue since {0}', [day(k.due_date)]) : t('due {0}', [day(k.due_date)])].join(' · ')}</Typography>
              </Stack>
            ))}
          </Box>
          <Stack direction="row" spacing={0.5} alignItems="center" sx={{ flexShrink: 0 }}>
            {s.state && <Typography variant="body2" sx={{ fontWeight: 600, color: INK[s.state], minWidth: { sm: 130 }, textAlign: { sm: 'right' }, mr: 0.5 }}>{label(s.state, 'step')}</Typography>}
            {where(s)}
            {can_assign && <Button size="small" onClick={() => setGiving(s)}>{t('Give out a task')}</Button>}
          </Stack>
        </Stack>
        {s.children.map(c => line(c, depth + 1))}
      </React.Fragment>
    );
  };
  return (
    <>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 2, maxWidth: '75ch' }}>{t('The work of a council and its plan, step by step. What is recorded is counted from the records themselves. Give a step to somebody as a task, with a date.')}</Typography>
      {processes.map(p => {
        const done = p.children.filter(c => c.state === 'recorded').length;
        return (
          <Accordion key={p.work_id} square disableGutters elevation={0} expanded={shown === p.work_id} onChange={(_, on) => setOpened(on ? p.work_id : '')} sx={{ border: 1, borderColor: 'divider', '&:not(:last-of-type)': { borderBottom: 0 }, '&::before': { display: 'none' } }}>
            <AccordionSummary expandIcon={<ExpandMore />}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={{ xs: 0.5, sm: 2 }} alignItems={{ sm: 'center' }} sx={{ width: '100%', pr: 2 }}>
                <Typography variant="h6" component="h3" sx={{ flex: 1 }}>{name(p)}</Typography>
                <Typography variant="body2" color="text.secondary">{t('{0} of {1} activities recorded', [num(done), num(p.children.length)])}</Typography>
                <LinearProgress variant="determinate" value={p.children.length ? 100 * done / p.children.length : 0} aria-label={name(p)} sx={{ width: { xs: '100%', sm: 120 }, height: 6, bgcolor: 'divider' }} />
              </Stack>
            </AccordionSummary>
            <AccordionDetails sx={{ pt: 0 }}>{p.children.map(c => line(c, 0))}</AccordionDetails>
          </Accordion>
        );
      })}
      {task && <TaskDetail id={task} onClose={changed => { setTask(null); if (changed) q.reload(); }} />}
      {giving && <TaskForm start={{ gn: place, work_id: giving.work_id, plan_id: plan.id, title: name(giving) }} onClose={saved => { setGiving(null); if (saved) q.reload(); }} />}
    </>
  );
};
export default PlanSteps;
