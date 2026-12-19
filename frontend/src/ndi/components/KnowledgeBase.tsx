import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Chip, Link, Stack, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, StatusChip, num, pct, useName } from '../ui';
import { label, t } from '../i18n';
import { FormDialog } from './FormDialog';

interface Target { ok: boolean; reason?: string; matched_by?: 'id' | 'name'; type?: 'capital' | 'pillar' | 'sdg_target' | 'component'; id?: number; ceycode?: string; relation?: string; relevance?: string; label?: string | null }
interface KbRecord {
  id: number; category: string; title: string | null; body: string | null; attrs: Record<string, string | boolean | null>; confidence: number | null;
  review: { status: 'pending' | 'accepted' | 'rejected'; note: string | null; by: string | null }; target: Target | null; mapping: { id: number; status: string } | null;
  source: { id: string; title: string | null; publisher: string | null; url: string | null; official: boolean; accessed_on: string | null } | null; evidence: { quote: string | null } | null;
}
interface KbResponse { near: { ceycode: string; name_en: string | null; name_si: string | null; name_ta: string | null; facts: number }[]; topics: { ran_at: string | null; model: string | null }[]; records: KbRecord[]; counts: Record<string, number>; can_review: boolean; can_propose: boolean }

// The sheets of the scraper's workbook, in their own order.
const CATEGORIES = ['subject', 'technical', 'economic', 'location', 'person', 'organisation', 'goods', 'services', 'knowledge', 'process', 'time', 'management', 'legal', 'legal_provision', 'cross_cutting', 'capital_map', 'pillar_map', 'sdg_map', 'admin_link'];
// Repeat the item the page already shows, so they are left out of each fact.
const SAME_FOR_ITEM = new Set(['Admin_Component', 'Admin_Item_Code', 'Geographic_Level']);
// Field names of the workbook itself stay as the scraper wrote them.
const words = (k: string) => k.replace(/_/g, ' ').replace(/^\w/, c => c.toUpperCase());

/** What proposing a researched fact as a link needs to know about it. */
export type Proposable = Pick<KbRecord, 'id' | 'body' | 'attrs' | 'target'> & { source: { id?: string; publisher: string | null; url: string | null } | null; evidence: { quote: string | null } | null };

export const ProposeFromFact: React.FC<{ ceycode: string; record: Proposable; onClose: (saved: boolean) => void }> = ({ ceycode, record, onClose }) => {
  const act = useAction();
  const target = record.target!;
  const [rationale, setRationale] = useState(String(record.attrs.Rationale ?? record.attrs.Relation_Rationale ?? record.body ?? ''));
  const save = async () => {
    const component = target.type === 'component';
    if (await act.run('/mappings', 'POST', { ceycode, kb_record_id: record.id, target_type: target.type, target_id: component ? null : target.id, target_ceycode: component ? target.ceycode : null, relation_type: target.relation, relevance: target.relevance, rationale,
      evidence: record.evidence?.quote ? `${record.evidence.quote} (${record.source?.url ?? record.source?.publisher ?? record.source?.id})` : null })) onClose(true);
  };
  return (
    <FormDialog title={t('Propose as a link')} save={t('Propose')} error={act.error} busy={act.busy} ready={rationale.trim().length >= 10} onClose={() => onClose(false)} onSave={save}>
      <Typography variant="body2"><b>{label(target.type)}</b> {target.label}</Typography>
      {target.matched_by === 'name' && <Alert severity="warning">{t('Matched to the master by name only. Check that it is the same item.')}</Alert>}
      <TextField size="small" label={t('Why they belong together')} value={rationale} onChange={e => setRationale(e.target.value)} multiline minRows={3} required helperText={t('Read the source first, and correct the wording where it claims too much.')} />
    </FormDialog>
  );
};

const FactRow: React.FC<{ r: KbRecord; data: KbResponse; onPropose: () => void; onReviewed: () => void }> = ({ r, data, onPropose, onReviewed }) => {
  const act = useAction();
  const [rejecting, setRejecting] = useState(false);
  const [note, setNote] = useState('');
  const review = async (status: string) => { if (await act.run(`/kb/records/${r.id}/review`, 'POST', { status, note: note || null })) onReviewed(); };
  const heading = r.target?.ok ? r.target.label ?? r.title : r.title && /^[a-z0-9_]+$/.test(r.title) ? words(r.title) : r.title;
  const shown = new Set([r.title, r.body, heading, r.evidence?.quote].filter(Boolean).map(String));
  const attrs = Object.entries(r.attrs).filter(([k, v]) => !k.startsWith('_') && !SAME_FOR_ITEM.has(k) && v !== null && v !== '' && !shown.has(String(v)));
  const s = r.source;
  const reviewable = data.can_review && r.review.status === 'pending';
  const proposable = data.can_propose && !!r.target?.ok && !r.mapping && r.review.status !== 'rejected';
  return (
    <Box sx={{ py: 1.75, borderTop: 1, borderColor: 'divider' }}>
      <Stack direction="row" alignItems="flex-start" justifyContent="space-between" useFlexGap sx={{ gap: 1, flexWrap: 'wrap' }}>
        <Box sx={{ minWidth: 0, flex: '1 1 260px' }}>
          <Typography sx={{ fontWeight: 600, overflowWrap: 'anywhere' }}>{heading || '—'}</Typography>
          {r.body && r.body !== heading && <Typography variant="body2" sx={{ mt: 0.25 }}>{r.body}</Typography>}
        </Box>
        <StatusChip status={r.review.status} />
      </Stack>
      {attrs.length > 0 && (
        <Box component="dl" sx={{ m: 0, mt: 1, display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'minmax(120px, max-content) 1fr' }, columnGap: 2, rowGap: { xs: 0, sm: 0.25 } }}>
          {attrs.map(([k, v]) => (
            <React.Fragment key={k}>
              <Typography component="dt" variant="caption" color="text.secondary">{words(k)}</Typography><Typography component="dd" variant="caption" sx={{ m: 0, mb: { xs: 0.5, sm: 0 }, overflowWrap: 'anywhere' }}>{String(v)}</Typography>
            </React.Fragment>
          ))}
        </Box>
      )}
      {r.evidence?.quote && <Typography component="blockquote" variant="body2" sx={{ m: 0, mt: 1, p: 1.25, bgcolor: 'grey.50' }}>“{r.evidence.quote}”</Typography>}
      <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 0.75 }}>
        {s ? (s.url ? <Link href={s.url} target="_blank" rel="noopener noreferrer nofollow">{s.publisher || s.title || s.url}</Link> : s.publisher || s.title) : t('No source named')}
        {[s && (s.official ? t('official source') : t('not an official source')), s?.accessed_on && t('read {0}', [s.accessed_on]), r.confidence !== null && t('{0} sure', [pct(Math.round(r.confidence * 100))]),
          r.target && !r.target.ok && t('cannot become a link: {0}', [r.target.reason]), r.mapping && `${t('proposed as a link')} (${label(r.mapping.status)})`, r.review.status !== 'pending' && [r.review.by, r.review.note].filter(Boolean).join(': ')]
          .filter(Boolean).map(x => ` · ${x}`).join('')}
      </Typography>
      {(reviewable || proposable) && (
        <Stack direction="row" alignItems="center" sx={{ mt: 1, flexWrap: 'wrap', gap: 1 }} useFlexGap>
          {reviewable && !rejecting && <><Button size="small" variant="outlined" disabled={act.busy} onClick={() => review('accepted')}>{t('Accept')}</Button><Button size="small" variant="outlined" color="error" onClick={() => setRejecting(true)}>{t('Reject')}</Button></>}
          {rejecting && <>
            <TextField size="small" label={t('What is wrong?')} value={note} onChange={e => setNote(e.target.value)} sx={{ minWidth: 240, flex: 1 }} autoFocus />
            <Button size="small" variant="contained" color="error" disabled={act.busy || !note.trim()} onClick={() => review('rejected')}>{t('Reject')}</Button><Button size="small" onClick={() => setRejecting(false)}>{t('Cancel')}</Button>
          </>}
          {proposable && !rejecting && <Button size="small" variant="outlined" onClick={onPropose}>{t('Propose as a link')}</Button>}
        </Stack>
      )}
      {act.error && <Alert severity="error" sx={{ mt: 1 }}>{act.error}</Alert>}
    </Box>
  );
};

/** Facts the CEYSTEM web scraper drafted for this item, with the source and quotation behind each. */
const KnowledgeBase: React.FC<{ ceycode: string; onMapped?: () => void }> = ({ ceycode, onMapped }) => {
  const name = useName();
  const { data, error, reload } = useNdiQuery<KbResponse>(`/factors/${encodeURIComponent(ceycode)}/knowledge`);
  const [category, setCategory] = useState('');
  const [status, setStatus] = useState('all');
  const [proposing, setProposing] = useState<KbRecord | null>(null);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  if (!data.records.length) return (
    <Box>
      <Empty>{t('The web scraper has gathered nothing about this item yet.')}</Empty>
      {data.near.length > 0 && <>
        <Typography variant="subtitle2" component="h3">{t('Nearest items with web knowledge')}</Typography>
        {data.near.map(n => (
          <Stack key={n.ceycode} direction="row" justifyContent="space-between" sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
            <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(n.ceycode)}?tab=knowledge`} underline="hover" color="inherit">{name(n) || n.ceycode}</Link><Typography variant="body2" color="text.secondary">{t('{0} facts', [num(n.facts)])}</Typography>
          </Stack>
        ))}
      </>}
    </Box>
  );
  const of = (c: string) => data.records.filter(r => r.category === c);
  const present = CATEGORIES.filter(c => of(c).length);
  const active = of(category).length ? category : present[0];
  const rows = of(active).filter(r => status === 'all' || r.review.status === status);
  const run = data.topics.find(x => x.ran_at);
  return (
    <Box>
      <Alert severity="info" icon={false} sx={{ mb: 2 }}>{t('An AI web scraper drafted these from public pages. They become official only when the steward accepts them.')}{run && ` ${run.ran_at}, ${run.model}.`}</Alert>
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '200px minmax(0, 1fr)' }, gap: { xs: 1.5, md: 3 } }}>
        <Box component="nav" aria-label={t('Kinds of facts')} sx={{ display: 'flex', flexDirection: { xs: 'row', md: 'column' }, flexWrap: { xs: 'wrap', md: 'nowrap' }, gap: 0.5, alignSelf: 'start' }}>
          {present.map(c => (
            <Button key={c} size="small" onClick={() => setCategory(c)} variant={c === active ? 'contained' : 'text'} disableElevation sx={{ justifyContent: 'space-between', gap: 1, textAlign: 'left', color: c === active ? undefined : 'text.primary' }}>
              <span>{label(c)}</span><Box component="span" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(of(c).length)}</Box>
            </Button>
          ))}
        </Box>
        <Box sx={{ minWidth: 0 }}>
          <Stack direction="row" sx={{ mb: 1, flexWrap: 'wrap', gap: 0.5 }} useFlexGap>
            {['all', 'pending', 'accepted', 'rejected'].filter(s => s === 'all' || data.counts[s]).map(s => (
              <Chip key={s} size="small" label={s === 'all' ? t('All') : `${label(s)} (${num(of(active).filter(r => r.review.status === s).length)})`} variant={status === s ? 'filled' : 'outlined'} color={status === s ? 'primary' : 'default'} onClick={() => setStatus(s)} />
            ))}
          </Stack>
          {!rows.length && <Typography color="text.secondary" sx={{ py: 2 }}>{t('Nothing with this status.')}</Typography>}
          {rows.map(r => <FactRow key={r.id} r={r} data={data} onPropose={() => setProposing(r)} onReviewed={reload} />)}
        </Box>
      </Box>
      {proposing && <ProposeFromFact ceycode={ceycode} record={proposing} onClose={saved => { setProposing(null); if (saved) { reload(); onMapped?.(); } }} />}
    </Box>
  );
};
export default KnowledgeBase;
