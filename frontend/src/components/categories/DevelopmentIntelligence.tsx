import React from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Skeleton, Typography } from '@mui/material';
import ArrowForwardIcon from '@mui/icons-material/ArrowForward';
import { useAuth } from '../../auth/AuthProvider';
import type { Lang, VillageAnswer } from './useVillage';

const TEXT = {
  en: {
    heading: 'National Development Intelligence', help: 'Figures, resources, plans and risks of this village, each with its source and how far it was checked.',
    records: (n: string, v: string, p: string) => `${n} public records for ${p}, ${v} of them verified.`, none: 'No public records about this village yet.',
    open: 'Open the village profile', public: 'View the public page', signIn: 'The profile and the other pages ask you to sign in. The public page does not.', signInOnly: 'These pages ask you to sign in.',
    unknown: 'This village is not linked to National Development Intelligence yet. You can still open the national pages.', openAll: 'Open National Development Intelligence',
    links: { administration: 'Administration Explorer', explorer: 'Data Cards', geography: 'Map and comparison', findings: 'Trends and risks', plans: 'Plans and projects', reports: 'Reports' },
  },
  si: {
    heading: 'ජාතික සංවර්ධන බුද්ධි තොරතුරු', help: 'මෙම ගමේ සංඛ්‍යා, සම්පත්, සැලසුම් සහ අවදානම්, ඒ එකිනෙකෙහි මූලාශ්‍රය සහ පරීක්ෂා කළ තරම සමඟ.',
    records: (n: string, v: string, p: string) => `${p} සඳහා පොදු වාර්තා ${n}ක්, ඉන් ${v}ක් තහවුරු කර ඇත.`, none: 'මෙම ගම ගැන පොදු වාර්තා තවම නැත.',
    open: 'ගමේ පැතිකඩ විවෘත කරන්න', public: 'පොදු පිටුව බලන්න', signIn: 'පැතිකඩ සහ අනෙක් පිටු සඳහා පුරනය විය යුතුය. පොදු පිටුවට අවශ්‍ය නැත.', signInOnly: 'මෙම පිටු සඳහා පුරනය විය යුතුය.',
    unknown: 'මෙම ගම තවම ජාතික සංවර්ධන බුද්ධි තොරතුරු සමඟ සම්බන්ධ කර නැත. ජාතික පිටු විවෘත කළ හැක.', openAll: 'ජාතික සංවර්ධන බුද්ධි තොරතුරු විවෘත කරන්න',
    links: { administration: 'පරිපාලන ගවේෂකය', explorer: 'දත්ත කාඩ්පත්', geography: 'සිතියම සහ සැසඳීම', findings: 'ප්‍රවණතා සහ අවදානම්', plans: 'සැලසුම් සහ ව්‍යාපෘති', reports: 'වාර්තා' },
  },
  ta: {
    heading: 'தேசிய அபிவிருத்தி அறிவுத்தளம்', help: 'இந்தக் கிராமத்தின் புள்ளிவிவரங்கள், வளங்கள், திட்டங்கள், இடர்கள்; ஒவ்வொன்றின் மூலமும் சரிபார்ப்பு நிலையும்.',
    records: (n: string, v: string, p: string) => `${p} க்கான பொதுப் பதிவுகள் ${n}, அவற்றில் ${v} சரிபார்க்கப்பட்டவை.`, none: 'இந்தக் கிராமம் பற்றிய பொதுப் பதிவுகள் இன்னும் இல்லை.',
    open: 'கிராமத்தின் விவரத்தைத் திற', public: 'பொதுப் பக்கத்தைப் பார்', signIn: 'விவரத்திற்கும் மற்றப் பக்கங்களுக்கும் உள்நுழைய வேண்டும். பொதுப் பக்கத்திற்குத் தேவையில்லை.', signInOnly: 'இந்தப் பக்கங்களுக்கு உள்நுழைய வேண்டும்.',
    unknown: 'இந்தக் கிராமம் இன்னும் தேசிய அபிவிருத்தி அறிவுத்தளத்துடன் இணைக்கப்படவில்லை. தேசியப் பக்கங்களைத் திறக்கலாம்.', openAll: 'தேசிய அபிவிருத்தி அறிவுத்தளத்தைத் திற',
    links: { administration: 'நிர்வாக ஆய்வகம்', explorer: 'தரவு அட்டைகள்', geography: 'வரைபடமும் ஒப்பீடும்', findings: 'போக்குகளும் இடர்களும்', plans: 'திட்டங்களும் கருத்திட்டங்களும்', reports: 'அறிக்கைகள்' },
  },
};

/** The way from a village's Resources & Research page into National Development Intelligence (/ndi), already set to that village.
 *  If NDI cannot be reached or does not know the village, the links still work and open the whole country. */
const DevelopmentIntelligence: React.FC<{ village: VillageAnswer; lang: Lang }> = ({ village, lang }) => {
  const t = TEXT[lang];
  const { isAuthenticated, isLoading } = useAuth();
  const known = village && village !== 'unknown' ? village : null;
  const here = known ? `?level=gn&code=${encodeURIComponent(known.gn_code)}` : '';
  const num = (n: number) => n.toLocaleString('en');
  const line = '1px solid rgba(255,255,255,0.2)';
  const focus = { '&:focus-visible': { outline: '3px solid #ffffff', outlineOffset: 2 } };
  const button = { minHeight: 48, px: 2.5, borderRadius: 0, textTransform: 'none', fontWeight: 600, fontSize: '0.95rem', boxShadow: 'none', ...focus } as const;

  return (
    <Box component="section" aria-labelledby="ndi-heading" sx={{ bgcolor: '#063d2c', color: '#ffffff' }}>
      <Box sx={{ maxWidth: 1280, mx: 'auto', px: { xs: 2, md: 4, lg: 6 }, py: { xs: 5, md: 8 }, display: 'grid', gridTemplateColumns: { xs: '1fr', md: '5fr 6fr' }, columnGap: { md: 8, lg: 12 }, rowGap: 5 }}>
        <Box>
          <Typography id="ndi-heading" component="h2" sx={{ color: 'inherit', fontSize: { xs: '1.6rem', md: '2.1rem' }, fontWeight: 600, lineHeight: lang === 'en' ? 1.15 : 1.35, letterSpacing: lang === 'en' ? '-0.02em' : 0, textWrap: 'balance' }}>{t.heading}</Typography>
          <Typography sx={{ mt: 2, fontSize: '1rem', lineHeight: 1.65, color: '#c5ded2', maxWidth: '52ch' }}>{t.help}</Typography>
          <Box aria-live="polite" sx={{ mt: 2.5, minHeight: 26 }}>
            {village === undefined
              ? <Skeleton width={280} height={26} sx={{ maxWidth: '100%', bgcolor: 'rgba(255,255,255,0.16)' }} />
              : village === 'unknown'
                ? <Typography sx={{ color: 'inherit', fontSize: '1rem', lineHeight: 1.6, maxWidth: '52ch' }}>{t.unknown}</Typography>
                : known?.public_page && <Typography sx={{ color: 'inherit', fontSize: '1rem', fontWeight: 600, lineHeight: 1.6 }}>{known.records > 0 ? t.records(num(known.records), num(known.verified), known.period ?? '') : t.none}</Typography>}
          </Box>
          <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 1.5, mt: 3 }}>
            <Button component={RouterLink} to={known ? `/ndi/area${here}` : '/ndi'} variant="contained" disableElevation disabled={village === undefined} endIcon={<ArrowForwardIcon />}
              sx={{ ...button, bgcolor: '#ffffff', color: '#063d2c', '&:hover': { bgcolor: '#d7ebe1', boxShadow: 'none', transform: 'none' }, '&.Mui-disabled': { bgcolor: 'rgba(255,255,255,0.2)', color: '#c5ded2' } }}>
              {known ? t.open : t.openAll}
            </Button>
            {known?.public_page && (
              <Button component={RouterLink} to={`/village/${encodeURIComponent(known.gn_code)}`} variant="outlined"
                sx={{ ...button, color: '#ffffff', borderColor: 'rgba(255,255,255,0.6)', bgcolor: 'transparent', '&:hover': { borderColor: '#ffffff', bgcolor: 'rgba(255,255,255,0.1)', boxShadow: 'none', transform: 'none' } }}>
                {t.public}
              </Button>
            )}
          </Box>
          {!isLoading && !isAuthenticated && <Typography sx={{ fontSize: '0.88rem', lineHeight: 1.6, color: '#c5ded2', mt: 2, maxWidth: '52ch' }}>{known?.public_page ? t.signIn : t.signInOnly}</Typography>}
        </Box>

        <Box component="ul" sx={{ listStyle: 'none', m: 0, p: 0, alignSelf: 'start', borderTop: line }}>
          {Object.entries(t.links).map(([page, name]) => (
            <Box component="li" key={page} sx={{ borderBottom: line }}>
              <Link component={RouterLink} to={`/ndi/${page}${here}`} underline="none" sx={{
                display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 2, minHeight: 60, py: 1, color: '#ffffff', fontSize: { xs: '1.05rem', md: '1.2rem' }, fontWeight: 500, lineHeight: 1.4,
                transition: 'background-color .2s, padding .35s cubic-bezier(0.16,1,0.3,1)', '& svg': { flexShrink: 0, color: '#8fd3b5', transition: 'color .2s' },
                '&:hover': { bgcolor: '#087f5b', px: 2, '& svg': { color: '#ffffff' } }, '@media (prefers-reduced-motion: reduce)': { transition: 'none' }, ...focus,
              }}>{name}<ArrowForwardIcon /></Link>
            </Box>
          ))}
        </Box>
      </Box>
    </Box>
  );
};

export default DevelopmentIntelligence;
