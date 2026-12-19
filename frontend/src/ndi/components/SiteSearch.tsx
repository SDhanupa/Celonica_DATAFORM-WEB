import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Autocomplete, Box, InputAdornment, TextField, Typography } from '@mui/material';
import { SearchOutlined } from '@mui/icons-material';
import { LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { GeoOption, human } from '../ui';
import { label, nameOf, t } from '../i18n';
import type { TreeRow } from './ClassificationTree';

type Hit = { key: string; group: string; name: string; about: string; to: string };
export const SEARCH_ID = 'ndi-search';

/** One box for everything: a place opens its profile, an item of the classification opens in the Explorer. */
const SiteSearch: React.FC = () => {
  const navigate = useNavigate();
  const [input, setInput] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const timer = setTimeout(() => setQ(input.trim()), 250); return () => clearTimeout(timer); }, [input]);
  const ask = q.length >= 2;
  const places = useNdiQuery<GeoOption[]>(ask ? `/geo/search${qs({ q })}` : null);
  const items = useNdiQuery<{ data: (TreeRow & { path?: TreeRow[]; aliases?: string[] })[] }>(ask ? `/factors${qs({ q })}` : null);
  const hits: Hit[] = !ask ? [] : [
    ...(places.data ?? []).slice(0, 12).map(p => ({ key: p.level + p.code, group: t('Places'), name: nameOf(p), about: [LEVEL_LABEL[p.level], p.parent_name && label(p.parent_name, 'area'), p.code].filter(Boolean).join(' · '), to: `/ndi/area${qs({ level: p.level, code: p.code })}` })),
    ...(items.data?.data ?? []).slice(0, 20).map(i => ({ key: i.ceycode, group: t('Items'), name: nameOf(i) || i.ceycode, about: [[human(i.section.toLowerCase()), ...(i.path ?? []).map(x => nameOf(x) || x.ceycode)].join(' › '), i.ceycode, ...(i.aliases ?? [])].join(' · '), to: `/ndi/explorer/${encodeURIComponent(i.ceycode)}` })),
  ];
  const title = t('Search a place or an item');
  return (
    <Autocomplete<Hit> id={SEARCH_ID} size="small" fullWidth value={null} blurOnSelect clearOnBlur={false} forcePopupIcon={false} options={hits} filterOptions={x => x}
      loading={places.loading || items.loading || q !== input.trim()} loadingText={t('Searching…')} noOptionsText={ask ? t('Nothing found') : t('Type at least 2 characters')}
      groupBy={h => h.group} getOptionLabel={h => h.name} isOptionEqualToValue={(a, b) => a.key === b.key}
      inputValue={input} onInputChange={(_, v, reason) => reason !== 'reset' && setInput(v)} onChange={(_, h) => { if (h) { setInput(''); navigate(h.to); } }}
      renderOption={(props, h) => <Box component="li" {...props} key={h.key} sx={{ display: 'block !important' }}><Typography variant="body2">{h.name}</Typography><Typography variant="caption" color="text.secondary" component="div">{h.about}</Typography></Box>}
      renderInput={p => <TextField {...p} placeholder={title} inputProps={{ ...p.inputProps, 'aria-label': title }} InputProps={{ ...p.InputProps, startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />} />
  );
};
export default SiteSearch;
