import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Link, Stack, Typography } from '@mui/material';
import { useNdiQuery } from '../api';
import { Empty, ErrorNote, Loading, MappingBadge, StatusChip, day, num, useEvidenceFile, useName } from '../ui';
import { label, t } from '../i18n';
import { Part } from './CardFacts';
import { toItem } from './CardHead';

interface Law { id: number; code: string; title: string; doc_type: string; issued_by: string | null; issued_on: string | null; effective_from: string | null; effective_to: string | null; summary: string | null; uri: string | null; status: string; force: string;
  relation_type: string; relevance: string; rationale: string; link_status: string; depth: number; item_ceycode: string; name_en: string | null; name_si: string | null; name_ta: string | null; provisions: number; files: { id: number; title: string | null; original_name: string }[] }
interface Named { id: number; category: string; title: string | null; body: string | null; review_status: string; number: string | null; year: string | null; issued_by: string | null; kind: string | null; source_title: string | null; publisher: string | null; url: string | null; official: boolean | null }

/** Legal tab (guideline §8): the laws and circulars linked to the item or to what it belongs to, and, kept apart, those a web search named. */
const CardLegal: React.FC<{ ceycode: string; onPropose?: () => void }> = ({ ceycode, onPropose }) => {
  const name = useName();
  const open = useEvidenceFile();
  const [problem, setProblem] = useState('');
  const { data, error } = useNdiQuery<{ data: Law[]; research: Named[] }>(`/data-cards/${encodeURIComponent(ceycode)}/legal`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  return (
    <Box>
      <Part title={t('Official documents')} note={t('Acts, regulations and circulars that govern this item or a group it belongs to. They are the same in every place.')} action={onPropose && <Button variant="outlined" size="small" onClick={onPropose}>{t('Link a document')}</Button>}>
        {problem && <Alert severity="error" sx={{ mb: 1 }}>{problem}</Alert>}
        {!data.data.length && <Empty>{t('No official document is linked to this item yet.')}</Empty>}
        {data.data.map(l => (
          <Box key={l.id} sx={{ py: 1.5, borderTop: 1, borderColor: 'divider' }}>
            <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, alignItems: 'center' }}><Typography sx={{ fontWeight: 600, minWidth: 0 }}>{l.title}</Typography><StatusChip status={l.force} group="law" /></Stack>
            <Typography variant="body2" color="text.secondary">{[l.code, label(l.doc_type), l.issued_by, l.issued_on && t('issued {0}', [day(l.issued_on)]), l.effective_from && t('in force from {0}', [day(l.effective_from)]), l.effective_to && t('until {0}', [day(l.effective_to)]), l.provisions > 0 && t('{0} provisions', [num(l.provisions)])].filter(Boolean).join(' · ')}</Typography>
            {l.summary && <Typography variant="body2" sx={{ mt: 0.5, maxWidth: '75ch' }}>{l.summary}</Typography>}
            <Typography variant="body2" sx={{ mt: 0.5, maxWidth: '75ch' }}>{l.rationale}</Typography>
            <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, mt: 0.75, alignItems: 'center' }}>
              <MappingBadge relation={l.relation_type} status={l.link_status} relevance={l.relevance} />
              {l.depth > 0 && <Typography variant="caption" color="text.secondary">{t('through')} <Link component={RouterLink} to={`${toItem(l.item_ceycode)}?tab=legal`}>{name(l) || l.item_ceycode}</Link></Typography>}
              {l.uri && <Button size="small" variant="outlined" href={l.uri} target="_blank" rel="noopener noreferrer">{t('Open the document')}</Button>}
              {l.files.map(f => <Button key={f.id} size="small" variant="outlined" onClick={() => { setProblem(''); open(f).catch(e => setProblem(e.message)); }}>{f.title || f.original_name}</Button>)}
              {!l.uri && !l.files.length && <Typography variant="caption" color="text.secondary">{t('The document itself has not been added yet.')}</Typography>}
            </Stack>
          </Box>
        ))}
      </Part>
      {data.research.length > 0 && (
        <Part title={t('Named by the web search')} note={t('An AI found these on public pages. They are not official until somebody has checked them.')}>
          {data.research.map(r => (
            <Box key={r.id} sx={{ py: 1.25, borderTop: 1, borderColor: 'divider' }}>
              <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, alignItems: 'center' }}><Typography variant="body2" sx={{ fontWeight: 600 }}>{r.title || label(r.category)}</Typography><StatusChip status={r.review_status} /></Stack>
              {r.body && r.body !== r.title && <Typography variant="body2" sx={{ maxWidth: '75ch' }}>{r.body}</Typography>}
              <Typography variant="caption" color="text.secondary" component="div">{[r.kind && label(r.kind.toLowerCase()), r.number, r.year, r.issued_by].filter(Boolean).join(' · ')}{r.url && <> · <Link href={r.url} target="_blank" rel="noopener noreferrer nofollow">{r.publisher || r.source_title || r.url}</Link></>}</Typography>
            </Box>
          ))}
        </Part>
      )}
    </Box>
  );
};
export default CardLegal;
