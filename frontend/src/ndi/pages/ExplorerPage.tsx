import React, { useEffect, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { Alert, Box, Button, Chip, Drawer, IconButton, InputAdornment, List, ListItemButton, ListItemText, Paper, Stack, TextField, Typography, useMediaQuery, useTheme } from '@mui/material';
import { CloseOutlined, PlaceOutlined, SchemaOutlined, SearchOutlined } from '@mui/icons-material';
import { GeoLevel, LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { ErrorNote, GeoOption, LoadProblem, Loading, PageHead, useName } from '../ui';
import { label, num, t } from '../i18n';
import { useScope } from '../Scope';
import { toItem } from '../components/CardHead';
import ClassificationTree from '../components/ClassificationTree';
import { ComponentOverview } from '../components/ComponentGrid';
import DataCard, { FactorResponse, FactorRow, FoundItems } from '../components/DataCard';
import GeographyTree from '../components/GeographyTree';
import { Pick } from '../components/Pick';
import { cascade, rise } from '../motion';

interface Meta { sections: { section: string; count: number; unlinked: number }[]; total: number }

/** The search text, and the same text once the reader has stopped typing. */
const useSearch = () => {
  const [text, setText] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const timer = setTimeout(() => setQ(text.trim()), 300); return () => clearTimeout(timer); }, [text]);
  return { text, setText, q: text.trim() ? q : '' };
};

const SearchField: React.FC<{ value: string; title: string; placeholder: string; onChange: (v: string) => void }> = ({ value, title, placeholder, onChange }) => (
  <TextField fullWidth size="small" type="search" placeholder={placeholder} value={value} onChange={e => onChange(e.target.value)} inputProps={{ 'aria-label': title }} InputProps={{ startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />
);

/** A navigator: its heading and search stay in place, the list below them scrolls. */
const Panel: React.FC<{ title: string; search: React.ReactNode; grow: number; onClear?: () => void; onClose?: () => void; children: React.ReactNode }> = ({ title, search, grow, onClear, onClose, children }) => (
  <Paper variant="outlined" component="section" aria-label={title} sx={{ display: 'flex', flexDirection: 'column', flex: `${grow} 1 0`, minHeight: 0, border: onClose ? 0 : undefined }}>
    <Stack spacing={1} sx={{ p: 1.5, borderBottom: 1, borderColor: 'divider' }}>
      <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ minHeight: 30 }}>
        <Typography variant="subtitle2" component="h2">{title}</Typography>
        <Stack direction="row" alignItems="center">
          {onClear && <Button size="small" onClick={onClear}>{t('Clear')}</Button>}
          {onClose && <IconButton aria-label={t('Close')} onClick={onClose} edge="end"><CloseOutlined fontSize="small" /></IconButton>}
        </Stack>
      </Stack>
      {search}
    </Stack>
    <Box sx={{ flex: 1, minHeight: 0, overflowY: 'auto', overscrollBehavior: 'contain' }}>{children}</Box>
  </Paper>
);

/** Dimension one: the geography (guideline §4). */
const PlacePanel: React.FC<{ onPick: (level: GeoLevel, code: string) => void; onClear?: () => void; onClose?: () => void }> = ({ onPick, onClear, onClose }) => {
  const name = useName();
  const { text, setText, q } = useSearch();
  const found = useNdiQuery<GeoOption[]>(q.length >= 2 ? `/geo/search${qs({ q })}` : null);
  const pick = (level: GeoLevel, code: string) => { setText(''); onPick(level, code); };
  return (
    <Panel title={t('Geography')} grow={9} onClear={onClear} onClose={onClose} search={<SearchField value={text} title={t('Search for a place')} placeholder={t('Name, P-code or CCODE')} onChange={setText} />}>
      {q.length < 2 ? <GeographyTree onPick={pick} /> : <>
        <ErrorNote error={found.error} />
        {found.data ? <List dense disablePadding sx={cascade}>{found.data.map(o => <ListItemButton key={o.code} divider onClick={() => pick(o.level, o.code)}><ListItemText primary={name(o)} secondary={[LEVEL_LABEL[o.level], o.parent_name, o.code].filter(Boolean).join(' · ')} /></ListItemButton>)}</List> : found.loading && <Loading />}
        {found.data?.length === 0 && <Typography variant="body2" color="text.secondary" sx={{ p: 1.5 }}>{t('Nothing found')}</Typography>}
      </>}
    </Panel>
  );
};

/** Dimension two: the field or subject, in the master's own classification, Level 1 to 8 (guideline §5). */
const SubjectPanel: React.FC<{ meta: Meta | null; error: string; section: string; path: string[]; chosen?: FactorRow; onSection: (s: string) => void; onPick: (c: string) => void; onClear?: () => void; onClose?: () => void }> = ({ meta, error, section, path, chosen, onSection, onPick, onClear, onClose }) => {
  const name = useName();
  const { text, setText, q } = useSearch();
  const found = useNdiQuery<{ data: FactorRow[]; count: number }>(q ? `/factors${qs({ q, section })}` : null);
  const hits = found.data?.count ?? 0;
  return (
    <Panel title={t('Field / Subject')} grow={11} onClear={onClear} onClose={onClose} search={<>
      <SearchField value={text} title={t('Search Administration factors')} placeholder={t('Name, CEYCODE or code')} onChange={setText} />
      <Pick label={t('Component')} value={meta ? section : ''} empty={t('All components')} options={(meta?.sections ?? []).map(s => [s.section, `${label(s.section.toLowerCase())} (${num(s.count)})`] as [string, string])} onChange={onSection} />
    </>}>
      {meta?.total === 0 && <Alert severity="warning" sx={{ m: 1.5 }}>{t('The Administration master is empty. Import it first.')}</Alert>}
      <ErrorNote error={error || found.error} />
      {q ? <>
        <Typography variant="caption" color="text.secondary" role="status" sx={{ px: 1.5, py: 0.5, display: 'block' }}>{found.loading ? t('Searching…') : hits > 200 ? t('{0} found, the first 200 shown', [num(hits)]) : t('{0} found', [num(hits)])}</Typography>
        <List dense disablePadding key={q} sx={cascade}>{(found.data?.data ?? []).map(r => (
          <ListItemButton key={r.ceycode} selected={r.ceycode === path[path.length - 1]} onClick={() => onPick(r.ceycode)} sx={{ borderTop: 1, borderColor: 'divider' }}>
            <ListItemText primary={name(r) || r.ceycode} secondary={[r.ceycode, label(r.section.toLowerCase()), r.path?.length ? r.path.map(p => name(p) || p.ceycode).join(' › ') : '', r.aliases?.length ? t('also {0}', [r.aliases.join(', ')]) : ''].filter(Boolean).join(' · ')} />
          </ListItemButton>
        ))}</List>
      </> : meta && <ClassificationTree key={section} sections={meta.sections} only={section || undefined} path={path} section={chosen?.section} apart={(chosen?.cey_level ?? 1) > path.length} onOpen={onPick} />}
    </Panel>
  );
};

/**
 * Data Cards (client guideline §4–§5): two independent choices, the place and the subject, and the card that answers to both.
 * Each choice can be changed or removed without losing the other.
 */
const ExplorerPage: React.FC = () => {
  const { ceycode } = useParams();
  const navigate = useNavigate();
  const name = useName();
  const scope = useScope();
  const [params, setParams] = useSearchParams();
  const wide = useMediaQuery(useTheme().breakpoints.up('lg'));
  const [drawer, setDrawer] = useState<'place' | 'subject' | null>(null);
  const section = params.get('section') ?? '';
  const meta = useNdiQuery<Meta>('/factors');
  const factor = useNdiQuery<FactorResponse>(ceycode ? `/factors/${encodeURIComponent(ceycode)}` : null);
  // The answer for the previous item must not stand under the new one while that loads.
  const current = factor.data?.factor.ceycode === ceycode ? factor.data : null;
  const path = ceycode ? [...(current?.path ?? []).map(p => p.ceycode), ceycode] : [];
  const national = scope.level === 'national';

  const go = (item: string | undefined, change: Record<string, string | null>) => {
    const next = new URLSearchParams({ level: scope.level, code: scope.code, ...(params.get('tab') && item ? { tab: params.get('tab')! } : {}), ...(section ? { section } : {}) });
    Object.entries(change).forEach(([k, v]) => (v ? next.set(k, v) : next.delete(k)));
    navigate(`${item ? toItem(item) : '/ndi/explorer'}?${next}`);
    setDrawer(null);
  };
  const openItem = (c: string) => go(c, {});
  const setPlace = (level: GeoLevel, code: string) => { scope.setArea(level, code); setDrawer(null); };
  const setSection = (s: string) => setParams(p => { const next = new URLSearchParams(p); if (s) next.set('section', s); else next.delete('section'); return next; }, { replace: true });
  const place = scope.unit ? name(scope.unit) : '';
  const subject = current ? name(current.factor) || current.factor.ceycode : '';

  // Clear Geography (guideline §4) and its counterpart for the field; each leaves the other choice as it is.
  const places = (close?: () => void) => <PlacePanel onPick={setPlace} onClear={national ? undefined : () => setPlace('national', 'LK')} onClose={close} />;
  const subjects = (close?: () => void) => <SubjectPanel meta={meta.data} error={meta.error} section={section} path={path} chosen={current?.factor} onSection={setSection} onPick={openItem} onClear={ceycode || section ? () => go(undefined, { section: null }) : undefined} onClose={close} />;
  // A retired CEYCODE answers 410 with the code that replaced it (code versioning).
  const moved = /changed to (\S+?)\.?$/.exec(factor.error)?.[1];
  return (
    <Box>
      {!ceycode && <PageHead title={t('Data Cards')} note={t('Choose a geography and a field. The card shows only the records that match both.')} />}
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', lg: '288px minmax(0, 1fr)' }, gap: 2.5, alignItems: 'start' }}>
        {wide ? <Box sx={{ position: 'sticky', top: 80, height: 'calc(100dvh - 96px)', display: 'flex', flexDirection: 'column', gap: 1.5 }}>{places()}{subjects()}</Box> : (
          <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: 1 }}>
            {([['place', <PlaceOutlined key="p" />, t('Geography')], ['subject', <SchemaOutlined key="s" />, t('Field / Subject')]] as const).map(([key, icon, text]) => (
              <Button key={key} variant="outlined" startIcon={icon} aria-haspopup="dialog" onClick={() => setDrawer(key)} sx={{ minHeight: 44, lineHeight: 1.25 }}>{text}</Button>
            ))}
          </Box>
        )}
        {!wide && <Drawer open={!!drawer} onClose={() => setDrawer(null)} PaperProps={{ sx: { width: 'min(380px, 92vw)', display: 'flex' }, role: 'dialog', 'aria-label': drawer === 'place' ? t('Geography') : t('Field / Subject') }}>{drawer === 'place' ? places(() => setDrawer(null)) : subjects(() => setDrawer(null))}</Drawer>}
        <Box sx={{ minWidth: 0 }}>
          <Stack direction="row" aria-label={t('What is chosen')} role="group" sx={{ flexWrap: 'wrap', gap: 1, mb: 1.5, alignItems: 'center', minHeight: 32 }}>
            <Chip size="small" icon={<PlaceOutlined />} label={place ? `${place} (${LEVEL_LABEL[scope.level]})` : '…'} onDelete={national ? undefined : () => setPlace('national', 'LK')} />
            {section && <Chip size="small" label={label(section.toLowerCase())} onDelete={() => setSection('')} />}
            {ceycode && <Chip size="small" icon={<SchemaOutlined />} label={subject || ceycode} onDelete={() => go(undefined, {})} sx={{ maxWidth: '100%' }} />}
            {(!national || section || ceycode) && <Button size="small" onClick={() => go(undefined, { level: 'national', code: 'LK', section: null })}>{t('Reset all')}</Button>}
          </Stack>
          {ceycode ? current ? <DataCard key={`${ceycode}|${scope.code}`} factor={current} reloadFactor={factor.reload} />
            : <Paper variant="outlined" sx={{ p: 3, minHeight: 480 }}>{factor.error && !factor.loading ? <LoadProblem error={factor.error} status={factor.status} onRetry={factor.reload} action={moved ? <Button color="inherit" size="small" onClick={() => openItem(moved)}>{t('Open {0}', [moved])}</Button> : undefined} /> : <Loading />}</Paper>
            : (
              <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, display: 'flex', flexDirection: national && !section ? 'column-reverse' : 'column', gap: 4, ...rise }}>
                {scope.unit && <Box component="section">
                  <Typography variant="h6" component="h2" sx={{ fontWeight: 600, mb: 0.5 }}>{t('Recorded in {0}', [place])}</Typography>
                  <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('Items that residents confirmed there, or that have records. Open one to see its card.')}</Typography>
                  <FoundItems key={`${scope.code}|${section}`} area={scope.unit} section={section || undefined} field={section ? label(section.toLowerCase()) : undefined} />
                </Box>}
                {!section && <ComponentOverview sections={meta.data?.sections ?? []} onPick={setSection} />}
              </Paper>
            )}
        </Box>
      </Box>
    </Box>
  );
};
export default ExplorerPage;
