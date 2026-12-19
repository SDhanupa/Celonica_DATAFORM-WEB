import React, { useState } from 'react';
import { Grid, Link, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, ToggleButton, ToggleButtonGroup, Typography } from '@mui/material';
import { qs, useNdiQuery } from '../api';
import { Empty, ErrorNote, Kpi, Loading, Section, StatusChip, day, human, money, num, pct, useName } from '../ui';
import { frameworkName, t, texts } from '../i18n';

const right = { fontVariantNumeric: 'tabular-nums' as const };
const VIEWS = texts({ pillar: 'Pillar', capital: 'Capital', goal: 'SDG goal', organization: 'Lead organisation', status: 'Status' });
interface Row { key: string; title: string; projects: number; budget: string; secured: string; spent: string }

/** Money and delivery of the projects of one area, and the ones that need attention (Proposal §13). An area counts only its own share of a project that spans several. */
const Portfolio: React.FC<{ params: Record<string, string | number | null | undefined>; onOpen: (id: number) => void }> = ({ params, onOpen }) => {
  const name = useName();
  const { data: d, loading, error } = useNdiQuery<any>(`/projects/portfolio${qs(params)}`);
  const [view, setView] = useState<keyof typeof VIEWS>('pillar');
  if (loading && !d) return <Loading />;
  if (!d) return <ErrorNote error={error} />;
  const total = d.total;
  const rows: Row[] = view === 'pillar' || view === 'capital' ? d[`by_${view}`].map((r: any) => ({ ...r, key: String(r.id), title: frameworkName(r, view) }))
    : view === 'goal' ? d.by_goal.map((r: any) => ({ ...r, key: String(r.id), title: `${r.id}. ${name(r)}` }))
      : view === 'organization' ? d.by_organization.map((r: any) => ({ ...r, key: r.name ?? '', title: r.name ?? t('No lead organisation') }))
        : d.by_status.map((r: any) => ({ ...r, key: r.status, title: human(r.status) }));
  const why = (p: any) => [p.past_end && t('past its end date'), Number(p.overdue) > 0 && t('{0} activities overdue', [num(p.overdue)]), p.overspent && t('spent more than its budget'), p.no_recent_report && t('no accepted report for 4 months')].filter(Boolean).join(', ');
  if (!Number(total.projects)) return <Empty>{t('No projects match this area and these filters.')}</Empty>;
  return (
    <>
      <Grid container spacing={1.5} sx={{ mb: 2.5 }}>
        <Grid item xs={12} sm={6} md={3}><Kpi label={t('Projects')} value={num(total.projects)} note={t('{0} activities overdue', [num(total.overdue_activities)])} /></Grid>
        <Grid item xs={12} sm={6} md={3}><Kpi label={t('Budget')} value={money(total.budget)} /></Grid>
        <Grid item xs={12} sm={6} md={3}><Kpi label={t('Funding secured')} value={money(total.secured)} note={t('gap {0}', [money(Math.max(0, Number(total.budget) - Number(total.secured)))])} /></Grid>
        <Grid item xs={12} sm={6} md={3}><Kpi label={t('Spent')} value={money(total.spent)} note={Number(total.budget) ? t('{0} of the budget', [pct((100 * Number(total.spent)) / Number(total.budget))]) : undefined} /></Grid>
      </Grid>
      <Section title={t('Where the money goes')} action={
        <ToggleButtonGroup size="small" exclusive value={view} onChange={(_, v) => v && setView(v)} aria-label={t('Group by')} sx={{ flexWrap: 'wrap' }}>
          {(Object.keys(VIEWS) as (keyof typeof VIEWS)[]).map(v => <ToggleButton key={v} value={v}>{VIEWS[v]}</ToggleButton>)}
        </ToggleButtonGroup>}>
        {!rows.length ? <Typography variant="body2" color="text.secondary">{t('No project is linked to one yet.')}</Typography> : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{VIEWS[view]}</TableCell><TableCell align="right">{t('Projects')}</TableCell><TableCell align="right">{t('Budget')}</TableCell><TableCell align="right">{t('Funding secured')}</TableCell><TableCell align="right">{t('Spent')}</TableCell></TableRow></TableHead>
            <TableBody>{rows.map(r => <TableRow key={r.key}><TableCell>{r.title}</TableCell><TableCell align="right" sx={right}>{num(r.projects)}</TableCell><TableCell align="right" sx={right}>{money(r.budget)}</TableCell><TableCell align="right" sx={right}>{money(r.secured)}</TableCell><TableCell align="right" sx={right}>{money(r.spent)}</TableCell></TableRow>)}</TableBody>
          </Table></TableContainer>
        )}
        {['pillar', 'capital', 'goal'].includes(view) && rows.length > 0 && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>{t('A project linked to two of these is counted under both, so the rows do not add up to the total.')}</Typography>}
      </Section>
      <Section title={t('Projects that need attention')}>
        {!d.attention.length ? <Typography variant="body2" color="text.secondary">{t('None: no project is late, overspent or without a recent report.')}</Typography> : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Project')}</TableCell><TableCell>{t('Why')}</TableCell><TableCell>{t('End')}</TableCell><TableCell>{t('Last accepted report')}</TableCell><TableCell align="right">{t('Physical progress')}</TableCell></TableRow></TableHead>
            <TableBody>{d.attention.map((p: any) => (
              <TableRow key={p.id} hover>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ textAlign: 'left' }} onClick={() => onOpen(p.id)}>{p.title}</Link><Typography variant="caption" color="text.secondary" component="div">{p.code} <StatusChip status={p.status} /></Typography></TableCell>
                <TableCell>{why(p)}</TableCell><TableCell>{day(p.end_date)}</TableCell><TableCell>{day(p.last_report)}</TableCell><TableCell align="right" sx={right}>{pct(p.reported_pct)}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </Section>
    </>
  );
};
export default Portfolio;
