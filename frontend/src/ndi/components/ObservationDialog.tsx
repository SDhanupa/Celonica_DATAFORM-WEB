import React, { useState } from 'react';
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, Stack, Table, TableBody, TableCell, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Option, optionLabel, useAction, useNdiQuery } from '../api';
import { ErrorNote, Loading, StatusChip, day, fmt, human, statusLabel, when } from '../ui';
import { label, nameOf, num, t } from '../i18n';
import EvidencePanel from './EvidencePanel';
import FeedbackPanel from './FeedbackPanel';
import { VerificationLog } from './Timeline';
import { answerText } from './answerText';



/** One answer with everything a reviewer needs: earlier values, versions, files, quality flags, history, and the decision (UI/UX §9 Verification queue). */
const ObservationDialog: React.FC<{ id: number; onClose: (changed: boolean) => void }> = ({ id, onClose }) => {
  const { data, error, reload } = useNdiQuery<any>(`/observations/${id}`);
  const act = useAction();
  const [comment, setComment] = useState('');
  const [changed, setChanged] = useState(false);
  const o = data?.observation;
  const verify = async (status: string) => { if (await act.run(`/observations/${id}/verify`, 'POST', { status, comment: comment || null })) { setComment(''); setChanged(true); reload(); } };
  const open = (data?.flags ?? []).filter((f: any) => f.status === 'open');

  return (
    <Dialog open onClose={() => onClose(changed)} fullWidth maxWidth="md">
      <DialogTitle>
        {o ? nameOf({ name_en: o.indicator_name_en, name_si: o.indicator_name_si, name_ta: o.indicator_name_ta }) : '…'}
        {o && <Typography variant="body2" color="text.secondary">{nameOf(data.gn)} · {label(data.gn?.ds_en, 'area')} · {o.period}</Typography>}
      </DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={error} />
        {!data ? !error && <Loading /> : (
          <Grid container spacing={3}>
            <Grid item xs={12} md={6}>
              <Stack direction="row" spacing={1} alignItems="center"><Typography variant="h5" component="p">{answerText(o, o)}</Typography><StatusChip status={o.status} /></Stack>
              {o.lower_bound !== null && <Typography variant="body2" color="text.secondary">{t('Estimate, between {0} and {1}', [num(o.lower_bound), num(o.upper_bound)])}</Typography>}
              <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>
                {[t('Source: {0}', [data.source?.name ?? o.source]), data.source && o.source !== data.source.name ? o.source : '', label(o.method), o.respondent_role && t('answered by: {0}', [label(o.respondent_role)]), o.collected_on && t('collected {0}', [day(o.collected_on)]), t('entered by {0}, {1}', [o.collected_by_name ?? '—', when(o.created_at)])].filter(Boolean).join(' · ')}
              </Typography>
              {o.notes && <Typography variant="body2" sx={{ mt: 1 }}>{o.notes}</Typography>}
              {data.covers.length > 0 && <Typography variant="body2" sx={{ mt: 1 }}>{t('Also covers: {0}', [data.covers.map(nameOf).join(', ')])}</Typography>}
              {open.map((f: any) => <Alert key={f.id} severity="warning" sx={{ mt: 1.5 }}>{t('Quality check: {0}', [label(f.flag_type)])}</Alert>)}
              {o.evidence_required && !data.evidence.length && <Alert severity="info" sx={{ mt: 1.5 }}>{t('This question needs a supporting file before official verification.')}</Alert>}

              {data.earlier.length > 0 && (
                <>
                  <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Earlier periods')}</Typography>
                  <Table size="small"><TableHead><TableRow><TableCell>{t('Period')}</TableCell><TableCell>{t('Answer')}</TableCell><TableCell>{t('Status')}</TableCell></TableRow></TableHead>
                    <TableBody>{data.earlier.map((e: any) => <TableRow key={e.id}><TableCell>{e.period}</TableCell><TableCell>{answerText(e, o)}</TableCell><TableCell>{human(e.status)}</TableCell></TableRow>)}</TableBody></Table>
                </>
              )}
              {data.versions.length > 1 && (
                <>
                  <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Versions of this answer')}</Typography>
                  {data.versions.map((v: any) => (
                    <Box key={v.id} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
                      <Stack direction="row" spacing={1} alignItems="center"><Typography variant="body2" sx={{ fontWeight: v.is_current ? 600 : 400 }}>{answerText(v, o)}</Typography><StatusChip status={v.status} />{v.is_current && <Typography variant="caption">{t('current')}</Typography>}</Stack>
                      <Typography variant="caption" color="text.secondary">{[v.collected_by_name, when(v.created_at)].filter(Boolean).join(' · ')}</Typography>
                    </Box>
                  ))}
                </>
              )}
              <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Evidence')}</Typography>
              <EvidencePanel owner="observation" id={o.id} items={data.evidence} canAdd={o.can_attach && o.is_current} gnCode={o.gn_code} onChange={() => { setChanged(true); reload(); }} />
            </Grid>
            <Grid item xs={12} md={6}>
              <Typography variant="h5" component="h3" sx={{ mb: 1 }}>{t('Verification')}</Typography>
              <VerificationLog rows={data.log} />
              <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Community validation')}</Typography>
              <FeedbackPanel target="observation" id={o.id} dense />
            </Grid>
          </Grid>
        )}
        {act.error && <Alert severity="error" sx={{ mt: 2 }}>{act.error}</Alert>}
      </DialogContent>
      <DialogActions sx={{ flexWrap: 'wrap', gap: 1 }}>
        {o?.can_verify && (
          <>
            <TextField size="small" label={t('Comment (needed to reject)')} value={comment} onChange={e => setComment(e.target.value)} sx={{ flex: 1, minWidth: 220 }} />
            {o.settable.filter((s: string) => s !== 'rejected' && s !== o.status).map((s: string) => <Button key={s} variant="contained" disabled={act.busy} onClick={() => verify(s)}>{t('Mark as: {0}', [statusLabel(s)])}</Button>)}
            {o.settable.includes('rejected') && <Button color="error" disabled={act.busy || !comment.trim()} onClick={() => verify('rejected')}>{t('Reject')}</Button>}
          </>
        )}
        <Button onClick={() => onClose(changed)}>{t('Close')}</Button>
      </DialogActions>
    </Dialog>
  );
};
export default ObservationDialog;
