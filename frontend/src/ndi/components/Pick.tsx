import React from 'react';
import { Autocomplete, MenuItem, TextField } from '@mui/material';
import { Indicator } from '../api';
import { frameworkName, label, nameOf, t } from '../i18n';

/** Codes (labelled from the shared list), a code → text map, or [value, text] pairs where the order of the list matters. */
export type Options = Record<string, string> | string[] | [string, string][];

export const Pick: React.FC<{ label: string; value: string; options: Options; onChange: (v: string) => void; error?: string; required?: boolean; empty?: string; disabled?: boolean; group?: string }> = ({ label: title, value, options, onChange, error, required, empty, disabled, group }) => {
  const entries: [string, string][] = Array.isArray(options) ? options.map(o => (Array.isArray(o) ? o : [o, label(o, group)])) : Object.entries(options);
  return (
    <TextField select fullWidth size="small" label={title} value={value} required={required} disabled={disabled} error={!!error} helperText={error} onChange={e => onChange(e.target.value)}>
      {empty !== undefined && <MenuItem value="">{empty}</MenuItem>}
      {entries.map(([k, v]) => <MenuItem key={k} value={k}>{v}</MenuItem>)}
    </TextField>
  );
};

/** Yes, no, or not known ('' as value). */
export const YesNo: React.FC<{ label: string; value: string; onChange: (v: string) => void; error?: string }> = p => <Pick {...p} options={[['yes', t('Yes')], ['no', t('No')]]} empty={t('Not stated')} />;

/** Capitals, Pillars or SDG goals as a list to choose from, in their own order. */
export const frameworkOptions = (rows: any[] | null | undefined, kind: 'capital' | 'pillar' | 'sdg'): [string, string][] =>
  (rows ?? []).map(r => [String(r.id), kind === 'sdg' ? `${r.id}. ${nameOf(r)}` : frameworkName(r, kind)]);

/** One indicator, found by typing part of its name. */
export const IndicatorPick: React.FC<{ list: Indicator[] | null | undefined; value: string; onChange: (id: string) => void; label?: string; error?: string }> = ({ list, value, onChange, label: title, error }) => (
  <Autocomplete size="small" fullWidth options={list ?? []} value={list?.find(i => String(i.id) === value) ?? null} getOptionLabel={i => nameOf(i)} isOptionEqualToValue={(a, b) => a.id === b.id}
    renderOption={(props, i) => <li {...props} key={i.id}>{nameOf(i)}</li>} onChange={(_, v) => onChange(v ? String(v.id) : '')} renderInput={p => <TextField {...p} label={title ?? t('Indicator')} error={!!error} helperText={error} />} />
);
