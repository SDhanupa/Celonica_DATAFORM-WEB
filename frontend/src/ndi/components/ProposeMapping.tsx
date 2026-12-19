import React, { useEffect, useState } from 'react';
import { Alert, Autocomplete, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Grid, Stack, TextField, Typography } from '@mui/material';
import { Indicator, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { ErrorNote, Loading, pct, useName } from '../ui';
import { label, t, texts, today } from '../i18n';
import { DateField } from './FormDialog';
import { IndicatorPick, Pick, frameworkOptions } from './Pick';

type TargetType = 'capital' | 'pillar' | 'sdg_target' | 'indicator' | 'document';
interface Suggestion {
  target_type?: TargetType; target_id?: number; goal_id?: number | null; target_ceycode?: string; component?: string; level?: string | null; path?: string;
  label: string; confidence: number; relevance: string; matched: string[]; method: string; relation_type?: string; rationale?: string; run_id?: number;
}
interface AiResult { run_id: number | null; status: string; cached: boolean; model: string; suggestions: Suggestion[]; message?: string }
interface Form { relation_type: string; relevance: string; rationale: string; evidence: string; assessed_on: string }
export interface Item { ceycode: string; section: string; name_en: string | null; name_si: string | null; name_ta: string | null; level?: string | null }

/** Who or what first suggested a link; shown wherever a link carries a confidence. */
export const METHOD_LABEL = texts({ 'keyword-v1': 'words in common', 'claude-v1': 'AI', 'keyword-components-v1': 'words in the name', 'claude-components-v1': 'AI', 'scraper-ceystem-v2': 'web knowledge' });
const share = (v: number | string) => pct(Math.round(Number(v) * 100));
const blank = (): Form => ({ relation_type: 'direct', relevance: 'medium', rationale: '', evidence: '', assessed_on: today() });
const credit = (s: Suggestion | null) => (!s ? {} : s.run_id ? { suggestion_run_id: s.run_id } : { suggestion_confidence: s.confidence, suggestion_method: s.method });

/** Suggestions for a link: the AI's when asked for, and items that share words with this one. Nothing is saved until the person proposes it. */
const Suggestions: React.FC<{ ceycode: string; kind: 'suggest' | 'suggest-components'; used: Suggestion | null; keep?: (s: Suggestion) => boolean; onUse: (s: Suggestion) => void }> = ({ ceycode, kind, used, keep = () => true, onUse }) => {
  const api = useNdiApi();
  const words = useNdiQuery<{ suggestions: Suggestion[] }>(`/mappings/${kind}${qs({ ceycode })}`);
  const [ai, setAi] = useState<AiResult | null>(null);
  const [busy, setBusy] = useState(false);
  const ask = async () => {
    setBusy(true);
    try { setAi(await api<AiResult>(`/mappings/${kind}-ai`, { method: 'POST', body: JSON.stringify({ ceycode, refresh: ai?.status === 'ok' }) })); }
    catch (e) { setAi({ run_id: null, status: 'error', cached: false, model: '', suggestions: [], message: (e as Error).message }); }
    finally { setBusy(false); }
  };
  const row = (s: Suggestion, key: string) => (
    <Box key={key} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
      <Stack direction="row" spacing={1} alignItems="center">
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography variant="body2" sx={{ fontWeight: 500 }}>{s.label}</Typography>
          {s.path && <Typography variant="caption" color="text.secondary" component="div" noWrap title={s.path}>{s.path}</Typography>}
          <Typography variant="caption" color="text.secondary">{[label(s.target_type ?? s.component?.toLowerCase()), s.relation_type && label(s.relation_type), t('{0} sure', [share(s.confidence)]), !s.run_id && s.matched.join(', ')].filter(Boolean).join(' · ')}</Typography>
        </Box>
        <Button size="small" variant={used === s ? 'contained' : 'outlined'} onClick={() => onUse(s)}>{used === s ? t('In use') : t('Use')}</Button>
      </Stack>
      {s.run_id && s.rationale && <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>{s.rationale}</Typography>}
    </Box>
  );
  // One object per suggestion for as long as the answer stands, so "in use" can compare by identity.
  const [fromAi, setFromAi] = useState<Suggestion[]>([]);
  useEffect(() => { setFromAi((ai?.suggestions ?? []).map(s => ({ ...s, run_id: ai?.run_id ?? undefined }))); }, [ai]);
  const aiRows = fromAi.filter(keep);
  const wordRows = (words.data?.suggestions ?? []).filter(keep);
  return (
    <Box>
      <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ mb: 0.5 }}>
        <Typography variant="subtitle2">{t('Suggested by AI')}</Typography>
        <Button size="small" variant="outlined" disabled={busy} onClick={ask}>{busy ? t('Asking…') : ai?.status === 'ok' ? t('Ask again') : t('Ask AI')}</Button>
      </Stack>
      {busy && <Loading />}
      {ai && ai.status !== 'ok' && <Alert severity={ai.status === 'disabled' ? 'info' : 'warning'} sx={{ mb: 1 }}>{ai.message}</Alert>}
      {ai?.status === 'ok' && !aiRows.length && <Typography variant="body2" color="text.secondary">{t('The AI found no link here.')}</Typography>}
      {aiRows.map((s, i) => row(s, `ai${i}`))}
      <Typography variant="subtitle2" sx={{ mt: 2.5, mb: 0.5 }}>{t('Words in common')}</Typography>
      <ErrorNote error={words.error} />
      {words.loading && !words.data && <Loading />}
      {words.data && !wordRows.length && <Typography variant="body2" color="text.secondary">{t('Nothing shares a word with this factor.')}</Typography>}
      {wordRows.map((s, i) => row(s, `w${i}`))}
    </Box>
  );
};

/** What every link states: how the two relate, how much it matters, why, on what evidence and when that was judged. */
const Assessment: React.FC<{ form: Form; set: (f: Form) => void; errors: Record<string, string> }> = ({ form, set, errors }) => (
  <>
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
      <Pick label={t('Contribution')} value={form.relation_type} options={['direct', 'indirect', 'enabling']} onChange={v => set({ ...form, relation_type: v })} />
      <Pick label={t('Relevance')} value={form.relevance} options={['high', 'medium', 'low']} onChange={v => set({ ...form, relevance: v })} />
      <DateField label={t('Assessed on')} value={form.assessed_on} max={today()} error={errors.assessed_on} onChange={v => set({ ...form, assessed_on: v })} />
    </Stack>
    <TextField size="small" label={t('Why they belong together')} required multiline minRows={3} value={form.rationale} error={!!errors.rationale} helperText={errors.rationale ?? t('At least 10 characters.')} onChange={e => set({ ...form, rationale: e.target.value })} />
    <TextField size="small" label={t('Evidence (source, document or indicator)')} multiline minRows={2} value={form.evidence} onChange={e => set({ ...form, evidence: e.target.value })} />
  </>
);

const Frame: React.FC<{ title: string; left?: React.ReactNode; busy: boolean; ready: boolean; error: string; used: Suggestion | null; onClose: () => void; onSave: () => void; children: React.ReactNode }> = ({ title, left, busy, ready, error, used, onClose, onSave, children }) => (
  <Dialog open onClose={onClose} fullWidth maxWidth="md">
    <DialogTitle>{title}</DialogTitle>
    <DialogContent>
      <Grid container spacing={3} direction={{ xs: 'column-reverse', md: 'row' }}>
        {left && <Grid item xs={12} md={5}>{left}</Grid>}
        <Grid item xs={12} md={left ? 7 : 12}>
          <Stack spacing={1.5} sx={{ pt: 1 }}>
            {children}
            {used && <Typography variant="caption" color="text.secondary">{t('The reviewer will see that this was suggested by {0} ({1} sure).', [used.run_id ? t('AI') : METHOD_LABEL[used.method as keyof typeof METHOD_LABEL] ?? used.method, share(used.confidence)])}</Typography>}
            <Typography variant="body2" color="text.secondary">{t('The link counts once the national data steward approves it.')}</Typography>
            {error && <Alert severity="error">{error}</Alert>}
          </Stack>
        </Grid>
      </Grid>
    </DialogContent>
    <DialogActions><Button onClick={onClose}>{t('Cancel')}</Button><Button variant="contained" disabled={busy || !ready} onClick={onSave}>{t('Propose')}</Button></DialogActions>
  </Dialog>
);

/** Propose that a factor contributes to a Capital, Pillar or SDG target, is measured by an indicator (Database §A4.1), or is governed by an official document. */
export const ProposeLink: React.FC<{ ceycode: string; title: string; start?: TargetType; onClose: (saved: boolean) => void }> = ({ ceycode, title, start = 'capital', onClose }) => {
  const act = useAction();
  const frameworks = useNdiQuery<{ capitals: any[]; pillars: any[]; sdg_goals: any[] }>('/frameworks');
  const [type, setType] = useState<TargetType>(start);
  const [goal, setGoal] = useState('');
  const [target, setTarget] = useState('');
  const [form, setForm] = useState(blank);
  const [picked, setPicked] = useState<Suggestion | null>(null);
  const indicators = useNdiQuery<Indicator[]>(type === 'indicator' ? '/indicators' : null);
  const documents = useNdiQuery<{ documents: { id: number; code: string; title: string }[] }>(type === 'document' ? '/governance-documents' : null);
  const targets = useNdiQuery<any[]>(type === 'sdg_target' && goal ? `/frameworks/sdg/${goal}/targets` : null);
  // A suggestion is credited only while its target stays chosen; any other target is the person's own proposal.
  const used = picked && picked.target_type === type && String(picked.target_id) === target ? picked : null;
  const use = (s: Suggestion) => {
    setPicked(s); setType(s.target_type!); setTarget(String(s.target_id)); setGoal(s.goal_id ? String(s.goal_id) : '');
    setForm({ ...form, relevance: s.relevance, relation_type: s.relation_type ?? form.relation_type, rationale: s.rationale ?? (form.rationale || t('Words in common: {0}.', [s.matched.join(', ')])) });
  };
  const save = async () => { if (await act.run('/mappings', 'POST', { ...form, evidence: form.evidence || null, assessed_on: form.assessed_on || null, ceycode, target_type: type, target_id: Number(target), ...credit(used) })) onClose(true); };
  return (
    <Frame title={t('Link {0}', [title])} left={type === 'indicator' || type === 'document' ? undefined : <Suggestions ceycode={ceycode} kind="suggest" used={used} onUse={use} />} busy={act.busy} ready={!!target && form.rationale.trim().length >= 10} error={act.error} used={used} onClose={() => onClose(false)} onSave={save}>
      <Pick label={t('Link to')} value={type} options={['capital', 'pillar', 'sdg_target', 'indicator', 'document']} onChange={v => { setType(v as TargetType); setTarget(''); }} />
      {type === 'sdg_target' && <Pick label={t('Goal')} value={goal} options={frameworkOptions(frameworks.data?.sdg_goals, 'sdg')} onChange={v => { setGoal(v); setTarget(''); }} />}
      {type === 'indicator' ? <IndicatorPick list={indicators.data} value={target} onChange={setTarget} error={act.fields.target_id} />
        : type === 'document' ? <Pick label={label(type)} value={documents.data ? target : ''} options={(documents.data?.documents ?? []).map(d => [String(d.id), `${d.code} ${d.title}`] as [string, string])} onChange={setTarget} error={act.fields.target_id} />
        : type === 'sdg_target' ? <Pick label={t('Target')} value={targets.data ? target : ''} options={(targets.data ?? []).map(x => [String(x.id), `${x.code} ${(x.description_en ?? '').slice(0, 110)}`] as [string, string])} onChange={setTarget} error={act.fields.target_id} />
          : <Pick label={label(type)} value={frameworks.data ? target : ''} options={frameworkOptions(type === 'capital' ? frameworks.data?.capitals : frameworks.data?.pillars, type)} onChange={setTarget} error={act.fields.target_id} />}
      {type === 'indicator' && form.relation_type === 'direct' && <Typography variant="caption" color="text.secondary">{t('A direct link means that the indicator measures this factor itself.')}</Typography>}
      {type === 'document' && documents.data?.documents.length === 0 && <Typography variant="caption" color="text.secondary">{t('No official document is registered yet. The national data steward adds them under Administration.')}</Typography>}
      <Assessment form={form} set={setForm} errors={act.fields} />
    </Frame>
  );
};

/** Propose that this item belongs with an item of another component. */
export const ProposeComponentLink: React.FC<{ ceycode: string; title: string; components: string[]; component: string; onClose: (saved: boolean) => void }> = ({ ceycode, title, components, component, onClose }) => {
  const act = useAction();
  const name = useName();
  const [section, setSection] = useState(component || components[0] || '');
  const [target, setTarget] = useState<Item | null>(null);
  const [form, setForm] = useState(blank);
  const [picked, setPicked] = useState<Suggestion | null>(null);
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const timer = setTimeout(() => setQ(search.trim()), 300); return () => clearTimeout(timer); }, [search]);
  const found = useNdiQuery<{ data: Item[] }>(q.length >= 2 && section ? `/factors${qs({ q, section })}` : null);
  const used = picked && target?.ceycode === picked.target_ceycode ? picked : null;
  const use = (s: Suggestion) => {
    setPicked(s); setSection(s.component!); setTarget({ ceycode: s.target_ceycode!, section: s.component!, name_en: s.label, name_si: null, name_ta: null, level: s.level });
    setForm({ ...form, relevance: s.relevance, relation_type: s.relation_type ?? form.relation_type, rationale: s.rationale ?? (form.rationale || t('Words in common: {0}.', [s.matched.join(', ')])) });
  };
  const save = async () => { if (target && await act.run('/mappings', 'POST', { ...form, evidence: form.evidence || null, assessed_on: form.assessed_on || null, ceycode, target_type: 'component', target_ceycode: target.ceycode, ...credit(used) })) onClose(true); };
  return (
    <Frame title={t('Link {0} to another component', [title])} left={<Suggestions ceycode={ceycode} kind="suggest-components" used={used} keep={s => s.component === section} onUse={use} />}
      busy={act.busy} ready={!!target && form.rationale.trim().length >= 10} error={act.error} used={used} onClose={() => onClose(false)} onSave={save}>
      <Pick label={t('Component')} value={section} options={components.map(c => [c, label(c.toLowerCase())] as [string, string])} onChange={v => { setSection(v); setTarget(null); }} />
      <Autocomplete size="small" options={found.data?.data ?? []} value={target} loading={found.loading} loadingText={t('Searching…')} filterOptions={x => x}
        getOptionLabel={o => `${name(o) || o.ceycode} (${o.ceycode})`} isOptionEqualToValue={(a, b) => a.ceycode === b.ceycode}
        onChange={(_, v) => setTarget(v)} onInputChange={(_, v, reason) => { if (reason === 'input') setSearch(v); }}
        noOptionsText={q.length < 2 ? t('Type at least two letters') : t('Nothing matches')}
        renderInput={p => <TextField {...p} label={t('Item')} placeholder={t('Name, CEYCODE or code')} />}
        renderOption={(props, o) => <li {...props} key={o.ceycode}><Box><Typography variant="body2">{name(o) || o.ceycode}</Typography><Typography variant="caption" color="text.secondary">{[o.ceycode, o.level].filter(Boolean).join(' · ')}</Typography></Box></li>} />
      <Assessment form={form} set={setForm} errors={act.fields} />
    </Frame>
  );
};
