import React from 'react';
import { useQuery } from '@apollo/client';
import { Box, Skeleton, Typography } from '@mui/material';
import { GET_CATEGORY_TREE_BY_SLUG } from '../../graphql/queries';
import { useLanguage } from '../../context/LanguageContext';
import type { PageColors } from './pageColors';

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

/** The categories of this page as a ruled index: each group with its sub-categories, in the chosen language first and then in the other two.
 *  `only` keeps one group of the tree, for a page that is itself that group (Resources under Resources & Research). */
const CategoryIndex: React.FC<{ slug: string; only?: string; tc: PageColors }> = ({ slug, only, tc }) => {
  const { language } = useLanguage();
  const lang: Lang = language === 'si' || language === 'ta' ? language : 'en';
  const { data, loading } = useQuery(GET_CATEGORY_TREE_BY_SLUG, { variables: { slug } });
  const main = (n: Named) => nameIn(n, lang) || n.nameEn;
  const others = (n: Named) => ORDER[lang].slice(1).map((l) => nameIn(n, l)).filter((x) => x && x !== main(n));

  const groups: Group[] = [...(data?.categoryBySlug?.children ?? [])].filter((g: Group) => !only || g.slug === only).sort(bySort);
  if (loading) return <Skeleton variant="rectangular" height={420} sx={{ mb: 10 }} />;
  if (groups.length === 0) return null;

  return (
    <Box component="section" aria-labelledby="covers-heading" sx={{ mb: { xs: 8, md: 12 } }}>
      <Typography id="covers-heading" component="h2" sx={{ fontSize: { xs: '1.6rem', md: '2.1rem' }, fontWeight: 600, lineHeight: 1.3, letterSpacing: lang === 'en' ? '-0.02em' : 0, color: tc.text, textWrap: 'balance' }}>{TEXT[lang].covers}</Typography>
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: groups.length > 1 ? '1fr 1fr' : '1fr' }, columnGap: { md: 6, lg: 8 }, rowGap: 6, mt: { xs: 4, md: 5 } }}>
        {groups.map((g) => {
          const subs = [...(g.children ?? [])].sort(bySort);
          const description = lang === 'si' ? g.descriptionSi : lang === 'ta' ? g.descriptionTa : g.descriptionEn;
          return (
            <Box key={g.id} sx={{ borderTop: `2px solid ${tc.text}`, pt: 2.5, minWidth: 0, display: { md: 'grid' }, gridTemplateRows: { md: 'subgrid' }, gridRow: { md: 'span 2' }, rowGap: 0 }}>
              <Box sx={{ pb: 3 }}>
                <Box sx={{ display: 'flex', alignItems: 'baseline', justifyContent: 'space-between', gap: 2 }}>
                  <Typography component="h3" sx={{ fontSize: '1.4rem', fontWeight: 600, lineHeight: 1.35, color: tc.text }}>{main(g)}</Typography>
                  <Typography sx={{ fontSize: '0.88rem', color: tc.muted, flexShrink: 0 }}>{subs.length} {TEXT[lang].items}</Typography>
                </Box>
                <Typography sx={{ fontSize: '0.95rem', lineHeight: 1.6, color: tc.muted }}>{others(g).join(' · ')}</Typography>
                {description && <Typography sx={{ mt: 1.5, fontSize: '0.98rem', lineHeight: 1.65, color: tc.text, maxWidth: '60ch' }}>{description}</Typography>}
              </Box>
              <Box component="ul" sx={{ listStyle: 'none', m: 0, p: 0 }}>
                {subs.map((s) => (
                  <Box component="li" key={s.id} sx={{ display: 'grid', gridTemplateColumns: { xs: '64px 1fr', sm: '72px 1fr 1fr' }, columnGap: 1.5, alignItems: 'baseline', py: 1.5, borderTop: `1px solid ${tc.border}` }}>
                    <Typography component="span" sx={{ fontSize: '0.85rem', fontWeight: 500, color: tc.accent, fontVariantNumeric: 'tabular-nums' }}>{s.number}</Typography>
                    <Typography sx={{ fontSize: '1rem', fontWeight: 500, lineHeight: 1.45, color: tc.text }}>{main(s)}</Typography>
                    <Typography sx={{ gridColumn: { xs: '2', sm: 'auto' }, fontSize: '0.85rem', lineHeight: 1.6, color: tc.muted }}>{others(s).map((n) => <Box key={n} component="span" sx={{ display: 'block' }}>{n}</Box>)}</Typography>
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

export default CategoryIndex;
