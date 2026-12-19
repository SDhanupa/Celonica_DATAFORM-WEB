import React, { useState } from 'react';
import { Alert, Box, Button, Grid, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../../api';
import { Empty, ErrorNote, Kpi, Loading, Pager, Section, StatusChip, day, human, num, pct, when } from '../../ui';
import { label, t } from '../../i18n';
import { Pick } from '../Pick';
import { AuditTimeline } from '../Timeline';

interface Job { job: string; last_ok: string | null; ok: number; failed: number; last_status: string | null; overdue: boolean }
interface Health {
  days: number; requests: number; avg_ms: number | null; p95_ms: number | null; p95_over_5s: boolean; error_pct: number | null; availability_pct: number | null; probes: number; jobs: Job[];
  by_day: { day: string; requests: number; errors: number; avg_ms: number | null }[]; recent: { id: number; job: string; started_at: string; finished_at: string | null; status: string; detail: unknown }[];
}
const ms = (v: number | null) => (v === null ? '—' : t('{0} ms', [num(v, 0)]));
const detail = (d: unknown) => (d && typeof d === 'object' ? Object.entries(d).filter(([, v]) => typeof v !== 'object').map(([k, v]) => `${label(k)}: ${typeof v === 'number' ? num(v) : String(v)}`).join(' · ') : d ? String(d) : '');

/** Response times, availability and the nightly jobs (Proposal §17, §20). */
export const SystemHealth: React.FC = () => {
  const q = useNdiQuery<Health>('/admin/system');
  const act = useAction();
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const h = q.data;
  const late = h.jobs.filter(j => j.overdue);
  return (
    <Box>
      {late.length > 0 && <Alert severity="warning" sx={{ mb: 2 }}>{t('Overdue: {0}. Check that the scheduler service is running.', [late.map(j => label(j.job, 'job')).join(', ')])}</Alert>}
      <Grid container spacing={2} sx={{ mb: 2.5 }}>
        <Grid item xs={6} md={3}><Kpi label={t('Availability')} value={pct(h.availability_pct)} note={h.probes ? t('{0} checks in {1} days', [num(h.probes), num(h.days)]) : t('No checks recorded yet')} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Average response')} value={ms(h.avg_ms)} note={t('{0} requests', [num(h.requests)])} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('95 of 100 answered within')} value={h.p95_over_5s ? t('more than 5 s') : ms(h.p95_ms)} note={t('last {0} days', [num(h.days)])} /></Grid>
        <Grid item xs={6} md={3}><Kpi label={t('Server errors')} value={pct(h.error_pct)} note={t('share of requests')} /></Grid>
      </Grid>
      <Section title={t('Regular jobs')} action={<Button size="small" disabled={act.busy} onClick={async () => { if (await act.run('/admin/admin-refs/sync', 'POST', {})) q.reload(); }}>{t('Check the Administration master now')}</Button>}>
        {act.error && <Alert severity="error" sx={{ mb: 1 }}>{act.error}</Alert>}
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Job')}</TableCell><TableCell>{t('Last success')}</TableCell><TableCell align="right">{t('Succeeded')}</TableCell><TableCell align="right">{t('Failed')}</TableCell><TableCell>{t('State')}</TableCell></TableRow></TableHead>
          <TableBody>{h.jobs.map(j => (
            <TableRow key={j.job}><TableCell>{label(j.job, 'job')}</TableCell><TableCell>{j.last_ok ? when(j.last_ok) : t('never')}</TableCell><TableCell align="right">{num(j.ok)}</TableCell><TableCell align="right">{num(j.failed)}</TableCell>
              <TableCell>{j.last_status === 'failed' ? t('last run failed') : j.overdue ? t('overdue') : t('in order')}</TableCell></TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      </Section>
      <Section title={t('Requests by day')}>
        {h.by_day.length ? <TableContainer sx={{ maxHeight: 320 }}><Table size="small" stickyHeader>
          <TableHead><TableRow><TableCell>{t('Day')}</TableCell><TableCell align="right">{t('Requests')}</TableCell><TableCell align="right">{t('Server errors')}</TableCell><TableCell align="right">{t('Average response')}</TableCell></TableRow></TableHead>
          <TableBody>{[...h.by_day].reverse().map(d => <TableRow key={d.day}><TableCell>{day(d.day)}</TableCell><TableCell align="right">{num(d.requests)}</TableCell><TableCell align="right">{num(d.errors)}</TableCell><TableCell align="right">{ms(d.avg_ms)}</TableCell></TableRow>)}</TableBody>
        </Table></TableContainer> : <Empty>{t('Nothing recorded yet.')}</Empty>}
      </Section>
      <Section title={t('Latest runs')}>
        {!h.recent.length && <Empty>{t('No job has run yet.')}</Empty>}
        {h.recent.map(r => (
          <Box key={r.id} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
            <Stack direction="row" spacing={1} alignItems="center"><Typography variant="body2" sx={{ fontWeight: 600 }}>{label(r.job, 'job')}</Typography><StatusChip status={r.status} /><Typography variant="caption" color="text.secondary">{when(r.started_at)}</Typography></Stack>
            <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{detail(r.detail)}</Typography>
          </Box>
        ))}
      </Section>
    </Box>
  );
};

const TABLES = ['observations', 'item_facts', 'village_profiles', 'evidence', 'resource_assets', 'risk_profiles', 'community_organizations', 'community_feedback', 'cdcs', 'cdc_members', 'cdc_roles', 'social_audits', 'development_plans', 'projects', 'project_reports',
  'factor_mappings', 'factor_aliases', 'classification_proposals', 'indicators', 'capitals', 'pillars', 'sdg_indicators', 'sdg_monitoring', 'sdg_observations', 'data_sources', 'import_batches', 'quality_flags', 'insights', 'data_requests', 'coordination_bodies',
  'governance_documents', 'governance_provisions', 'organizations', 'org_members', 'org_scopes', 'roles', 'settings', 'exports', 'admin_item_refs'];

/** Who changed, opened or exported what (Architecture §7, §11). Nothing in it can be edited or removed. */
export const AuditLog: React.FC = () => {
  const [filter, setFilter] = useState({ table: '', record: '' });
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<any>>(`/admin/audit${qs({ ...filter, page })}`);
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 280 }}><Pick label={t('Kind of record')} value={filter.table} options={TABLES.map(x => [x, human(x, 'table')] as [string, string]).sort((a, b) => a[1].localeCompare(b[1]))} empty={t('All')} onChange={v => set({ table: v })} /></Box>
        <TextField size="small" label={t('Record number')} value={filter.record} onChange={e => set({ record: e.target.value.trim() })} />
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && <AuditTimeline rows={list.data.data} />}
      <Pager page={list.data} onPage={setPage} />
    </Box>
  );
};
