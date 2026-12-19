import React from 'react';
import { useQuery } from '@apollo/client';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Chip, Skeleton, Typography } from '@mui/material';
import { GET_CATEGORY_TREE_BY_SLUG } from '../../graphql/queries';
import { useLanguage } from '../../context/LanguageContext';
import { CategoryIcon } from './categoryVisuals';
import ArrowForwardRoundedIcon from '@mui/icons-material/ArrowForwardRounded';

type Lang = 'en' | 'si' | 'ta';
interface Named { nameEn?: string | null; nameSi?: string | null; nameTa?: string | null }
interface Sub extends Named { id: string; slug: string; code?: string | null; number?: string | null; sortOrder?: number | null }
interface Group extends Sub {
  descriptionEn?: string | null; descriptionSi?: string | null; descriptionTa?: string | null;
  children?: Sub[] | null;
}

const ORDER: Record<Lang, Lang[]> = { en: ['en', 'si', 'ta'], si: ['si', 'en', 'ta'], ta: ['ta', 'en', 'si'] };
const nameIn = (c: Named, l: Lang) => (l === 'si' ? c.nameSi : l === 'ta' ? c.nameTa : c.nameEn) || '';
const bySort = (a: Sub, b: Sub) => (a.sortOrder ?? 0) - (b.sortOrder ?? 0);

const TEXT = {
  en: { covers: 'What this category covers', items: 'sub-categories' },
  si: { covers: 'මෙම කාණ්ඩයට අයත් දේ', items: 'උප කාණ්ඩ' },
  ta: { covers: 'இந்தப் பிரிவில் அடங்குபவை', items: 'துணைப் பிரிவுகள்' },
};

/** Names in the chosen language first, then the other two smaller, so every item reads in
 *  English, Sinhala and Tamil. */
const Names: React.FC<{ item: Named; lang: Lang; size: number; color: string; muted: string; weight?: number }> = ({ item, lang, size, color, muted, weight = 700 }) => {
  const [first, ...rest] = ORDER[lang];
  const others = rest.map((l) => nameIn(item, l)).filter((n) => n && n !== nameIn(item, first));
  return (
    <Box sx={{ minWidth: 0 }}>
      <Typography sx={{ fontSize: size, fontWeight: weight, color, lineHeight: 1.3 }}>{nameIn(item, first) || item.nameEn}</Typography>
      {others.length > 0 && (
        <Typography sx={{ fontSize: size * 0.82, color: muted, lineHeight: 1.4, mt: 0.3 }}>{others.join(' · ')}</Typography>
      )}
    </Box>
  );
};

/** Overview of a category's groups and sub-categories (for example Resources & Research):
 *  one card per group with its sub-categories, in all three languages. With `pageUrl` (the village page) each
 *  card opens that group's own page; `only` keeps one group, for the page that is itself that group. */
const CategoryOverview: React.FC<{ slug: string; isDarkMode: boolean; only?: string; pageUrl?: string }> = ({ slug, isDarkMode, only, pageUrl }) => {
  const { language } = useLanguage();
  const lang: Lang = language === 'si' || language === 'ta' ? language : 'en';
  const { data, loading } = useQuery(GET_CATEGORY_TREE_BY_SLUG, { variables: { slug } });

  const c = {
    card: isDarkMode ? '#111827' : '#ffffff',
    text: isDarkMode ? '#f1f5f9' : '#0f172a',
    muted: isDarkMode ? '#94a3b8' : '#64748b',
    border: isDarkMode ? 'rgba(255,255,255,0.08)' : '#e6eaf0',
    tile: isDarkMode ? 'rgba(255,255,255,0.04)' : '#f8fafc',
    accent: '#2563eb',
    tint: isDarkMode ? 'rgba(37,99,235,0.16)' : 'rgba(37,99,235,0.08)',
  };

  const groups: Group[] = [...(data?.categoryBySlug?.children ?? [])].filter((g: Group) => !only || g.slug === only).sort(bySort);
  if (loading) return <Skeleton variant="rounded" height={220} sx={{ borderRadius: '20px', mb: 4 }} />;
  if (groups.length === 0) return null;

  return (
    <Box component="section" aria-label={TEXT[lang].covers} sx={{ mb: 5 }}>
      <Box sx={{ display: 'flex', alignItems: 'center', gap: 1.5, mb: 2 }}>
        <Typography sx={{ fontSize: '0.72rem', fontWeight: 700, color: c.muted, textTransform: 'uppercase', letterSpacing: '0.6px', whiteSpace: 'nowrap' }}>
          {TEXT[lang].covers}
        </Typography>
        <Box sx={{ flex: 1, height: '1px', bgcolor: c.border }} />
      </Box>

      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: groups.length > 1 ? '1fr 1fr' : '1fr' }, gap: 2.5 }}>
        {groups.map((g) => {
          const subs = [...(g.children ?? [])].sort(bySort);
          const description = lang === 'si' ? g.descriptionSi : lang === 'ta' ? g.descriptionTa : g.descriptionEn;
          return (
            <Box key={g.id} {...(pageUrl && { component: RouterLink, to: `${pageUrl}/${g.slug}` })}
              sx={{ display: 'block', textDecoration: 'none', color: 'inherit', bgcolor: c.card, border: `1px solid ${c.border}`, borderRadius: '20px', p: { xs: 2.2, md: 2.8 },
                ...(pageUrl && { transition: 'border-color 0.2s ease, box-shadow 0.2s ease', '&:hover': { borderColor: c.accent, boxShadow: isDarkMode ? '0 10px 26px rgba(0,0,0,0.5)' : '0 12px 28px rgba(15,23,42,0.1)' }, '&:focus-visible': { outline: `2px solid ${c.accent}`, outlineOffset: '2px' } }) }}>
              <Box sx={{ display: 'flex', alignItems: 'flex-start', gap: 1.5, mb: 1.2 }}>
                <Box sx={{ width: 44, height: 44, borderRadius: '13px', flexShrink: 0, display: 'flex', alignItems: 'center', justifyContent: 'center', bgcolor: c.tint }}>
                  <CategoryIcon category={{ slug: g.slug, nameEn: g.nameEn ?? '' }} size={22} />
                </Box>
                <Box sx={{ flex: 1, minWidth: 0 }}>
                  <Names item={g} lang={lang} size={18} color={c.text} muted={c.muted} weight={800} />
                </Box>
                <Chip size="small" label={`${subs.length} ${TEXT[lang].items}`} sx={{ height: 22, fontSize: '0.7rem', fontWeight: 700, bgcolor: c.tint, color: c.accent, flexShrink: 0 }} />
                {pageUrl && <ArrowForwardRoundedIcon aria-hidden sx={{ fontSize: '1.15rem', color: c.accent, flexShrink: 0, mt: 0.1 }} />}
              </Box>
              {description && <Typography sx={{ fontSize: '0.85rem', color: c.muted, mb: 2, lineHeight: 1.55 }}>{description}</Typography>}

              <Box component="ul" sx={{ listStyle: 'none', m: 0, p: 0, display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '1fr 1fr' }, gap: 1 }}>
                {subs.map((s) => (
                  <Box component="li" key={s.id} sx={{ display: 'flex', alignItems: 'flex-start', gap: 1.1, p: 1.3, borderRadius: '12px', bgcolor: c.tile, border: `1px solid ${c.border}` }}>
                    <Typography component="span" sx={{ fontSize: '0.68rem', fontWeight: 700, color: c.accent, fontVariantNumeric: 'tabular-nums', pt: 0.25, flexShrink: 0 }}>
                      {s.number}
                    </Typography>
                    <Names item={s} lang={lang} size={13.5} color={c.text} muted={c.muted} weight={600} />
                  </Box>
                ))}
              </Box>
            </Box>
          );
        })}
      </Box>
    </Box>
  );
};

export default CategoryOverview;
