import React, { useEffect, useState } from 'react';
import { Link as RouterLink, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { Alert, Box, Breadcrumbs, Button, Chip, Grid, InputAdornment, Link, List, ListItemButton, ListItemText, Paper, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { SearchOutlined, StyleOutlined } from '@mui/icons-material';
import { GeoUnit, qs, useAction, useNdiQuery } from '../api';
import { useScope } from '../Scope';
import { EASE, cascade, fade, rise } from '../motion';
import { toItem } from '../components/CardHead';
import { can, useMe } from '../NdiApp';
import { ErrorNote, GeoPicker, Loading, MappingBadge, PageHead, StatusChip, day, num, pct, useName } from '../ui';
import { label, levelText, stored, t, texts } from '../i18n';
import ClassificationTree, { TreeRow } from '../components/ClassificationTree';
import { ComponentGrid, ComponentOverview } from '../components/ComponentGrid';
import { AreaIndicators, AreaQuality } from '../components/FactorAreaFigures';
import FactorFigures, { LinkedIndicator } from '../components/FactorFigures';
import FactorLinked from '../components/FactorLinked';
import FactorTargets, { Related, TargetKind } from '../components/FactorTargets';
import ItemProfile from '../components/ItemProfile';
import KnowledgeBase from '../components/KnowledgeBase';
import { Pick } from '../components/Pick';
import { METHOD_LABEL, ProposeLink } from '../components/ProposeMapping';

type FactorRow = TreeRow & { verification_status?: string | null; path?: FactorRow[]; aliases?: string[] };
type TargetType = 'capital' | 'pillar' | 'sdg_target' | 'indicator';
interface Mapping { id: number; name_en: string | null; name_si: string | null; name_ta: string | null; target_type: TargetType; relation_type: string; relevance: string; rationale: string; evidence: string | null; assessed_on: string | null; status: string; review_note: string | null; capital_name: string | null; pillar_name: string | null; sdg_target_code: string | null; sdg_target_description: string | null; suggested?: boolean; confidence?: string | null; suggestion_method?: string | null }
interface Version { version: number; ceycode: string; change_type: string; changed_fields: string[] | string | null; valid_from: string; valid_to: string | null }
interface Alias { id: number; alias: string; language: 'en' | 'si' | 'ta'; mine: boolean }
interface FactorResponse { factor: FactorRow & Record<string, any>; path: FactorRow[]; children: FactorRow[]; history: Version[]; mappings: Mapping[]; aliases: Alias[]; indicators: LinkedIndicator[]; related: Related[]; area: GeoUnit | null }
interface QualityData {
  master: { verification_status: string | null; code_status: string | null; validation_notes: string | null }; gn_total: number; mappings: { approved: number; pending: number; rejected: number };
  indicators: { id: number; name_en: string; name_si: string | null; name_ta: string | null; latest_period: string | null; gn_with_data: number; coverage_pct: number | null; by_status: Record<string, number> | null; open_flags: number; evidence_files: number; sources: string[] | null; last_updated: string | null }[];
  research: { facts: number; accepted: number; sources: number; official_sources: number; with_quote: number };
}
const to = (c: string) => `/ndi/administration/${encodeURIComponent(c)}`;
const LANGUAGE = texts({ en: 'English', si: 'Sinhala', ta: 'Tamil' });
// Names of the master's own columns, as the version history lists them.
const FIELD = texts({ ceycode: 'CEYCODE', parent_ceycode: 'Parent', code: 'Code', name_en: 'Name in English', name_si: 'Name in Sinhala', name_ta: 'Name in Tamil', level: 'Level', cey_level: 'Level', section: 'Component' });

/** Evidence and data quality (UI/UX §5): the indicators that measure the factor, how complete and checked they are, and where they come from. */
const FactorQuality: React.FC<{ ceycode: string; area: GeoUnit | null }> = ({ ceycode, area }) => {
  const name = useName();
  const { data, error } = useNdiQuery<QualityData>(`/factors/${encodeURIComponent(ceycode)}/quality`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  return (
    <Box>
      <Facts rows={[[t('Status in the master'), stored(data.master.verification_status)], [t('Status of the code'), data.master.code_status], [t('Links'), t('{0} approved, {1} waiting, {2} rejected', [num(data.mappings.approved), num(data.mappings.pending), num(data.mappings.rejected)])], [t('Note in the master'), data.master.validation_notes]]} />
      {area && <Box sx={{ mt: 3 }}><Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Records of {0}', [name(area)])}</Typography><AreaQuality area={area} render={rows => <Facts rows={rows} />} /></Box>}
      <Box sx={{ mt: 3 }}>
        <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Web knowledge')}</Typography>
        {data.research.facts ? <>
          <Facts rows={[[t('Facts'), t('{0}, of which {1} accepted by the steward', [num(data.research.facts), num(data.research.accepted)])], [t('With a quotation'), num(data.research.with_quote)], [t('Sources'), t('{0}, of which {1} official', [num(data.research.sources), num(data.research.official_sources)])]]} />
          <Button size="small" variant="outlined" sx={{ mt: 1 }} component={RouterLink} to="?tab=knowledge">{t('Read the facts')}</Button>
        </> : <Typography variant="body2" color="text.secondary">{t('The web scraper has gathered nothing about this item yet.')}</Typography>}
      </Box>
      {!data.indicators.length ? !area && <Typography color="text.secondary" sx={{ mt: 2 }}>{t('No indicator measures this factor yet, so there is nothing to assess.')}</Typography> : (
        <TableContainer sx={{ mt: 2 }}><Table size="small">
          <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Coverage')}</TableCell><TableCell>{t('Verification')}</TableCell><TableCell align="right">{t('Open flags')}</TableCell><TableCell align="right">{t('Files')}</TableCell><TableCell>{t('Sources')}</TableCell><TableCell>{t('Updated')}</TableCell></TableRow></TableHead>
          <TableBody>{data.indicators.map(i => (
            <TableRow key={i.id} hover>
              <TableCell><Link component={RouterLink} color="inherit" underline="hover" to={`/ndi/geography?indicator=${i.id}`}>{name(i)}</Link></TableCell><TableCell>{i.latest_period ?? '—'}</TableCell>
              <TableCell align="right">{pct(i.coverage_pct)}<Typography variant="caption" color="text.secondary" component="div">{t('{0} of {1}', [num(i.gn_with_data), num(data.gn_total)])}</Typography></TableCell>
              <TableCell>{Object.entries(i.by_status ?? {}).map(([s, n]) => `${label(s)} ${num(n)}`).join(' · ') || '—'}</TableCell>
              <TableCell align="right">{num(i.open_flags)}</TableCell><TableCell align="right">{num(i.evidence_files)}</TableCell><TableCell>{(i.sources ?? []).join(', ') || '—'}</TableCell><TableCell>{day(i.last_updated)}</TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      )}
    </Box>
  );
};

const Facts: React.FC<{ rows: [string, React.ReactNode][] }> = ({ rows }) => (
  <Box component="dl" sx={{ m: 0 }}>{rows.filter(([, v]) => v).map(([k, v]) => (
    <Stack key={k} direction="row" spacing={2} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}>
      <Typography component="dt" variant="body2" color="text.secondary" sx={{ width: 150, flexShrink: 0 }}>{k}</Typography><Typography component="dd" variant="body2" sx={{ m: 0, overflowWrap: 'anywhere' }}>{v}</Typography>
    </Stack>
  ))}</Box>
);

/** Other names people use for the factor; search finds it by them. The master's own names stay as they are. */
const Aliases: React.FC<{ ceycode: string; rows: Alias[]; onChange: () => void }> = ({ ceycode, rows, onChange }) => {
  const me = useMe();
  const act = useAction();
  const [form, setForm] = useState({ alias: '', language: 'si' });
  const add = async () => { if (await act.run(`/factors/${encodeURIComponent(ceycode)}/aliases`, 'POST', { ...form, alias: form.alias.trim() })) { setForm({ ...form, alias: '' }); onChange(); } };
  return (
    <Box sx={{ mt: 3 }}>
      <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Other names')}</Typography>
      {!rows.length && <Typography variant="body2" color="text.secondary">{t('None recorded.')}</Typography>}
      <Stack direction="row" useFlexGap sx={{ flexWrap: 'wrap', gap: 0.75 }}>{rows.map(a => (
        <Chip key={a.id} size="small" variant="outlined" label={`${a.alias} (${LANGUAGE[a.language]})`} disabled={act.busy} onDelete={a.mine || me?.steward ? async () => { if (await act.run(`/factor-aliases/${a.id}`, 'DELETE')) onChange(); } : undefined} />
      ))}</Stack>
      {can(me, 'propose') && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1.5, maxWidth: 560 }}>
          <TextField size="small" fullWidth label={t('Another name people use')} value={form.alias} error={!!act.fields.alias} helperText={act.fields.alias} onChange={e => setForm({ ...form, alias: e.target.value })} />
          <Box sx={{ minWidth: 130 }}><Pick label={t('Language')} value={form.language} options={LANGUAGE} onChange={v => setForm({ ...form, language: v })} /></Box>
          <Button variant="outlined" disabled={act.busy || form.alias.trim().length < 2} onClick={add}>{t('Add')}</Button>
        </Stack>
      )}
      {act.error && !act.fields.alias && <Alert severity="error" sx={{ mt: 1 }}>{act.error}</Alert>}
    </Box>
  );
};

const History: React.FC<{ rows: Version[] }> = ({ rows }) => {
  const fields = (v: Version['changed_fields']) => (Array.isArray(v) ? v : String(v ?? '').replace(/[{}"]/g, '').split(',').filter(Boolean)).map(f => FIELD[f as keyof typeof FIELD] ?? f);
  return (
    <Box sx={{ mt: 3 }}>
      <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Changes to the code and names')}</Typography>
      {!rows.length ? <Typography variant="body2" color="text.secondary">{t('No change recorded yet.')}</Typography> : (
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Version')}</TableCell><TableCell>{t('Change')}</TableCell><TableCell>CEYCODE</TableCell><TableCell>{t('What changed')}</TableCell><TableCell>{t('From')}</TableCell><TableCell>{t('Until')}</TableCell></TableRow></TableHead>
          <TableBody>{rows.map(v => <TableRow key={v.version}><TableCell>{v.version}</TableCell><TableCell>{label(v.change_type)}</TableCell><TableCell>{v.ceycode}</TableCell><TableCell>{fields(v.changed_fields).join(', ') || '—'}</TableCell><TableCell>{day(v.valid_from)}</TableCell><TableCell>{v.valid_to ? day(v.valid_to) : t('today')}</TableCell></TableRow>)}</TableBody>
        </Table></TableContainer>
      )}
    </Box>
  );
};

const MappingList: React.FC<{ rows: Mapping[] }> = ({ rows }) => {
  const name = useName();
  return (
  <Box>
    {rows.map(m => (
      <Box key={m.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
        <Stack direction="row" useFlexGap alignItems="center" sx={{ mb: 0.5, flexWrap: 'wrap', gap: 1 }}>
          <Typography sx={{ fontWeight: 600 }}>{m.sdg_target_code ?? name(m)}</Typography><MappingBadge relation={m.relation_type} status={m.status} relevance={m.relevance} />
        </Stack>
        {m.sdg_target_code && <Typography variant="body2" color="text.secondary">{name(m)}</Typography>}
        <Typography variant="body2">{m.rationale}</Typography>
        <Typography variant="caption" color="text.secondary" component="div">{[
          m.evidence && t('Evidence: {0}', [m.evidence]), m.assessed_on && t('assessed {0}', [day(m.assessed_on)]),
          m.suggested && t('suggested by {0}{1}', [METHOD_LABEL[m.suggestion_method as keyof typeof METHOD_LABEL] ?? m.suggestion_method ?? '', m.confidence ? ` (${pct(Math.round(Number(m.confidence) * 100))})` : '']), m.review_note && t('review: {0}', [m.review_note]),
        ].filter(Boolean).join(' · ')}</Typography>
      </Box>
    ))}
  </Box>
  );
};

/** The item at a glance: each figure opens the tab that lists it. */
const Glance: React.FC<{ items: { tab: string; text: string; n: number }[]; onOpen: (tab: string) => void }> = ({ items, onOpen }) => (
  <Box sx={{ display: 'grid', gridTemplateColumns: { xs: 'repeat(2, minmax(0, 1fr))', sm: `repeat(${items.length}, minmax(0, 1fr))` }, gap: '1px', bgcolor: 'divider', border: 1, borderColor: 'divider', mt: 2.5, ...cascade }}>
    {items.map(({ tab, text, n }) => (
      <Box key={text} component="button" type="button" onClick={() => onOpen(tab)}
        sx={{ all: 'unset', boxSizing: 'border-box', cursor: 'pointer', position: 'relative', overflow: 'hidden', bgcolor: 'background.paper', px: 2, py: 1.5, transition: `background-color 160ms ${EASE}`,
          '&::after': { content: '""', position: 'absolute', left: 0, right: 0, bottom: 0, height: 2, bgcolor: 'primary.main', transform: 'scaleX(0)', transformOrigin: 'left', transition: `transform 220ms ${EASE}` },
          '&:hover': { bgcolor: 'primary.light' }, '&:hover::after, &:focus-visible::after': { transform: 'scaleX(1)' },
          '&:focus-visible': { outline: 2, outlineColor: 'primary.main', outlineOffset: -2 }, '@media (prefers-reduced-motion: reduce)': { transition: 'none', '&::after': { transition: 'none' } } }}>
        <Typography sx={{ fontSize: { xs: '1.375rem', md: '1.625rem' }, fontWeight: 600, lineHeight: 1.2, fontVariantNumeric: 'tabular-nums', color: n ? 'text.primary' : 'text.secondary' }}>{num(n)}</Typography>
        <Typography variant="caption" color="text.secondary">{text}</Typography>
      </Box>
    ))}
  </Box>
);

const FactorProfile: React.FC<{ data: FactorResponse | null; error: string; reload: () => void }> = ({ data, error, reload }) => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') ?? 'components';
  const [proposing, setProposing] = useState<TargetType | null>(null);
  if (!data) {
    if (!error) return <Loading />;
    // A retired CEYCODE answers 410 with the code that replaced it (code versioning).
    const moved = /changed to (\S+?)\.?$/.exec(error)?.[1];
    return <Paper variant="outlined" sx={{ p: 3 }}><ErrorNote error={error} />{moved && <Button sx={{ mt: 2 }} variant="outlined" onClick={() => navigate(to(moved))}>{t('Open {0}', [moved])}</Button>}</Paper>;
  }
  const f = data.factor;
  const title = name(f) || f.ceycode;
  const by = (k: TargetType) => data.mappings.filter(m => m.target_type === k);
  // Every target that reaches the item counts once, whether linked, researched, or coming from above or below.
  const reach = (k: TargetKind) => new Set([...by(k).map(m => `${(m as any)[`${k}_id`]}`), ...data.related.filter(r => r.target_type === k).map(r => String(r.target_id))]).size;
  const targets = (k: TargetKind) => <><MappingList rows={by(k)} /><FactorTargets key={k} ceycode={f.ceycode} kind={k} rows={data.related} linked={by(k).length > 0} proposer={can(me, 'propose')} onPropose={() => setProposing(k)} onChanged={reload} /></>;
  const count = (text: string, n: number) => (n ? `${text} (${num(n)})` : text);
  const openTab = (v: string) => setParams({ tab: v }, { replace: true });
  // An item that is itself a place holds what is recorded there; any other item is read in the area chosen at the top.
  const where = data.area ?? scope.unit;
  const linked = ({ resources: 'assets', risks: 'risks', projects: 'projects' } as const)[tab as 'resources' | 'risks' | 'projects'];
  return (
    <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, ...rise }}>
      {data.path.length > 0 && <Breadcrumbs sx={{ mb: 1 }}>{data.path.map(p => <Link key={p.ceycode} component={RouterLink} to={to(p.ceycode)} underline="hover">{name(p) || p.ceycode}</Link>)}<Typography color="text.primary">{title}</Typography></Breadcrumbs>}
      <Stack direction="row" justifyContent="space-between" useFlexGap sx={{ flexWrap: 'wrap', gap: 1.5 }}>
        <Box sx={{ minWidth: 0, flex: '1 1 320px' }}>
          <Typography variant="h5" component="h1" sx={{ fontWeight: 600 }}>{title}</Typography>
          <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>{[`CEYCODE ${f.ceycode}`, f.code && t('code {0}', [f.code]), label(f.section.toLowerCase()), levelText(f.level)].filter(Boolean).join(' · ')}</Typography>
          <Stack direction="row" useFlexGap sx={{ mt: 1, flexWrap: 'wrap', gap: 0.75 }}>
            {f.verification_status && <StatusChip status={String(f.verification_status).toLowerCase().replace(' ', '_')} />}
            {!f.parent_ceycode && (f.cey_level ?? 1) > 1 && <Chip size="small" color="warning" variant="outlined" label={t('The master gives no parent')} />}
          </Stack>
        </Box>
        <Stack direction="row" useFlexGap alignItems="flex-start" sx={{ flexWrap: 'wrap', gap: 1, minWidth: 0, '& .MuiAutocomplete-root': { minWidth: { xs: '100%', sm: 230 } } }}>
          <GeoPicker value={null} onlyGn label={t('Open in a GN division')} onChange={v => v && navigate(`${toItem(f.ceycode)}/gn/${encodeURIComponent(v.code)}`)} />
          <Button variant="outlined" sx={{ height: 40 }} startIcon={<StyleOutlined />} component={RouterLink} to={`${toItem(f.ceycode)}${qs(scope.params)}`}>{t('Open its Data Card')}</Button>
          <Button variant="outlined" sx={{ height: 40 }} component={RouterLink} to={`/ndi/reports?kind=factor&id=${encodeURIComponent(f.ceycode)}`}>{t('Report')}</Button>
          {can(me, 'propose') && <Button variant="contained" sx={{ height: 40 }} onClick={() => setProposing('capital')}>{t('Propose a link')}</Button>}
        </Stack>
      </Stack>
      <Glance onOpen={openTab} items={[
        { tab: 'overview', text: t('Below it'), n: data.children.length }, { tab: 'indicators', text: t('Indicators'), n: data.indicators.length },
        { tab: 'capitals', text: t('Links'), n: reach('capital') + reach('pillar') + reach('sdg_target') }, { tab: 'overview', text: t('Other names'), n: data.aliases.length },
      ]} />
      <ItemProfile ceycode={f.ceycode} name={title} />
      <Tabs value={tab} onChange={(_, v) => openTab(v)} variant="scrollable" allowScrollButtonsMobile sx={{ my: 2, borderBottom: 1, borderColor: 'divider' }}>
        <Tab value="components" label={t('Components')} /><Tab value="overview" label={t('Overview')} /><Tab value="indicators" label={count(t('Indicators'), data.indicators.length)} />
        <Tab value="capitals" label={count(t('Capitals'), reach('capital'))} /><Tab value="pillars" label={count(t('Pillars'), reach('pillar'))} /><Tab value="sdgs" label={count(t('SDGs'), reach('sdg_target'))} />
        <Tab value="quality" label={t('Evidence and quality')} /><Tab value="resources" label={t('Resources')} /><Tab value="risks" label={t('Risks')} /><Tab value="projects" label={t('Projects')} /><Tab value="knowledge" label={t('Web knowledge')} />
      </Tabs>
      <Box key={tab} sx={fade}>
      {tab === 'components' && <ComponentGrid ceycode={f.ceycode} />}
      {tab === 'overview' && <>
        <Grid container spacing={3}>
          <Grid item xs={12} md={6}><Facts rows={[[t('Name in English'), f.name_en], [t('Name in Sinhala'), f.name_si], [t('Name in Tamil'), f.name_ta], [t('Standard name'), f.canonical_en], [t('Parent'), f.parent_ceycode], [t('Status of the code'), f.code_status], [t('Earlier code'), f.legacy_code]]} /></Grid>
          <Grid item xs={12} md={6}>
            <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{count(t('Below it'), data.children.length)}</Typography>
            <List dense disablePadding sx={{ maxHeight: 360, overflowY: 'auto', borderTop: 1, borderColor: 'divider' }}>
              {data.children.map(c => <ListItemButton key={c.ceycode} component={RouterLink} to={to(c.ceycode)}><ListItemText primary={name(c) || c.ceycode} secondary={[c.ceycode, c.child_count ? t('{0} below', [num(c.child_count)]) : ''].filter(Boolean).join(' · ')} /></ListItemButton>)}
              {!data.children.length && <Typography variant="body2" color="text.secondary" sx={{ py: 1 }}>{t('Nothing; this is the last level.')}</Typography>}
            </List>
          </Grid>
        </Grid>
        <Aliases ceycode={f.ceycode} rows={data.aliases} onChange={reload} />
        <History rows={data.history ?? []} />
      </>}
      {tab === 'indicators' && data.area && <AreaIndicators area={data.area} />}
      {tab === 'indicators' && (!data.area || data.indicators.length > 0) && <FactorFigures rows={data.indicators} onPropose={can(me, 'propose') ? () => setProposing('indicator') : undefined} />}
      {tab === 'capitals' && targets('capital')}
      {tab === 'pillars' && targets('pillar')}
      {tab === 'sdgs' && targets('sdg_target')}
      {tab === 'quality' && <FactorQuality ceycode={f.ceycode} area={data.area} />}
      {linked && (where ? <FactorLinked ceycode={f.ceycode} title={title} area={where} isPlace={!!data.area} kind={linked} /> : <Loading />)}
      {tab === 'knowledge' && <KnowledgeBase ceycode={f.ceycode} onMapped={reload} />}
      </Box>
      {proposing && <ProposeLink ceycode={f.ceycode} title={title} start={proposing} onClose={saved => { setProposing(null); if (saved) reload(); }} />}
    </Paper>
  );
};

/** Administration Explorer: the CEYSTEM classification as the master holds it, and everything linked to one item. Its Data Card is one button away. */
const AdministrationExplorerPage: React.FC = () => {
  const { ceycode } = useParams();
  const navigate = useNavigate();
  const name = useName();
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [section, setSection] = useState('');
  useEffect(() => { const timer = setTimeout(() => setQ(search.trim()), 300); return () => clearTimeout(timer); }, [search]);
  const meta = useNdiQuery<{ sections: { section: string; count: number; unlinked: number }[]; total: number }>('/factors');
  const found = useNdiQuery<{ data: FactorRow[]; count: number }>(q ? `/factors${qs({ q, section })}` : null);
  const factor = useNdiQuery<FactorResponse>(ceycode ? `/factors/${encodeURIComponent(ceycode)}` : null);
  // The answer for the previous item must not stand under the new one while that loads.
  const current = factor.data?.factor.ceycode === ceycode ? factor.data : null;
  const path = ceycode ? [...(current?.path ?? []).map(p => p.ceycode), ceycode] : [];
  const open = (c: string) => navigate(to(c));
  const hits = found.data?.count ?? 0;
  return (
    <Box>
      {!ceycode && <PageHead title={t('Administration Explorer')} note={t('The CEYSTEM classification exactly as the master holds it. Rows without a parent are listed apart.')} />}
      <Grid container spacing={2.5}>
        <Grid item xs={12} md={4}>
          <Paper variant="outlined" sx={{ position: { md: 'sticky' }, top: { md: 80 } }}>
            <Stack spacing={1.5} sx={{ p: 1.5 }}>
              <TextField fullWidth size="small" placeholder={t('Name, CEYCODE or code')} value={search} onChange={e => setSearch(e.target.value)} inputProps={{ 'aria-label': t('Search Administration factors') }}
                InputProps={{ startAdornment: <InputAdornment position="start"><SearchOutlined fontSize="small" /></InputAdornment> }} />
              <Pick label={t('Component')} value={section} empty={t('All components')} options={(meta.data?.sections ?? []).map(s => [s.section, `${label(s.section.toLowerCase())} (${num(s.count)})`] as [string, string])} onChange={setSection} />
            </Stack>
            {meta.data?.total === 0 && <Alert severity="warning" sx={{ m: 1.5 }}>{t('The Administration master is empty. Import it first.')}</Alert>}
            <ErrorNote error={meta.error || found.error} />
            <Box sx={{ maxHeight: { xs: ceycode ? 320 : 'none', md: 'calc(100dvh - 260px)' }, overflowY: 'auto' }}>
              {q ? <>
                <Typography variant="caption" color="text.secondary" sx={{ px: 1.5, py: 0.5, display: 'block', borderTop: 1, borderColor: 'divider' }}>{found.loading ? t('Searching…') : hits > 200 ? t('{0} found, the first 200 shown', [num(hits)]) : t('{0} found', [num(hits)])}</Typography>
                <List dense disablePadding key={q} sx={cascade}>{(found.data?.data ?? []).map(r => (
                  <ListItemButton key={r.ceycode} selected={r.ceycode === ceycode} onClick={() => open(r.ceycode)} sx={{ borderTop: 1, borderColor: 'divider' }}>
                    <ListItemText primary={name(r) || r.ceycode} secondary={[r.ceycode, r.path?.length ? r.path.map(p => name(p) || p.ceycode).join(' › ') : label(r.section.toLowerCase()), r.aliases?.length ? t('also {0}', [r.aliases.join(', ')]) : ''].filter(Boolean).join(' · ')} />
                  </ListItemButton>
                ))}</List>
              </> : meta.data && <ClassificationTree key={section} sections={meta.data.sections} only={section || undefined} path={path} section={current?.factor.section} apart={(current?.factor.cey_level ?? 1) > path.length} onOpen={open} />}
            </Box>
          </Paper>
        </Grid>
        <Grid item xs={12} md={8}>
          {ceycode ? <FactorProfile key={ceycode} data={current} error={factor.error} reload={factor.reload} /> : <Paper variant="outlined" sx={{ p: { xs: 2, md: 3 }, ...rise }}><ComponentOverview sections={meta.data?.sections ?? []} onPick={setSection} /></Paper>}
        </Grid>
      </Grid>
    </Box>
  );
};
export default AdministrationExplorerPage;
