import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Stack, Typography } from '@mui/material';
import { qs, useNdiQuery } from '../api';
import { MappingBadge, StatusChip, num, pct, useName } from '../ui';
import { label, t } from '../i18n';
import { ProposeFromFact } from './KnowledgeBase';

type Names = { name_en: string | null; name_si: string | null; name_ta: string | null };
export type TargetKind = 'capital' | 'pillar' | 'sdg_target';
export interface Related {
  target_type: TargetKind; target_id: number; target: Names & { code: string; goal_id?: number }; place: 'here' | 'above' | 'below'; basis: 'link' | 'research'; status: string; relation_type: string; relevance: string | null;
  reason: string | null; confidence: number | null; kb_record_id: number | null; source_name: string | null; source_url: string | null; official: boolean | null; quote: string | null; items: number; approved: number; ceycode: string; item: Names | null;
}
interface WordSuggestion { target_type: string; target_id: number; label: string; confidence: number; matched: string[] }
const share = (v: number) => pct(Math.round(v * 100));

const Group: React.FC<{ title: string; note: React.ReactNode; children: React.ReactNode }> = ({ title, note, children }) => (
  <Box component="section" sx={{ mt: 3 }}>
    <Typography variant="subtitle1" component="h3" sx={{ fontWeight: 600 }}>{title}</Typography>
    <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{note}</Typography>
    {children}
  </Box>
);

/** The Capitals, Pillars or SDG targets that reach an item without a reviewed link: from the web research, from above, from below and from its name. */
const FactorTargets: React.FC<{ ceycode: string; kind: TargetKind; rows: Related[]; linked: boolean; proposer: boolean; onPropose: () => void; onChanged: () => void }> = ({ ceycode, kind, rows, linked, proposer, onPropose, onChanged }) => {
  const name = useName();
  const [proposing, setProposing] = useState<Related | null>(null);
  const of = (place: Related['place']) => rows.filter(r => r.target_type === kind && r.place === place);
  const here = of('here'), above = of('above'), below = of('below');
  // Words of the name are the weakest ground, so they are offered only when nothing better is known about the item itself.
  const words = useNdiQuery<{ suggestions: WordSuggestion[] }>(proposer && !linked && !here.length ? `/mappings/suggest${qs({ ceycode })}` : null);
  const guesses = (words.data?.suggestions ?? []).filter(s => s.target_type === kind);
  const title = (r: Related) => (kind === 'sdg_target' ? `${r.target.code} ${name(r.target)}` : name(r.target));
  const href = (r: Related) => `/ndi/frameworks/${kind === 'sdg_target' ? 'sdg' : kind}/${kind === 'sdg_target' ? r.target.goal_id : r.target_id}`;
  const row = (r: Related, extra: React.ReactNode) => (
    <Box key={r.target_id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
      <Link component={RouterLink} to={href(r)} underline="hover" color="inherit" sx={{ fontWeight: 600, overflowWrap: 'anywhere' }}>{title(r)}</Link>
      {extra}
    </Box>
  );
  if (!linked && !here.length && !above.length && !below.length && !guesses.length && !words.loading) return <Typography color="text.secondary">{t('No link yet.')}</Typography>;
  return (
    <>
      {here.length > 0 && (
        <Group title={t('Found by the web research')} note={t('Not official yet. Each becomes a link when someone proposes it and the steward approves it.')}>
          {here.map(r => row(r, <>
            <Box sx={{ my: 0.5 }}><MappingBadge relation={r.relation_type} relevance={r.relevance ?? undefined} status={r.status === 'accepted' ? 'accepted' : 'pending'} /></Box>
            {r.reason && <Typography variant="body2">{r.reason}</Typography>}
            <Stack direction="row" alignItems="center" useFlexGap sx={{ mt: 0.5, gap: 1.5, flexWrap: 'wrap' }}>
              <Typography variant="caption" color="text.secondary">
                {r.source_url ? <Link href={r.source_url} target="_blank" rel="noopener noreferrer nofollow">{r.source_name || r.source_url}</Link> : r.source_name || t('No source named')}
                {[r.official !== null && (r.official ? t('official source') : t('not an official source')), r.confidence !== null && t('{0} sure', [share(r.confidence)])].filter(Boolean).map(x => ` · ${x}`).join('')}
              </Typography>
              {proposer && <Button size="small" variant="outlined" onClick={() => setProposing(r)}>{t('Propose as a link')}</Button>}
            </Stack>
          </>))}
        </Group>
      )}
      {above.length > 0 && (
        <Group title={t('From the item above')} note={<>{t('These belong to')} <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(above[0].ceycode)}`}>{above[0].item ? name(above[0].item) : above[0].ceycode}</Link></>}>
          {above.map(r => row(r, <Typography variant="body2" color="text.secondary">{r.approved ? label('approved') : t('Not checked yet')}{r.reason ? ` · ${r.reason}` : ''}</Typography>))}
        </Group>
      )}
      {below.length > 0 && (
        <Group title={t('From the items below')} note={t('How many items under this one point to each.')}>
          {below.map(r => (
            <Stack key={r.target_id} direction="row" justifyContent="space-between" spacing={2} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
              <Link component={RouterLink} to={href(r)} underline="hover" color="inherit" sx={{ minWidth: 0, overflowWrap: 'anywhere' }}>{title(r)}</Link>
              <Typography variant="body2" color="text.secondary" sx={{ flexShrink: 0, textAlign: 'right' }}>{t('{0} items, {1} approved', [num(r.items), num(r.approved)])}</Typography>
            </Stack>
          ))}
        </Group>
      )}
      {guesses.length > 0 && (
        <Group title={t('Suggested by its name')} note={t('Only words in common. Read them as a starting point, not as a finding.')}>
          {guesses.map(s => (
            <Stack key={s.target_id} direction="row" justifyContent="space-between" spacing={2} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
              <Typography variant="body2">{s.label}</Typography><Typography variant="body2" color="text.secondary" sx={{ textAlign: 'right' }}>{`${s.matched.join(', ')} · ${t('{0} sure', [share(s.confidence)])}`}</Typography>
            </Stack>
          ))}
          <Button size="small" variant="outlined" sx={{ mt: 1 }} onClick={onPropose}>{t('Propose a link')}</Button>
        </Group>
      )}
      {proposing && <ProposeFromFact ceycode={ceycode} onClose={saved => { setProposing(null); if (saved) onChanged(); }} record={{
        id: proposing.kb_record_id!, body: proposing.reason, attrs: {}, evidence: { quote: proposing.quote }, source: { publisher: proposing.source_name, url: proposing.source_url },
        target: { ok: true, type: kind, id: proposing.target_id, relation: proposing.relation_type, relevance: proposing.relevance ?? undefined, label: title(proposing) },
      }} />}
    </>
  );
};
export default FactorTargets;
