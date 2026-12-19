import React, { useEffect, useRef, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Button, ButtonBase, Dialog, DialogActions, DialogContent, DialogTitle, Link, Stack, TextField, Typography } from '@mui/material';
import { AddPhotoAlternateOutlined } from '@mui/icons-material';
import { CardPicture } from '../../components/dataCard/CardFace';
import { useAction } from '../api';
import { StatusChip, useName } from '../ui';
import { label, labelled, t } from '../i18n';
import { useMe } from '../NdiApp';
import { FormDialog } from './FormDialog';
import { Pick } from './Pick';

export interface Named { name_en: string | null; name_si: string | null; name_ta: string | null }
export interface CardImage {
  id: number | null; url: string; alt_text: string | null; owner: string | null; source: string | null; licence: string | null; licence_version?: string | null; licence_url?: string | null;
  status: string; is_primary: boolean; origin: 'register' | 'category' | 'catalogue'; basis?: string | null; added_by_name?: string | null; added_at?: string | null; reviewed_at?: string | null; of?: (Named & { ceycode: string }) | null;
}
const external = { target: '_blank', rel: 'noopener noreferrer nofollow' };
const licenceName = (i: CardImage) => i.licence && (i.licence_version ?? label(i.licence, 'licence'));

/** Owner and licence, which open licences want beside the picture. `source` also links to the page the picture was taken from. */
export const Credit: React.FC<{ image: CardImage; source?: boolean }> = ({ image, source }) => {
  const licence = licenceName(image);
  if (!image.owner && !licence) return null;
  return (
    <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 0.5, overflowWrap: 'anywhere' }}>
      {source && image.source && /^https?:/.test(image.source) ? <Link href={image.source} {...external} color="inherit">{image.owner}</Link> : image.owner}
      {licence && <>{image.owner && ' · '}{image.licence_url ? <Link href={image.licence_url} {...external} color="inherit">{licence}</Link> : licence}</>}
    </Typography>
  );
};
const LICENCE = labelled(['own_work', 'permission', 'government', 'public_domain', 'cc_by', 'cc_by_sa'], 'licence');
const WIDTH = 1280;

/** Redraws the picture at card size. This also leaves behind what a phone writes into a photo, such as where it was taken. */
const redraw = async (file: File): Promise<Blob> => {
  const picture = await createImageBitmap(file);
  const scale = Math.min(1, WIDTH / picture.width);
  const canvas = Object.assign(document.createElement('canvas'), { width: Math.round(picture.width * scale), height: Math.round(picture.height * scale) });
  const pen = canvas.getContext('2d')!;
  pen.fillStyle = '#fff'; pen.fillRect(0, 0, canvas.width, canvas.height);
  pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
  return new Promise((done, fail) => canvas.toBlob(b => (b ? done(b) : fail(new Error())), 'image/jpeg', 0.85));
};

const AddPicture: React.FC<{ ceycode: string; title: string; onClose: (saved: boolean) => void }> = ({ ceycode, title, onClose }) => {
  const act = useAction();
  const input = useRef<HTMLInputElement>(null);
  const [form, setForm] = useState({ alt_text: '', owner: '', source: '', licence: '' });
  const [picture, setPicture] = useState<{ blob: Blob; url: string } | null>(null);
  const [problem, setProblem] = useState('');
  useEffect(() => () => { if (picture) URL.revokeObjectURL(picture.url); }, [picture]);
  const choose = async (file?: File) => {
    if (!file) return;
    act.clear(); setProblem('');
    try { const blob = await redraw(file); setPicture({ blob, url: URL.createObjectURL(blob) }); } catch { setPicture(null); setProblem(t('This file cannot be read as a picture. Choose a JPG, PNG or WebP file.')); }
  };
  const save = async () => {
    const body = new FormData();
    body.append('image', picture!.blob, 'picture.jpg');
    Object.entries(form).forEach(([k, v]) => v.trim() && body.append(k, v.trim()));
    if (await act.run(`/data-cards/${encodeURIComponent(ceycode)}/media`, 'POST', body)) onClose(true);
  };
  const text = (key: 'alt_text' | 'owner' | 'source', title: string, help?: string) => <TextField size="small" label={title} required={key !== 'source'} value={form[key]} error={!!act.fields[key]} helperText={act.fields[key] ?? help} onChange={e => setForm({ ...form, [key]: e.target.value })} />;
  return (
    <FormDialog title={t('Add a picture of {0}', [title])} save={act.busy ? t('Sending…') : t('Send for approval')} error={problem || act.error} busy={act.busy} ready={!!picture && form.alt_text.trim().length >= 3 && form.owner.trim().length >= 2 && !!form.licence} onClose={() => onClose(false)} onSave={save}>
      {picture && <CardPicture image={{ url: picture.url, alt_text: form.alt_text }} emptyText="" />}
      <input ref={input} hidden type="file" accept="image/jpeg,image/png,image/webp" aria-label={t('Picture file')} onChange={e => choose(e.target.files?.[0])} />
      <Box><Button variant="outlined" onClick={() => input.current?.click()}>{picture ? t('Choose another picture') : t('Choose a picture')}</Button></Box>
      {text('alt_text', t('What the picture shows'), t('Read out to people who cannot see it.'))}
      {text('owner', t('Photographer or owner'))}
      <Pick label={t('Right to use it')} value={form.licence} options={LICENCE} onChange={v => setForm({ ...form, licence: v })} error={act.fields.licence} />
      {text('source', t('Where it comes from'), t('A web address or a collection, if it is not your own.'))}
      <Typography variant="body2" color="text.secondary">{t('The national data steward checks the picture before others see it. Do not send pictures in which a person can be recognised without their consent.')}</Typography>
    </FormDialog>
  );
};

/** The main picture of an item (16:9, or the standard placeholder), the others, and what is known about each (guideline §7). `main` is the server's choice. */
const CardPictures: React.FC<{ ceycode: string; title: string; images: CardImage[]; main: CardImage | null; canAdd: boolean; onChange: () => void }> = ({ ceycode, title, images, main: chosen, canAdd, onChange }) => {
  const steward = useMe()?.steward;
  const act = useAction();
  const [at, setAt] = useState<number | null>(null);
  const [adding, setAdding] = useState(false);
  const [note, setNote] = useState('');
  const name = useName();
  const main = chosen ? images.find(i => i.url === chosen.url) ?? null : null;
  const waits = (i: CardImage) => i.status === 'pending' && i.origin === 'register';
  const waiting = images.filter(waits).length;
  const shown = at === null ? null : images[at];
  const run = async (path: string, body: unknown = {}) => { if (await act.run(path, 'POST', body)) { setAt(null); setNote(''); onChange(); } };
  const decide = (status: 'approved' | 'rejected') => run('/media/review', { ids: [shown!.id], status, note: note.trim() || null });
  const show = (i: number) => { act.clear(); setNote(''); setAt(i); };
  return (
    <Box>
      {main
        ? <ButtonBase onClick={() => show(images.indexOf(main))} aria-label={t('Open the picture: {0}', [main.alt_text ?? title])} sx={{ display: 'block', width: '100%' }}><CardPicture image={main} emptyText={t('No picture yet')} /></ButtonBase>
        : <CardPicture emptyText={t('No picture yet')} />}
      {images.length > 1 && (
        <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(4, minmax(0, 1fr))', gap: 0.5, mt: 0.5 }}>
          {images.slice(0, 4).map((i, n) => (
            <ButtonBase key={i.id ?? 'category'} onClick={() => show(n)} aria-label={t('Open the picture: {0}', [i.alt_text ?? title])} sx={{ position: 'relative', outline: i === main ? '2px solid' : 'none', outlineColor: 'primary.main', outlineOffset: -2 }}>
              <CardPicture image={i} emptyText="" sx={waits(i) ? { opacity: 0.55 } : undefined} />
              {n === 3 && images.length > 4 && <Box sx={{ position: 'absolute', inset: 0, display: 'grid', placeItems: 'center', bgcolor: 'rgba(16,24,20,0.6)', color: '#fff', fontWeight: 600 }}>+{images.length - 4}</Box>}
            </ButtonBase>
          ))}
        </Box>
      )}
      {main?.of && <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 0.5 }}>{t('Picture of the group:')} <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(main.of.ceycode)}`}>{name(main.of)}</Link></Typography>}
      {main && <Credit image={main} source />}
      {main?.status === 'pending' && !waits(main) && <Typography variant="caption" color="text.secondary" component="p">{t('From an open catalogue, not checked yet.')}</Typography>}
      {waiting > 0 && <Button size="small" sx={{ px: 0 }} onClick={() => show(images.findIndex(waits))}>{waiting === 1 ? t('1 picture waits for approval') : t('{0} pictures wait for approval', [waiting])}</Button>}
      {canAdd && <Button size="small" startIcon={<AddPhotoAlternateOutlined />} sx={{ px: 0, display: 'flex' }} onClick={() => setAdding(true)}>{t('Add a picture')}</Button>}

      {shown && (
        <Dialog open onClose={() => setAt(null)} fullWidth maxWidth="md">
          <DialogTitle>{shown.alt_text || title}</DialogTitle>
          <DialogContent>
            <Box component="img" src={shown.url} alt={shown.alt_text ?? ''} sx={{ display: 'block', maxWidth: '100%', maxHeight: '60dvh', mx: 'auto' }} />
            <Box component="dl" sx={{ m: 0, mt: 2 }}>
              {([[t('Photographer or owner'), shown.owner], [t('Right to use it'), licenceName(shown) && (shown.licence_url ? <a href={shown.licence_url} {...external}>{licenceName(shown)}</a> : licenceName(shown))], [t('Where it comes from'), shown.origin === 'category' ? t('The picture of its category') : shown.source && (/^https?:\/\//.test(shown.source) ? <a href={shown.source} {...external}>{shown.source}</a> : shown.source)], [t('How it was found'), shown.basis], [t('Added by'), shown.added_by_name]] as [string, React.ReactNode][]).filter(([, v]) => v).map(([k, v]) => (
                <Stack key={k} direction={{ xs: 'column', sm: 'row' }} sx={{ py: 0.5, columnGap: 2 }}><Typography component="dt" variant="body2" color="text.secondary" sx={{ width: 180, flexShrink: 0 }}>{k}</Typography><Typography component="dd" variant="body2" sx={{ m: 0, overflowWrap: 'anywhere' }}>{v}</Typography></Stack>
              ))}
            </Box>
            {shown.status === 'pending' && <Box sx={{ mt: 1 }}><StatusChip status="pending" /></Box>}
            {steward && shown.id && <TextField fullWidth size="small" sx={{ mt: 2 }} label={shown.status === 'pending' ? t('Note (needed to reject)') : t('Why it is withdrawn')} value={note} onChange={e => setNote(e.target.value)} />}
            {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions sx={{ flexWrap: 'wrap' }}>
            {images.length > 1 && <Box sx={{ mr: 'auto' }}><Button disabled={at === 0} onClick={() => show(at! - 1)}>{t('Previous')}</Button><Button disabled={at === images.length - 1} onClick={() => show(at! + 1)}>{t('Next')}</Button></Box>}
            {steward && shown.id && <Button color="error" disabled={act.busy || !note.trim()} onClick={() => decide('rejected')}>{shown.status === 'pending' ? t('Reject') : t('Withdraw')}</Button>}
            {steward && shown.id && shown.status === 'pending' && <Button variant="contained" disabled={act.busy} onClick={() => decide('approved')}>{t('Approve')}</Button>}
            {steward && shown.id && shown.status === 'approved' && !shown.is_primary && <Button variant="outlined" disabled={act.busy} onClick={() => run(`/media/${shown.id}/primary`)}>{t('Make it the main picture')}</Button>}
            <Button onClick={() => setAt(null)}>{t('Close')}</Button>
          </DialogActions>
        </Dialog>
      )}
      {adding && <AddPicture ceycode={ceycode} title={title} onClose={saved => { setAdding(false); if (saved) onChange(); }} />}
    </Box>
  );
};
export default CardPictures;
