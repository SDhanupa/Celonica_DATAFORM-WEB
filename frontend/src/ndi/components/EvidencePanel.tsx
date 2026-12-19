import React, { useRef, useState } from 'react';
import { Alert, Box, Button, Grid, Stack, TextField, Typography } from '@mui/material';
import { VerifiedOutlined } from '@mui/icons-material';
import { Paged, qs, useAction, useNdiQuery } from '../api';
import { AccessChip, StatusChip, day, num, useEvidenceFile } from '../ui';
import { label, labelled, t, today } from '../i18n';
import { Pick } from './Pick';

export interface EvidenceFile {
  id: number; original_name: string; title: string | null; evidence_type: string; document_date: string | null; size_bytes: number; sha256: string; access_level: string; relation_type?: string;
  verified_at: string | null; verified_by_name?: string | null; uploaded_by_name?: string | null; created_at: string; can_verify?: boolean; source_name?: string | null; used_by?: number;
}
const TYPES = labelled(['document', 'photo', 'survey_form', 'certificate', 'minutes', 'map', 'dataset', 'other']);
const RELATION = labelled(['supports', 'contradicts', 'context']);
const ACCESS = labelled(['public', 'internal', 'restricted', 'confidential']);
const empty = { title: '', evidence_type: 'document', document_date: '', relation_type: 'supports', access_level: 'internal' };

/** The files behind one record (UI/UX §12 Evidence panel): what each one is, its checksum, who may see it, and whether anybody checked it. */
const EvidencePanel: React.FC<{ owner: string; id: number; items: EvidenceFile[]; canAdd: boolean; gnCode?: string | null; onChange: () => void }> = ({ owner, id, items, canAdd, gnCode, onChange }) => {
  const act = useAction();
  const open = useEvidenceFile();
  const file = useRef<HTMLInputElement>(null);
  const [form, setForm] = useState<typeof empty | null>(null);
  const [chosen, setChosen] = useState<File | null>(null);
  const [reuse, setReuse] = useState(false);
  const [error, setError] = useState('');
  const held = useNdiQuery<Paged<EvidenceFile>>(form && reuse && gnCode ? `/evidence${qs({ gn_code: gnCode })}` : null);
  const done = (ok: unknown) => { if (ok) { setForm(null); setChosen(null); setReuse(false); onChange(); } };
  const send = async () => {
    if (!form || !chosen) return;
    const body = new FormData();
    body.append('owner', owner); body.append('owner_id', String(id)); body.append('file', chosen);
    Object.entries(form).forEach(([k, v]) => v && body.append(k, v));
    done(await act.run('/evidence', 'POST', body));
  };
  return (
    <Box>
      {!items.length && <Typography variant="body2" color="text.secondary">{t('No files attached.')}</Typography>}
      {items.map(e => (
        <Box key={e.id} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
          <Stack direction="row" spacing={1} alignItems="center" sx={{ flexWrap: 'wrap', rowGap: 0.5 }}>
            <Button size="small" sx={{ px: 0.5, textAlign: 'left' }} onClick={() => { setError(''); open(e).catch(x => setError(x.message)); }}>{e.title || e.original_name}</Button>
            {e.relation_type && e.relation_type !== 'supports' && <StatusChip status={e.relation_type} />}
            <AccessChip level={e.access_level} />
            {e.verified_at ? <Stack direction="row" spacing={0.5} alignItems="center"><VerifiedOutlined fontSize="small" color="success" /><Typography variant="caption">{t('Checked {0}', [day(e.verified_at)])}</Typography></Stack>
              : e.can_verify && <Button size="small" variant="outlined" disabled={act.busy} onClick={async () => { if (await act.run(`/evidence/${e.id}/verify`, 'POST')) onChange(); }}>{t('Mark as checked')}</Button>}
          </Stack>
          <Typography variant="caption" color="text.secondary" component="div">
            {[label(e.evidence_type), e.document_date && day(e.document_date), e.source_name, t('{0} KB', [num(Math.ceil(e.size_bytes / 1024))]), e.uploaded_by_name && t('added by {0}', [e.uploaded_by_name])].filter(Boolean).join(' · ')}
          </Typography>
          <Typography variant="caption" color="text.secondary" component="div" sx={{ overflowWrap: 'anywhere' }}>SHA-256 {e.sha256}</Typography>
        </Box>
      ))}
      {canAdd && !form && <Button size="small" variant="outlined" sx={{ mt: 1 }} onClick={() => { act.clear(); setForm({ ...empty }); }}>{t('Attach a file')}</Button>}
      {form && (
        <Box sx={{ mt: 1.5, p: 1.5, border: 1, borderColor: 'divider' }}>
          {gnCode && <Button size="small" sx={{ mb: 1, px: 0 }} onClick={() => setReuse(!reuse)}>{reuse ? t('Upload a new file instead') : t('Use a file already held for this division')}</Button>}
          {reuse ? (
            <Box>
              {held.data && !held.data.data.length && <Typography variant="body2" color="text.secondary">{t('No files are held for this division yet.')}</Typography>}
              {held.data?.data.filter(h => !items.some(i => i.id === h.id)).map(h => (
                <Stack key={h.id} direction="row" spacing={1} alignItems="center" sx={{ py: 0.5, borderTop: 1, borderColor: 'divider' }}>
                  <Typography variant="body2" sx={{ flex: 1 }}>{h.title || h.original_name} <Typography component="span" variant="caption" color="text.secondary">{t('used by {0} records', [num(h.used_by)])}</Typography></Typography>
                  <Button size="small" disabled={act.busy} onClick={async () => done(await act.run('/evidence', 'POST', { owner, owner_id: id, evidence_id: h.id, relation_type: form.relation_type }))}>{t('Use this file')}</Button>
                </Stack>
              ))}
            </Box>
          ) : (
            <Grid container spacing={1.25}>
              <Grid item xs={12}>
                <input ref={file} hidden type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.csv" onChange={e => setChosen(e.target.files?.[0] ?? null)} />
                <Stack direction="row" spacing={1} alignItems="center"><Button size="small" variant="outlined" onClick={() => file.current?.click()}>{t('Choose a file')}</Button><Typography variant="body2" color="text.secondary">{chosen ? chosen.name : t('PDF, picture, Word, Excel or CSV, up to 10 MB')}</Typography></Stack>
              </Grid>
              <Grid item xs={12} sm={6}><TextField fullWidth size="small" label={t('What it shows')} value={form.title} onChange={e => setForm({ ...form, title: e.target.value })} /></Grid>
              <Grid item xs={6} sm={3}><Pick label={t('Type')} value={form.evidence_type} options={TYPES} onChange={v => setForm({ ...form, evidence_type: v })} /></Grid>
              <Grid item xs={6} sm={3}><TextField fullWidth size="small" type="date" label={t('Date on it')} InputLabelProps={{ shrink: true }} inputProps={{ max: today() }} value={form.document_date} onChange={e => setForm({ ...form, document_date: e.target.value })} /></Grid>
              <Grid item xs={6}><Pick label={t('What it does')} value={form.relation_type} options={RELATION} onChange={v => setForm({ ...form, relation_type: v })} /></Grid>
              <Grid item xs={6}><Pick label={t('Who may open it')} value={form.access_level} options={ACCESS} onChange={v => setForm({ ...form, access_level: v })} /></Grid>
            </Grid>
          )}
          <Stack direction="row" spacing={1} sx={{ mt: 1.5 }}>
            {!reuse && <Button size="small" variant="contained" disabled={act.busy || !chosen} onClick={send}>{act.busy ? t('Attaching…') : t('Attach')}</Button>}
            <Button size="small" onClick={() => { setForm(null); setChosen(null); }}>{t('Cancel')}</Button>
          </Stack>
        </Box>
      )}
      {(act.error || error) && <Alert severity="error" sx={{ mt: 1 }}>{act.error || error}</Alert>}
      {items.length > 0 && <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>{t('Files are stored encrypted. The checksum proves that a file has not changed since it was added.')}</Typography>}
    </Box>
  );
};
export default EvidencePanel;
