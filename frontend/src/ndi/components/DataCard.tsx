import React, { useEffect, useRef, useState } from 'react';
import { Link as RouterLink, useSearchParams } from 'react-router-dom';
import { Alert, AlertTitle, Box, Button, Chip, Link, List, ListItemButton, ListItemText, Paper, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography } from '@mui/material';
import { GeoUnit, qs, useAction, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { Empty, ErrorNote, LoadProblem, Loading, MappingBadge, Pager, day, num, pct, useName } from '../ui';
import { label, levelText, stored, t, texts } from '../i18n';
import CardEvidence, { CardPhotos } from './CardEvidence';
import CardFacts, { Part } from './CardFacts';
import CardHead, { Card, toItem } from './CardHead';
import CardLegal from './CardLegal';
import { TreeRow } from './ClassificationTree';
import { ComponentGrid } from './ComponentGrid';
import { AreaIndicators, AreaQuality } from './FactorAreaFigures';
import FactorFigures, { LinkedIndicator } from './FactorFigures';
import FactorLinked from './FactorLinked';
import FactorTargets, { Related, TargetKind } from './FactorTargets';
import KnowledgeBase from './KnowledgeBase';
import { Pick } from './Pick';
import { METHOD_LABEL, ProposeLink } from './ProposeMapping';
import { EASE, fade } from '../motion';

export type FactorRow = TreeRow & { verification_status?: string | null; path?: FactorRow[]; aliases?: string[] };
type TargetType = 'capital' | 'pillar' | 'sdg_target' | 'indicator' | 'document';
interface Mapping { id: number; name_en: string | null; name_si: string | null; name_ta: string | null; target_type: TargetType; relation_type: string; relevance: string; rationale: string; evidence: string | null; assessed_on: string | null; status: string; review_note: string | null; capital_name: string | null; pillar_name: string | null; sdg_target_code: string | null; sdg_target_description: string | null; suggested?: boolean; confidence?: string | null; suggestion_method?: string | null }
interface Version { version: number; ceycode: string; change_type: string; changed_fields: string[] | string | null; valid_from: string; valid_to: string | null }
interface Alias { id: number; alias: string; language: 'en' | 'si' | 'ta'; mine: boolean }
export interface FactorResponse { factor: FactorRow & Record<string, any>; path: FactorRow[]; children: FactorRow[]; history: Version[]; mappings: Mapping[]; aliases: Alias[]; indicators: LinkedIndicator[]; related: Related[]; area: GeoUnit | null }
interface QualityData {
  master: { verification_status: string | null; code_status: string | null; validation_notes: string | null }; gn_total: number; mappings: { approved: number; pending: number; rejected: number };
  indicators: { id: number; name_en: string; name_si: string | null; name_ta: string | null; latest_period: string | null; gn_with_data: number; coverage_pct: number | null; by_status: Record<string, number> | null; open_flags: number; evidence_files: number; sources: string[] | null; last_updated: string | null }[];
  research: { facts: number; accepted: number; sources: number; official_sources: number; with_quote: number };
}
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
      {/* With nothing gathered, the Web knowledge part below already says so. */}
      {data.research.facts > 0 && <Box sx={{ mt: 3 }}>
        <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Web knowledge')}</Typography>
        <Facts rows={[[t('Facts'), t('{0}, of which {1} accepted by the steward', [num(data.research.facts), num(data.research.accepted)])], [t('With a quotation'), num(data.research.with_quote)], [t('Sources'), t('{0}, of which {1} official', [num(data.research.sources), num(data.research.official_sources)])]]} />
      </Box>}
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

interface FoundRow extends FactorRow { places: number; records: number }
/** Items that have something in a place: confirmed there by residents, or with records. `below` keeps to one branch. */
export const FoundItems: React.FC<{ area: GeoUnit; below?: string; section?: string; field?: string }> = ({ area, below, section, field }) => {
  const name = useName();
  const [page, setPage] = useState(1);
  const { data, error } = useNdiQuery<{ data: FoundRow[]; total: number; page: number; page_size: number }>(`/data-cards${qs({ geography_id: area.code, field_id: below, below: below ? 1 : null, section, page })}`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  // Guideline §6: the empty state names both choices, and nothing from another place or field stands in.
  if (!data.total) return <Empty>{field ? t('No data has been recorded for this context: {0}, {1}.', [name(area), field]) : t('No data has been recorded in this context yet: {0}.', [name(area)])}</Empty>;
  return (
    <>
      <List dense disablePadding sx={{ borderTop: 1, borderColor: 'divider' }}>{data.data.map(r => (
        <ListItemButton key={r.ceycode} component={RouterLink} to={toItem(r.ceycode)} divider sx={{ columnGap: 2, flexDirection: { xs: 'column', sm: 'row' }, alignItems: { xs: 'flex-start', sm: 'center' } }}>
          <ListItemText primary={name(r) || r.ceycode} secondary={[r.ceycode, label(r.section.toLowerCase()), levelText(r.level)].filter(Boolean).join(' · ')} />
          <Typography variant="caption" color="text.secondary" sx={{ textAlign: { sm: 'right' }, flexShrink: 0, maxWidth: { sm: '45%' } }}>{[r.places ? (area.level === 'gn' ? t('residents say yes') : t('in {0} GN divisions', [num(r.places)])) : '', r.records ? t('{0} records', [num(r.records)]) : ''].filter(Boolean).join(' · ')}</Typography>
        </ListItemButton>
      ))}</List>
      <Pager page={{ current_page: data.page, last_page: Math.max(1, Math.ceil(data.total / data.page_size)), total: data.total }} onPage={setPage} />
    </>
  );
};

/** One level below the item, a page at a time (guideline §16): some groups hold thousands. */
const BelowIt: React.FC<{ ceycode: string }> = ({ ceycode }) => {
  const name = useName();
  const [offset, setOffset] = useState(0);
  const { data, error } = useNdiQuery<{ count: number; data: TreeRow[] }>(`/factors${qs({ parent: ceycode, offset: offset || null })}`);
  const size = 200;
  return (
    <Part title={data?.count ? `${t('Below it')} (${num(data.count)})` : t('Below it')}>
      {!data ? error ? <ErrorNote error={error} /> : <Loading /> : <>
        <List dense disablePadding sx={{ maxHeight: 360, overflowY: 'auto', borderTop: 1, borderColor: 'divider' }}>
          {data.data.map(x => <ListItemButton key={x.ceycode} component={RouterLink} to={toItem(x.ceycode)}><ListItemText primary={name(x) || x.ceycode} secondary={[x.ceycode, x.child_count ? t('{0} below', [num(x.child_count)]) : ''].filter(Boolean).join(' · ')} /></ListItemButton>)}
          {!data.count && <Typography variant="body2" color="text.secondary" sx={{ py: 1 }}>{t('Nothing; this is the last level.')}</Typography>}
        </List>
        <Pager page={{ current_page: offset / size + 1, last_page: Math.max(1, Math.ceil(data.count / size)), total: data.count }} onPage={p => setOffset((p - 1) * size)} />
      </>}
    </Part>
  );
};

const TABS = ['overview', 'components', 'capitals', 'pillars', 'sdgs', 'legal', 'projects', 'evidence'];
/** Tab names used in links before the card had its eight tabs. */
const MOVED: Record<string, string> = { indicators: 'overview', resources: 'projects', risks: 'projects', quality: 'evidence', knowledge: 'evidence', sdg: 'sdgs' };

/**
 * The Universal Data Card (guideline §6–§9): one item in the chosen place. The eight tabs are always there; a tab without records
 * says so. The tab, the place and the item are all in the address, so the card can be shared exactly as it is seen.
 */
const DataCard: React.FC<{ factor: FactorResponse; reloadFactor: () => void }> = ({ factor: data, reloadFactor }) => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const f = data.factor;
  const card = useNdiQuery<Card>(`/data-cards/${encodeURIComponent(f.ceycode)}${qs({ geography_id: scope.code })}`);
  const [params, setParams] = useSearchParams();
  const asked = params.get('tab') ?? 'overview';
  const tab = TABS.includes(asked) ? asked : MOVED[asked] ?? 'overview';
  const [proposing, setProposing] = useState<TargetType | null>(null);
  const figures = useRef<HTMLDivElement>(null);
  const go = (to: string) => {
    if (to === 'figures') { figures.current?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); return; }
    setParams(p => { const next = new URLSearchParams(p); next.set('tab', to); return next; }, { replace: true });
  };
  useEffect(() => { if (asked === 'indicators' && card.data) figures.current?.scrollIntoView({ block: 'start' }); }, [asked, card.data]);
  if (!card.data) return <Paper variant="outlined" sx={{ p: 3, minHeight: 480 }}>{card.error ? <LoadProblem error={card.error} status={card.status} onRetry={card.reload} /> : <Loading />}</Paper>;
  const c = card.data;
  const title = name(f) || f.ceycode;
  const area = c.context.geography_path[c.context.geography_path.length - 1];
  const by = (k: TargetType) => data.mappings.filter(m => m.target_type === k);
  // Every target that reaches the item counts once, whether linked, researched, or coming from above or below.
  const reach = (k: TargetKind) => new Set([...by(k).map(m => `${(m as any)[`${k}_id`]}`), ...data.related.filter(r => r.target_type === k).map(r => String(r.target_id))]).size;
  const targets = (k: TargetKind) => <><MappingList rows={by(k)} /><FactorTargets key={k} ceycode={f.ceycode} kind={k} rows={data.related} linked={by(k).length > 0} proposer={can(me, 'propose')} onPropose={() => setProposing(k)} onChanged={reloadFactor} /></>;
  const count = (text: string, n: number | undefined) => (n ? `${text} (${num(n)})` : text);
  const s = c.summary;
  const linked = (kind: 'assets' | 'risks' | 'projects') => c.context.mismatch ? <Empty>{t('Not applicable: this item is another place.')}</Empty> : <FactorLinked ceycode={f.ceycode} title={title} area={area} isPlace={!!c.context.place} kind={kind} />;
  return (
    <Paper variant="outlined" component="article" aria-label={title} sx={{ p: { xs: 2, md: 3 } }}>
      <CardHead card={c} onPropose={() => setProposing('capital')} onChange={card.reload} />
      <Tabs value={tab} onChange={(_, v) => go(v)} variant="scrollable" scrollButtons="auto" allowScrollButtonsMobile aria-label={t('Parts of the card')} sx={{ mt: 3, mb: 3, mx: { xs: -2, md: -3 }, px: { xs: 1, md: 1.5 }, position: 'sticky', top: { xs: 0, md: 64 }, zIndex: 3, bgcolor: 'background.paper', borderBottom: 1, borderColor: 'divider', '& .MuiTab-root': { minWidth: 0, px: 1.5 }, '& .MuiTabs-indicator': { height: 3, transition: `all 320ms ${EASE}` } }}>
        <Tab value="overview" label={t('Overview')} /><Tab value="components" label={t('Components')} />
        <Tab value="capitals" label={count(t('Capitals'), reach('capital'))} /><Tab value="pillars" label={count(t('Pillars'), reach('pillar'))} /><Tab value="sdgs" label={count(t('SDG'), reach('sdg_target'))} />
        <Tab value="legal" label={count(t('Legal'), s.legal?.count)} /><Tab value="projects" label={count(t('Projects'), s.projects?.count)} /><Tab value="evidence" label={count(t('Evidence'), s.evidence?.count)} />
      </Tabs>
      <Box key={tab} sx={fade}>
      {tab === 'overview' && <>
        <Part title={t('What is recorded in {0}', [name(area)])}>
          {c.quality.restricted && <Alert severity="info" sx={{ mb: 2 }}><AlertTitle>{t('Partial data')}</AlertTitle>{t('Some records here lie outside your access. What you may see is shown, so these totals are incomplete.')}</Alert>}
          <CardFacts card={c} onTab={go} />
        </Part>
        {data.children.length > 0 && !c.context.place && <Part title={t('Found below it in {0}', [name(area)])} note={t('Items of this group that residents confirmed there, or that have records.')}><FoundItems area={area} below={f.ceycode} field={title} /></Part>}
        <Box ref={figures} sx={{ mt: 4, scrollMarginTop: 80 }}><Part title={t('Figures')}>
          {data.area && !c.context.mismatch && <AreaIndicators area={area} />}
          {(!data.area || data.indicators.length > 0) && <FactorFigures rows={data.indicators} onPropose={can(me, 'propose') ? () => setProposing('indicator') : undefined} />}
        </Part></Box>
        <Box sx={{ mt: 4, display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', md: 'repeat(2, minmax(0, 1fr))' }, gap: 3 }}>
          <Box><Part title={t('Names and codes')}><Facts rows={[[t('Name in English'), f.name_en], [t('Name in Sinhala'), f.name_si], [t('Name in Tamil'), f.name_ta], [t('Standard name'), f.canonical_en], [t('Parent'), f.parent_ceycode ?? (f.parent_by_code ? t('{0}, found from the code; the master gives none', [f.parent_by_code]) : (f.cey_level ?? 1) > 1 ? t('The master gives no parent') : null)], [t('Status of the code'), f.code_status], [t('Earlier code'), f.legacy_code]]} /></Part></Box>
          <Box><BelowIt ceycode={f.ceycode} /></Box>
        </Box>
        <Aliases ceycode={f.ceycode} rows={data.aliases} onChange={reloadFactor} />
        <History rows={data.history ?? []} />
      </>}
      {tab === 'components' && <ComponentGrid ceycode={f.ceycode} />}
      {tab === 'capitals' && targets('capital')}
      {tab === 'pillars' && targets('pillar')}
      {tab === 'sdgs' && targets('sdg_target')}
      {tab === 'legal' && <CardLegal key={`${proposing}`} ceycode={f.ceycode} onPropose={can(me, 'propose') ? () => setProposing('document') : undefined} />}
      {tab === 'projects' && <><Part title={t('Projects')}>{linked('projects')}</Part><Part title={t('Resources')}>{linked('assets')}</Part><Part title={t('Risks')}>{linked('risks')}</Part></>}
      {tab === 'evidence' && <>
        <Part title={t('Evidence files')} note={t('The files behind the records of this item in {0}.', [name(area)])}>{c.context.mismatch ? <Empty>{t('Not applicable: this item is another place.')}</Empty> : <CardEvidence ceycode={f.ceycode} title={title} area={area} />}</Part>
        <Part title={t('Photos')} note={t('Pictures of the item: where each comes from, when it was added and whether it has been checked.')}><CardPhotos images={c.images} title={title} /></Part>
        <Part title={t('Quality of the data')}><FactorQuality ceycode={f.ceycode} area={data.area} /></Part>
        <Part title={t('Web knowledge')}><KnowledgeBase ceycode={f.ceycode} onMapped={reloadFactor} /></Part>
      </>}
      </Box>
      {proposing && <ProposeLink ceycode={f.ceycode} title={title} start={proposing} onClose={saved => { setProposing(null); if (saved) reloadFactor(); }} />}
    </Paper>
  );
};
export default DataCard;
