import React, { useState } from 'react';
import { Alert, Box, Button, Stack, Typography } from '@mui/material';
import { GeoUnit, qs, useNdiQuery } from '../api';
import { AccessChip, Empty, ErrorNote, Loading, Pager, StatusChip, day, useEvidenceFile, useName } from '../ui';
import { label, t } from '../i18n';
import { CardPicture } from '../../components/dataCard/CardFace';
import { CardImage, Credit } from './CardPictures';

interface FileRow { id: number; title: string | null; original_name: string; evidence_type: string; document_date: string | null; access_level: string; verified_at: string | null; created_at: string; source_name: string | null; gn_name_en: string | null; gn_name_si: string | null; gn_name_ta: string | null }

/** The files behind the records of the card's place and subject: source, date, type and whether anybody checked them (guideline §8 Evidence). */
const CardEvidence: React.FC<{ ceycode: string; title: string; area: GeoUnit }> = ({ ceycode, title, area }) => {
  const name = useName();
  const open = useEvidenceFile();
  const [page, setPage] = useState(1);
  const [problem, setProblem] = useState('');
  const { data, error } = useNdiQuery<{ data: FileRow[]; total: number; page: number; page_size: number }>(`/data-cards/${encodeURIComponent(ceycode)}/evidence${qs({ geography_id: area.code, page })}`);
  if (!data) return error ? <ErrorNote error={error} /> : <Loading />;
  return (
    <Box>
      {problem && <Alert severity="error" sx={{ mb: 1 }}>{problem}</Alert>}
      {!data.total && <Empty>{t('No evidence file has been recorded for {0} in {1}.', [title, name(area)])}</Empty>}
      {data.data.map(e => (
        <Stack key={e.id} direction="row" sx={{ py: 1, gap: 1.5, alignItems: 'center', borderTop: 1, borderColor: 'divider' }}>
          <Box sx={{ flex: 1, minWidth: 0 }}>
            <Button size="small" sx={{ px: 0, textAlign: 'left', overflowWrap: 'anywhere' }} onClick={() => { setProblem(''); open(e).catch(x => setProblem(x.message)); }}>{e.title || e.original_name}</Button>
            <Typography variant="caption" color="text.secondary" component="div">{[label(e.evidence_type), e.source_name ?? t('No source named'), day(e.document_date ?? e.created_at), name({ name_en: e.gn_name_en, name_si: e.gn_name_si, name_ta: e.gn_name_ta })].filter(Boolean).join(' · ')}</Typography>
          </Box>
          <AccessChip level={e.access_level} /><StatusChip status={e.verified_at ? 'verified' : 'pending'} group="card" />
        </Stack>
      ))}
      <Pager page={{ current_page: data.page, last_page: Math.max(1, Math.ceil(data.total / data.page_size)), total: data.total }} onPage={setPage} />
    </Box>
  );
};

/** The item's photos as evidence (guideline §8 Evidence: source, date, type, verification). A photo is of the item, so it is the same in every place. */
export const CardPhotos: React.FC<{ images: CardImage[]; title: string }> = ({ images, title }) => {
  const name = useName();
  if (!images.length) return <Empty>{t('No photo of {0} has been recorded.', [title])}</Empty>;
  const type = (i: CardImage) => i.of ? t('Picture of the group {0}', [name(i.of)]) : i.origin === 'category' ? t('The picture of its category') : i.origin === 'catalogue' ? t('From an open catalogue') : t('Sent by a contributor');
  return (
    <Box>
      {images.map((i, n) => (
        <Stack key={i.id ?? `${i.origin}${n}`} direction="row" sx={{ py: 1.25, gap: 2, alignItems: 'center', borderTop: 1, borderColor: 'divider' }}>
          <Box sx={{ width: 112, flexShrink: 0 }}><CardPicture image={i} emptyText="" /></Box>
          <Box sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="body2" sx={{ fontWeight: 600, overflowWrap: 'anywhere' }}>{i.alt_text || title}</Typography>
            <Typography variant="caption" color="text.secondary" component="div">{[type(i), i.added_at && t('added {0}', [day(i.added_at)]), i.reviewed_at && t('checked {0}', [day(i.reviewed_at)])].filter(Boolean).join(' · ')}</Typography>
            <Credit image={i} source />
          </Box>
          <StatusChip status={i.status === 'approved' ? 'verified' : 'pending'} group="card" />
        </Stack>
      ))}
    </Box>
  );
};
export default CardEvidence;
