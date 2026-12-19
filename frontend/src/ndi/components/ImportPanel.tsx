import React, { useRef, useState } from 'react';
import { Alert, Box, Button, Grid, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { NdiError, Paged, SECTIONS, download, qs, useNdiApi, useNdiQuery } from '../api';
import { ErrorNote, GeoPicker, Pager, Section, num, when } from '../ui';
import { label, nameOf, t } from '../i18n';
import { useScope } from '../Scope';
import { Pick } from './Pick';

interface Result { batch_id: number | null; saved: boolean; rows: number; blank: number; ready: number; revised: number; unchanged: number; error_count: number; errors: { row: number; column: string; message: string }[]; indicators: number; divisions: number }
const METHODS = ['survey', 'field_visit', 'administrative_record', 'census', 'community_meeting', 'import'];

/** Answers from a spreadsheet in three steps: get the template, check the filled file, import it. A file is taken whole or not at all. */
const ImportPanel: React.FC<{ onImported: () => void }> = ({ onImported }) => {
  const api = useNdiApi();
  const scope = useScope();
  const input = useRef<HTMLInputElement>(null);
  const sources = useNdiQuery<any[]>('/sources');
  const [page, setPage] = useState(1);
  const past = useNdiQuery<Paged<any>>(`/imports${qs({ page })}`);
  const [want, setWant] = useState({ section: 'natural', period: String(new Date().getFullYear()) });
  const [file, setFile] = useState<File | null>(null);
  const [meta, setMeta] = useState({ source_id: '', method: 'survey' });
  const [result, setResult] = useState<Result | null>(null);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const small = scope.level === 'gn' || scope.level === 'ds';

  const template = async () => {
    setBusy('template'); setError('');
    try { await download(await api<Response>(`/imports/template${qs({ level: scope.level, code: scope.code, ...want })}`), 'ndi_answers.xlsx'); } catch (e) { setError((e as Error).message); } finally { setBusy(''); }
  };
  const send = async (checkOnly: boolean) => {
    if (!file) return;
    setBusy(checkOnly ? 'check' : 'import'); setError('');
    const body = new FormData();
    body.append('file', file); body.append('source_id', meta.source_id); body.append('method', meta.method); body.append('check_only', checkOnly ? '1' : '0');
    try {
      const r = await api<Result>('/imports', { method: 'POST', body });
      setResult(r);
      if (r.saved) { setFile(null); if (input.current) input.current.value = ''; past.reload(); onImported(); }
    } catch (e) {
      // A file with problems answers 422 and still lists them row by row.
      const body422 = e instanceof NdiError ? (e.body as Result | undefined) : undefined;
      if (body422?.errors && Array.isArray(body422.errors)) setResult(body422); else { setResult(null); setError((e as Error).message); }
    } finally { setBusy(''); }
  };

  return (
    <>
      <Section title={t('1. Get the template')}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('One row for each question and GN division you may answer for. Leave a row blank if you have no answer.')}</Typography>
        <Grid container spacing={1.5} alignItems="center">
          <Grid item xs={12} md={4}>{small ? <Typography variant="body2">{nameOf(scope.unit)} ({label(scope.level)})</Typography> : <GeoPicker value={null} label={t('Choose a DS or GN division')} onChange={v => v && scope.setArea(v.level, v.code)} />}</Grid>
          <Grid item xs={6} md={3}><Pick label={t('Section')} value={want.section} options={SECTIONS} onChange={v => setWant({ ...want, section: v })} /></Grid>
          <Grid item xs={6} md={2}><TextField fullWidth size="small" label={t('Period')} value={want.period} onChange={e => setWant({ ...want, period: e.target.value })} /></Grid>
          <Grid item xs={12} md={3}><Button variant="outlined" disabled={!small || !!busy} onClick={template}>{busy === 'template' ? t('Preparing…') : t('Download template')}</Button></Grid>
        </Grid>
      </Section>
      <Section title={t('2. Check and import the filled file')}>
        <Grid container spacing={1.5} alignItems="center">
          <Grid item xs={12} md={4}>
            <input ref={input} hidden type="file" accept=".xlsx,.csv" onChange={e => { setFile(e.target.files?.[0] ?? null); setResult(null); }} />
            <Stack direction="row" spacing={1} alignItems="center"><Button variant="outlined" onClick={() => input.current?.click()}>{t('Choose a file')}</Button><Typography variant="body2" color="text.secondary" noWrap>{file?.name ?? t('.xlsx or .csv, up to 2,000 rows')}</Typography></Stack>
          </Grid>
          <Grid item xs={6} md={3}><Pick label={t('Source')} required value={meta.source_id} options={Object.fromEntries((sources.data ?? []).filter(s => s.active !== false).map(s => [String(s.id), s.name]))} onChange={v => setMeta({ ...meta, source_id: v })} /></Grid>
          <Grid item xs={6} md={2}><Pick label={t('How it was collected')} value={meta.method} options={METHODS} onChange={v => setMeta({ ...meta, method: v })} /></Grid>
          <Grid item xs={12} md={3}>
            <Stack direction="row" spacing={1}>
              <Button variant="outlined" disabled={!file || !meta.source_id || !!busy} onClick={() => send(true)}>{busy === 'check' ? t('Checking…') : t('Check')}</Button>
              <Button variant="contained" disabled={!file || !meta.source_id || !!busy || !result || result.saved || result.error_count > 0 || !result.ready} onClick={() => send(false)}>{busy === 'import' ? t('Importing…') : t('Import')}</Button>
            </Stack>
          </Grid>
        </Grid>
        <ErrorNote error={error} />
        {result && (
          <Box sx={{ mt: 2 }} aria-live="polite">
            {result.saved ? <Alert severity="success">{t('Imported as file {0}: {1} answers for {2} GN divisions. They now wait for verification.', [result.batch_id, num(result.ready), num(result.divisions)])}</Alert>
              : result.error_count ? <Alert severity="error">{t('{0} rows need correcting. Nothing was saved.', [num(result.error_count)])}</Alert>
                : result.ready ? <Alert severity="info">{t('Ready: {0} new answers, {1} of them replacing an earlier one; {2} already stored the same; {3} rows without an answer. Nothing is saved until you import.', [num(result.ready), num(result.revised), num(result.unchanged), num(result.blank)])}</Alert>
                  : <Alert severity="info">{t('Every answer in this file is already stored. There is nothing to import.')}</Alert>}
            {result.errors.length > 0 && (
              <TableContainer sx={{ mt: 1.5, maxHeight: 360 }}>
                <Table size="small" stickyHeader>
                  <TableHead><TableRow><TableCell>{t('Row')}</TableCell><TableCell>{t('Column')}</TableCell><TableCell>{t('What is wrong')}</TableCell></TableRow></TableHead>
                  <TableBody>{result.errors.map((e, i) => <TableRow key={i}><TableCell>{e.row}</TableCell><TableCell>{e.column}</TableCell><TableCell>{e.message}</TableCell></TableRow>)}</TableBody>
                </Table>
              </TableContainer>
            )}
          </Box>
        )}
      </Section>
      {!!past.data?.data.length && (
        <Section title={t('Imported files')}>
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('File')}</TableCell><TableCell>{t('Source')}</TableCell><TableCell align="right">{t('Saved')}</TableCell><TableCell align="right">{t('Already stored')}</TableCell><TableCell>{t('Imported')}</TableCell></TableRow></TableHead>
            <TableBody>{past.data.data.map(b => <TableRow key={b.id}><TableCell>{b.id}. {b.file_name}</TableCell><TableCell>{b.source_name}</TableCell><TableCell align="right">{num(b.rows_saved)}</TableCell><TableCell align="right">{num(b.rows_unchanged)}</TableCell><TableCell>{[b.created_by_name, when(b.created_at)].filter(Boolean).join(', ')}</TableCell></TableRow>)}</TableBody>
          </Table></TableContainer>
          <Pager page={past.data} onPage={setPage} />
        </Section>
      )}
    </>
  );
};
export default ImportPanel;
