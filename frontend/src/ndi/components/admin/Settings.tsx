import React, { useState } from 'react';
import { Alert, Box, Button, FormControlLabel, Grid, Stack, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { useAction } from '../../api';
import { Section } from '../../ui';
import { Config, config, t } from '../../i18n';
import { Pick } from '../Pick';

type Values = Config & { default_language: string; stale_years: number; stale_months: number; backup_keep_days: number };
const KEYS = ['default_language', 'date_format', 'number_format', 'currency', 'currency_symbol', 'default_period', 'stale_years', 'stale_months', 'public_portal', 'boundary_version', 'backup_keep_days', 'idle_minutes', 'support_days'] as const;

/** System configuration (UI/UX §2, §13): language, formats, out-of-date rule, public access, backups and the words for units. */
const Settings: React.FC = () => {
  const current = config() as Values;
  const act = useAction();
  const [form, setForm] = useState<Record<string, any>>(() => Object.fromEntries(KEYS.map(k => [k, current[k] ?? ''])));
  const [units, setUnits] = useState<[string, string, string, string][]>(() => Object.entries(current.units ?? {}).map(([code, w]) => [code, ...w] as [string, string, string, string]));
  const f = act.fields;
  // The page reloads because every open screen formats with these values.
  const save = async () => {
    const words = Object.fromEntries(units.filter(u => u[0].trim()).map(([code, ...w]) => [code.trim(), w]));
    if (await act.run('/admin/settings', 'PUT', { ...form, default_period: form.default_period || null, boundary_version: form.boundary_version || null, units: words })) window.location.reload();
  };
  const text = (k: string, title: string, help?: string, type = 'text') => <TextField fullWidth size="small" type={type} label={title} value={form[k]} error={!!f[k]} helperText={f[k] ?? help} onChange={e => setForm({ ...form, [k]: e.target.value })} />;
  return (
    <Box>
      <Section title={t('Language and formats')}>
        <Grid container spacing={2}>
          <Grid item xs={12} sm={4}><Pick label={t('Language for new visitors')} value={form.default_language} options={[['si', 'සිංහල'], ['ta', 'தமிழ்'], ['en', 'English']]} onChange={v => setForm({ ...form, default_language: v })} /></Grid>
          <Grid item xs={12} sm={4}><Pick label={t('Dates')} value={form.date_format} options={[['iso', '2026-12-16'], ['dmy', '16/12/2026'], ['long', '16 December 2026']]} onChange={v => setForm({ ...form, date_format: v })} /></Grid>
          <Grid item xs={12} sm={4}><Pick label={t('Numbers')} value={form.number_format} options={[['thousands', '1,234,567'], ['lakhs', '12,34,567'], ['plain', '1234567']]} onChange={v => setForm({ ...form, number_format: v })} /></Grid>
          <Grid item xs={6} sm={4}>{text('currency', t('Currency code'), t('Three capital letters'))}</Grid>
          <Grid item xs={6} sm={4}>{text('currency_symbol', t('Currency sign'))}</Grid>
        </Grid>
      </Section>
      <Section title={t('Data')}>
        <Grid container spacing={2}>
          <Grid item xs={12} sm={4}>{text('default_period', t('Period the screens open on'), t('Empty: the newest period with data. Otherwise a year, or a month such as 2026-05.'))}</Grid>
          <Grid item xs={12} sm={4}>{text('stale_years', t('Years until a yearly figure is out of date'), undefined, 'number')}</Grid>
          <Grid item xs={12} sm={4}>{text('stale_months', t('Months until a monthly figure is out of date'), undefined, 'number')}</Grid>
          <Grid item xs={12} sm={8}>{text('boundary_version', t('Source and version of the GN boundaries'), t('Shown under every map.'))}</Grid>
          <Grid item xs={12} sm={4}>{text('idle_minutes', t('Minutes without action until sign-out'), t('0: never. Otherwise 5 to 480.'), 'number')}</Grid>
          <Grid item xs={12} sm={4}>{text('support_days', t('Days to answer a help request'), undefined, 'number')}</Grid>
          <Grid item xs={12} sm={4}>{text('backup_keep_days', t('Days to keep backups'), undefined, 'number')}</Grid>
        </Grid>
        <FormControlLabel sx={{ mt: 1 }} control={<Switch checked={!!form.public_portal} onChange={e => setForm({ ...form, public_portal: e.target.checked })} />} label={t('Anyone may open the public page of a village without signing in')} />
      </Section>
      <Section title={t('Words for units')} action={<Button size="small" onClick={() => setUnits([...units, ['', '', '', '']])}>{t('Add a unit')}</Button>}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('The code is the unit as the indicators store it. The words appear on screens and in exports.')}</Typography>
        <TableContainer sx={{ maxHeight: 460 }}><Table size="small" stickyHeader>
          <TableHead><TableRow>{[t('Code'), 'English', 'සිංහල', 'தமிழ்'].map(h => <TableCell key={h}>{h}</TableCell>)}</TableRow></TableHead>
          <TableBody>{units.map((u, i) => (
            <TableRow key={i}>{u.map((v, c) => (
              <TableCell key={c} sx={{ minWidth: 130 }}>{c === 0 && config().units?.[v] ? v
                : <TextField fullWidth size="small" variant="standard" value={v} inputProps={{ 'aria-label': `${[t('Code'), 'English', 'සිංහල', 'தமிழ்'][c]} ${u[0]}`, maxLength: 60 }} onChange={e => setUnits(units.map((x, n) => (n === i ? x.map((y, m) => (m === c ? e.target.value : y)) as typeof u : x)))} />}</TableCell>
            ))}</TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      </Section>
      {act.error && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
      <Stack direction="row"><Button variant="contained" disabled={act.busy} onClick={save}>{t('Save settings')}</Button></Stack>
    </Box>
  );
};
export default Settings;
