import React from 'react';
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField } from '@mui/material';
import { t } from '../i18n';

/** A form in its own dialog; stays open with the server's message when saving fails. */
export const FormDialog: React.FC<{ title: string; error: string; busy: boolean; ready: boolean; save?: string; wide?: boolean; onClose: () => void; onSave: () => void; children: React.ReactNode }> = ({ title, error, busy, ready, save, wide, onClose, onSave, children }) => (
  <Dialog open onClose={onClose} fullWidth maxWidth={wide ? 'md' : 'sm'}>
    <DialogTitle>{title}</DialogTitle>
    <DialogContent><Stack spacing={1.5} sx={{ mt: 1 }}>{children}{error && <Alert severity="error">{error}</Alert>}</Stack></DialogContent>
    <DialogActions><Button onClick={onClose}>{t('Cancel')}</Button><Button variant="contained" disabled={busy || !ready} onClick={onSave}>{save ?? t('Save')}</Button></DialogActions>
  </Dialog>
);

export const DateField: React.FC<{ label: string; value: string; error?: string; min?: string; max?: string; onChange: (v: string) => void }> = ({ label, value, error, min, max, onChange }) =>
  <TextField fullWidth size="small" type="date" label={label} InputLabelProps={{ shrink: true }} inputProps={{ min, max }} value={value} error={!!error} helperText={error} onChange={e => onChange(e.target.value)} />;
