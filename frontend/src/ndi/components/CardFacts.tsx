import React from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, ButtonBase, Stack, Typography } from '@mui/material';
import { ChevronRight } from '@mui/icons-material';
import { EASE, grow } from '../motion';
import { StatusChip, day, num, pct, useName } from '../ui';
import { label, t } from '../i18n';
import { Card, Line, toItem } from './CardHead';

/** A titled part of a tab. */
export const Part: React.FC<{ title: string; note?: string; action?: React.ReactNode; children: React.ReactNode }> = ({ title, note, action, children }) => (
  <Box component="section" sx={{ '& + &': { mt: 4 } }}>
    <Box sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1, mb: 1.25 }}>
      <Box sx={{ minWidth: 0 }}><Typography variant="subtitle1" component="h2" sx={{ fontWeight: 600 }}>{title}</Typography>{note && <Typography variant="body2" color="text.secondary" sx={{ maxWidth: '75ch' }}>{note}</Typography>}</Box>
      {action}
    </Box>
    {children}
  </Box>
);

/** Same rule as the server's DataCards::state, for one kind of record: nothing recorded is said as such, never as a zero that looks measured;
 *  nothing visible while records exist outside the reader's access is "Access restricted" (guideline §12). */
const stateOf = (line?: Line) => !line ? 'not_applicable' : !line.count ? (line.restricted ? 'restricted' : 'not_recorded') : line.stale ? 'needs_update' : line.verified === undefined ? 'available' : line.verified === line.count ? 'verified' : line.verified > 0 ? 'available' : 'pending';

/** Each state has one colour, always beside its name, so the colour is never the only signal. */
const TONE: Record<string, { fill: string; dashed?: boolean }> = {
  verified: { fill: '#087f5b' }, available: { fill: '#58b28a' }, pending: { fill: '#d39b23' }, needs_update: { fill: '#c46a1c' },
  restricted: { fill: '#7d6aa8' }, not_recorded: { fill: '#dfe5e1' }, not_applicable: { fill: 'transparent', dashed: true },
};
const ORDER = ['verified', 'available', 'pending', 'needs_update', 'restricted', 'not_recorded', 'not_applicable'];
const Swatch: React.FC<{ state: string; size?: number }> = ({ state, size = 10 }) => (
  <Box component="span" aria-hidden sx={{ display: 'inline-block', flexShrink: 0, width: size, height: size, bgcolor: TONE[state]?.fill, border: TONE[state]?.dashed ? '1px dashed #9aa79f' : 0, boxSizing: 'border-box' }} />
);

/** What is known about the item in this place, kind by kind, each with its own state and the way to it (guideline §8 Overview, §12). */
const CardFacts: React.FC<{ card: Card; onTab: (tab: string) => void }> = ({ card, onTab }) => {
  const name = useName();
  const { summary: s, answers } = card;
  const places = card.context.geography_path;
  const unit = places[places.length - 1];
  const a = answers.summary;
  const checked = (l?: Line) => (l?.count && l.verified !== undefined ? t('{0} of {1} verified', [num(l.verified), num(l.count)]) : '');
  const share = (l?: Line) => (l?.count && l.verified !== undefined ? l.verified / l.count : undefined);
  // Partial data (guideline §18): what may be seen is shown, and marked incomplete when more lies outside the reader's access.
  const about = (l: Line | undefined, words: string) => ({ state: stateOf(l), share: share(l), text: l?.count ? [words, checked(l), l.updated_at && t('updated {0}', [day(l.updated_at)]), l.restricted && t('more outside your access')].filter(Boolean).join(' · ')
    : l?.restricted ? t('Records exist here that your access does not cover.') : '' });
  const gnPage = unit.level === 'gn' && !card.context.place && !card.context.mismatch ? `${toItem(card.id)}/gn/${encodeURIComponent(unit.code)}` : undefined;
  const rows: { key: string; title: string; state: string; share?: number; text: string; tab?: string; to?: string }[] = [
    { key: 'answers', title: t('Residents’ answers'), state: !a ? 'not_applicable' : a.places_answered ? 'available' : a.pending ? 'pending' : 'not_recorded',
      text: !a ? card.context.mismatch ? '' : answers.reason === 'no_category' ? t('Answers cannot be kept for this item: the CEYSTEM list gives it no category.') : t('Residents are asked only about places and facilities.')
        : [unit.level === 'gn' ? (a.answered ? t('{0} yes, {1} no, {2} not sure', [num(a.yes), num(a.no), num(a.unsure)]) : '')
          : a.places_answered ? t('{0} of {1} GN divisions answered: {2} yes, {3} no, {4} not sure', [num(a.places_answered), num(a.places), num(a.places_yes), num(a.places_no), num(a.places_unsure)]) : '',
          a.pending ? t('{0} to be checked', [num(a.pending)]) : ''].filter(Boolean).join(' · ') },
    { key: 'details', title: t('Details of the item'), ...about(s.details, s.details?.visible ? t('{0} of {1} details filled in ({2})', [num(s.details.recorded), num(s.details.visible), pct(s.details.completeness_pct)]) : t('{0} details', [num(s.details?.count)])), to: gnPage },
    { key: 'indicators', title: t('Figures'), ...about(s.indicators, s.indicators ? [t('{0} indicators with data', [num(s.indicators.with_data)]), s.indicators.period && t('latest {0}', [s.indicators.period])].filter(Boolean).join(', ') : ''), tab: s.indicators ? 'figures' : undefined },
    { key: 'assets', title: t('Resources'), ...about(s.assets, t('{0} recorded', [num(s.assets?.count)])), tab: 'projects' },
    { key: 'organizations', title: t('Community organisations'), ...about(s.organizations, t('{0} recorded', [num(s.organizations?.count)])) },
    { key: 'projects', title: t('Projects'), ...about(s.projects, t('{0} at work', [num(s.projects?.count)])), tab: 'projects' },
    { key: 'risks', title: t('Risks'), ...about(s.risks, t('{0} recorded', [num(s.risks?.count)])), tab: 'projects' },
    { key: 'evidence', title: t('Evidence files'), ...about(s.evidence, t('{0} files', [num(s.evidence?.count)])), tab: 'evidence' },
    { key: 'legal', title: t('Laws and regulations'), ...about(s.legal, t('{0} linked; the same in every place', [num(s.legal?.count)])), tab: 'legal' },
  ];
  const where = name(unit);
  const applies = rows.filter(r => r.state !== 'not_applicable').length;
  const known = rows.filter(r => !['not_applicable', 'not_recorded'].includes(r.state)).length;
  const states = ORDER.map(st => [st, rows.filter(r => r.state === st).length] as const).filter(([, n]) => n);
  return (
    <Box>
      <Typography variant="body2" sx={{ mb: 1.25 }}><Box component="span" sx={{ fontWeight: 600, fontVariantNumeric: 'tabular-nums' }}>{t('{0} of {1} kinds of record have data in {2}', [num(known), num(applies), where])}</Box></Typography>
      <Box role="img" aria-label={states.map(([st, n]) => `${label(st, 'card')}: ${num(n)}`).join(', ')} sx={{ display: 'grid', gridTemplateColumns: `repeat(${rows.length}, minmax(0, 1fr))`, gap: '3px', height: 14 }}>
        {rows.map((r, i) => <Box key={r.key} title={`${r.title}: ${label(r.state, 'card')}`} sx={{ bgcolor: TONE[r.state]?.fill, border: TONE[r.state]?.dashed ? '1px dashed #b7c2bb' : 0, boxSizing: 'border-box', ...grow(180 + i * 55) }} />)}
      </Box>
      <Stack direction="row" useFlexGap sx={{ flexWrap: 'wrap', columnGap: 2.5, rowGap: 0.5, mt: 1, mb: 2.5 }}>
        {states.map(([st, n]) => <Stack key={st} direction="row" alignItems="center" spacing={0.75}><Swatch state={st} /><Typography variant="caption" color="text.secondary" sx={{ fontVariantNumeric: 'tabular-nums' }}>{label(st, 'card')} {num(n)}</Typography></Stack>)}
      </Stack>
      <Box component="ul" aria-label={t('What is recorded in {0}', [where])} sx={{ listStyle: 'none', m: 0, p: 0, borderTop: 1, borderColor: 'divider' }}>
        {rows.map(r => {
          const open = r.state !== 'not_applicable' && (r.tab || r.to);
          const quiet = r.state === 'not_recorded' || r.state === 'not_applicable';
          const body = (
            <>
              <Box sx={{ display: 'flex', alignItems: 'center', gap: 1.25, minWidth: 0 }}><Swatch state={r.state} /><Typography variant="body2" sx={{ fontWeight: 600, color: quiet ? 'text.secondary' : 'text.primary' }}>{r.title}</Typography></Box>
              <Box sx={{ minWidth: 0 }}>
                <Typography variant="body2" sx={{ color: r.text ? 'text.primary' : 'text.secondary' }}>{r.text || (r.key === 'details' && r.state === 'not_recorded' && unit.level === 'gn' ? t('Open it to record the first one.') : '—')}</Typography>
                {r.share !== undefined && <Box aria-hidden sx={{ mt: 0.75, height: 3, bgcolor: '#e3e9e5', maxWidth: 240 }}><Box sx={{ height: '100%', width: `${Math.round(r.share * 100)}%`, bgcolor: 'primary.main', ...grow(400) }} /></Box>}
              </Box>
              <Box sx={{ justifySelf: { sm: 'end' } }}><StatusChip status={r.state} group="card" /></Box>
              <ChevronRight className="row-go" fontSize="small" sx={{ display: { xs: 'none', sm: 'block' }, color: 'text.secondary', visibility: open ? 'visible' : 'hidden', transition: `transform 180ms ${EASE}` }} />
            </>
          );
          const row = { display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', sm: 'minmax(160px, 30%) minmax(0, 1fr) auto 20px' }, columnGap: 2, rowGap: 0.5, alignItems: 'center', width: '100%', textAlign: 'left', px: 1, py: 1.25, boxSizing: 'border-box', color: 'inherit', textDecoration: 'none',
            transition: `background-color 160ms ${EASE}`, '&:hover': open ? { bgcolor: 'primary.light', '& .row-go': { transform: 'translateX(3px)', color: 'primary.main' } } : {}, '&:focus-visible': { outline: 2, outlineColor: 'primary.main', outlineOffset: -2 } };
          return (
            <Box component="li" key={r.key} sx={{ borderBottom: 1, borderColor: 'divider' }}>
              {!open ? <Box sx={row}>{body}</Box>
                : r.to ? <ButtonBase component={RouterLink} to={r.to} sx={row}>{body}</ButtonBase>
                : <ButtonBase onClick={() => onTab(r.tab!)} sx={row}>{body}</ButtonBase>}
            </Box>
          );
        })}
      </Box>
    </Box>
  );
};
export default CardFacts;
