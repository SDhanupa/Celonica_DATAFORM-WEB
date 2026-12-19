import React, { useEffect, useState } from 'react';
import { Autocomplete, Box, InputAdornment, TextField, Typography } from '@mui/material';
import { SearchOutlined } from '@mui/icons-material';
import { qs, useNdiQuery } from '../api';
import { human, useName } from '../ui';
import { t } from '../i18n';
import type { TreeRow } from './ClassificationTree';

type Hit = TreeRow & { path?: { ceycode: string; name_en: string | null; name_si: string | null; name_ta: string | null }[]; aliases?: string[] };

/**
 * Factor search (UI/UX §5, §12): CEYCODE, code, a name in any language or another name people use, each result with its
 * place in the classification. Hands the chosen one to `onPick`; the box in the top bar is SiteSearch.
 */
const FactorSearch: React.FC<{ onPick: (ceycode: string, name: string) => void; label?: string }> = ({ onPick, label }) => {
  const name = useName();
  const [input, setInput] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const timer = setTimeout(() => setQ(input.trim()), 250); return () => clearTimeout(timer); }, [input]);
  const res = useNdiQuery<{ data: Hit[] }>(q.length >= 2 ? `/factors${qs({ q })}` : null);
  const title = t('Search Administration factors');
  return (
    <Autocomplete<Hit>
      size="small" fullWidth value={null} blurOnSelect clearOnBlur={false}
      options={q.length >= 2 ? res.data?.data.slice(0, 30) ?? [] : []} loading={res.loading} loadingText={t('Searching…')} filterOptions={x => x}
      getOptionLabel={o => name(o) || o.ceycode} isOptionEqualToValue={(a, b) => a.ceycode === b.ceycode}
      inputValue={input} onInputChange={(_, v, reason) => reason !== 'reset' && setInput(v)}
      onChange={(_, v) => { if (!v) return; setInput(''); onPick(v.ceycode, name(v)); }}
      noOptionsText={q.length < 2 ? t('Type at least 2 characters') : t('Nothing found')}
      renderOption={(props, o) => (
        <Box component="li" {...props} key={o.ceycode} sx={{ display: 'block !important' }}>
          <Typography variant="body2">{name(o) || o.ceycode}</Typography>
          <Typography variant="caption" color="text.secondary" component="div">{[human(o.section.toLowerCase()), ...(o.path ?? []).map(p => name(p) || p.ceycode)].join(' › ')}</Typography>
          <Typography variant="caption" color="text.secondary" component="div">{[o.ceycode, o.code, o.aliases?.length ? o.aliases.join(', ') : ''].filter(Boolean).join(' · ')}</Typography>
        </Box>
      )}
      renderInput={p => <TextField {...p} label={label} placeholder={t('CEYCODE, code or name')} inputProps={{ ...p.inputProps, 'aria-label': title }}
        InputProps={{ ...p.InputProps, startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />}
    />
  );
};
export default FactorSearch;
