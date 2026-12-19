import React, { useState } from 'react';
import { Box, Button, Grid, LinearProgress, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';
import { Link as RouterLink } from 'react-router-dom';
import { SECTIONS, optionLabel, qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, StatusChip, day, fmt, human, num, pct, useName } from '../ui';
import { frameworkName, label, t } from '../i18n';

const answer = (value: string, options: any[] | null) => { const o = options?.find(x => x.value === value); return o ? optionLabel(o) : label(value); };

/** The facts behind a finding, in words a reader can check against the profile. */
const facts = (s: any): string => {
  const e = s.evidence;
  const parts = s.source_kind === 'observation' ? (e.here !== undefined ? [t('{0} here, {1} in the DS division', [pct(e.here), pct(e.ds)]), e.period] : [e.value && answer(e.value, e.options), e.period, human(e.status)])
    : s.source_kind === 'risk' ? [t('severity: {0}', [human(e.severity)]), t('likelihood: {0}', [human(e.likelihood)]), e.households && t('{0} households exposed', [num(e.households)]), human(e.action_status, 'action'), human(e.status)]
    : s.source_kind === 'asset' ? [e.condition && human(e.condition), e.operating_status && human(e.operating_status), human(e.status)]
    : s.source_kind === 'organization' ? [label(e.org_type, 'org'), e.members && t('{0} members', [num(e.members)]), human(e.status)]
    : s.source_kind === 'feedback' ? [human(e.participant_role), day(e.date)]
    : [t('{0} of {1} questions answered', [num(e.answered), num(e.questions)])];
  return parts.filter(Boolean).join(' · ');
};

/** What the Village Resource Profile already says about this division: a person decides which findings become part of the plan (A4.8). */
const PlanProfile: React.FC<{ planId: number; gnCode: string; issues: any[]; onAdd: ((issue: Record<string, unknown>) => void) | null }> = ({ planId, gnCode, issues, onAdd }) => {
  const name = useName();
  const q = useNdiQuery<any>(`/plans/${planId}/baseline`);
  const [figures, setFigures] = useState(false);
  if (q.error) return <ErrorNote error={q.error} />;
  if (!q.data) return <Loading />;
  const d = q.data;
  const titleOf = (s: any) => (s.source_kind === 'risk' ? human(s.name_en) : s.source_kind === 'capital_gap' ? t('{0}: too little is recorded to plan from', [frameworkName(d.capitals.find((c: any) => c.capital_id === s.capital_id), 'capital')]) : name(s));
  const inPlan = (s: any) => issues.some(i => i.source_kind === s.source_kind && Number(i.source_id) === s.source_id);
  const add = (s: any) => onAdd?.({ kind: s.kind, title: titleOf(s), description: '', capital_id: s.capital_id ?? '', ceycode: '', evidence: `${label(s.reason, 'reason')}: ${facts(s)}`, source_kind: s.source_kind, source_id: s.source_id });
  return (
    <Grid container spacing={3}>
      <Grid item xs={12} md={8}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>
          {d.period ? t('Taken from the Village Resource Profile of {0}. Nothing here is in the plan until you add it.', [d.period]) : t('This division has no Village Resource Profile yet.')}
        </Typography>
        {!d.suggestions.length ? <Empty>{t('The profile shows nothing that the plan should respond to.')}</Empty> : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Finding')}</TableCell><TableCell>{t('Why it is listed')}</TableCell><TableCell>{t('Kind')}</TableCell>{onAdd && <TableCell />}</TableRow></TableHead>
            <TableBody>{d.suggestions.map((s: any) => (
              <TableRow key={`${s.source_kind}-${s.source_id}`}>
                <TableCell>{titleOf(s)}<Typography variant="caption" color="text.secondary" component="div">{facts(s)}</Typography></TableCell>
                <TableCell>{label(s.reason, 'reason')}</TableCell>
                <TableCell>{human(s.kind)}</TableCell>
                {onAdd && <TableCell align="right">{inPlan(s) ? <Typography variant="caption" color="text.secondary">{t('In the plan')}</Typography> : <Button size="small" onClick={() => add(s)}>{t('Add to the plan')}</Button>}</TableCell>}
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </Grid>
      <Grid item xs={12} md={4}>
        <Typography variant="h6" component="h3">{t('What the profile covers')}</Typography>
        {d.profile && <Stack direction="row" spacing={1} alignItems="center" sx={{ my: 0.5 }}><StatusChip status={d.profile.status} /></Stack>}
        {d.capitals.map((c: any) => (
          <Box key={c.capital_id} sx={{ py: 0.75 }}>
            <Stack direction="row" justifyContent="space-between"><Typography variant="body2">{frameworkName(c, 'capital')}</Typography><Typography variant="body2" color="text.secondary">{c.questions ? t('{0} of {1}', [num(c.answered), num(c.questions)]) : t('no questions')}</Typography></Stack>
            {c.questions > 0 && <LinearProgress variant="determinate" value={Math.min(100, (100 * c.answered) / c.questions)} sx={{ height: 4 }} aria-label={frameworkName(c, 'capital')} />}
          </Box>
        ))}
        <Stack direction="row" spacing={1} sx={{ mt: 1, flexWrap: 'wrap' }}>
          <Button size="small" component={RouterLink} to={`/ndi/profile${qs({ level: 'gn', code: gnCode })}`}>{t('Open the profile')}</Button>
          {d.figures.length > 0 && <Button size="small" aria-expanded={figures} onClick={() => setFigures(!figures)}>{figures ? t('Hide the answers') : t('Show the {0} answers', [num(d.figures.length)])}</Button>}
        </Stack>
      </Grid>
      {figures && (
        <Grid item xs={12}>
          <TableContainer sx={{ maxHeight: 420 }}><Table size="small" stickyHeader>
            <TableHead><TableRow><TableCell>{t('Section')}</TableCell><TableCell>{t('Question')}</TableCell><TableCell align="right">{t('Answer')}</TableCell><TableCell>{t('Status')}</TableCell></TableRow></TableHead>
            <TableBody>{d.figures.map((f: any) => (
              <TableRow key={f.id}>
                <TableCell>{SECTIONS[f.section] ?? '—'}</TableCell><TableCell>{name(f)}</TableCell>
                <TableCell align="right">{f.value_text !== null ? answer(f.value_text, f.options) : fmt(f.value_numeric === null ? null : Number(f.value_numeric), f.unit, f.value_type)}</TableCell><TableCell><StatusChip status={f.status} /></TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        </Grid>
      )}
    </Grid>
  );
};
export default PlanProfile;
