import React, { useCallback, useEffect, useState } from 'react';
import {
  Alert, Box, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Grid, IconButton, InputAdornment,
  LinearProgress, MenuItem, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TablePagination, TableRow,
  TableSortLabel, Tab, Tabs, TextField, Tooltip, Typography,
} from '@mui/material';
import { AddOutlined, DeleteOutline, EditOutlined, FileDownloadOutlined, RefreshOutlined, SearchOutlined, VerifiedOutlined } from '@mui/icons-material';
import { useAuth } from '../auth/AuthProvider';
import AdministrationCategoriesTab, { CategoryRow } from './AdministrationCategoriesTab';

interface Row {
  id: number; section: string; category: string | null; province: string | null; district: string | null; ds: string | null; ccode: string | null; code: string | null; name_si: string | null; name_en: string | null; name_ta: string | null;
  geo_level: string | null; level: string | null; parent: string | null; extra_1: string | null; extra_2: string | null; extra_3: string | null;
  extra_4: string | null; excel_row: number | null;
  ceycode: string | null; parent_ceycode: string | null; verification_status: string | null;
  verified_by_name: string | null; verified_at: string | null;
  category_id: number | null; category_number: string | null; category_name: string | null;
}
// CEYCODE fields come from the CEYCODE workbook and are shown read-only.
// category_number is the linked category; left blank, the server links the row automatically.
type FormFields = Omit<Row, 'id' | 'excel_row' | 'ceycode' | 'parent_ceycode' | 'category_id' | 'category_name' | 'verified_by_name' | 'verified_at'>;
// Pending / Needs Review come from the CEYCODE workbook; admins mark rows Verified after checking them.
const STATUSES = ['Pending', 'Needs Review', 'Verified'];
const emptyForm: FormFields = { section: '', category: '', province: '', district: '', ds: '', ccode: '', code: '', name_si: '', name_en: '', name_ta: '', geo_level: '', level: '', parent: '', extra_1: '', extra_2: '', extra_3: '', extra_4: '', category_number: '', verification_status: '' };
const fieldLabels: Record<keyof FormFields, string> = {
  section: 'Section', category: 'Category', province: 'Province', district: 'District', ds: 'DS', ccode: 'CCODE', code: 'Code', name_si: 'Name (Sinhala)', name_en: 'Name (English)', name_ta: 'Name (Tamil)',
  geo_level: 'Geo level', level: 'Level', parent: 'Parent', extra_1: 'Extra 1', extra_2: 'Extra 2', extra_3: 'Extra 3', extra_4: 'Extra 4',
  category_number: 'Linked category number', verification_status: 'Status',
};
const columns: { key: keyof Row; label: string; width?: number; sortable?: false }[] = [
  { key: 'section', label: 'Section', width: 110 }, { key: 'category', label: 'Category', width: 100 }, { key: 'category_number', label: 'Linked category', width: 200, sortable: false }, { key: 'ceycode', label: 'CEYCODE', width: 110 }, { key: 'ccode', label: 'CCODE', width: 150 }, { key: 'code', label: 'Code', width: 100 },
  { key: 'name_si', label: 'Sinhala' }, { key: 'name_en', label: 'English' }, { key: 'name_ta', label: 'Tamil' },
  { key: 'province', label: 'Province', width: 120 }, { key: 'district', label: 'District', width: 110 }, { key: 'ds', label: 'DS', width: 130 },
  { key: 'level', label: 'Level', width: 80 }, { key: 'geo_level', label: 'Geo level', width: 130 }, { key: 'parent', label: 'Parent', width: 130 },
  { key: 'parent_ceycode', label: 'Parent CEYCODE', width: 130 }, { key: 'verification_status', label: 'Status', width: 120 },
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
  const [status, setStatus] = useState('');
  const [tab, setTab] = useState(0);
  // Show only the rows linked to one category (picked in the Categories tab).
  const [linkedTo, setLinkedTo] = useState<{ id: number; label: string } | null>(null);
  const [sort, setSort] = useState<keyof Row>('excel_row');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');
  const [sections, setSections] = useState<{ section: string; count: number }[]>([]);
  const [levels, setLevels] = useState<string[]>([]);
  const [categories, setCategories] = useState<{ category: string; count: number }[]>([]);
  const [statuses, setStatuses] = useState<{ status: string; count: number }[]>([]);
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
  const [exporting, setExporting] = useState(false);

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
    try { const result = await request('/filters'); setSections(result.sections); setLevels(result.levels); setCategories(result.categories ?? []); setStatuses(result.statuses ?? []); setAllCount(result.total); }
    catch { /* the table still works without filter options */ }
  }, [request]);

  useEffect(() => { if (isAuthenticated) void loadFilters(); }, [isAuthenticated, loadFilters, reloadKey]);

  useEffect(() => {
    if (!isAuthenticated || tab !== 0) return;
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page + 1), per_page: String(perPage), sort, dir });
    if (query) params.set('q', query);
    if (section) params.set('section', section);
    if (level) params.set('level', level);
    if (category) params.set('category', category);
    if (status) params.set('status', status);
    if (linkedTo) params.set('category_id', String(linkedTo.id));
    setLoading(true); setError('');
    request(`?${params}`, { signal: controller.signal })
      .then(result => { setRows(result.data); setTotal(result.total); setSelected([]); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Unable to load rows.'); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [isAuthenticated, request, page, perPage, query, section, level, category, status, linkedTo, sort, dir, reloadKey, tab]);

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

  // Excel of exactly what the table shows: the same search, filters and sort, all pages, every column.
  async function exportExcel() {
    setExporting(true); setError('');
    try {
      const params = new URLSearchParams({ sort, dir });
      if (query) params.set('q', query);
      if (section) params.set('section', section);
      if (level) params.set('level', level);
      if (category) params.set('category', category);
      if (status) params.set('status', status);
      if (linkedTo) params.set('category_id', String(linkedTo.id));
      const token = await getToken();
      if (!token) throw new Error('Your session has expired. Sign in again.');
      const response = await fetch(`/api/admin/administrations/export?${params}`, { headers: { Authorization: `Bearer ${token}` } });
      if (!response.ok) {
        const result = await response.json().catch(() => ({}));
        throw new Error(result.message || 'The export failed. Try again.');
      }
      const name = /filename="?([^";]+)"?/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? 'administration_data.xlsx';
      const url = URL.createObjectURL(await response.blob());
      const link = document.createElement('a');
      link.href = url; link.download = name; document.body.appendChild(link); link.click(); link.remove();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
      setNotice(`Exported ${total.toLocaleString()} rows to ${name}.`);
    } catch (reason) { setError(reason instanceof Error ? reason.message : 'The export failed.'); }
    finally { setExporting(false); }
  }

  // Set the status of the ticked rows (Mark as Verified / Set Pending / Needs Review).
  async function setStatusOf(ids: number[], next: string) {
    setSaving(true); setError('');
    try {
      const result = await request('/bulk-status', { method: 'POST', body: JSON.stringify({ ids, status: next }) });
      setNotice(`${result.changed} row${result.changed === 1 ? '' : 's'} set to ${next}.${result.already ? ` ${result.already} already were.` : ''}`);
      setReloadKey(key => key + 1);
    } catch (reason) { setError(reason instanceof Error ? reason.message : 'Unable to change the status.'); }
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
  const showRowsOf = (c: CategoryRow) => {
    setLinkedTo({ id: c.id, label: [c.number, c.name_en || c.name_si].filter(Boolean).join(' ') });
    setSearch(''); setQuery(''); setSection(''); setLevel(''); setCategory(''); setStatus(''); setPage(0); setTab(0);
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
        <Tabs value={tab} onChange={(_, value) => setTab(value)} sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
          <Tab label="Admin rows" />
          <Tab label="Categories" />
        </Tabs>
        {tab === 1 ? <AdministrationCategoriesTab request={request} enabled={isAuthenticated} onShowRows={showRowsOf} /> : <>
        <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
          <TextField size="small" placeholder="Search name, CEYCODE, CCODE, code, province, district, DS..." value={search} onChange={e => setSearch(e.target.value)} sx={{ flex: 1 }}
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
          <TextField select size="small" label="Status" value={status} onChange={e => { setStatus(e.target.value); setPage(0); }} sx={{ minWidth: 150 }}>
            <MenuItem value="">All statuses</MenuItem>
            {statuses.map(s => <MenuItem key={s.status} value={s.status}>{s.status} ({s.count.toLocaleString()})</MenuItem>)}
            <MenuItem value="(none)">No CEYCODE</MenuItem>
          </TextField>
          <Tooltip title="Reload"><IconButton onClick={() => setReloadKey(key => key + 1)}><RefreshOutlined /></IconButton></Tooltip>
          <Tooltip title={`Download the ${total.toLocaleString()} rows shown (all pages, every column) as an Excel file`}>
            <span><Button variant="outlined" startIcon={<FileDownloadOutlined />} onClick={exportExcel} disabled={exporting || total === 0} sx={{ whiteSpace: 'nowrap', height: '100%' }}>
              {exporting ? 'Exporting...' : 'Export Excel'}
            </Button></span>
          </Tooltip>
          <Button variant="contained" startIcon={<AddOutlined />} onClick={() => openEditor('new')}>Add row</Button>
        </Stack>

        {linkedTo && (
          <Chip color="primary" label={`Linked to category ${linkedTo.label}`} onDelete={() => { setLinkedTo(null); setPage(0); }} sx={{ mb: 1.5, maxWidth: '100%' }} />
        )}

        {selected.length > 0 && (
          <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5, p: 1, borderRadius: 2, bgcolor: 'action.hover' }}>
            <Typography variant="body2" sx={{ flex: 1 }}>{selected.length} selected</Typography>
            <Button size="small" onClick={() => setSelected([])}>Clear</Button>
            <Button size="small" variant="contained" color="success" startIcon={<VerifiedOutlined />} disabled={saving} onClick={() => setStatusOf(selected, 'Verified')}>Mark as Verified</Button>
            <Button size="small" variant="outlined" disabled={saving} onClick={() => setStatusOf(selected, 'Pending')}>Set Pending</Button>
            <Button size="small" variant="outlined" color="warning" disabled={saving} onClick={() => setStatusOf(selected, 'Needs Review')}>Needs Review</Button>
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
                    {column.sortable === false ? column.label
                      : <TableSortLabel active={sort === column.key} direction={sort === column.key ? dir : 'asc'} onClick={() => sortBy(column.key)}>{column.label}</TableSortLabel>}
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
                  <TableCell>{row.category_number && <>
                    <Typography component="div" sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.category_number}</Typography>
                    <Typography component="div" variant="caption" color="text.secondary">{row.category_name}</Typography>
                  </>}</TableCell>
                  <TableCell sx={{ fontFamily: 'monospace', fontSize: 12, fontWeight: 600 }}>{row.ceycode}</TableCell>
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
                  <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.parent_ceycode}</TableCell>
                  <TableCell>{row.verification_status && (
                    <Tooltip title={row.verification_status === 'Verified' && row.verified_at
                      ? `Verified by ${row.verified_by_name ?? 'an admin'} on ${new Date(row.verified_at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })}` : ''}>
                      <Chip size="small" variant={row.verification_status === 'Verified' ? 'filled' : 'outlined'} label={row.verification_status}
                        color={row.verification_status === 'Needs Review' ? 'warning' : row.verification_status === 'Verified' ? 'success' : 'default'} />
                    </Tooltip>
                  )}</TableCell>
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
        </>}
      </Paper>

      <Dialog open={editing !== null} onClose={() => !saving && setEditing(null)} fullWidth maxWidth="md">
        <form onSubmit={save}>
          <DialogTitle>{editing === 'new' ? 'Add row' : `Edit row${editing?.ceycode ? ` ${editing.ceycode}` : ''}${editing?.excel_row ? ` (Excel row ${editing.excel_row})` : ''}`}</DialogTitle>
          <DialogContent>
            {formError && <Alert severity="error" sx={{ mb: 2 }}>{formError}</Alert>}
            <Grid container spacing={2} sx={{ mt: 0 }}>
              {(Object.keys(emptyForm) as (keyof FormFields)[]).map(key => (
                <Grid item xs={12} sm={key.startsWith('name_') || key === 'extra_1' || key === 'parent' ? 12 : 6} key={key}>
                  {key === 'section' ? (
                    <TextField select required fullWidth size="small" label={fieldLabels[key]} value={form.section} onChange={e => setForm({ ...form, section: e.target.value })}>
                      {sections.map(s => <MenuItem key={s.section} value={s.section}>{s.section}</MenuItem>)}
                    </TextField>
                  ) : key === 'verification_status' ? (
                    <TextField select fullWidth size="small" label={fieldLabels[key]} value={form.verification_status ?? ''}
                      helperText={editing !== 'new' && editing?.verification_status === 'Verified' && editing.verified_at
                        ? `Verified by ${editing.verified_by_name ?? 'an admin'} on ${new Date(editing.verified_at).toLocaleDateString()}` : 'Set Verified after checking the row is correct.'}
                      onChange={e => setForm({ ...form, verification_status: e.target.value })}>
                      <MenuItem value="">None</MenuItem>
                      {STATUSES.map(s => <MenuItem key={s} value={s}>{s}</MenuItem>)}
                    </TextField>
                  ) : key === 'level' ? (
                    <TextField select fullWidth size="small" label={fieldLabels[key]} value={form.level ?? ''} onChange={e => setForm({ ...form, level: e.target.value })}>
                      <MenuItem value="">None</MenuItem>
                      {levels.map(l => <MenuItem key={l} value={l}>{l}</MenuItem>)}
                    </TextField>
                  ) : (
                    <TextField fullWidth size="small" label={fieldLabels[key]} value={form[key] ?? ''} multiline={key.startsWith('name_')}
                      disabled={isGnRow && (key === 'province' || key === 'district' || key === 'ds')}
                      helperText={key === 'category_number' ? 'Leave blank to link automatically (places by level, trees by name, others by number).'
                        : isGnRow && key === 'province' ? 'Province, District and DS are filled from the CCODE on save.'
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
