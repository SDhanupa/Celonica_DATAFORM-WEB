import React, { useEffect, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, AlertTitle, Autocomplete, Box, Breadcrumbs, Button, Chip, CircularProgress, Link, Paper, Stack, TableCell, TableSortLabel, TextField, Tooltip, Typography } from '@mui/material';
import { AreaResult, GeoLevel, LEVEL_LABEL, Option, optionLabel, useNdiApi } from './api';
import { label, nameOf, num, pct, t, unitLabel } from './i18n';

export { day, money, num, pct, when } from './i18n';

/** Pick the name in the user's language, falling back to English. */
export const useName = () => nameOf;

export const fmt = (value: number | null | undefined, unit?: string | null, valueType?: string) => {
  if (value === null || value === undefined) return '—';
  if (valueType === 'percent' || unit === '%') return pct(value);
  const n = num(value, Math.abs(value) < 100 ? 2 : 0);
  return unit ? `${n} ${unitLabel(unit)}` : n;
};

// What a state means at a glance; the words come from the shared label list.
const COLOR: Record<string, 'success' | 'info' | 'warning' | 'error' | 'primary'> = Object.fromEntries(([
  ['success', ['officially_verified', 'approved', 'verified', 'active', 'accepted', 'fulfilled', 'completed', 'achieved', 'on_track', 'implemented', 'confirmed', 'added', 'done', 'ok', 'received', 'improving', 'satisfactory', 'in_place', 'answered', 'in_force']],
  ['info', ['community_verified', 'community_validated', 'in_progress', 'committed', 'running', 'converted']], ['primary', ['expert_verified']],
  ['warning', ['unverified', 'pending', 'proposed', 'submitted', 'open', 'delayed', 'paused', 'moderate', 'awaiting_verification', 'stale', 'elevated', 'needs_improvement', 'partly_active', 'returned', 'suspended']],
  ['error', ['rejected', 'needs_correction', 'declined', 'off_track', 'regressing', 'worsening', 'failed', 'high', 'critical', 'unsatisfactory']],
] as const).flatMap(([color, codes]) => codes.map(c => [c, color])));
export const statusLabel = (s: string, group?: string) => label(s, group);
/** A stored code in words. */
export const human = (s: string | null | undefined, group?: string) => label(s, group);
// Colour is never the only signal: every chip carries its text.
export const StatusChip: React.FC<{ status: string; size?: 'small' | 'medium'; group?: string }> = ({ status, size = 'small', group }) =>
  <Chip size={size} variant="outlined" color={COLOR[status] ?? 'default'} label={label(status, group)} />;

export const AccessChip: React.FC<{ level: string }> = ({ level }) =>
  level === 'public' ? null : <Chip size="small" variant="outlined" label={label(level)} />;

export const MappingBadge: React.FC<{ relation: string; status: string; relevance?: string }> = ({ relation, status, relevance }) => (
  <Stack direction="row" spacing={0.5} useFlexGap flexWrap="wrap">
    <Chip size="small" label={relevance ? t('{0} link, {1} relevance', [label(relation), label(relevance).toLowerCase()]) : t('{0} link', [label(relation)])} />
    {status !== 'approved' && <StatusChip status={status} />}
  </Stack>
);

/** "Good 12 · Poor 3": how many divisions gave each answer, most frequent first. */
export const shares = (distribution: Record<string, number>, options?: Option[] | string | null) => {
  const list: Option[] = typeof options === 'string' ? JSON.parse(options) : options ?? [];
  return Object.entries(distribution).sort((a, b) => b[1] - a[1]).map(([k, v]) => { const o = list.find(x => x.value === k); return `${o ? optionLabel(o) : label(k)} ${num(v)}`; }).join(' · ');
};

/** Why a value is not shown; never rendered as zero. */
export const DataState: React.FC<{ result: AreaResult | null | undefined; unit?: string | null; valueType?: string; dense?: boolean; options?: Option[] | string | null }> = ({ result, unit, valueType, dense, options }) => {
  if (!result || result.state === 'no_data' || result.state === 'not_applicable') {
    const reason = label(result?.state === 'not_applicable' ? 'not_applicable' : result?.reason ?? 'no_data');
    return <Typography variant="body2" color="text.secondary">{dense ? reason : t('{0}: this area has no figure for the period.', [reason])}</Typography>;
  }
  if (result.state === 'restricted') return <Typography variant="body2" color="text.secondary">{dense ? label('restricted') : t('Restricted: outside your access scope.')}</Typography>;
  if (result.distribution) return <Typography variant="body2">{shares(result.distribution, options)}</Typography>;
  return <Typography variant={dense ? 'body2' : 'h5'}>{fmt(result.value ?? null, unit, valueType)}</Typography>;
};

/** Coverage and verification beside every statistic (UI spec §12 KPI card). */
export const Quality: React.FC<{ result: AreaResult | null | undefined }> = ({ result }) => {
  if (!result || result.state !== 'value') return null;
  return (
    <Typography variant="caption" color="text.secondary" component="div">
      {[t('{0} of {1} GN divisions reporting ({2})', [num(result.sample_size), num(result.expected_units), pct(result.coverage_pct)]), result.na_units ? t('not applicable in {0}', [num(result.na_units)]) : '',
        result.denominator ? t('{0} of {1}', [num(result.numerator), num(result.denominator)]) : '', result.verified_share !== null && result.verified_share !== undefined ? t('{0} verified', [pct(result.verified_share)]) : '',
        result.method ? label(result.method, 'rule') : ''].filter(Boolean).join(' · ')}
    </Typography>
  );
};

export const Kpi: React.FC<{ label: string; value: React.ReactNode; note?: React.ReactNode; onClick?: () => void }> = ({ label: title, value, note, onClick }) => (
  <Paper variant="outlined" onClick={onClick} {...(onClick ? { component: 'button', type: 'button' } as object : {})} sx={{ p: 2.25, height: '100%', width: '100%', display: 'block', textAlign: 'left', font: 'inherit', color: 'inherit', cursor: onClick ? 'pointer' : 'default', '&:hover': onClick ? { borderColor: 'primary.main' } : undefined }}>
    <Typography variant="body2" color="text.secondary">{title}</Typography>
    <Typography sx={{ fontSize: { xs: 24, sm: 28 }, fontWeight: 600, mt: 0.5, lineHeight: 1.2, fontVariantNumeric: 'tabular-nums', overflowWrap: 'anywhere' }}>{value}</Typography>
    {note && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 0.5 }}>{note}</Typography>}
  </Paper>
);

export const Loading: React.FC = () => <Box sx={{ display: 'flex', justifyContent: 'center', py: 6 }}><CircularProgress size={28} /></Box>;
export const ErrorNote: React.FC<{ error: string }> = ({ error }) => error ? <Alert severity="error" sx={{ my: 2 }}>{error}</Alert> : null;

/**
 * Why something could not be shown (guideline §18): no permission is said as such and offers no retry, since trying again
 * changes nothing; a network or server failure offers to try again.
 */
export const LoadProblem: React.FC<{ error: string; status: number; onRetry: () => void; action?: React.ReactNode }> = ({ error, status, onRetry, action }) => status === 403
  ? <Alert severity="warning"><AlertTitle>{t('Permission denied')}</AlertTitle>{t('You do not have permission to see this. Ask your data steward for access.')}</Alert>
  : <Alert severity="error" action={action ?? <Button color="inherit" size="small" onClick={onRetry}>{t('Try again')}</Button>}>{error}</Alert>;

/** The top of every screen: where you are, what this is, and its main action (UI/UX §3). */
export const PageHead: React.FC<{ title: string; here?: string; note?: React.ReactNode; crumbs?: [string, string?][]; children?: React.ReactNode }> = ({ title, here = title, note, crumbs = [], children }) => (
  <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'flex-end' }} justifyContent="space-between" className="ndi-noprint" sx={{ mb: 3 }}>
    <Box sx={{ minWidth: 0 }}>
      <Breadcrumbs aria-label={t('You are here')} sx={{ mb: 0.5, fontSize: 13 }}>
        <Link component={RouterLink} to="/ndi" underline="hover" variant="body2">{t('Home')}</Link>
        {crumbs.map(([text, to], i) => to ? <Link key={i} component={RouterLink} to={to} underline="hover" variant="body2">{text}</Link> : <Typography key={i} variant="body2" color="text.secondary">{text}</Typography>)}
        <Typography variant="body2" color="text.primary" aria-current="page">{here}</Typography>
      </Breadcrumbs>
      <Typography variant="h4" component="h1">{title}</Typography>
      {note && <Typography color="text.secondary" sx={{ mt: 0.5, maxWidth: '75ch' }}>{note}</Typography>}
    </Box>
    {children && <Stack direction="row" sx={{ gap: 1, flexWrap: 'wrap', flexShrink: 0 }}>{children}</Stack>}
  </Stack>
);

export const Section: React.FC<{ title: string; action?: React.ReactNode; children: React.ReactNode }> = ({ title, action, children }) => (
  <Paper variant="outlined" sx={{ p: { xs: 2, md: 2.5 }, mb: 2.5 }}>
    <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ mb: 1.5, gap: 1, flexWrap: 'wrap' }}>
      <Typography variant="h5" component="h2">{title}</Typography>
      {action}
    </Stack>
    {children}
  </Paper>
);

export interface GeoOption { level: GeoLevel; code: string; name_en: string; name_si?: string | null; name_ta?: string | null; parent_name?: string | null; ccode?: string | null }

/** Search a GN, DS, district or province by name (any language), P-code or CCODE. */
export const GeoPicker: React.FC<{ value: GeoOption | null; onChange: (v: GeoOption | null) => void; label?: string; onlyGn?: boolean; size?: 'small' | 'medium' }> = ({ value, onChange, label: title, onlyGn, size = 'small' }) => {
  const api = useNdiApi();
  const name = useName();
  const [input, setInput] = useState('');
  const [options, setOptions] = useState<GeoOption[]>([]);
  const [loading, setLoading] = useState(false);
  useEffect(() => {
    const q = input.trim();
    if (q.length < 2) { setOptions([]); return; }
    const timer = setTimeout(() => {
      setLoading(true);
      api<GeoOption[]>(`/geo/search?q=${encodeURIComponent(q)}`).then(rows => setOptions(onlyGn ? rows.filter(r => r.level === 'gn') : rows)).catch(() => setOptions([])).finally(() => setLoading(false));
    }, 300);
    return () => clearTimeout(timer);
  }, [api, input, onlyGn]);
  return (
    <Autocomplete size={size} value={value} options={options} loading={loading} filterOptions={x => x}
      isOptionEqualToValue={(a, b) => a.level === b.level && a.code === b.code}
      getOptionLabel={o => `${name(o)} (${LEVEL_LABEL[o.level]})`}
      onChange={(_, v) => onChange(v)} onInputChange={(_, v) => setInput(v)}
      renderOption={(props, o) => (
        <li {...props} key={`${o.level}-${o.code}`}>
          <Box><Typography variant="body2">{name(o)}</Typography>
            <Typography variant="caption" color="text.secondary">{LEVEL_LABEL[o.level]} · {o.code}{o.ccode ? ` · ${o.ccode}` : ''}{o.parent_name ? ` · ${o.parent_name}` : ''}</Typography></Box>
        </li>
      )}
      noOptionsText={input.trim().length < 2 ? t('Type at least 2 characters') : t('Nothing found')}
      renderInput={params => <TextField {...params} label={title ?? t('Area')} placeholder={t('Name, P-code or CCODE')} />} sx={{ minWidth: 260 }} />
  );
};

export const Hint: React.FC<{ title: string; children: React.ReactElement }> = ({ title, children }) => <Tooltip title={title} arrow>{children}</Tooltip>;

/** Prev/next for a Laravel paginator. */
export const Pager: React.FC<{ page: { current_page: number; last_page: number; total: number } | null | undefined; onPage: (p: number) => void }> = ({ page, onPage }) =>
  !page || page.last_page <= 1 ? null : (
    <Stack direction="row" spacing={1} alignItems="center" justifyContent="flex-end" sx={{ mt: 1.5 }}>
      <Typography variant="body2" color="text.secondary">{t('Page {0} of {1} · {2} records', [page.current_page, page.last_page, num(page.total)])}</Typography>
      <Button size="small" disabled={page.current_page <= 1} onClick={() => onPage(page.current_page - 1)}>{t('Previous')}</Button>
      <Button size="small" disabled={page.current_page >= page.last_page} onClick={() => onPage(page.current_page + 1)}>{t('Next')}</Button>
    </Stack>
  );

/** Which column a list is sorted by: "name" upwards, "-name" downwards, '' in its own order. */
export interface Sorter { sort: string; by: (id: string) => void }
export const useSorter = (after?: () => void): Sorter => {
  const [sort, setSort] = useState('');
  return { sort, by: id => { setSort(sort === id ? `-${id}` : sort === `-${id}` ? '' : id); after?.(); } };
};
/** A column heading that sorts its list: once upwards, again downwards, a third time back to the list's own order. */
export const SortCell: React.FC<{ sorter: Sorter; id: string; align?: 'left' | 'right'; sx?: object; children: React.ReactNode }> = ({ sorter: { sort, by }, id, align, sx, children }) => {
  const down = sort === `-${id}`, active = down || sort === id;
  return <TableCell align={align} sx={sx} sortDirection={active ? (down ? 'desc' : 'asc') : false}><TableSortLabel active={active} direction={down ? 'desc' : 'asc'} onClick={() => by(id)}>{children}</TableSortLabel></TableCell>;
};
/** The same for a list that is loaded whole. Empty values come last either way. */
export const sorted = <T,>(rows: T[], { sort }: Sorter, columns: Record<string, (row: T) => string | number | null | undefined>): T[] => {
  const of = columns[sort.replace(/^-/, '')];
  if (!of) return rows;
  const way = sort.startsWith('-') ? -1 : 1;
  const empty = (v: unknown) => v === null || v === undefined || v === '';
  return [...rows].sort((a, b) => { const x = of(a), y = of(b); return empty(x) || empty(y) ? Number(empty(x)) - Number(empty(y)) : way * (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))); });
};

export const Empty: React.FC<{ children: React.ReactNode }> = ({ children }) =>
  <Typography variant="body2" color="text.secondary" sx={{ py: 3, textAlign: 'center' }}>{children}</Typography>;

/** Opens a stored file in a new tab, or saves it when the browser cannot show it. */
export function useEvidenceFile() {
  const api = useNdiApi();
  return async (e: { id: number; original_name: string }) => {
    const url = URL.createObjectURL(await (await api<Response>(`/evidence/${e.id}`)).blob());
    const a = Object.assign(document.createElement('a'), { href: url, download: e.original_name });
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
}
