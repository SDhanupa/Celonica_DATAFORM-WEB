import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, FormControlLabel, Link, Stack, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { LEVEL_LABEL, Paged, qs, useAction, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, Pager, StatusChip, fmt, human, num, pct, useName } from '../ui';
import { label, t } from '../i18n';
import { useScope } from '../Scope';
import { FormDialog } from './FormDialog';
import { Pick } from './Pick';

const FLAG_TYPES = ['outlier', 'sudden_change', 'stale', 'inconsistent', 'duplicate_pattern'];

/** Values the rules found doubtful (Proposal §19): a person confirms the problem or dismisses the flag, always with a note. */
export const QualityFlags: React.FC = () => {
  const name = useName();
  const scope = useScope();
  const [status, setStatus] = useState('open');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<any>>(`/quality-flags${qs({ status, flag_type: type, ...scope.params, page })}`);
  const act = useAction();
  const [review, setReview] = useState<{ id: number; status: string; note: string } | null>(null);
  return (
    <Box>
      <Typography color="text.secondary" sx={{ mb: 2 }}>{t('Rules check every submission and the whole database each night. A flag never changes a value; it asks a person to look.')} {t('Area')}: {scope.unit ? `${name(scope.unit)} (${LEVEL_LABEL[scope.level]})` : t('Whole country')}</Typography>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 190 }}><Pick label={t('Status')} value={status} options={['open', 'confirmed', 'dismissed']} onChange={v => { setStatus(v); setPage(1); }} /></Box>
        <Box sx={{ minWidth: 260 }}><Pick label={t('Kind')} value={type} options={FLAG_TYPES} empty={t('All')} onChange={v => { setType(v); setPage(1); }} /></Box>
      </Stack>
      <ErrorNote error={list.error || act.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{t('No flags here.')}</Empty>}
      {list.data?.data.map(f => (
        <Box key={f.id} sx={{ py: 1.25, borderTop: 1, borderColor: 'divider' }}>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={1} alignItems={{ md: 'center' }}>
            <Box sx={{ flex: 1 }}>
              <Typography variant="body2" sx={{ fontWeight: 600 }}>{human(f.flag_type)} · {t('confidence {0}', [pct(100 * Number(f.confidence))])}</Typography>
              <Typography variant="body2"><Link component={RouterLink} underline="hover" to={`/ndi/records?indicator_id=${f.indicator_id}&period=${f.period}&level=gn&code=${f.gn_code}`}>{name({ name_en: f.indicator_name_en, name_si: f.indicator_name_si, name_ta: f.indicator_name_ta })}</Link>: {fmt(f.value_numeric === null ? null : Number(f.value_numeric), f.unit)} · {name({ name_en: f.gn_name_en, name_si: f.gn_name_si, name_ta: f.gn_name_ta })}, {f.ds_en} · {f.period}</Typography>
              {f.detail && <Typography variant="caption" color="text.secondary" component="div">{Object.entries(f.detail).map(([k, v]) => `${label(k, 'col')}: ${typeof v === 'number' ? num(v, 3) : String(v)}`).join(' · ')}</Typography>}
              {f.review_note && <Typography variant="caption" component="div">{t('Decided by {0}: {1}', [f.reviewed_by_name ?? '—', f.review_note])}</Typography>}
            </Box>
            {f.can_review && review?.id !== f.id && <Stack direction="row" spacing={1}><Button size="small" onClick={() => { act.clear(); setReview({ id: f.id, status: 'confirmed', note: '' }); }}>{t('Confirm the problem')}</Button><Button size="small" onClick={() => { act.clear(); setReview({ id: f.id, status: 'dismissed', note: '' }); }}>{t('Dismiss')}</Button></Stack>}
            {!f.can_review && status !== 'open' && <StatusChip status={f.status} />}
          </Stack>
          {review?.id === f.id && (
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
              <TextField size="small" fullWidth autoFocus label={review!.status === 'confirmed' ? t('What is wrong and who will correct it') : t('Why the value is right')} value={review!.note} onChange={e => setReview({ ...review!, note: e.target.value })} />
              <Button variant="contained" disabled={act.busy || review!.note.trim().length < 3} onClick={async () => { if (await act.run(`/quality-flags/${f.id}/review`, 'POST', { status: review!.status, note: review!.note })) { setReview(null); list.reload(); } }}>{t('Save')}</Button>
              <Button onClick={() => setReview(null)}>{t('Cancel')}</Button>
            </Stack>
          )}
        </Box>
      ))}
      <Pager page={list.data} onPage={setPage} />
    </Box>
  );
};

const SOURCE_TYPES = ['census', 'survey', 'administrative', 'document', 'partner_system', 'community', 'field_collection', 'other'];
const SOURCE = ['code', 'name', 'source_type', 'owner', 'uri', 'licence', 'source_version'] as const;

/** Where the data comes from (Architecture §7): every record names one of these, with its owner, licence and version. */
export const DataSources: React.FC = () => {
  const list = useNdiQuery<any[]>('/sources');
  const act = useAction();
  const [form, setForm] = useState<Record<string, any> | null>(null);
  const f = act.fields;
  const open = (s: any = { source_type: 'survey', active: true }) => { act.clear(); setForm({ id: s.id, active: !!s.active, needs_agreement: !!s.needs_agreement, ...Object.fromEntries(SOURCE.map(k => [k, s[k] ?? ''])) }); };
  const save = async () => {
    const { id, active, needs_agreement, ...rest } = form!;
    if (await act.run(id ? `/sources/${id}` : '/sources', id ? 'PUT' : 'POST', { ...Object.fromEntries(Object.entries(rest).map(([k, v]) => [k, v || null])), active, needs_agreement })) { setForm(null); list.reload(); }
  };
  const field = (k: string, title: string, more: object = {}) => <TextField size="small" fullWidth label={title} value={form![k]} error={!!f[k]} helperText={f[k]} onChange={e => setForm({ ...form, [k]: e.target.value })} {...more} />;
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('A source that is no longer used is switched off, not removed: its records keep pointing to it.')}</Typography>
        <Button variant="contained" onClick={() => open()}>{t('Add a source')}</Button>
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.length && <Empty>{t('No sources are registered yet.')}</Empty>}
      {!!list.data?.length && (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Source')}</TableCell><TableCell>{t('Type')}</TableCell><TableCell>{t('Owner')}</TableCell><TableCell>{t('Version')}</TableCell><TableCell align="right">{t('Records')}</TableCell><TableCell /></TableRow></TableHead>
          <TableBody>{list.data.map(s => (
            <TableRow key={s.id} hover sx={{ opacity: s.active ? 1 : 0.6 }}>
              <TableCell><Typography variant="body2" sx={{ fontWeight: 600 }}>{s.name}</Typography><Typography variant="caption" color="text.secondary">{[s.code, s.licence, !s.active && t('switched off')].filter(Boolean).join(' · ')}</Typography>{s.needs_agreement && <Typography variant="caption" component="div" color={s.agreed ? 'primary.dark' : 'warning.dark'}>{s.agreed ? t('agreement in force') : t('waiting for an agreement: no new records')}</Typography>}</TableCell>
              <TableCell>{human(s.source_type)}</TableCell><TableCell>{s.owner ?? '—'}</TableCell><TableCell>{s.source_version ?? '—'}</TableCell><TableCell align="right">{num(s.observations)}</TableCell>
              <TableCell align="right"><Button size="small" onClick={() => open(s)}>{t('Change')}</Button></TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      )}
      {form && (
        <FormDialog title={form.id ? form.name : t('Add a source')} error={act.error} busy={act.busy} ready={!!form.code && !!form.name.trim()} onClose={() => setForm(null)} onSave={save}>
          {field('code', t('Code'), { helperText: f.code ?? t('Capital letters, digits and _ . -'), onChange: (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, code: e.target.value.toUpperCase() }) })}
          {field('name', t('Name'))}
          <Pick label={t('Type')} value={form.source_type} options={SOURCE_TYPES} onChange={v => setForm({ ...form, source_type: v })} />
          {field('owner', t('Owner'))}{field('uri', t('Web address'))}{field('licence', t('Licence or terms of use'))}{field('source_version', t('Version'))}
          <FormControlLabel control={<Switch checked={form.active} onChange={e => setForm({ ...form, active: e.target.checked })} />} label={t('In use')} />
          <FormControlLabel control={<Switch checked={form.needs_agreement} onChange={e => setForm({ ...form, needs_agreement: e.target.checked })} />} label={t('Needs a data-sharing agreement')} />
          {!form.active && <Alert severity="info">{t('New records can no longer choose this source.')}</Alert>}
        </FormDialog>
      )}
    </Box>
  );
};
