import React, { useState } from 'react';
import { Alert, Box, Button, Link, Stack, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { StatusChip, pct } from '../ui';
import { t } from '../i18n';

interface ProfileImage { url: string; page: string | null; creator: string | null; licence: string; attribution: string }
interface Profile {
  id: number; description: string | null; key_facts: string[]; images: ProfileImage[];
  source: { title: string | null; url: string | null; name: string | null; retrieved_on: string | null };
  confidence: number | null; shared_source: number | null;
  review: { status: 'pending' | 'accepted' | 'rejected'; note: string | null; by: string | null };
}

/** A photo, always with its licence and credit; one that no longer loads is dropped rather than shown broken. */
const Photo: React.FC<{ img: ProfileImage; alt: string; main?: boolean }> = ({ img, alt, main }) => {
  const [broken, setBroken] = useState(false);
  if (broken) return null;
  return (
    <Box component="figure" sx={{ m: 0, minWidth: 0 }}>
      <Box component="img" src={img.url} alt={alt} loading="lazy" referrerPolicy="no-referrer" onError={() => setBroken(true)}
        sx={{ display: 'block', width: '100%', aspectRatio: main ? '4 / 3' : '1 / 1', objectFit: 'cover', borderRadius: 1, bgcolor: 'grey.100' }} />
      <Typography component="figcaption" variant="caption" color="text.secondary" sx={{ display: 'block', mt: 0.5, overflowWrap: 'anywhere' }}>
        {img.page ? <Link href={img.page} target="_blank" rel="noopener noreferrer nofollow" color="inherit">{img.attribution}</Link> : img.attribution} · {img.licence}
      </Typography>
    </Box>
  );
};

/** The item's description and photos, drafted by the CEYSTEM component scraper. Shown as a draft until the steward accepts it. */
const ItemProfile: React.FC<{ ceycode: string; name: string }> = ({ ceycode, name }) => {
  const { data, reload } = useNdiQuery<{ profile: Profile | null; can_review: boolean }>(`/factors/${encodeURIComponent(ceycode)}/profile`);
  const act = useAction();
  const [rejecting, setRejecting] = useState(false);
  const [note, setNote] = useState('');
  const p = data?.profile;
  if (!p || (!p.description && !p.images.length)) return null;
  const review = async (status: string) => { if (await act.run(`/kb/profiles/${p.id}/review`, 'POST', { status, note: note || null })) { setRejecting(false); reload(); } };
  const s = p.source;
  const [main, ...more] = p.images;
  return (
    <Box component="section" aria-label={t('About this item')} sx={{ mt: 2, p: { xs: 1.5, md: 2 }, border: 1, borderColor: 'divider', borderRadius: 1,
      display: 'grid', gridTemplateColumns: { xs: '1fr', sm: main ? 'minmax(180px, 260px) minmax(0, 1fr)' : '1fr' }, gap: 2 }}>
      {main && (
        <Stack spacing={1} sx={{ minWidth: 0 }}>
          <Photo img={main} alt={name} main />
          {more.length > 0 && <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(2, 1fr)', gap: 1 }}>{more.map(i => <Photo key={i.url} img={i} alt={name} />)}</Box>}
        </Stack>
      )}
      <Box sx={{ minWidth: 0 }}>
        <Stack direction="row" justifyContent="space-between" alignItems="flex-start" useFlexGap sx={{ gap: 1, flexWrap: 'wrap' }}>
          <Typography variant="subtitle1" component="h2" sx={{ fontWeight: 600 }}>{t('About this item')}</Typography>
          <StatusChip status={p.review.status} />
        </Stack>
        {p.description && <Typography variant="body2" sx={{ mt: 0.75, whiteSpace: 'pre-line' }}>{p.description}</Typography>}
        {p.key_facts.length > 0 && <Box component="ul" sx={{ m: 0, mt: 1, pl: 2.5, typography: 'body2' }}>{p.key_facts.map(k => <li key={k}>{k}</li>)}</Box>}
        {!!p.shared_source && <Alert severity="warning" sx={{ mt: 1.25 }}>{t('The same general page was used for {0} items, so this may describe a wider area or a related item rather than this one.', [p.shared_source])}</Alert>}
        <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>
          {s.url ? <Link href={s.url} target="_blank" rel="noopener noreferrer nofollow">{s.title || s.name || s.url}</Link> : s.title || t('No source named')}
          {[s.name && s.title && s.name !== s.title && s.name, s.retrieved_on && t('read {0}', [s.retrieved_on]), p.confidence !== null && t('{0} sure', [pct(Math.round(p.confidence * 100))]),
            p.review.status === 'pending' ? t('AI draft, awaiting the steward') : [p.review.by, p.review.note].filter(Boolean).join(': ')].filter(Boolean).map(x => ` · ${x}`).join('')}
        </Typography>
        {data.can_review && p.review.status === 'pending' && (
          <Stack direction="row" alignItems="center" useFlexGap sx={{ mt: 1, flexWrap: 'wrap', gap: 1 }}>
            {!rejecting && <><Button size="small" variant="outlined" disabled={act.busy} onClick={() => review('accepted')}>{t('Accept')}</Button><Button size="small" variant="outlined" color="error" onClick={() => setRejecting(true)}>{t('Reject')}</Button></>}
            {rejecting && <>
              <TextField size="small" label={t('What is wrong?')} value={note} onChange={e => setNote(e.target.value)} sx={{ minWidth: 240, flex: 1 }} autoFocus />
              <Button size="small" variant="contained" color="error" disabled={act.busy || !note.trim()} onClick={() => review('rejected')}>{t('Reject')}</Button><Button size="small" onClick={() => setRejecting(false)}>{t('Cancel')}</Button>
            </>}
          </Stack>
        )}
        {act.error && <Alert severity="error" sx={{ mt: 1 }}>{act.error}</Alert>}
      </Box>
    </Box>
  );
};
export default ItemProfile;
