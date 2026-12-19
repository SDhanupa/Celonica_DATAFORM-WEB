import React, { useEffect, useRef, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Typography } from '@mui/material';
import ArrowBackIcon from '@mui/icons-material/ArrowBack';
import type { Lang, VillageAnswer } from './useVillage';

// Silent 1080p loop that plays forward and then backward, so it never jumps. The MP4 is only for browsers without WebM (older iPhones).
const VIDEO = { webm: '/resources-hero.webm', mp4: '/resources-hero.mp4', poster: '/resources-hero-poster.webp' };
const INK = '#0b2b1f';

const TEXT = {
  en: { place: (ds: string, dis: string, pro: string) => `${ds} DS division, ${dis} district, ${pro} province`, size: (n: string) => `${n} km²`, map: 'Open the village map', back: (v: string) => `Back to ${v}` },
  si: { place: (ds: string, dis: string, pro: string) => `${ds} ප්‍රාදේශීය ලේකම් කොට්ඨාසය, ${dis} දිස්ත්‍රික්කය, ${pro} පළාත`, size: (n: string) => `වර්ග කි.මී. ${n}`, map: 'ගමේ සිතියම විවෘත කරන්න', back: (v: string) => `${v} වෙත ආපසු` },
  ta: { place: (ds: string, dis: string, pro: string) => `${ds} பிரதேச செயலகப் பிரிவு, ${dis} மாவட்டம், ${pro} மாகாணம்`, size: (n: string) => `${n} ச.கி.மீ.`, map: 'கிராமத்தின் வரைபடத்தைத் திற', back: (v: string) => `${v} பக்கத்திற்குத் திரும்பு` },
};
const focus = { '&:focus-visible': { outline: `3px solid ${INK}`, outlineOffset: 3 } };
const still = () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Opens a village's Resources page over a silent looping animation, with the village's own name, place and size over it. */
const VillageHero: React.FC<{ title: string; villageName: string; villageUrl: string; village: VillageAnswer; lang: Lang }> = ({ title, villageName, villageUrl, village, lang }) => {
  const t = TEXT[lang];
  const v = village && village !== 'unknown' ? village : null;
  const own = (key: 'name' | 'ds' | 'dis' | 'pro') => (v ? v[`${key}_${lang}`] || v[`${key}_en`] : '');
  const name = own('name') || villageName;
  const [calm] = useState(still);
  const video = useRef<HTMLVideoElement>(null);

  // Plays only while on screen, to spare phones' batteries and processors.
  useEffect(() => {
    const el = video.current;
    if (!el || typeof IntersectionObserver === 'undefined') return;
    const watch = new IntersectionObserver(([e]) => { if (e.isIntersecting) el.play().catch(() => {}); else el.pause(); });
    watch.observe(el);
    return () => watch.disconnect();
  }, []);

  const fill = { position: 'absolute', inset: 0, zIndex: 0, width: '100%', height: '100%', objectFit: 'cover', objectPosition: 'center' } as const;
  // On a wide screen the words take the left, so the drawing starts further right and fades in at its edge.
  // Moved, not enlarged: it is never shown larger than it was made, so it stays sharp.
  const wideShift = { left: { xs: 0, md: '16%' }, width: { xs: '100%', md: '84%' }, maskImage: { xs: 'none', md: 'linear-gradient(90deg, transparent 0, #000 14%)' } } as const;
  return (
    <Box component="section" aria-label={title} sx={{
      position: 'relative', overflow: 'hidden', isolation: 'isolate', display: 'flex', bgcolor: '#eceeec', color: INK,
      minHeight: { xs: 600, md: 'clamp(460px, 64vh, 660px)' },
    }}>
      {calm ? (
        <Box component="img" src={VIDEO.poster} alt="" sx={{ ...fill, ...wideShift }} />
      ) : (
        <Box component="video" ref={video} autoPlay muted loop playsInline preload="auto" poster={VIDEO.poster} aria-hidden tabIndex={-1}
          disablePictureInPicture {...{ disableRemotePlayback: true }} sx={{ ...fill, pointerEvents: 'none', ...wideShift }}>
          <source src={VIDEO.webm} type='video/webm; codecs="vp9"' />
          <source src={VIDEO.mp4} type="video/mp4" />
        </Box>
      )}
      {/* A pale wash under the words; the drawing stays clear where they are not. */}
      <Box aria-hidden sx={{ position: 'absolute', inset: 0, zIndex: 1, pointerEvents: 'none', background: {
        xs: 'linear-gradient(0deg, rgba(243,244,242,0.97) 0%, rgba(243,244,242,0.9) 42%, rgba(243,244,242,0) 64%)',
        md: 'linear-gradient(90deg, rgba(243,244,242,0.95) 0%, rgba(243,244,242,0.82) 34%, rgba(243,244,242,0) 58%)',
      } }} />
      <Box sx={{ position: 'relative', zIndex: 2, width: '100%', maxWidth: 1280, mx: 'auto', px: { xs: 2, md: 4, lg: 6 }, pt: 2, pb: { xs: 4, md: 6 }, display: 'flex', flexDirection: 'column', justifyContent: 'space-between', gap: { xs: '200px', md: 6 } }}>
        <Link component={RouterLink} to={villageUrl} underline="hover" sx={{ alignSelf: 'flex-start', display: 'inline-flex', alignItems: 'center', gap: 1, minHeight: 44, px: 1, ml: -1, color: INK, fontSize: '0.92rem', fontWeight: 500, bgcolor: 'rgba(243,244,242,0.8)', ...focus }}>
          <ArrowBackIcon sx={{ fontSize: '1.15rem' }} />{t.back(name)}
        </Link>
        <Box sx={{ maxWidth: { xs: '100%', md: '46%' } }}>
          <Typography component="h1" sx={{ color: 'inherit', fontSize: { xs: 'clamp(2.1rem, 10vw, 2.8rem)', md: lang === 'en' ? 'clamp(2.8rem, 4.6vw, 4.4rem)' : 'clamp(2.3rem, 3.6vw, 3.4rem)' }, fontWeight: 600, lineHeight: lang === 'en' ? 1.04 : 1.25, letterSpacing: lang === 'en' ? '-0.03em' : 0, textWrap: 'balance' }}>{title}</Typography>
          <Typography sx={{ mt: 2.5, color: 'inherit', fontSize: { xs: '1.25rem', md: '1.5rem' }, fontWeight: 600, lineHeight: 1.35 }}>{name}</Typography>
          {v && (
            <Typography sx={{ mt: 0.5, fontSize: '0.98rem', lineHeight: 1.6, color: '#3b4a41' }}>
              {t.place(own('ds'), own('dis'), own('pro'))}{v.area_km2 ? <><br />{t.size(v.area_km2.toLocaleString('en', { maximumFractionDigits: 2 }))}</> : null}
            </Typography>
          )}
          <Button component={RouterLink} to={villageUrl} variant="outlined" sx={{ mt: 3, minHeight: 48, px: 2.5, borderRadius: 0, textTransform: 'none', fontWeight: 600, fontSize: '0.95rem', color: INK, borderColor: INK, bgcolor: 'rgba(243,244,242,0.6)', boxShadow: 'none', transition: 'background-color .2s, color .2s, border-color .2s', '&:hover': { bgcolor: '#087f5b', color: '#ffffff', borderColor: '#087f5b', boxShadow: 'none', transform: 'none' }, ...focus }}>{t.map}</Button>
        </Box>
      </Box>
    </Box>
  );
};

export default VillageHero;
