import React, { Suspense } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Typography } from '@mui/material';
import ArrowBackIcon from '@mui/icons-material/ArrowBack';
import type { Lang, VillageAnswer } from './useVillage';

// Leaflet is loaded only by the pages that show the picture.
const VillageAerial = React.lazy(() => import('./VillageAerial'));

const TEXT = {
  en: { place: (ds: string, dis: string, pro: string) => `${ds} DS division, ${dis} district, ${pro} province`, size: (n: string) => `${n} km²`, map: 'Open the village map', back: (v: string) => `Back to ${v}` },
  si: { place: (ds: string, dis: string, pro: string) => `${ds} ප්‍රාදේශීය ලේකම් කොට්ඨාසය, ${dis} දිස්ත්‍රික්කය, ${pro} පළාත`, size: (n: string) => `වර්ග කි.මී. ${n}`, map: 'ගමේ සිතියම විවෘත කරන්න', back: (v: string) => `${v} වෙත ආපසු` },
  ta: { place: (ds: string, dis: string, pro: string) => `${ds} பிரதேச செயலகப் பிரிவு, ${dis} மாவட்டம், ${pro} மாகாணம்`, size: (n: string) => `${n} ச.கி.மீ.`, map: 'கிராமத்தின் வரைபடத்தைத் திற', back: (v: string) => `${v} பக்கத்திற்குத் திரும்பு` },
};
const focus = { '&:focus-visible': { outline: '3px solid #ffffff', outlineOffset: 3 } };

/** Opens a village's page on its own land. Without a boundary, or without an answer from the server, the island stands in for it. */
const VillageHero: React.FC<{ title: string; villageName: string; villageUrl: string; village: VillageAnswer; lang: Lang }> = ({ title, villageName, villageUrl, village, lang }) => {
  const t = TEXT[lang];
  const v = village && village !== 'unknown' ? village : null;
  const own = (key: 'name' | 'ds' | 'dis' | 'pro') => (v ? v[`${key}_${lang}`] || v[`${key}_en`] : '');
  const name = own('name') || villageName;
  return (
    <Box component="section" aria-label={title} sx={{
      position: 'relative', overflow: 'hidden', isolation: 'isolate', display: 'flex', bgcolor: '#0b2b1f', color: '#ffffff',
      minHeight: { xs: 600, md: 'clamp(460px, 64vh, 660px)' },
      ...(village !== undefined && !v?.outline && { background: '#0b2b1f url("/mapgeo-v2.webp") center / cover no-repeat' }),
    }}>
      {v?.outline && <Suspense fallback={null}><VillageAerial outline={v.outline} /></Suspense>}
      {/* Keeps the words readable over any land, bright fields and cloud included. */}
      <Box aria-hidden sx={{ position: 'absolute', inset: 0, zIndex: 1, pointerEvents: 'none', background: {
        xs: 'linear-gradient(0deg, rgba(4,21,14,0.94) 0%, rgba(4,21,14,0.84) 44%, rgba(4,21,14,0) 66%)',
        md: 'linear-gradient(90deg, rgba(4,21,14,0.88) 0%, rgba(4,21,14,0.66) 36%, rgba(4,21,14,0) 62%)',
      } }} />
      <Box sx={{ position: 'relative', zIndex: 2, width: '100%', maxWidth: 1280, mx: 'auto', px: { xs: 2, md: 4, lg: 6 }, pt: 2, pb: { xs: 4, md: 6 }, display: 'flex', flexDirection: 'column', justifyContent: 'space-between', gap: { xs: '200px', md: 6 } }}>
        <Link component={RouterLink} to={villageUrl} underline="hover" sx={{ alignSelf: 'flex-start', display: 'inline-flex', alignItems: 'center', gap: 1, minHeight: 44, color: '#ffffff', fontSize: '0.92rem', fontWeight: 500, textShadow: '0 1px 6px rgba(4,21,14,0.8)', ...focus }}>
          <ArrowBackIcon sx={{ fontSize: '1.15rem' }} />{t.back(name)}
        </Link>
        <Box sx={{ maxWidth: { xs: '100%', md: '46%' } }}>
          <Typography component="h1" sx={{ color: 'inherit', fontSize: { xs: 'clamp(2.1rem, 10vw, 2.8rem)', md: lang === 'en' ? 'clamp(2.8rem, 4.6vw, 4.4rem)' : 'clamp(2.3rem, 3.6vw, 3.4rem)' }, fontWeight: 600, lineHeight: lang === 'en' ? 1.04 : 1.25, letterSpacing: lang === 'en' ? '-0.03em' : 0, textWrap: 'balance' }}>{title}</Typography>
          <Typography sx={{ mt: 2.5, color: 'inherit', fontSize: { xs: '1.25rem', md: '1.5rem' }, fontWeight: 600, lineHeight: 1.35 }}>{name}</Typography>
          {v && (
            <Typography sx={{ mt: 0.5, fontSize: '0.98rem', lineHeight: 1.6, color: '#d3e6dc' }}>
              {t.place(own('ds'), own('dis'), own('pro'))}{v.area_km2 ? <><br />{t.size(v.area_km2.toLocaleString('en', { maximumFractionDigits: 2 }))}</> : null}
            </Typography>
          )}
          <Button component={RouterLink} to={villageUrl} variant="outlined" sx={{ mt: 3, minHeight: 48, px: 2.5, borderRadius: 0, textTransform: 'none', fontWeight: 600, fontSize: '0.95rem', color: '#ffffff', borderColor: 'rgba(255,255,255,0.7)', bgcolor: 'transparent', boxShadow: 'none', transition: 'background-color .2s, color .2s', '&:hover': { bgcolor: '#ffffff', color: '#063d2c', borderColor: '#ffffff', boxShadow: 'none', transform: 'none' }, ...focus }}>{t.map}</Button>
        </Box>
      </Box>
      {v?.outline && <Typography sx={{ position: 'absolute', right: 8, bottom: 6, zIndex: 2, fontSize: '0.69rem', color: 'rgba(255,255,255,0.86)', textShadow: '0 1px 3px #04150e' }}>Imagery © Esri, Maxar, Earthstar Geographics</Typography>}
    </Box>
  );
};

export default VillageHero;
