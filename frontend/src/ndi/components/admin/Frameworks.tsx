import React, { useState } from 'react';
import { Box, Button, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../../api';
import { ErrorNote, Loading, Section } from '../../ui';
import { frameworkName, stored, t } from '../../i18n';
import { FormDialog } from '../FormDialog';

/** Names and translations of the Capitals and Pillars; their codes stay fixed because every link uses them. */
const Frameworks: React.FC = () => {
  const q = useNdiQuery<any>('/frameworks');
  const act = useAction();
  const [form, setForm] = useState<any>(null);
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const save = async () => {
    const { type, id, name_en, name_si, name_ta, description, framework_version, active } = form;
    if (await act.run(`/admin/frameworks/${type}/${id}`, 'PUT', { name_en, name_si: name_si || null, name_ta: name_ta || null, description: description || null, framework_version, active })) { setForm(null); q.reload(); }
  };
  const field = (k: string, title: string, more: object = {}) => <TextField size="small" fullWidth label={title} value={form[k] ?? ''} error={!!f[k]} helperText={f[k]} onChange={e => setForm({ ...form, [k]: e.target.value })} {...more} />;
  return (
    <Box>
      <Typography color="text.secondary" sx={{ mb: 2 }}>{t('Enter the official names here once they are approved. Until then the screens show a working translation.')}</Typography>
      {([['capitals', 'capital', t('Eight Capitals')], ['pillars', 'pillar', t('Six Pillars')]] as const).map(([type, kind, title]) => (
        <Section key={type} title={title}>
          {q.data[type].map((r: any) => (
            <Stack key={r.id} direction="row" spacing={1} alignItems="center" sx={{ py: 0.75, borderTop: 1, borderColor: 'divider', opacity: r.active ? 1 : 0.6 }}>
              <Box sx={{ flex: 1 }}>
                <Typography variant="body2" sx={{ fontWeight: 600 }}>{r.ref_code} {frameworkName(r, kind)}</Typography>
                <Typography variant="caption" color="text.secondary">{[t('Names from: {0}', [stored(r.framework_version)]), !r.name_si && t('no official Sinhala name'), !r.name_ta && t('no official Tamil name'), !r.active && t('switched off')].filter(Boolean).join(' · ')}</Typography>
              </Box>
              <Button size="small" onClick={() => { act.clear(); setForm({ ...r, active: !!r.active, type }); }}>{t('Change')}</Button>
            </Stack>
          ))}
        </Section>
      ))}
      {form && (
        <FormDialog title={form.name_en} error={act.error} busy={act.busy} ready={!!form.name_en.trim() && !!form.framework_version} onClose={() => setForm(null)} onSave={save}>
          {field('name_en', t('Name in English'))}{field('name_si', t('Name in Sinhala'))}{field('name_ta', t('Name in Tamil'))}
          {field('description', t('Description'), { multiline: true, minRows: 2 })}{field('framework_version', t('Version'))}
          <FormControlLabel control={<Switch checked={form.active} onChange={e => setForm({ ...form, active: e.target.checked })} />} label={t('In use')} />
        </FormDialog>
      )}
    </Box>
  );
};
export default Frameworks;
