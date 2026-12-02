import React, { useCallback, useEffect, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import {
  Alert, Box, Button, Chip, InputAdornment, LinearProgress, MenuItem, Paper, Stack, Table, TableBody, TableCell, TableContainer,
  TableHead, TablePagination, TableRow, TextField, ToggleButton, ToggleButtonGroup, Tooltip, Typography,
} from '@mui/material';
import { MapOutlined, RestartAltOutlined, SearchOutlined } from '@mui/icons-material';
import { useAuth } from '../auth/AuthProvider';

type Lang = 'en' | 'si' | 'ta';
interface Option { code: string; name_en: string | null; name_si: string | null; name_ta: string | null; gn_count: number }
interface GnRow {
  id: number; province_code: string | null; PCCODE: string | null; pro_en: string | null; pro_si: string | null; pro_ta: string | null;
  district_code: string | null; DCCODE: string | null; dis_en: string | null; dis_si: string | null; dis_ta: string | null;
  divisional_secretariat_code: string | null; DSCCODE: string | null; ds_en: string | null; ds_si: string | null; ds_ta: string | null;
  code: string | null; CCODE: string | null; name_en: string | null; name_si: string | null; name_ta: string | null;
}
interface Totals { provinces: number; districts: number; ds: number; gns: number }
const panel = { p: { xs: 2, md: 3 }, borderRadius: '24px', minWidth: 0 };
const optionName = (o: Option, lang: Lang) => o[`name_${lang}`] || o.name_en || o.code;
const pick = (row: GnRow, prefix: 'pro' | 'dis' | 'ds' | 'name', lang: Lang) =>
  (row[`${prefix}_${lang}` as keyof GnRow] as string | null) || (row[`${prefix}_en` as keyof GnRow] as string | null) || '';
const mapLink = (row: GnRow) => row.CCODE
  ? `/gnpage/${encodeURIComponent(String(row.name_en || '').replace(/ /g, '-'))}/${encodeURIComponent(row.CCODE)}` : null;

function Level({ label, value, onChange, options, lang, disabled, hint }: {
  label: string; value: string; onChange: (value: string) => void; options: Option[]; lang: Lang; disabled?: boolean; hint?: string;
}) {
  return (
    <TextField select size="small" label={label} value={value} onChange={e => onChange(e.target.value)} disabled={disabled}
      helperText={hint} sx={{ minWidth: 200, flex: 1 }}>
      <MenuItem value="">All</MenuItem>
      {options.map(o => <MenuItem key={o.code} value={o.code}>{optionName(o, lang)} <Typography component="span" variant="caption" color="text.secondary" sx={{ ml: 1 }}>{o.code} · {o.gn_count} GN</Typography></MenuItem>)}
    </TextField>
  );
}

export default function GnMappingPage() {
  const { getToken, isAuthenticated } = useAuth();
  const [lang, setLang] = useState<Lang>('en');
  const [province, setProvince] = useState('');
  const [district, setDistrict] = useState('');
  const [ds, setDs] = useState('');
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(0);
  const [perPage, setPerPage] = useState(50);
  const [provinces, setProvinces] = useState<Option[]>([]);
  const [districts, setDistricts] = useState<Option[]>([]);
  const [dsOptions, setDsOptions] = useState<Option[]>([]);
  const [totals, setTotals] = useState<Totals | null>(null);
  const [rows, setRows] = useState<GnRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const request = useCallback(async (path: string, signal?: AbortSignal) => {
    const token = await getToken();
    if (!token) throw new Error('Your session has expired. Sign in again.');
    const response = await fetch(`/api/admin/gn-mapping${path}`, { signal, headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.message || 'The request failed. Try again.');
    return result;
  }, [getToken]);

  useEffect(() => {
    const timer = setTimeout(() => { setQuery(search.trim()); setPage(0); }, 350);
    return () => clearTimeout(timer);
  }, [search]);

  // Dropdown options: each level is narrowed by the level above it.
  useEffect(() => {
    if (!isAuthenticated) return;
    const controller = new AbortController();
    const params = new URLSearchParams();
    if (province) params.set('province', province);
    if (district) params.set('district', district);
    request(`/options?${params}`, controller.signal)
      .then(result => { setProvinces(result.provinces); setDistricts(result.districts); setDsOptions(result.ds); setTotals(result.totals); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Unable to load options.'); });
    return () => controller.abort();
  }, [isAuthenticated, request, province, district]);

  useEffect(() => {
    if (!isAuthenticated) return;
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page + 1), per_page: String(perPage) });
    if (province) params.set('province', province);
    if (district) params.set('district', district);
    if (ds) params.set('ds', ds);
    if (query) params.set('q', query);
    setLoading(true); setError('');
    request(`?${params}`, controller.signal)
      .then(result => { setRows(result.data); setTotal(result.total); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Unable to load GN mapping.'); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [isAuthenticated, request, province, district, ds, query, page, perPage]);

  const chooseProvince = (value: string) => { setProvince(value); setDistrict(''); setDs(''); setPage(0); };
  const chooseDistrict = (value: string) => { setDistrict(value); setDs(''); setPage(0); };
  const chooseDs = (value: string) => { setDs(value); setPage(0); };
  const reset = () => { setProvince(''); setDistrict(''); setDs(''); setSearch(''); setPage(0); };

  return (
    <Box sx={{ p: { xs: 1, md: 3 }, display: 'flex', flexDirection: 'column', gap: 2, minWidth: 0 }}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'flex-end' }} spacing={1}>
        <Box>
          <Typography variant="h5" sx={{ fontWeight: 600 }}>GN mapping</Typography>
          <Typography variant="body2" color="text.secondary">Province → District → Divisional Secretariat → GN division, with codes.</Typography>
        </Box>
        <ToggleButtonGroup size="small" exclusive value={lang} onChange={(_, value) => value && setLang(value)} aria-label="Name language">
          <ToggleButton value="en">English</ToggleButton>
          <ToggleButton value="si">සිංහල</ToggleButton>
          <ToggleButton value="ta">தமிழ்</ToggleButton>
        </ToggleButtonGroup>
      </Stack>

      {totals && (
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          <Chip label={`${totals.provinces} provinces`} />
          <Chip label={`${totals.districts} districts`} />
          <Chip label={`${totals.ds} DS divisions`} />
          <Chip label={`${Number(totals.gns).toLocaleString()} GN divisions`} />
        </Stack>
      )}

      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}

      <Paper variant="outlined" sx={panel}>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 1.5 }}>
          <Level label="Province" value={province} onChange={chooseProvince} options={provinces} lang={lang} />
          <Level label="District" value={district} onChange={chooseDistrict} options={districts} lang={lang} />
          <Level label="Divisional Secretariat (DS)" value={ds} onChange={chooseDs} options={dsOptions} lang={lang}
            disabled={!province && !district} hint={!province && !district ? 'Choose a province or district first' : undefined} />
        </Stack>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
          <TextField size="small" placeholder="Search GN name, GN code or CCODE..." value={search} onChange={e => setSearch(e.target.value)} sx={{ flex: 1 }}
            InputProps={{ startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />
          <Button startIcon={<RestartAltOutlined />} onClick={reset}>Reset</Button>
        </Stack>

        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{total.toLocaleString()} GN divisions</Typography>
        {loading && <LinearProgress sx={{ mb: 1 }} />}
        <TableContainer sx={{ maxHeight: '62vh' }}>
          <Table size="small" stickyHeader>
            <TableHead>
              <TableRow>
                {['Province', 'District', 'DS division', 'GN division', 'GN code', 'CCODE', ''].map(h => <TableCell key={h} sx={{ fontWeight: 600 }}>{h}</TableCell>)}
              </TableRow>
            </TableHead>
            <TableBody>
              {rows.map(row => {
                const link = mapLink(row);
                return (
                  <TableRow key={row.id} hover>
                    <TableCell>{pick(row, 'pro', lang)}<Typography variant="caption" color="text.secondary" display="block">{row.province_code} · {row.PCCODE}</Typography></TableCell>
                    <TableCell>{pick(row, 'dis', lang)}<Typography variant="caption" color="text.secondary" display="block">{row.district_code} · {row.DCCODE}</Typography></TableCell>
                    <TableCell>{pick(row, 'ds', lang)}<Typography variant="caption" color="text.secondary" display="block">{row.divisional_secretariat_code} · {row.DSCCODE}</Typography></TableCell>
                    <TableCell sx={{ fontWeight: 500 }}>{pick(row, 'name', lang)}</TableCell>
                    <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.code}</TableCell>
                    <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.CCODE}</TableCell>
                    <TableCell align="right">
                      {link && <Tooltip title="Open this GN on the village map"><Button size="small" component={RouterLink} to={link} startIcon={<MapOutlined fontSize="small" />}>Map</Button></Tooltip>}
                    </TableCell>
                  </TableRow>
                );
              })}
              {!loading && rows.length === 0 && (
                <TableRow><TableCell colSpan={7} align="center" sx={{ py: 5, color: 'text.secondary' }}>No GN divisions match.</TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        </TableContainer>
        <TablePagination component="div" count={total} page={page} rowsPerPage={perPage} rowsPerPageOptions={[25, 50, 100]}
          onPageChange={(_, value) => setPage(value)} onRowsPerPageChange={e => { setPerPage(parseInt(e.target.value, 10)); setPage(0); }} />
      </Paper>
    </Box>
  );
}
