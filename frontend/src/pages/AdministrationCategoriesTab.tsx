import React, { useEffect, useState } from 'react';
import {
  Alert, Box, Button, Checkbox, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, IconButton,
  InputAdornment, LinearProgress, MenuItem, Stack, Table, TableBody, TableCell, TableContainer,
  TableHead, TablePagination, TableRow, TableSortLabel, TextField, Tooltip, Typography,
} from '@mui/material';
import { AddOutlined, CreateNewFolderOutlined, DeleteOutline, EditOutlined, SearchOutlined } from '@mui/icons-material';
import { useMutation } from '@apollo/client';
import CategoryDialog from '../components/CategoryDialog';
import { DELETE_CATEGORY } from '../graphql/mutations';

export interface CategoryRow {
  id: number; parent_id: number | null; number: string | null; code: string | null; name_si: string | null; name_en: string | null;
  name_ta: string | null; parent_code: string | null; slug: string; linked_count: number;
  description_en: string | null; description_si: string | null; description_ta: string | null; image_path: string | null; sort_order: number;
}
interface DeleteImpact { sub_categories: number; answers: number; submissions: number; questions: number; admin_rows: number }

// The shape CategoryDialog (shared with the Categories page) expects.
const toDialogCategory = (c: CategoryRow) => ({
  id: String(c.id), slug: c.slug, code: c.code, number: c.number, nameEn: c.name_en, nameSi: c.name_si, nameTa: c.name_ta,
  descriptionEn: c.description_en, descriptionSi: c.description_si, descriptionTa: c.description_ta,
  imagePath: c.image_path, sortOrder: c.sort_order, parentCode: c.parent_code,
});
const label = (c: CategoryRow) => [c.number, c.name_en || c.name_si].filter(Boolean).join(' ');
type SortKey = 'number' | 'code' | 'name_si' | 'name_en' | 'name_ta' | 'parent_code' | 'linked_count';

const columns: { key: SortKey; label: string; width?: number; align?: 'right' }[] = [
  { key: 'number', label: 'Number', width: 150 }, { key: 'code', label: 'Code', width: 90 },
  { key: 'name_si', label: 'Sinhala' }, { key: 'name_en', label: 'English' }, { key: 'name_ta', label: 'Tamil' },
  { key: 'parent_code', label: 'Parent', width: 130 }, { key: 'linked_count', label: 'Admin rows', width: 120, align: 'right' },
];

interface Props {
  request: (path: string, init?: RequestInit) => Promise<any>;
  enabled: boolean;
  // Show the Administration rows linked to this category.
  onShowRows: (category: CategoryRow) => void;
}

// All categories in the same table style as the Administration rows, with how many rows link to each.
export default function AdministrationCategoriesTab({ request, enabled, onShowRows }: Props) {
  const [rows, setRows] = useState<CategoryRow[]>([]);
  const [total, setTotal] = useState(0);
  const [summary, setSummary] = useState<{ categories: number; linked: number; rows_linked: number } | null>(null);
  const [page, setPage] = useState(0);
  const [perPage, setPerPage] = useState(25);
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [links, setLinks] = useState('');
  const [sort, setSort] = useState<SortKey>('number');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [reloadKey, setReloadKey] = useState(0);
  // Add / edit use the same dialog as the Categories page.
  const [dialog, setDialog] = useState<{ category?: CategoryRow; parent?: CategoryRow } | null>(null);
  const [deleting, setDeleting] = useState<CategoryRow | null>(null);
  const [impact, setImpact] = useState<DeleteImpact | null>(null);
  const [understood, setUnderstood] = useState(false);
  const [busy, setBusy] = useState(false);
  const [deleteCategory] = useMutation(DELETE_CATEGORY);

  useEffect(() => {
    const timer = setTimeout(() => { setQuery(search.trim()); setPage(0); }, 350);
    return () => clearTimeout(timer);
  }, [search]);

  useEffect(() => {
    if (!enabled) return;
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page + 1), per_page: String(perPage), sort, dir });
    if (query) params.set('q', query);
    if (links) params.set('links', links);
    setLoading(true); setError('');
    request(`/categories?${params}`, { signal: controller.signal })
      .then(result => { setRows(result.data); setTotal(result.total); setSummary(result.summary); })
      .catch(reason => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Unable to load categories.'); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [enabled, request, page, perPage, query, links, sort, dir, reloadKey]);

  const openDelete = (c: CategoryRow) => {
    setDeleting(c); setImpact(null); setUnderstood(false);
    request(`/categories/${c.id}/delete-impact`).then(setImpact)
      .catch(reason => { setDeleting(null); setError(reason instanceof Error ? reason.message : 'Unable to check this category.'); });
  };
  // Deleting removes sub-categories and their answers / submissions, so that has to be confirmed explicitly.
  const losesData = !!impact && (impact.sub_categories > 0 || impact.answers > 0 || impact.submissions > 0);

  async function confirmDelete() {
    if (!deleting) return;
    setBusy(true); setError('');
    try {
      await deleteCategory({ variables: { id: String(deleting.id) } });
      setNotice(`Deleted ${label(deleting)}${impact?.sub_categories ? ` and ${impact.sub_categories.toLocaleString()} sub-categories` : ''}.`);
      setDeleting(null); setReloadKey(key => key + 1);
    } catch (reason: any) {
      setError(reason?.graphQLErrors?.[0]?.message || reason?.message || 'Unable to delete.');
    } finally { setBusy(false); }
  }

  const sortBy = (key: SortKey) => {
    if (sort === key) setDir(dir === 'asc' ? 'desc' : 'asc'); else { setSort(key); setDir(key === 'linked_count' ? 'desc' : 'asc'); }
    setPage(0);
  };

  return (
    <Box>
      {summary && (
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>
          {summary.categories.toLocaleString()} categories. {summary.linked.toLocaleString()} have Administration rows linked
          ({summary.rows_linked.toLocaleString()} rows); {(summary.categories - summary.linked).toLocaleString()} have none.
        </Typography>
      )}
      {notice && <Alert severity="success" sx={{ mb: 1.5 }} onClose={() => setNotice('')}>{notice}</Alert>}
      {error && <Alert severity="error" sx={{ mb: 1.5 }} onClose={() => setError('')}>{error}</Alert>}
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <TextField size="small" placeholder="Search number (1.1.10 shows it and everything under it), code or name..." value={search}
          onChange={e => setSearch(e.target.value)} sx={{ flex: 1 }}
          InputProps={{ startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />
        <TextField select size="small" label="Admin rows" value={links} onChange={e => { setLinks(e.target.value); setPage(0); }} sx={{ minWidth: 200 }}>
          <MenuItem value="">All categories</MenuItem>
          <MenuItem value="linked">With Administration rows</MenuItem>
          <MenuItem value="unlinked">Without Administration rows</MenuItem>
        </TextField>
        <Button variant="contained" startIcon={<AddOutlined />} onClick={() => setDialog({})}>Add category</Button>
      </Stack>

      {loading && <LinearProgress sx={{ mb: 1 }} />}
      <TableContainer sx={{ maxHeight: '65vh' }}>
        <Table size="small" stickyHeader>
          <TableHead>
            <TableRow>
              {columns.map(column => (
                <TableCell key={column.key} align={column.align} sx={{ minWidth: column.width, fontWeight: 600 }}>
                  <TableSortLabel active={sort === column.key} direction={sort === column.key ? dir : 'asc'} onClick={() => sortBy(column.key)}>{column.label}</TableSortLabel>
                </TableCell>
              ))}
              <TableCell align="right" sx={{ fontWeight: 600 }}>Actions</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {rows.map(row => (
              <TableRow key={row.id} hover>
                <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.number ?? <Typography variant="caption" color="text.secondary">{row.slug}</Typography>}</TableCell>
                <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.code}</TableCell>
                <TableCell>{row.name_si}</TableCell>
                <TableCell>{row.name_en}</TableCell>
                <TableCell>{row.name_ta}</TableCell>
                <TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>{row.parent_code}</TableCell>
                <TableCell align="right">
                  {row.linked_count > 0
                    ? <Button size="small" onClick={() => onShowRows(row)}>{row.linked_count.toLocaleString()} rows</Button>
                    : <Typography variant="caption" color="text.secondary">none</Typography>}
                </TableCell>
                <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                  <Tooltip title="Edit"><IconButton size="small" onClick={() => setDialog({ category: row })}><EditOutlined fontSize="small" /></IconButton></Tooltip>
                  <Tooltip title="Add sub-category"><IconButton size="small" onClick={() => setDialog({ parent: row })}><CreateNewFolderOutlined fontSize="small" /></IconButton></Tooltip>
                  <Tooltip title="Delete"><IconButton size="small" color="error" onClick={() => openDelete(row)}><DeleteOutline fontSize="small" /></IconButton></Tooltip>
                </TableCell>
              </TableRow>
            ))}
            {!loading && rows.length === 0 && (
              <TableRow><TableCell colSpan={columns.length + 1} align="center" sx={{ py: 5, color: 'text.secondary' }}>No categories match your search.</TableCell></TableRow>
            )}
          </TableBody>
        </Table>
      </TableContainer>
      <TablePagination component="div" count={total} page={page} rowsPerPage={perPage} rowsPerPageOptions={[25, 50, 100]}
        onPageChange={(_, value) => setPage(value)} onRowsPerPageChange={e => { setPerPage(parseInt(e.target.value, 10)); setPage(0); }} />

      {dialog && (
        <CategoryDialog open onClose={() => { setDialog(null); setReloadKey(key => key + 1); }}
          category={dialog.category ? toDialogCategory(dialog.category) : undefined}
          parentId={dialog.parent ? String(dialog.parent.id) : undefined} parentSlug={dialog.parent?.slug} />
      )}

      <Dialog open={deleting !== null} onClose={() => !busy && setDeleting(null)} maxWidth="sm" fullWidth>
        <DialogTitle>Delete category {deleting && label(deleting)}?</DialogTitle>
        <DialogContent>
          {!impact ? <LinearProgress /> : (
            <Stack spacing={1}>
              <Typography variant="body2">This cannot be undone. Deleting it also:</Typography>
              <Typography variant="body2" component="ul" sx={{ pl: 2, m: 0 }}>
                <li>deletes <b>{impact.sub_categories.toLocaleString()}</b> sub-categories under it</li>
                <li>deletes <b>{impact.answers.toLocaleString()}</b> village answers and <b>{impact.submissions.toLocaleString()}</b> submissions saved on them</li>
                <li>leaves <b>{impact.questions.toLocaleString()}</b> questions without a category</li>
                <li>unlinks <b>{impact.admin_rows.toLocaleString()}</b> Administration rows (the rows themselves stay)</li>
              </Typography>
              {losesData && (
                <FormControlLabel control={<Checkbox checked={understood} onChange={e => setUnderstood(e.target.checked)} />}
                  label="I understand the sub-categories, answers and submissions above are deleted too." />
              )}
            </Stack>
          )}
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setDeleting(null)} disabled={busy}>Cancel</Button>
          <Button color="error" variant="contained" onClick={confirmDelete} disabled={busy || !impact || (losesData && !understood)}>
            {busy ? 'Deleting...' : 'Delete'}
          </Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
}
