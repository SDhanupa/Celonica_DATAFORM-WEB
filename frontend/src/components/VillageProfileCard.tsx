import React, { useEffect, useState } from 'react';
import { Box, Button, Chip, Link, Typography } from '@mui/material';
import ImageNotSupportedOutlinedIcon from '@mui/icons-material/ImageNotSupportedOutlined';
import { useAuth } from '../auth/AuthProvider';
import { glassSx, glassTileSx } from './glass';

interface ProfileImage { url: string; page: string | null; licence: string; attribution: string }
interface Profile {
  description: string | null; key_facts: string[]; images: ProfileImage[];
  source: { title: string | null; url: string | null; name: string | null };
  shared_source: number | null; review: { status: 'pending' | 'accepted' | 'rejected' };
}

type Lang = 'en' | 'si' | 'ta';
const L = (lang: Lang, en: string, si: string, ta: string) => (lang === 'si' ? si : lang === 'ta' ? ta : en);

/**
 * The village's description and photo from the CEYSTEM profile scraper, under the village name card on /gnpage.
 * Visitors see it only after the data steward accepts it (/api/public/item-profiles); a signed-in admin also sees
 * the draft, marked as one (/api/ndi/factors/{code}/profile). Renders nothing when there is nothing to show.
 */
const VillageProfileCard: React.FC<{ ccode?: string | null; language: Lang; isDarkMode: boolean }> = ({ ccode, language, isDarkMode }) => {
  const { isAuthenticated, getToken } = useAuth();
  const [profile, setProfile] = useState<Profile | null>(null);
  const [open, setOpen] = useState(false);
  const [broken, setBroken] = useState(false);

  useEffect(() => {
    setProfile(null); setOpen(false); setBroken(false);
    if (!ccode) return;
    const code = encodeURIComponent(ccode);
    let live = true;
    const load = async () => {
      const get = async (url: string, headers: Record<string, string> = {}) => {
        const r = await fetch(url, { headers: { Accept: 'application/json', ...headers } });
        return r.ok ? ((await r.json()).profile as Profile | null) : undefined;
      };
      let p: Profile | null | undefined;
      // Admins may see drafts; anyone else (or an admin call that is refused) gets the accepted profile only.
      if (isAuthenticated) {
        const token = await getToken().catch(() => undefined);
        if (token) p = await get(`/api/ndi/factors/${code}/profile`, { Authorization: `Bearer ${token}` }).catch(() => undefined);
      }
      if (p === undefined) p = await get(`/api/public/item-profiles/${code}`).catch(() => null);
      if (live) setProfile(p && (p.description || p.images.length) ? p : null);
    };
    load();
    return () => { live = false; };
  }, [ccode, isAuthenticated, getToken]);

  if (!profile) return null;
  const ink = isDarkMode ? '#f8fafc' : '#0f172a';
  const inkSoft = isDarkMode ? '#cbd5e1' : '#334155';
  const inkMuted = isDarkMode ? '#94a3b8' : '#64748b';
  const img = profile.images[0];
  const draft = profile.review.status !== 'accepted';
  const s = profile.source;

  return (
    <Box component="section" aria-label={L(language, 'About this village', 'ගම ගැන', 'கிராமம் பற்றி')}
      sx={{ ...glassSx(isDarkMode), borderRadius: { xs: '24px', md: '22px' }, p: { xs: 2, md: 2.2, lg: 2.5 }, display: 'flex', flexDirection: 'column', gap: 1.2, animation: 'fadeInUp 0.5s ease 160ms both' }}>
      <Box sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 1 }}>
        <Typography component="h2" sx={{ fontFamily: 'inherit', fontSize: '0.74rem', fontWeight: 700, color: inkMuted, textTransform: 'uppercase', letterSpacing: '0.08em' }}>
          {L(language, 'About this village', 'ගම ගැන', 'கிராமம் பற்றி')}
        </Typography>
        {draft && <Chip size="small" color="warning" variant="outlined" label={L(language, 'Draft', 'කෙටුම්පත', 'வரைவு')} sx={{ height: 22, fontSize: '0.68rem' }} />}
      </Box>

      {img && !broken && (
        <Box component="figure" sx={{ m: 0 }}>
          <Box component="img" src={img.url} alt={L(language, 'Photo of the village', 'ගමේ ඡායාරූපය', 'கிராமத்தின் படம்')} loading="lazy" referrerPolicy="no-referrer" onError={() => setBroken(true)}
            sx={{ display: 'block', width: '100%', aspectRatio: '16 / 9', objectFit: 'cover', borderRadius: '14px', bgcolor: isDarkMode ? 'rgba(255,255,255,0.06)' : 'rgba(15,23,42,0.05)' }} />
          <Typography component="figcaption" sx={{ mt: 0.5, fontSize: '0.66rem', color: inkMuted, lineHeight: 1.35, overflowWrap: 'anywhere' }}>
            {img.page ? <Link href={img.page} target="_blank" rel="noopener noreferrer nofollow" color="inherit">{img.attribution}</Link> : img.attribution}
          </Typography>
        </Box>
      )}
      {!img && (
        <Box sx={{ ...glassTileSx(isDarkMode), borderRadius: '14px', py: 1.2, display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 0.75, color: inkMuted }}>
          <ImageNotSupportedOutlinedIcon sx={{ fontSize: '1rem' }} />
          <Typography sx={{ fontFamily: 'inherit', fontSize: '0.74rem' }}>{L(language, 'No photo of this village yet', 'මෙම ගමේ ඡායාරූපයක් තවම නැත', 'இந்தக் கிராமத்தின் படம் இன்னும் இல்லை')}</Typography>
        </Box>
      )}

      {profile.description && (
        <Box>
          <Typography sx={{ fontFamily: 'inherit', fontSize: '0.86rem', lineHeight: 1.6, color: inkSoft, ...(open ? {} : { display: '-webkit-box', WebkitLineClamp: 5, WebkitBoxOrient: 'vertical', overflow: 'hidden' }) }}>
            {profile.description}
          </Typography>
          {open && profile.key_facts.length > 0 && (
            <Box component="ul" sx={{ m: 0, mt: 1, pl: 2.25, color: inkSoft, fontSize: '0.82rem', lineHeight: 1.55 }}>
              {profile.key_facts.map(k => <li key={k}>{k}</li>)}
            </Box>
          )}
          <Button size="small" disableRipple onClick={() => setOpen(o => !o)} sx={{ mt: 0.5, px: 0, minWidth: 0, textTransform: 'none', fontWeight: 700, color: ink, '&:hover': { bgcolor: 'transparent', textDecoration: 'underline' } }}>
            {open ? L(language, 'Show less', 'අඩුවෙන් පෙන්වන්න', 'குறைவாகக் காட்டு') : L(language, 'Read more', 'තවත් කියවන්න', 'மேலும் படிக்க')}
          </Button>
        </Box>
      )}

      {!!profile.shared_source && (
        <Typography sx={{ fontFamily: 'inherit', fontSize: '0.72rem', color: '#b45309', lineHeight: 1.45 }}>
          {L(language, 'This text comes from a general page about the wider area.', 'මෙම පෙළ පුළුල් ප්‍රදේශය පිළිබඳ සාමාන්‍ය පිටුවකින් ලබාගත්තකි.', 'இந்த உரை பரந்த பகுதி பற்றிய பொதுப் பக்கத்திலிருந்து எடுக்கப்பட்டது.')}
        </Typography>
      )}

      <Typography sx={{ fontFamily: 'inherit', fontSize: '0.68rem', color: inkMuted, lineHeight: 1.4, overflowWrap: 'anywhere' }}>
        {L(language, 'Source', 'මූලාශ්‍රය', 'மூலம்')}:{' '}
        {s.url ? <Link href={s.url} target="_blank" rel="noopener noreferrer nofollow" color="inherit">{s.title || s.name || s.url}</Link> : s.title || s.name || '—'}
        {draft && ` · ${L(language, 'AI drafted, not yet checked', 'AI කෙටුම්පතකි, තවම පරීක්ෂා කර නැත', 'AI வரைவு, இன்னும் சரிபார்க்கப்படவில்லை')}`}
      </Typography>
    </Box>
  );
};

export default VillageProfileCard;
