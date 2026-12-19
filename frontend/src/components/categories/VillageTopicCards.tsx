import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, ButtonBase, Link, Skeleton, Typography } from '@mui/material';
import CheckRoundedIcon from '@mui/icons-material/CheckRounded';
import ChevronRightIcon from '@mui/icons-material/ChevronRight';
import ImageOutlinedIcon from '@mui/icons-material/ImageOutlined';
import { useAuth } from '../../auth/AuthProvider';
import type { PageColors } from './pageColors';

type Lang = 'en' | 'si' | 'ta';
type Answer = 'yes' | 'no' | 'unsure';
type Filter = 'all' | Answer | 'none';
interface TopicCard {
  id: number; slug: string; children: number; draft?: boolean;
  name: Record<Lang, string | null>; description: Record<Lang, string | null>;
  image: { url: string; credit: string | null; page: string | null } | null;
  source: { url: string | null; title: string | null } | null;
  village: { verdict: Answer | null; yes: number; no: number; unsure: number; pending: number };
}
interface Mine { answer: Answer; status: string }

const L = (lang: Lang, en: string, si: string, ta: string) => (lang === 'si' ? si : lang === 'ta' ? ta : en);
const pick = (r: Record<Lang, string | null>, lang: Lang) => r[lang] || r.en || r.si || r.ta || '';
const norm = (s: string) => s.toLowerCase().normalize('NFC');
// One colour per answer, always shown with its word (the same colours as the NDI Data Card).
const TONE: Record<Answer | 'none', string> = { yes: '#087f5b', no: '#c0563b', unsure: '#6f86a6', none: '#b8c4bd' };
const WORD = (lang: Lang): Record<Answer, string> => ({ yes: L(lang, 'Yes', 'ඔව්', 'ஆம்'), no: L(lang, 'No', 'නැත', 'இல்லை'), unsure: L(lang, 'Not sure', 'විශ්වාස නැත', 'உறுதியில்லை') });
const NONE = (lang: Lang) => L(lang, 'Not recorded', 'සටහන් කර නැත', 'பதிவு இல்லை');

/**
 * The kinds of place under a category as cards: photo, name, a short description and "Is there … in {village}?",
 * answered Yes, No or Not sure. Answers wait for a moderator, as on Rapid Fire and the NDI Data Card; the village's
 * answer counts only checked ones. Visitors see accepted photos and texts; signed-in members also see drafts, marked.
 */
const VillageTopicCards: React.FC<{
  slug: string; ccode: string; gnName: string; villageName: string; lang: Lang; tc: PageColors; isDarkMode: boolean;
  query?: string; onCount?: (n: number, village: Record<Lang, string | null> | null) => void;
}> = ({ slug, ccode, gnName, villageName: fallbackName, lang, tc, isDarkMode, query = '', onCount }) => {
  const { isAuthenticated, getToken, login } = useAuth();
  const [cards, setCards] = useState<TopicCard[] | null>(null);
  const [more, setMore] = useState(false);
  const [mine, setMine] = useState<Record<number, Mine>>({});
  const [sending, setSending] = useState<number | null>(null);
  const [error, setError] = useState<Record<number, string>>({});
  const [filter, setFilter] = useState<Filter>('all');
  const [village, setVillage] = useState<Record<Lang, string | null> | null>(null);
  const words = WORD(lang);
  const villageName = (village && pick(village, lang)) || fallbackName;

  const authed = useCallback(async (path: string, init: RequestInit = {}) => {
    const token = await getToken();
    if (!token) throw new Error(L(lang, 'Sign in again to answer.', 'පිළිතුරු දීමට නැවත පිවිසෙන්න.', 'பதிலளிக்க மீண்டும் உள்நுழையவும்.'));
    const r = await fetch(`/api/rapid-fire${path}`, { ...init, headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, ...(init.body ? { 'Content-Type': 'application/json' } : {}) } });
    const body = await r.json().catch(() => null);
    if (!r.ok || !body?.success) throw new Error(body?.message || `Request failed (${r.status})`);
    return body.data;
  }, [getToken, lang]);

  useEffect(() => {
    let live = true;
    setCards(null); setMine({}); setError({}); setFilter('all');
    const path = `${encodeURIComponent(ccode)}/${encodeURIComponent(slug)}`;
    (async () => {
      let data: { cards: TopicCard[]; more: boolean; village?: Record<Lang, string | null> | null } | null = null;
      if (isAuthenticated) data = await authed(`/topics/cards/${path}`).catch(() => null);
      if (!data) data = await fetch(`/api/public/village-topics/${path}`).then(r => r.json()).then(b => (b?.success ? b.data : null)).catch(() => null);
      if (!live) return;
      setCards(data?.cards ?? []); setMore(!!data?.more); setVillage(data?.village ?? null);
      if (isAuthenticated && data?.cards.length) {
        const own = await authed(`/topics/mine?ccode=${encodeURIComponent(ccode)}&ids=${data.cards.map(c => c.id).join(',')}`).catch(() => ({}));
        if (live) setMine(own || {});
      }
    })();
    return () => { live = false; };
  }, [slug, ccode, isAuthenticated, authed]);

  useEffect(() => { if (cards) onCount?.(cards.length, village); }, [cards, village, onCount]);

  const counts = useMemo(() => {
    const c: Record<Filter, number> = { all: 0, yes: 0, no: 0, unsure: 0, none: 0 };
    (cards ?? []).forEach(k => { c.all++; c[k.village.verdict ?? 'none']++; });
    return c;
  }, [cards]);

  const answer = async (card: TopicCard, value: Answer) => {
    if (sending !== null || mine[card.id]?.answer === value) return;
    setSending(card.id); setError(e => ({ ...e, [card.id]: '' }));
    try {
      const saved = await authed(`/topics/${card.id}/answer`, { method: 'POST', body: JSON.stringify({ ccode, answer: value }) });
      setMine(m => ({ ...m, [card.id]: saved }));
    } catch (e) { setError(x => ({ ...x, [card.id]: (e as Error).message })); } finally { setSending(null); }
  };

  if (cards === null) return (
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '1fr 1fr', md: 'repeat(3, 1fr)' }, gap: 2, mb: 4 }}>
      {[0, 1, 2].map(i => <Skeleton key={i} variant="rounded" height={260} sx={{ borderRadius: tc.round('18px') }} />)}
    </Box>
  );
  if (!cards.length) return null;

  const q = norm(query.trim());
  const shown = cards.filter(c => (filter === 'all' || (c.village.verdict ?? 'none') === filter)
    && (!q || [c.name.en, c.name.si, c.name.ta, pick(c.description, lang)].some(x => x && norm(x).includes(q))));
  const anyPhoto = cards.some(c => c.image);
  const answered = counts.all - counts.none;
  const question = (name: string) => L(lang, `Is there ${name} in ${villageName}?`, `${villageName} හි ${name} තිබේද?`, `${villageName} இல் ${name} உள்ளதா?`);
  const FILTERS: [Filter, string][] = [['all', L(lang, 'All', 'සියල්ල', 'அனைத்தும்')], ['yes', words.yes], ['no', words.no], ['unsure', words.unsure], ['none', NONE(lang)]];

  return (
    <Box component="section" aria-labelledby="village-topics-heading" sx={{ mb: 5 }}>
      {/* Heading, what the answers mean, and how much of it the village has answered */}
      <Box sx={{ display: 'flex', flexWrap: 'wrap', alignItems: 'flex-end', justifyContent: 'space-between', gap: 2, mb: 2 }}>
        <Box sx={{ minWidth: 0, maxWidth: 620 }}>
          <Typography id="village-topics-heading" component="h2" sx={{ fontWeight: 800, fontSize: { xs: '1.2rem', md: '1.35rem' }, color: tc.text, lineHeight: 1.25 }}>
            {L(lang, `What is in ${villageName}?`, `${villageName} හි ඇත්තේ කුමක්ද?`, `${villageName} இல் என்ன உள்ளது?`)}
          </Typography>
          <Typography sx={{ mt: 0.5, fontSize: '0.86rem', color: tc.muted, lineHeight: 1.55 }}>
            {L(lang, 'Answer for the kinds you know. Each answer is checked before it counts for the village.',
              'ඔබ දන්නා වර්ග සඳහා පිළිතුරු දෙන්න. සෑම පිළිතුරක්ම ගම සඳහා ගණන් ගැනීමට පෙර පරීක්ෂා කෙරේ.',
              'உங்களுக்குத் தெரிந்த வகைகளுக்குப் பதிலளியுங்கள். ஒவ்வொரு பதிலும் கிராமத்திற்குக் கணக்கிடப்படும் முன் சரிபார்க்கப்படுகிறது.')}
          </Typography>
        </Box>
        <Box sx={{ minWidth: 200, flex: { xs: '1 1 100%', sm: '0 0 240px' } }}>
          <Typography sx={{ fontSize: '0.78rem', fontWeight: 600, color: tc.text }}>
            {L(lang, `${answered} of ${counts.all}${more ? '+' : ''} kinds answered`, `වර්ග ${counts.all}${more ? '+' : ''} න් ${answered}කට පිළිතුරු ඇත`, `${counts.all}${more ? '+' : ''} வகைகளில் ${answered} பதிலளிக்கப்பட்டது`)}
          </Typography>
          <Box aria-hidden sx={{ mt: 0.75, display: 'flex', height: 6, borderRadius: 3, overflow: 'hidden', bgcolor: tc.chipBg }}>
            {(['yes', 'no', 'unsure'] as Answer[]).map(a => counts[a] > 0 && <Box key={a} sx={{ width: `${(counts[a] / counts.all) * 100}%`, bgcolor: TONE[a] }} />)}
          </Box>
        </Box>
      </Box>

      {/* Filter by what the village says */}
      <Box role="toolbar" aria-label={L(lang, 'Show', 'පෙන්වන්න', 'காட்டு')} sx={{ display: 'flex', gap: 0.75, flexWrap: 'wrap', mb: 2 }}>
        {FILTERS.filter(([f]) => f === 'all' || counts[f] > 0).map(([f, text]) => {
          const on = filter === f;
          return (
            <ButtonBase key={f} aria-pressed={on} onClick={() => setFilter(f)}
              sx={{ height: 32, px: 1.5, gap: 0.75, borderRadius: tc.round('999px'), fontFamily: 'inherit', fontSize: '0.8rem', fontWeight: 600,
                color: on ? '#fff' : tc.text, bgcolor: on ? tc.accentBg : tc.card, border: `1px solid ${on ? tc.accentBg : tc.border}`, '&:hover': { borderColor: tc.accent } }}>
              {f !== 'all' && <Box component="span" aria-hidden sx={{ width: 8, height: 8, borderRadius: '50%', bgcolor: TONE[f] }} />}
              {text}<Box component="span" sx={{ opacity: 0.75, fontVariantNumeric: 'tabular-nums' }}>{counts[f]}</Box>
            </ButtonBase>
          );
        })}
      </Box>

      {!shown.length && (
        <Typography sx={{ py: 4, textAlign: 'center', color: tc.muted, fontSize: '0.9rem' }}>
          {L(lang, 'Nothing matches. Clear the search or choose All.', 'කිසිවක් නොගැළපේ. සෙවීම ඉවත් කරන්න හෝ සියල්ල තෝරන්න.', 'எதுவும் பொருந்தவில்லை. தேடலை அழிக்கவும் அல்லது அனைத்தும் என்பதைத் தேர்வுசெய்யவும்.')}
        </Typography>
      )}

      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '1fr 1fr', md: 'repeat(3, 1fr)' }, gap: 2 }}>
        {shown.map(card => {
          const name = pick(card.name, lang);
          const text = pick(card.description, lang);
          const own = mine[card.id];
          const v = card.village;
          const verdict = v.verdict ?? 'none';
          const open = card.children > 0 ? `/gnpage/${encodeURIComponent(gnName)}/${encodeURIComponent(ccode)}/${card.slug}` : null;
          return (
            <Box key={card.id} component="article" aria-label={name}
              sx={{ display: 'flex', flexDirection: 'column', bgcolor: tc.card, border: `1px solid ${tc.border}`, borderRadius: tc.round('18px'), overflow: 'hidden',
                boxShadow: isDarkMode ? 'none' : '0 1px 2px rgba(15,23,42,0.04), 0 8px 22px rgba(15,23,42,0.05)', transition: 'box-shadow .2s ease, transform .2s ease',
                '&:hover': { boxShadow: isDarkMode ? 'none' : '0 2px 4px rgba(15,23,42,0.05), 0 14px 30px rgba(15,23,42,0.09)' } }}>
              <CardImage card={card} name={name} tc={tc} lang={lang} tall={anyPhoto} />
              <Box sx={{ p: 2, display: 'flex', flexDirection: 'column', gap: 0.75, flex: 1 }}>
                <Box sx={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 1 }}>
                  <Typography component="h3" sx={{ fontWeight: 700, fontSize: '1.02rem', color: tc.text, lineHeight: 1.3 }}>{name}</Typography>
                  {card.draft && <Typography component="span" title={L(lang, 'AI drafted photo and text, not yet checked', 'AI කෙටුම්පත් කළ ඡායාරූපය සහ පෙළ, තවම පරීක්ෂා කර නැත', 'AI வரைந்த படமும் உரையும், இன்னும் சரிபார்க்கப்படவில்லை')}
                    sx={{ flexShrink: 0, px: 0.75, py: 0.15, fontSize: '0.66rem', fontWeight: 700, color: '#b45309', bgcolor: 'rgba(245,158,11,0.1)', borderRadius: tc.round('6px') }}>{L(lang, 'Draft', 'කෙටුම්පත', 'வரைவு')}</Typography>}
                </Box>
                {text && <Typography sx={{ fontSize: '0.84rem', lineHeight: 1.55, color: tc.muted, display: '-webkit-box', WebkitLineClamp: 3, WebkitBoxOrient: 'vertical', overflow: 'hidden' }}>{text}</Typography>}
                {card.source?.url && <Link href={card.source.url} target="_blank" rel="noopener noreferrer nofollow" underline="hover" sx={{ fontSize: '0.7rem', color: tc.faint, overflowWrap: 'anywhere', alignSelf: 'flex-start' }}>{card.source.title || card.source.url}</Link>}
                {open && (
                  <Button component={RouterLink} to={open} size="small" endIcon={<ChevronRightIcon />} sx={{ alignSelf: 'flex-start', px: 0, minWidth: 0, textTransform: 'none', fontWeight: 700, color: tc.accent }}>
                    {L(lang, `See its ${card.children} kinds`, `එහි වර්ග ${card.children} බලන්න`, `அதன் ${card.children} வகைகளைப் பார்க்க`)}
                  </Button>
                )}

                {/* The village's answer, then this person's */}
                <Box sx={{ mt: 'auto', pt: 1.25, borderTop: `1px solid ${tc.border}` }}>
                  <Box sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 1, mb: 1 }}>
                    <Typography sx={{ fontSize: '0.8rem', fontWeight: 600, color: tc.text, lineHeight: 1.35 }}>{question(name)}</Typography>
                    <Box sx={{ flexShrink: 0, display: 'inline-flex', alignItems: 'center', gap: 0.5, px: 0.9, py: 0.25, borderRadius: tc.round('999px'), bgcolor: verdict === 'none' ? tc.chipBg : `${TONE[verdict]}1a` }}
                      title={v.yes + v.no + v.unsure > 0 ? `${v.yes} ${words.yes}, ${v.no} ${words.no}, ${v.unsure} ${words.unsure}` : undefined}>
                      <Box component="span" aria-hidden sx={{ width: 7, height: 7, borderRadius: '50%', bgcolor: TONE[verdict] }} />
                      <Typography component="span" sx={{ fontSize: '0.7rem', fontWeight: 700, color: verdict === 'none' ? tc.muted : TONE[verdict], whiteSpace: 'nowrap' }}>
                        {verdict === 'none' ? NONE(lang) : words[verdict]}
                      </Typography>
                    </Box>
                  </Box>
                  {isAuthenticated ? (
                    <Box role="group" aria-label={question(name)} sx={{ display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: 0.75 }}>
                      {(['yes', 'no', 'unsure'] as Answer[]).map(a => {
                        const on = own?.answer === a;
                        return (
                          <ButtonBase key={a} aria-pressed={on} disabled={sending === card.id} onClick={() => answer(card, a)}
                            sx={{ height: 38, px: 0.5, gap: 0.4, borderRadius: tc.round('10px'), fontFamily: 'inherit', fontSize: '0.8rem', fontWeight: 700, whiteSpace: 'nowrap',
                              color: on ? '#fff' : TONE[a], bgcolor: on ? TONE[a] : 'transparent', border: `1.5px solid ${on ? TONE[a] : `${TONE[a]}80`}`, transition: 'background-color .15s ease, border-color .15s ease',
                              '&:hover': { bgcolor: on ? TONE[a] : `${TONE[a]}14`, borderColor: TONE[a] }, '&.Mui-disabled': { opacity: 0.6 }, '&:focus-visible': { outline: `2px solid ${TONE[a]}`, outlineOffset: 2 } }}>
                            {on && <CheckRoundedIcon sx={{ fontSize: '1rem' }} />}{words[a]}
                          </ButtonBase>
                        );
                      })}
                    </Box>
                  ) : (
                    <Button fullWidth variant="outlined" onClick={() => login(window.location.href)} sx={{ height: 38, textTransform: 'none', fontWeight: 700, borderRadius: tc.round('10px'), color: tc.accent, borderColor: tc.border }}>
                      {L(lang, 'Sign in to answer', 'පිළිතුරු දීමට පිවිසෙන්න', 'பதிலளிக்க உள்நுழையவும்')}
                    </Button>
                  )}
                  {own?.status === 'pending' && <Typography sx={{ mt: 0.75, fontSize: '0.72rem', color: tc.muted }}>{L(lang, 'Your answer is waiting to be checked.', 'ඔබේ පිළිතුර පරීක්ෂාව සඳහා රැඳී ඇත.', 'உங்கள் பதில் சரிபார்ப்புக்காகக் காத்திருக்கிறது.')}</Typography>}
                  {own?.status === 'approved' && <Typography sx={{ mt: 0.75, fontSize: '0.72rem', color: TONE.yes }}>{L(lang, 'Your answer was checked and counts.', 'ඔබේ පිළිතුර පරීක්ෂා කර ගණන් ගැනේ.', 'உங்கள் பதில் சரிபார்க்கப்பட்டு கணக்கிடப்படுகிறது.')}</Typography>}
                  {error[card.id] && <Typography role="alert" sx={{ mt: 0.75, fontSize: '0.72rem', color: '#dc2626' }}>{error[card.id]}</Typography>}
                </Box>
              </Box>
            </Box>
          );
        })}
      </Box>
    </Box>
  );
};

/** The photo with its credit. Without one: a picture-sized placeholder when others on the page have photos (rows stay even), else a thin strip. */
const CardImage: React.FC<{ card: TopicCard; name: string; tc: PageColors; lang: Lang; tall: boolean }> = ({ card, name, tc, lang, tall }) => {
  const [broken, setBroken] = useState(false);
  const img = card.image && !broken ? card.image : null;
  const none = L(lang, 'No photo yet', 'තවම ඡායාරූපයක් නැත', 'இன்னும் படம் இல்லை');
  if (!img) return tall ? (
    <Box sx={{ aspectRatio: '16 / 9', display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', gap: 0.5, bgcolor: tc.chipBg, color: tc.faint }}>
      <ImageOutlinedIcon sx={{ fontSize: '1.6rem', opacity: 0.6 }} />
      <Typography sx={{ fontSize: '0.72rem' }}>{none}</Typography>
    </Box>
  ) : (
    <Box sx={{ height: 6, bgcolor: tc.tint }} aria-hidden />
  );
  return (
    <Box component="figure" sx={{ m: 0, position: 'relative', bgcolor: tc.chipBg }}>
      <Box component="img" src={img.url} alt={name} loading="lazy" referrerPolicy="no-referrer" onError={() => setBroken(true)} sx={{ display: 'block', width: '100%', aspectRatio: '16 / 9', objectFit: 'cover' }} />
      {img.credit && (
        <Typography component="figcaption" sx={{ position: 'absolute', left: 0, right: 0, bottom: 0, px: 1, pt: 1.5, pb: 0.4, fontSize: '0.6rem', color: '#fff', background: 'linear-gradient(transparent, rgba(0,0,0,0.6))', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
          {img.page ? <Link href={img.page} target="_blank" rel="noopener noreferrer nofollow" color="inherit" underline="hover">{img.credit}</Link> : img.credit}
        </Typography>
      )}
    </Box>
  );
};

export default VillageTopicCards;
