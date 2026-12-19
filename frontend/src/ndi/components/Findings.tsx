import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Collapse, Stack, Table, TableBody, TableCell, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { GeoLevel, LEVEL_LABEL, Paged, qs, useAction, useNdiQuery } from '../api';
import { useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { Empty, ErrorNote, Loading, Pager, Section, StatusChip, fmt, human, num, pct, when } from '../ui';
import { nameOf, t } from '../i18n';
import TrendChart from './TrendChart';
import { Pick } from './RegisterDialogs';

interface Finding {
  id: number; kind: 'trend' | 'risk'; geo_level: GeoLevel; geo_code: string; period: string; assessment: string; confidence: string; status: string; hazard_type: string | null; indicator_id: number | null;
  indicator_name_en: string | null; indicator_name_si: string | null; indicator_name_ta: string | null; unit: string | null; area_en: string | null; area_si: string | null; area_ta: string | null;
  review_note: string | null; reviewed_by_name: string | null; reviewed_at: string | null; can_review: boolean; evidence: any;
}

const Row: React.FC<{ f: Finding; onDone: () => void }> = ({ f, onDone }) => {
  const act = useAction();
  const [open, setOpen] = useState(false);
  const [note, setNote] = useState('');
  const e = f.evidence;
  const area = `${nameOf({ name_en: f.area_en, name_si: f.area_si, name_ta: f.area_ta }) || f.geo_code} (${LEVEL_LABEL[f.geo_level]})`;
  const subject = f.kind === 'trend' ? nameOf({ name_en: f.indicator_name_en, name_si: f.indicator_name_si, name_ta: f.indicator_name_ta }) : human(f.hazard_type);
  const decide = async (status: string) => { if (await act.run(`/insights/${f.id}/review`, 'POST', { status, note })) { setNote(''); onDone(); } };
  return (
    <Box sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }}>
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography sx={{ fontWeight: 600 }}>{subject}</Typography>
          <Typography variant="body2" color="text.secondary">
            {area} · {f.kind === 'trend' ? t('{0} over {1} periods to {2}', [`${e.change_pct > 0 ? '+' : ''}${pct(e.change_pct)}`, e.periods, f.period]) : t('high risk in {0} of {1} assessed GN divisions, {2}', [e.divisions, e.assessed, f.period])}
          </Typography>
        </Box>
        <StatusChip status={f.assessment} />
        <Typography variant="body2" sx={{ fontVariantNumeric: 'tabular-nums' }}>{t('Confidence {0}', [pct(Number(f.confidence) * 100)])}</Typography>
        <Button size="small" aria-expanded={open} onClick={() => setOpen(!open)}>{open ? t('Hide the figures') : t('Show the figures')}</Button>
      </Stack>
      <Collapse in={open} unmountOnExit>
        <Box sx={{ mt: 1.5 }}>
          {f.kind === 'trend' ? (
            <>
              <TrendChart title={subject} periods={e.series.map((s: any) => s.period)} series={[{ id: 'v', name: subject, values: e.series.map((s: any) => s.value) }]} unit={f.unit} height={200} />
              <Table size="small" sx={{ maxWidth: 520 }}>
                <TableHead><TableRow><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Value')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell></TableRow></TableHead>
                <TableBody>{e.series.map((s: any) => <TableRow key={s.period}><TableCell>{s.period}</TableCell><TableCell align="right">{fmt(s.value, f.unit)}</TableCell><TableCell align="right">{pct(s.coverage_pct)}</TableCell></TableRow>)}</TableBody>
              </Table>
              <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>{t('Change a year: {0}. Verified share of the newest figure: {1}.', [fmt(e.per_year, f.unit), pct(e.verified_share)])}{e.left_out > 0 ? ` ${t('{0} periods were left out because far fewer or far more divisions reported.', [e.left_out])}` : ''}</Typography>
            </>
          ) : (
            <Typography variant="body2">{t('Average score {0} of 16 (severity × likelihood). Households exposed: {1}. Divisions without action: {2}. Verified records: {3}.', [num(e.score), num(e.households), num(e.without_action), pct(e.verified_share)])} {e.gn_codes?.join(', ')}</Typography>
          )}
        </Box>
      </Collapse>
      {f.status !== 'open' && <Typography variant="body2" sx={{ mt: 0.5 }}>{human(f.status)}: {f.review_note} <Typography component="span" variant="caption" color="text.secondary">{f.reviewed_by_name}, {when(f.reviewed_at)}</Typography></Typography>}
      {f.can_review && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
          <TextField size="small" fullWidth label={t('Why you confirm or dismiss it')} value={note} onChange={x => setNote(x.target.value)} />
          <Button variant="contained" disabled={act.busy || note.trim().length < 3} onClick={() => decide('confirmed')}>{t('Confirm')}</Button>
          <Button disabled={act.busy || note.trim().length < 3} onClick={() => decide('dismissed')}>{t('Dismiss')}</Button>
        </Stack>
      )}
      {act.error && <Alert severity="error" sx={{ mt: 1 }}>{act.error}</Alert>}
    </Box>
  );
};

/** Trends and risk concentrations found in the data; a person decides whether each one is real (Proposal §16). */
const Findings: React.FC<{ compact?: boolean; checkedAt?: string | null; onScanned?: () => void }> = ({ compact, checkedAt, onScanned }) => {
  const me = useMe();
  const scope = useScope();
  const member = !!me && (me.steward || me.grants.length > 0);
  const [status, setStatus] = useState(member ? 'open' : 'confirmed');
  const [kind, setKind] = useState('');
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<Finding>>(`/insights${qs({ ...scope.params, status, kind, page })}`);
  const act = useAction();
  const [found, setFound] = useState<{ trends: number; risks: number } | null>(null);
  const scan = async () => { const r = await act.run('/insights/scan', 'POST'); if (r) { setFound(r); list.reload(); onScanned?.(); } };
  const rows = list.data?.data ?? [];
  if (compact && !rows.length) return null;
  const body = (
    <>
      <ErrorNote error={list.error || act.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !rows.length && <Empty>{status === 'open' ? t('Nothing to review. A trend needs at least three periods with similar coverage; a risk needs two divisions with the same high hazard.') : t('No findings with this status here.')}</Empty>}
      {(compact ? rows.slice(0, 5) : rows).map(f => <Row key={f.id} f={f} onDone={list.reload} />)}
    </>
  );
  if (compact) return <Section title={t('Trends and risks')} action={<Button component={RouterLink} to="/ndi/findings" size="small">{t('All findings')}</Button>}>{body}</Section>;
  return (
    <Section title={member ? t('Findings to check') : t('Confirmed findings')} action={me?.steward && <Button variant="outlined" size="small" disabled={act.busy} onClick={scan}>{act.busy ? t('Checking…') : t('Check again now')}</Button>}>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 2, maxWidth: '75ch' }}>{t('Every night the system looks for trends and for hazards that neighbouring divisions share. A person then decides whether each one is real.')}{checkedAt && ` ${t('Last checked: {0}.', [checkedAt])}`}</Typography>
      {found && <Alert severity="info" sx={{ mb: 2 }}>{t('Checked the whole country: {0} trends and {1} shared risks found.', [num(found.trends), num(found.risks)])}</Alert>}
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 1.5, maxWidth: 480 }}>
        {member && <Pick label={t('Status')} value={status} options={['open', 'confirmed', 'dismissed']} onChange={v => { setStatus(v); setPage(1); }} />}
        <Pick label={t('Kind')} value={kind} options={{ trend: human('trend'), risk: human('risk', 'record') }} empty={t('All')} onChange={v => { setKind(v); setPage(1); }} />
      </Stack>
      {body}
      <Pager page={list.data} onPage={setPage} />
    </Section>
  );
};
export default Findings;
