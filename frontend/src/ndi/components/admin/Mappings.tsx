import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Checkbox, Chip, Link, Stack, TextField, Typography } from '@mui/material';
import { Paged, qs, useAction, useNdiQuery } from '../../api';
import { Empty, ErrorNote, Loading, MappingBadge, Pager, day, human, num, pct, useName } from '../../ui';
import { frameworkName, label, t } from '../../i18n';
import { Pick } from '../Pick';
import { useSelection } from './useSelection';

/** Where a machine suggestion came from, by the method stored with it. */
const method = (m: string | null) => (m?.startsWith('claude') ? t('AI suggestion') : m?.startsWith('scraper') ? t('from collected facts') : m?.startsWith('questionnaire') ? t('from the questionnaire') : t('suggested by matching names'));

/** Links between factors and Capitals, Pillars, SDG targets, indicators, official documents and other components: nothing counts until a steward approves it (Proposal §7–9). */
const Mappings: React.FC<{ steward: boolean }> = ({ steward }) => {
  const name = useName();
  const [filter, setFilter] = useState({ status: 'pending', target_type: '' });
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<any>>(`/mappings${qs({ ...filter, page })}`);
  const fw = useNdiQuery<any>('/frameworks').data;
  const act = useAction();
  const [notes, setNotes] = useState<Record<number, string>>({});
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  const chosen = useSelection((list.data?.data ?? []).filter(m => m.status === 'pending').map(m => m.id));
  const run = async (path: string, body: unknown) => { if (await act.run(path, 'POST', body)) { chosen.clear(); list.reload(); } };
  const framework = (kind: 'capital' | 'pillar', id: number) => { const row = fw?.[kind === 'capital' ? 'capitals' : 'pillars']?.find((x: any) => x.id === id); return row ? frameworkName(row, kind) : '…'; };
  const target = (m: any) => (m.target_type === 'component' ? `${name({ name_en: m.target_name_en, name_si: m.target_name_si, name_ta: m.target_name_ta })} (${human(String(m.target_section).toLowerCase())}, ${m.target_ceycode})`
    : m.target_type === 'indicator' ? name({ name_en: m.indicator_name_en, name_si: m.indicator_name_si, name_ta: m.indicator_name_ta })
      : m.target_type === 'document' ? `${m.document_code} ${m.document_title}`
      : m.target_type === 'sdg_target' ? `${m.sdg_target_code} ${m.sdg_target_description ?? ''}` : framework(m.target_type, m.target_type === 'capital' ? m.capital_id : m.pillar_id));

  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 200 }}><Pick label={t('Status')} value={filter.status} options={['pending', 'approved', 'rejected']} onChange={v => set({ status: v })} /></Box>
        <Box sx={{ minWidth: 240 }}><Pick label={t('Linked to')} value={filter.target_type} options={['capital', 'pillar', 'sdg_target', 'indicator', 'component', 'document']} empty={t('All')} onChange={v => set({ target_type: v })} /></Box>
      </Stack>
      {!steward && <Alert severity="info" sx={{ mb: 2 }}>{t('You can propose links on the Data Cards. The national data steward approves them.')}</Alert>}
      <ErrorNote error={list.error || act.error} />
      {list.loading && !list.data && <Loading />}
      {steward && filter.status === 'pending' && !!list.data?.data.length && (
        <Stack direction="row" alignItems="center" sx={{ gap: 1, py: 1, flexWrap: 'wrap' }}>
          {chosen.all}
          <Button variant="contained" disabled={act.busy || !chosen.ids.length} onClick={() => run('/mappings/review', { ids: chosen.ids, status: 'approved' })}>{t('Approve the chosen links')} ({num(chosen.ids.length)})</Button>
        </Stack>
      )}
      {list.data?.data.map(m => {
        const note = notes[m.id] ?? '';
        const retire = m.status === 'approved' && !m.valid_to;
        return (
          <Box key={m.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
            <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
              {steward && m.status === 'pending' && <Checkbox checked={chosen.has(m.id)} onChange={() => chosen.toggle(m.id)} inputProps={{ 'aria-label': t('Choose {0}', [name({ name_en: m.factor_name_en, name_si: m.factor_name_si, name_ta: m.factor_name_ta }) || m.ceycode]) }} sx={{ ml: -1.25 }} />}
              <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(m.ceycode)}`} underline="hover" sx={{ fontWeight: 600 }}>{name({ name_en: m.factor_name_en, name_si: m.factor_name_si, name_ta: m.factor_name_ta }) || m.ceycode}</Link>
              <Typography variant="caption" color="text.secondary">{m.ceycode}</Typography>
              <Typography variant="body2">→ {label(m.target_type)}: {target(m)}</Typography>
              <MappingBadge relation={m.relation_type} status={m.status} relevance={m.relevance} />
              {m.suggested && <Chip size="small" variant="outlined" label={[method(m.suggestion_method), m.confidence !== null && t('confidence {0}', [pct(100 * Number(m.confidence))])].filter(Boolean).join(', ')} />}
              {m.valid_to && <Chip size="small" label={t('Retired {0}', [day(m.valid_to)])} />}
            </Stack>
            <Typography variant="body2" sx={{ mt: 0.5 }}>{[m.document_summary, m.rationale].filter(Boolean).join(' ')}</Typography>
            {m.evidence && <Typography variant="body2" color="text.secondary">{t('Evidence')}: {/^https?:\/\/\S+$/.test(m.evidence) ? <Link href={m.evidence} target="_blank" rel="noopener noreferrer nofollow" sx={{ overflowWrap: 'anywhere' }}>{m.evidence}</Link> : m.evidence}</Typography>}
            <Typography variant="caption" color="text.secondary" component="div">{[t('Proposed by {0}', [m.proposed_by_name ?? '—']), m.assessed_on && t('assessed {0}', [day(m.assessed_on)]), m.reviewed_by_name && t('reviewed by {0}', [m.reviewed_by_name]), m.review_note].filter(Boolean).join(' · ')}</Typography>
            {steward && (m.status === 'pending' || retire) && (
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1 }}>
                <TextField size="small" fullWidth label={retire ? t('Reason to retire the link') : t('Note (needed to reject)')} value={note} onChange={e => setNotes({ ...notes, [m.id]: e.target.value })} />
                {retire ? <Button disabled={act.busy || note.trim().length < 5} onClick={() => run(`/mappings/${m.id}/retire`, { reason: note })}>{t('Retire')}</Button> : <>
                  <Button variant="contained" disabled={act.busy} onClick={() => run('/mappings/review', { ids: [m.id], status: 'approved', note: note || null })}>{t('Approve')}</Button>
                  <Button color="error" disabled={act.busy || !note.trim()} onClick={() => run('/mappings/review', { ids: [m.id], status: 'rejected', note })}>{t('Reject')}</Button></>}
              </Stack>
            )}
          </Box>
        );
      })}
      {list.data && !list.data.data.length && <Empty>{filter.status === 'pending' ? t('No links are waiting for a decision.') : t('Nothing found')}</Empty>}
      <Pager page={list.data} onPage={setPage} />
    </Box>
  );
};
export default Mappings;
