import React, { useState } from 'react';
import { Alert, Box, Button, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';
import { download, qs, useNdiApi, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { ErrorNote, Loading, num, when } from '../ui';
import { lang, t } from '../i18n';

interface Section { key: string; title: string; note: string | null; columns: { key: string; label: string; align: 'left' | 'right' }[]; rows: (string | number | null)[][] }
interface Report { kind: string; title: string; subject: string; period: string; area: { level_label: string; name: string } | null; generated_at: string; sections: Section[] }

/** Any report of UI/UX §11: read on screen, printed or saved as PDF by the browser, or downloaded as Excel. All three show the same rows. */
const ReportView: React.FC<{ kind: string; params: Record<string, string | number | null | undefined> }> = ({ kind, params }) => {
  const api = useNdiApi();
  const me = useMe();
  const path = `/reports/build/${kind}${qs({ ...params, lang: lang() })}`;
  const r = useNdiQuery<Report>(path);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const excel = async () => {
    setBusy(true); setError('');
    try { await download(await api<Response>(`${path}&format=xlsx`), `ndi_${kind}.xlsx`); } catch (e) { setError((e as Error).message); } finally { setBusy(false); }
  };
  if (r.loading && !r.data) return <Loading />;
  if (!r.data) return <ErrorNote error={r.error} />;
  const d = r.data;
  const cell = (v: string | number | null, key: string) => (v === null || v === '' ? '—' : typeof v === 'number' && key !== 'year' ? num(v) : v);

  return (
    <Box component="article" sx={{ bgcolor: 'background.paper', border: 1, borderColor: 'divider', p: { xs: 2, md: 4 }, '@media print': { border: 0, p: 0 } }}>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'flex-start' }} sx={{ mb: 3, pb: 2, borderBottom: 2, borderColor: 'text.primary' }}>
        <Box sx={{ flex: 1 }}>
          <Typography variant="body2" color="text.secondary">{d.title}</Typography>
          <Typography variant="h4" component="h2">{d.subject}</Typography>
          <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>{[d.area && `${d.area.level_label}: ${d.area.name}`, t('Period {0}', [d.period]), t('made {0}', [when(d.generated_at)])].filter(Boolean).join(' · ')}</Typography>
        </Box>
        <Stack direction="row" spacing={1} className="ndi-noprint">
          <Button variant="outlined" onClick={() => window.print()}>{t('Print or save as PDF')}</Button>
          {can(me, 'export') && <Button variant="outlined" disabled={busy} onClick={excel}>{t('Excel')}</Button>}
        </Stack>
      </Stack>
      {error && <Alert severity="error" sx={{ mb: 2 }}>{error}</Alert>}
      {d.sections.map(s => (
        <Box component="section" key={s.key} sx={{ mb: 3.5 }}>
          <Typography variant="h5" component="h3" sx={{ mb: 0.75, breakAfter: 'avoid' }}>{s.title}{s.note ? `: ${s.note}` : ''}</Typography>
          {!s.rows.length ? <Typography variant="body2" color="text.secondary">{t('Nothing recorded.')}</Typography> : (
            <TableContainer sx={{ '@media print': { overflow: 'visible' } }}>
              <Table size="small" sx={{ '& tr': { breakInside: 'avoid' }, '& td': { verticalAlign: 'top' }, '@media print': { '& th, & td': { p: '3px 6px', fontSize: 10.5 } } }}>
                <TableHead><TableRow>{s.columns.map(c => <TableCell key={c.key} align={c.align}>{c.label}</TableCell>)}</TableRow></TableHead>
                <TableBody>
                  {s.rows.map((row, i) => <TableRow key={i}>{row.map((v, j) => <TableCell key={j} align={s.columns[j]?.align} sx={s.columns[j]?.align === 'right' ? { fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' } : { overflowWrap: 'break-word', minWidth: 96, '@media print': { overflowWrap: 'anywhere', minWidth: 0 } }}>{cell(v, s.columns[j]?.key)}</TableCell>)}</TableRow>)}
                </TableBody>
              </Table>
            </TableContainer>
          )}
        </Box>
      ))}
      <Typography variant="caption" color="text.secondary">{t('Calculated from GN-level records. A dash means there is no figure; it never means zero.')}</Typography>
    </Box>
  );
};
export default ReportView;
