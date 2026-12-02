import React, { useCallback, useEffect, useState } from 'react';
import {
  Alert, Box, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, IconButton, InputAdornment,
  LinearProgress, MenuItem, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TablePagination, TableRow,
  TableSortLabel, TextField, Tooltip, Typography,
} from '@mui/material';
import { AddOutlined, DeleteOutline, EditOutlined, RefreshOutlined, SearchOutlined } from '@mui/icons-material';
import { useAuth } from '../auth/AuthProvider';

interface Row {
  id: number; section: string; category: string | null; province: string | null; district: string | null; ds: string | null; ccode: string | null; code: string | null; name_si: string | null; name_en: string | null; name_ta: string | null;
  geo_level: string | null; level: string | null; parent: string | null; extra_1: string | null; extra_2: string | null; extra_3: string | null;
  extra_4: string | null; excel_row: number | null;
}
type FormFields = Omit<Row, 'id' | 'excel_row'>;
const emptyForm: FormFields = { section: '', category: '', province: '', district: '', ds: '', ccode: '', code: '', name_si: '', name_en: '', name_ta: '', geo_level: '', level: '', parent: '', extra_1: '', extra_2: '', extra_3: '', extra_4: '' };
const fieldLabels: Record<keyof FormFields, string> = {
  section: 'Section', category: 'Category', province: 'Province', district: 'District', ds: 'DS', ccode: 'CCODE', code: 'Code', name_si: 'Name (Sinhala)', name_en: 'Name (English)', name_ta: 'Name (Tamil)',
  geo_level: 'Geo level', level: 'Level', parent: 'Parent', extra_1: 'Extra 1', extra_2: 'Extra 2', extra_3: 'Extra 3', extra_4: 'Extra 4',
};
const columns: { key: keyof Row; label: string; width?: number }[] = [
  { key: 'section', label: 'Section', width: 110 }, { key: 'category', label: 'Category', width: 100 }, { key: 'ccode', label: 'CCODE', width: 150 }, { key: 'code', label: 'Code', width: 100 },
  { key: 'name_si', label: 'Sinhala' }, { key: 'name_en', label: 'English' }, { key: 'name_ta', label: 'Tamil' },
  { key: 'province', label: 'Province', width: 120 }, { key: 'district', label: 'District', width: 110 }, { key: 'ds', label: 'DS', width: 130 },
  { key: 'level', label: 'Level', width: 80 }, { key: 'geo_level', label: 'Geo level', width: 130 }, { key: 'parent', label: 'Parent', width: 130 },
];
const panel = { p: { xs: 2, md: 3 }, borderRadius: '24px', minWidth: 0 };

export default function AdministrationPage() {
  const { getToken, isAuthenticated } = useAuth();
  const [rows, setRows] = useState<Row[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(0);
  const [perPage, setPerPage] = useState(25);
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [section, setSection] = useState('');
  const [level, setLevel] = useState('');
  const [category, setCategory] = useState('');
  const [sort, setSort] = useState<keyof Row>('excel_row');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');
  const [sections, setSections] = useState<{ section: string; count: number }[]>([]);
  const [levels, setLevels] = useState<string[]>([]);
  const [categories, setCategories] = useState<{ category: string; count: number }[]>([]);
  const [allCount, setAllCount] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [selected, setSelected] = useState<number[]>([]);
  const [editing, setEditing] = useState<Row | 'new' | null>(null);
  const [form, setForm] = useState<FormFields>(emptyForm);
  const [formError, setFormError] = useState('');
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState<number[] | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  const request = useCallback(async (path: string, init?: RequestInit) => {
    const token = await getToken();
    if (!token) throw new Error('Your session has expired. Sign in again.');
    const response = await fetch(`/api/admin/administrations${path}`, { ...init,
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' } });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      const firstError = result.errors ? Object.values(result.errors as Record<string, string[]>)[0]?.[0] : '';
      throw new Error(firstError || result.message || 'The request failed. Try again.');
    }
    return result;
  }, [getToken]);

  // Wait until typing pauses before searching 100k rows.
  useEffect(() => {
    const timer = setTimeout(() => { setQuery(search.trim()); setPage(0); }, 350);
    return () => clearTimeout(timer);
  }, [search]);

  const loadFilters = useCallback(async () => {
    try { const result = await request('/filters'); setSections(result.sections); setLevels(result.levels); setCategories(result.categories ?? []); setAllCount(result.total); }
    catch { /* the table still works without filter options */ }
  }, [request]);

  useEffect(() => { if (isAuthenticated) void loadFilters(); }, [isAuthenticated, loadFilters, reloadKey]);

  useEffect(() => {
    if (!isAuthenticated) return;
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page + 1), per_page: String(perPage), sort, dir });
    if (query) params.set('q', query);
    if (section) params.set('section', section);
    if (level) params.set('level', level);
    if (category) params.set('category', category);
    setLoading(true); setError('');
    request(`?${params}`, { signal: controller.signal })
      .then(result => { setRows(result.data); setTotal(result.total); setSelected([]); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Unable to load rows.'); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [isAuthenticated, request, page, perPage, query, section, level, category, sort, dir, reloadKey]);

  const openEditor = (row: Row | 'new') => {
    setEditing(row); setFormError('');
    if (row === 'new') setForm({ ...emptyForm, section });
    else setForm(Object.fromEntries(Object.keys(emptyForm).map(key => [key, row[key as keyof FormFields] ?? ''])) as FormFields);
  };

  // Category GN rows are kept in step with GN mapping by the server.
  const isGnRow = form.category?.trim() === 'GN' && form.section === 'Location' && ['Level 1', 'Level 2', 'Level 3', 'Level 4'].includes(form.level ?? '');

  async function save(event: React.FormEvent) {
    event.preventDefault(); if (!editing) return;
    setSaving(true); setFormError('');
    try {
      const result = editing === 'new'
        ? await request('', { method: 'POST', body: JSON.stringify(form) })
        : await request(`/${editing.id}`, { method: 'PUT', body: JSON.stringify(form) });
      const sync: string[] = result.gn_sync ?? [];
      setNotice([editing === 'new' ? 'Row added.' : 'Row updated.', ...sync].join(' '));
      setEditing(null); setReloadKey(key => key + 1);
    } catch (reason) { setFormError(reason instanceof Error ? reason.message : 'Unable to save.'); }
    finally { setSaving(false); }
  }

  async function confirmDelete() {
    if (!deleting) return;
    setSaving(true); setError('');
    try {
      const result = deleting.length === 1
        ? await request(`/${deleting[0]}`, { method: 'DELETE' })
        : await request('/bulk-delete', { method: 'POST', body: JSON.stringify({ ids: deleting }) });
      const sync: string[] = result.gn_sync ?? [];
      setNotice([`${deleting.length} row${deleting.length === 1 ? '' : 's'} deleted.`, ...sync].join(' '));
      setReloadKey(key => key + 1);
    } catch (reason) { setError(reason instanceof Error ? reason.message : 'Unable to delete.'); }
    finally { setSaving(false); setDeleting(null); }
  }

  const sortBy = (key: keyof Row) => {
    if (sort === key) setDir(dir === 'asc' ? 'desc' : 'asc'); else { setSort(key); setDir('asc'); }
    setPage(0);
  };
  const allOnPage = rows.length > 0 && rows.every(row => selected.includes(row.id));
  const toggleAll = () => setSelected(allOnPage ? [] : rows.map(row => row.id));
  const toggle = (id: number) => setSelected(previous => previous.includes(id) ? previous.filter(x => x !== id) : [...previous, id]);

  return (
    <Box sx={{ p: { xs: 1, md: 3 }, display: 'flex', flexDirection: 'column', gap: 2, minWidth: 0 }}>
      <Box>
        <Typography variant="h5" sx={{ fontWeight: 600 }}>Administration data</Typography>
        <Typography variant="body2" color="text.secondary">
          {allCount.toLocaleString()} rows across Location, Person, Organisation, Goods, Services and Knowledge. Search, add, edit and delete.
        </Typography>
      </Box>

      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}

      <Paper variant="outlined" sx={panel}>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
          <TextField size="small" placeholder="Search name, CCODE, code, province, district, DS..." value={search} onChange={e => setSearch(e.target.value)} sx={{ flex: 1 }}
            InputProps={{ startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />
          <TextField select size="small" label="Section" value={section} onChange={e => { setSection(e.target.value); setPage(0); }} sx={{ minWidth: 190 }}>
            <MenuItem value="">All sections</MenuItem>
            {sections.map(s => <MenuItem key={s.section} value={s.section}>{s.section} ({s.count.toLocaleString()})</MenuItem>)}
          </TextField>
          <TextField select size="small" label="Level" value={level} onChange={e => { setLevel(e.target.value); setPage(0); }} sx={{ minWidth: 130 }}>
            <MenuItem value="">All levels</MenuItem>
            {levels.map(l => <MenuItem key={l} value={l}>{l}</MenuItem>)}
          </TextField>
          <TextField select size="small" label="Category" value={category} onChange={e => { setCategory(e.target.value); setPage(0); }} sx={{ minWidth: 150 }}>
            <MenuItem value="">All categories</MenuItem>
            {categories.map(c => <MenuItem key={c.category} value={c.category}>{c.category} ({c.count.toLocaleString()})</MenuItem>)}
            <MenuItem value="(none)">No category</MenuItem>
          </TextField>
          <Tooltip title="Reload"><IconButton onClick={() => setReloadKey(key => key + 1)}><RefreshOutlined /></IconButton></Tooltip>
          <Button variant="contained" startIcon={<AddOutlined />} onClick={() => openEditor('new')}>Add row</Button>
        </Stack>

        {selected.length > 0 && (
          <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5, p: 1, borderRadius: 2, bgcolor: 'action.hover' }}>
            <Typography variant="body2" sx={{ flex: 1 }}>{selected.length} selected</Typography>
            <Button size="small" onClick={() => setSelected([])}>Clear</Button>
            <Button size="small" color="error" variant="contained" startIcon={<DeleteOutline />} onClick={() => setDeleting(selected)}>Delete selected</Button>
          </Stack>
        )}

        {loading && <LinearProgress sx={{ mb: 1 }} />}
        <TableContainer sx={{ maxHeight: '65vh' }}>
          <Table size="small" stickyHeader>
            <TableHead>
              <TableRow>
                <TableCell padding="checkbox"><Checkbox checked={allOnPage} indeterminate={selected.length > 0 && !allOnPage} onChange={toggleAll} inputProps={{ 'aria-label': 'Select all rows on this page' }} /></TableCell>
                {columns.map(column => (
                  <TableCell key={column.key} sx={{ minWidth: column.width, fontWeight: 600 }}>
                    <TableSortLabel active={sort === column.key} direction={sort === column.key ? dir : 'asc'} onClick={() => sortBy(column.key)}>{column.label}</TableSortLabel>
                  </TableCell>
                ))}
                <TableCell align="right" sx={{ fontWeight: 600 }}>Actions</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {rows.map(row => (
                <TableRow key={row.id} hover selected={selected.includes(row.id)}>
                  <TableCell padding="checkbox"><Checkbox checked={selected.includes(row.id)} onChange={() => toggle(row.id)} inputProps={{ 'aria-label': `Select row ${row.id}` }} /></TableCell>
                  <TableCell><Chip size="small" label={row.section} /></TableCell>
                  <TableCell>{row.category && <Chip size="small" color="primary" variant="outlined" label={row.category} />}</TableCell>
                  <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.ccode}</TableCell>
                  <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.code}</TableCell>
                  <TableCell>{row.name_si}</TableCell>
                  <TableCell>{row.name_en}</TableCell>
                  <TableCell>{row.name_ta}</TableCell>
                  <TableCell>{row.province}</TableCell>
                  <TableCell>{row.district}</TableCell>
                  <TableCell>{row.ds}</TableCell>
                  <TableCell>{row.level}</TableCell>
                  <TableCell>{row.geo_level}</TableCell>
                  <TableCell sx={{ fontSize: 12 }}>{row.parent}</TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                    <Tooltip title="Edit"><IconButton size="small" onClick={() => openEditor(row)}><EditOutlined fontSize="small" /></IconButton></Tooltip>
                    <Tooltip title="Delete"><IconButton size="small" color="error" onClick={() => setDeleting([row.id])}><DeleteOutline fontSize="small" /></IconButton></Tooltip>
                  </TableCell>
                </TableRow>
              ))}
              {!loading && rows.length === 0 && (
                <TableRow><TableCell colSpan={columns.length + 2} align="center" sx={{ py: 5, color: 'text.secondary' }}>No rows match your search.</TableCell></TableRow>
              )}
            </TableBody>
          </Table>
        </TableContainer>
        <TablePagination component="div" count={total} page={page} rowsPerPage={perPage} rowsPerPageOptions={[25, 50, 100]}
          onPageChange={(_, value) => setPage(value)} onRowsPerPageChange={e => { setPerPage(parseInt(e.target.value, 10)); setPage(0); }} />
      </Paper>

      <Dialog open={editing !== null} onClose={() => !saving && setEditing(null)} fullWidth maxWidth="md">
        <form onSubmit={save}>
          <DialogTitle>{editing === 'new' ? 'Add row' : `Edit row${editing?.excel_row ?` (Excel row ${editing.excel_row})` : ''}`}</DialogTitle>
          <DialogContent>
            {formError && <Alert severity="error" sx={{ mb: 2 }}>{formError}</Alert>}
            <Grid container spacing={2} sx={{ mt: 0 }}>
              {(Object.keys(emptyForm) as (keyof FormFields)[]).map(key => (
                <Grid item xs={12} sm={key.startsWith('name_') || key === 'extra_1' || key === 'parent' ? 12 : 6} key={key}>
                  {key === 'section' ? (
                    <TextField select required fullWidth size="small" label={fieldLabels[key]} value={form.section} onChange={e => setForm({ ...form, section: e.target.value })}>
                      {sections.map(s => <MenuItem key={s.section} value={s.section}>{s.section}</MenuItem>)}
                    </TextField>
                  ) : key === 'level' ? (
                    <TextField select fullWidth size="small" label={fieldLabels[key]} value={form.level ?? ''} onChange={e => setForm({ ...form, level: e.target.value })}>
                      <MenuItem value="">None</MenuItem>
                      {levels.map(l => <MenuItem key={l} value={l}>{l}</MenuItem>)}
                    </TextField>
                  ) : (
                    <TextField fullWidth size="small" label={fieldLabels[key]} value={form[key] ?? ''} multiline={key.startsWith('name_')}
                      disabled={isGnRow && (key === 'province' || key === 'district' || key === 'ds')}
                      helperText={isGnRow && key === 'province' ? 'Province, District and DS are filled from the CCODE on save.'
                        : isGnRow && key === 'ccode' ? 'Saved to GN mapping and the GN page dropdown.' : undefined}
                      onChange={e => setForm({ ...form, [key]: e.target.value })} />
                  )}
                </Grid>
              ))}
            </Grid>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setEditing(null)} disabled={saving}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={saving}>{saving ? 'Saving...' : 'Save'}</Button>
          </DialogActions>
        </form>
      </Dialog>

      <Dialog open={deleting !== null} onClose={() => !saving && setDeleting(null)}>
        <DialogTitle>Delete {deleting?.length === 1 ? 'this row' : `${deleting?.length} rows`}?</DialogTitle>
        <DialogContent><Typography variant="body2">This cannot be undone.</Typography></DialogContent>
        <DialogActions>
          <Button onClick={() => setDeleting(null)} disabled={saving}>Cancel</Button>
          <Button color="error" variant="contained" onClick={confirmDelete} disabled={saving}>{saving ? 'Deleting...' : 'Delete'}</Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
}
