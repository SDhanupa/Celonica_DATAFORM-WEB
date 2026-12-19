import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, Checkbox, Link, Stack, TextField, Typography } from '@mui/material';
import { CardPicture } from '../../../components/dataCard/CardFace';
import { qs, useAction, useNdiQuery } from '../../api';
import { Empty, ErrorNote, Loading, Pager, num, useName } from '../../ui';
import { labelled, t } from '../../i18n';
import { CardImage, Credit, Named } from '../CardPictures';
import { Pick } from '../Pick';
import { useSelection } from './useSelection';

type Row = CardImage & Named & { id: number; ceycode: string; review_note: string | null };

/** The pictures of the Data Cards, to check many at a time: what people sent first, then what was found in open catalogues (guideline §7). */
const Pictures: React.FC = () => {
  const name = useName();
  const act = useAction();
  const [filter, setFilter] = useState({ status: 'pending', origin: '' });
  const [page, setPage] = useState(1);
  const [note, setNote] = useState('');
  const list = useNdiQuery<{ data: Row[]; total: number; page: number; page_size: number }>(`/media${qs({ ...filter, page })}`);
  const rows = list.data?.data ?? [];
  const chosen = useSelection(rows.map(r => r.id));
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  const decide = async (status: 'approved' | 'rejected') => {
    if (await act.run('/media/review', 'POST', { ids: chosen.ids, status, note: note.trim() || null })) { setNote(''); chosen.clear(); list.reload(); }
  };
  return (
    <Box>
      <Typography color="text.secondary" sx={{ mb: 2, maxWidth: '75ch' }}>{t('Pictures from open catalogues were found by the scientific name of a plant, or chosen for a group. They show at once with the note “not checked yet”. Check that the picture shows what its name says.')}</Typography>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 200 }}><Pick label={t('Status')} value={filter.status} options={['pending', 'approved', 'rejected']} onChange={v => set({ status: v })} /></Box>
        <Box sx={{ minWidth: 260 }}><Pick label={t('Where it comes from')} value={filter.origin} options={labelled(['person', 'catalogue'], 'picture')} empty={t('All')} onChange={v => set({ origin: v })} /></Box>
      </Stack>
      <ErrorNote error={list.error || act.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !rows.length && <Empty>{filter.status === 'pending' ? t('No pictures are waiting for a decision.') : t('Nothing found')}</Empty>}
      {!!rows.length && filter.status !== 'rejected' && (
        <Stack direction={{ xs: 'column', md: 'row' }} sx={{ gap: 1, alignItems: { md: 'center' }, py: 1, borderTop: 1, borderBottom: 1, borderColor: 'divider' }}>
          {chosen.all}
          <TextField size="small" sx={{ flex: 1 }} label={t('Note (needed to reject)')} value={note} onChange={e => setNote(e.target.value)} />
          {filter.status === 'pending' && <Button variant="contained" disabled={act.busy || !chosen.ids.length} onClick={() => decide('approved')}>{t('Approve')} ({num(chosen.ids.length)})</Button>}
          <Button color="error" disabled={act.busy || !chosen.ids.length || !note.trim()} onClick={() => decide('rejected')}>{filter.status === 'pending' ? t('Reject') : t('Withdraw')} ({num(chosen.ids.length)})</Button>
        </Stack>
      )}
      <Box component="ul" sx={{ listStyle: 'none', m: 0, p: 0, mt: 2, display: 'grid', gap: 2.5, gridTemplateColumns: 'repeat(auto-fill, minmax(220px, 1fr))' }}>
        {rows.map(r => (
          <Box component="li" key={r.id} sx={{ minWidth: 0 }}>
            <Box component="label" sx={{ display: 'block', position: 'relative', cursor: filter.status === 'rejected' ? 'default' : 'pointer', outline: chosen.has(r.id) ? '2px solid' : 'none', outlineColor: 'primary.main', outlineOffset: 2 }}>
              <CardPicture image={r} emptyText={t('This picture cannot be shown.')} sx={{ aspectRatio: '4 / 3' }} />
              {filter.status !== 'rejected' && <Checkbox checked={chosen.has(r.id)} onChange={() => chosen.toggle(r.id)} inputProps={{ 'aria-label': t('Choose {0}', [name(r) || r.ceycode]) }} sx={{ position: 'absolute', top: 0, left: 0, bgcolor: 'rgba(255,255,255,0.92)', borderRadius: 0, '&:hover': { bgcolor: '#fff' } }} />}
            </Box>
            <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(r.ceycode)}`} underline="hover" sx={{ fontWeight: 600, fontSize: '0.875rem', display: 'block', mt: 0.75, overflowWrap: 'anywhere' }}>{name(r) || r.ceycode}</Link>
            <Credit image={r} source />
            {r.basis && <Typography variant="caption" color="text.secondary" component="p" sx={{ overflowWrap: 'anywhere' }}>{r.basis}</Typography>}
            {r.review_note && <Typography variant="caption" component="p">{r.review_note}</Typography>}
          </Box>
        ))}
      </Box>
      <Pager page={list.data && { current_page: list.data.page, last_page: Math.ceil(list.data.total / list.data.page_size), total: list.data.total }} onPage={setPage} />
      {act.error && rows.length > 4 && <Alert severity="error" sx={{ mt: 2 }}>{act.error}</Alert>}
    </Box>
  );
};
export default Pictures;
