import React, { useMemo, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Box, Breadcrumbs, Button, IconButton, Link, Stack, Tooltip, Typography } from '@mui/material';
import { AccountTreeOutlined, CheckOutlined, ContentCopyOutlined } from '@mui/icons-material';
import { useAuth } from '../../auth/AuthProvider';
import AnswerButtons, { Answer } from '../../components/dataCard/AnswerButtons';
import { fill, useContributeCopy } from '../../components/contribute/copy';
import { rapidFireApi } from '../../components/rapidFire/api';
import { GeoUnit, LEVEL_LABEL, qs } from '../api';
import { can, ndiTheme, useMe } from '../NdiApp';
import { grow } from '../motion';
import { useScope } from '../Scope';
import { GeoOption, GeoPicker, StatusChip, day, num, useName } from '../ui';
import { label, levelText, t } from '../i18n';
import CardPictures, { CardImage, Named } from './CardPictures';

export interface FieldNode extends Named { ceycode: string | null; code: string | null; level: string | null; source?: 'master' | 'code'; shared_by?: number }
/** One kind of record in the card's place and subject. */
export interface Line { count: number; verified?: number; updated_at?: string | null; linked?: number | null; with_data?: number; period?: string | null; stale?: boolean; visible?: number; recorded?: number; completeness_pct?: number; restricted?: boolean }
/** Residents' answers in the card's place. A village's answer (verdict) is decided on the server, by one rule: see DataCards::answers. */
export interface AnswerSummary {
  answered: number; yes: number; no: number; unsure: number; pending: number; updated_at: string | null;
  places: number; places_yes: number; places_no: number; places_unsure: number; places_answered: number;
  verdict: Answer | null; found_below: (Named & { ceycode: string })[];
}
/** GET /data-cards/{ceycode}: an item in one place and one subject. */
export interface Card extends Named {
  id: string; code: string | null; type: string; level: string | null; cey_level: number | null; description: Named | null; status: string | null; images: CardImage[]; primary_image: CardImage | null;
  context: { geography_id: string; geography_path: GeoUnit[]; field_id: string; field_path: FieldNode[]; place: GeoUnit | null; mismatch: 'geography' | 'field' | null };
  answers: { asked: boolean; reason: 'no_category' | 'area' | null; ccode: string | null; mine: { answer: Answer; status: string; answered_at: string } | null; summary: AnswerSummary | null };
  summary: Partial<Record<'details' | 'indicators' | 'assets' | 'organizations' | 'projects' | 'risks' | 'evidence' | 'legal', Line>>;
  quality: { status: string; restricted: boolean; records: number; verified: number; verified_at: string | null; source_count: number; last_updated: string | null };
}
export const toItem = (c: string) => `/ndi/explorer/${encodeURIComponent(c)}`;

const CopyCode: React.FC<{ code: string }> = ({ code }) => {
  const [state, setState] = useState<'' | 'done' | 'failed'>('');
  const copy = async () => { try { await navigator.clipboard.writeText(code); setState('done'); } catch { setState('failed'); } setTimeout(() => setState(''), 2000); };
  const text = state === 'done' ? t('Copied') : state === 'failed' ? t('Your browser did not allow copying') : t('Copy the code');
  return <Tooltip title={text} open={state ? true : undefined}><IconButton size="small" aria-label={text} onClick={copy} sx={{ ml: 0.25 }}>{state === 'done' ? <CheckOutlined fontSize="inherit" color="success" /> : <ContentCopyOutlined fontSize="inherit" />}</IconButton></Tooltip>;
};

// shortcut: a fixed example item with answers; if the master renames LTS01B the link shows "no such item" — pick another then.
const ANSWER_EXAMPLE = 'LTS01B';

/** Why a Location item has no Yes / No / Not sure, said where the buttons would be, with a way to one that has them. */
const NoAnswers: React.FC<{ card: Card; title: string }> = ({ card, title }) => {
  const area = card.answers.reason === 'area';
  return (
    <Box component="section" aria-label={t('Residents’ answers')} sx={{ mt: 3, px: { xs: 2, md: 3 }, py: 2, bgcolor: '#f1f4f2' }}>
      <Typography component="h2" sx={{ fontWeight: 600, fontSize: '1.0625rem', color: '#24382d' }}>{area ? t('{0} is an area, not a place in a village', [title]) : t('Residents are not asked about {0} yet', [title])}</Typography>
      <Typography variant="body2" sx={{ mt: 0.5, color: '#3d5649', maxWidth: '70ch' }}>
        {area ? t('Yes, No and Not sure are for places and facilities inside a village, such as a school, a tank or a tourist spot. Open one of those under Field / Subject.')
          : t('CEYSTEM has no question for this item, so an answer cannot be saved. Yes, No and Not sure are on places and facilities that have one.')}
      </Typography>
      {card.id !== ANSWER_EXAMPLE && <Button component={RouterLink} to={{ pathname: toItem(ANSWER_EXAMPLE), search: window.location.search }} size="small" sx={{ mt: 1, ml: -1 }}>{t('See an example: Tourist spaces')}</Button>}
    </Box>
  );
};

/** Each answer has one colour, always shown beside its name. */
const ANSWER_TONE: Record<Answer | 'none', string> = { yes: '#087f5b', no: '#c0563b', unsure: '#6f86a6', none: '#c9d3cd' };

/**
 * "Is this in this village?" Asked only in one GN division, the place chosen under Place: the answer always belongs to the village on screen.
 * A wider area is never answered as a whole; it shows how its GN divisions answered (guideline §4, §6, §19).
 */
const AnswerPanel: React.FC<{ card: Card; title: string; onSaved: () => void }> = ({ card, title, onSaved }) => {
  const { getToken } = useAuth();
  const me = useMe();
  const name = useName();
  const { t: shared } = useContributeCopy();
  const api = useMemo(() => rapidFireApi(getToken), [getToken]);
  const [sending, setSending] = useState<Answer | null>(null);
  const [error, setError] = useState('');
  // Above GN level an answer first needs the village it is for: the chosen answer waits here while the person picks one.
  const [choosing, setChoosing] = useState<Answer | null>(null);
  const scope = useScope();
  const { asked, ccode, mine, summary: a } = card.answers;
  if (!asked || !a) return card.answers.reason ? <NoAnswers card={card} title={title} /> : null;
  const path = card.context.geography_path;
  const where = name(path[path.length - 1]);
  const single = path[path.length - 1].level === 'gn';
  const words: Record<Answer, string> = { yes: shared.rfYes, no: shared.rfNo, unsure: shared.rfUnsure };
  const answer = async (value: Answer) => {
    if (sending || mine?.answer === value) return;
    setSending(value); setError('');
    try { await api.answerItem(card.id, ccode!, value); onSaved(); } catch (e) { setError((e as Error).message); } finally { setSending(null); }
  };
  const answerFor = async (gn: GeoOption | null) => {
    if (!gn || !choosing) return;
    if (!gn.ccode) { setError(t('Answers cannot be given for this GN division yet.')); return; }
    setSending(choosing); setError('');
    try { await api.answerItem(card.id, gn.ccode, choosing); setChoosing(null); scope.setArea('gn', gn.code); } catch (e) { setError((e as Error).message); } finally { setSending(null); }
  };
  const pending = a.pending ? t('Waiting to be checked: {0}.', [num(a.pending)]) : '';
  // Why the village's answer is what it is: its own answers, or an item below the group that residents confirmed.
  const because = a.found_below.length && a.yes <= a.no ? t('Yes: residents confirmed {0} below it.', [a.found_below.map(f => name(f)).join(', ')])
    : a.verdict === 'yes' ? t('Residents say yes.') : a.verdict === 'no' ? t('Residents say no.') : a.verdict === 'unsure' ? t('Residents are not sure.')
    // Only checked answers decide the village's answer: say so when the person's own is the one waiting.
    : mine?.status === 'pending' ? t('Your answer is waiting to be checked. It counts here once a reviewer approves it.') : t('No checked answer here yet.');
  const counts = a.yes + a.no + a.unsure ? t('{0} yes, {1} no, {2} not sure', [num(a.yes), num(a.no), num(a.unsure)]) : '';
  const parts = [['yes', a.places_yes], ['no', a.places_no], ['unsure', a.places_unsure], ['none', a.places - a.places_answered]] as const;
  const named = (k: Answer | 'none') => (k === 'none' ? label('not_recorded', 'card') : words[k]);
  return (
    <Box component="section" aria-label={t('Residents’ answers')} sx={{ mt: 3, px: { xs: 2, md: 3 }, py: { xs: 2, md: 2.5 }, bgcolor: 'primary.light', '& .MuiTypography-root.MuiTypography-body2': { color: '#3d5649' } }}>
      {single ? (
        <Stack direction={{ xs: 'column', md: 'row' }} sx={{ gap: { xs: 1.5, md: 3 }, alignItems: { md: 'center' } }}>
          <Box sx={{ flex: '1 1 0', minWidth: 0 }}>
            <Typography component="h2" sx={{ fontWeight: 600, lineHeight: 1.3, fontSize: { xs: '1.0625rem', md: '1.1875rem' }, color: 'primary.dark', textWrap: 'balance' }}>{fill(shared.rfQuestion, { village: where })}</Typography>
            <Stack direction="row" alignItems="center" spacing={1} sx={{ mt: 0.75 }}>
              <Box component="span" aria-hidden sx={{ width: 10, height: 10, flexShrink: 0, bgcolor: ANSWER_TONE[a.verdict ?? 'none'] }} />
              <Typography variant="body2" sx={{ fontWeight: 600 }}>{because}</Typography>
            </Stack>
            {(counts || pending) && <Typography variant="body2" sx={{ mt: 0.25 }}>{[counts, pending].filter(Boolean).join(' · ')}</Typography>}
            {me?.steward && a.pending > 0 && <Button href="/admin/rapid-fire-approvals" size="small" sx={{ mt: 0.5, ml: -1 }}>{t('Check waiting answers')}</Button>}
          </Box>
          {ccode && me?.signed_in && (
            <Box sx={{ flex: '1 1 0', minWidth: 0, maxWidth: { md: 440 } }}>
              <AnswerButtons labels={words} groupLabel={fill(shared.rfQuestion, { village: where })} value={sending ?? mine?.answer ?? null} accent="#087f5b" disabled={!!sending} onAnswer={answer} />
              <Typography variant="caption" color="text.secondary" component="p" role="status" sx={{ mt: 0.75, minHeight: 18 }}>{sending ? t('Saving…') : mine ? (mine.status === 'approved' ? t('Your answer has been checked. You can still change it.') : mine.status === 'rejected' ? t('Your answer was not accepted. You can give another one.') : t('Your answer is saved and waits to be checked. You can still change it.')) : t('Choose one. You can change it later.')}</Typography>
            </Box>
          )}
          {!ccode && <Typography variant="body2">{t('Answers cannot be given for this GN division yet.')}</Typography>}
        </Stack>
      ) : (
        <Stack direction={{ xs: 'column', md: 'row' }} sx={{ gap: { xs: 1.5, md: 3 }, alignItems: { md: 'flex-start' } }}>
          <Box sx={{ flex: '1 1 0', minWidth: 0 }}>
            <Typography component="h2" sx={{ fontWeight: 600, lineHeight: 1.3, fontSize: { xs: '1.0625rem', md: '1.1875rem' }, color: 'primary.dark', textWrap: 'balance' }}>{t('Where is {0} in {1}?', [title, where])}</Typography>
            <Typography variant="body2" sx={{ mt: 0.5, fontVariantNumeric: 'tabular-nums' }}>{[t('{0} of {1} GN divisions have answered.', [num(a.places_answered), num(a.places)]), pending].filter(Boolean).join(' ')}</Typography>
            <Box role="img" aria-label={parts.map(([k, n]) => `${named(k)}: ${num(n)}`).join(', ')} sx={{ display: 'flex', gap: '3px', height: 12, mt: 1.5 }}>
              {parts.filter(([, n]) => n > 0).map(([k, n], i) => <Box key={k} sx={{ flex: `${n} 1 0`, minWidth: 4, bgcolor: ANSWER_TONE[k], ...grow(160 + i * 70) }} />)}
            </Box>
            <Stack direction="row" useFlexGap sx={{ flexWrap: 'wrap', columnGap: 2.5, rowGap: 0.5, mt: 1 }}>
              {parts.map(([k, n]) => <Stack key={k} direction="row" alignItems="center" spacing={0.75}><Box component="span" aria-hidden sx={{ width: 10, height: 10, bgcolor: ANSWER_TONE[k] }} /><Typography variant="caption" sx={{ color: '#3d5649', fontVariantNumeric: 'tabular-nums' }}>{named(k)} {num(n)}</Typography></Stack>)}
            </Stack>
          </Box>
          {me?.signed_in && (
            <Box sx={{ flex: '1 1 0', minWidth: 0, maxWidth: { md: 440 } }}>
              <Typography variant="body2" sx={{ fontWeight: 600, mb: 1 }}>{t('Is it in your village?')}</Typography>
              <AnswerButtons labels={words} groupLabel={t('Is it in your village?')} value={sending ?? choosing} accent="#087f5b" disabled={!!sending} onAnswer={v => { setChoosing(v); setError(''); }} />
              {choosing ? (
                <Box sx={{ mt: 1.5, bgcolor: 'background.paper', p: 1.5 }}>
                  <Typography variant="body2" component="label" sx={{ display: 'block', fontWeight: 600, mb: 1 }}>{t('Which GN division is this answer for?')}</Typography>
                  <GeoPicker value={null} onlyGn label={t('GN division')} onChange={answerFor} />
                  <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ mt: 0.75 }}>
                    <Typography variant="caption" color="text.secondary" role="status">{sending ? t('Saving…') : t('The answer is saved for the GN division you choose.')}</Typography>
                    <Button size="small" onClick={() => setChoosing(null)} disabled={!!sending}>{t('Cancel')}</Button>
                  </Stack>
                </Box>
              ) : <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 0.75 }}>{t('Choose an answer, then the GN division it is for.')}</Typography>}
            </Box>
          )}
        </Stack>
      )}
      {error && <Alert severity="error" sx={{ mt: 1.5 }}>{error}</Alert>}
    </Box>
  );
};

/**
 * The card header (guideline §3 B, §7 and its wireframe): the main picture at 16:9 beside the name; code, category and status
 * on one line; the short description. Then the context path (§3 C) in both dimensions, each step leading back to it.
 */
const CardHead: React.FC<{ card: Card; onPropose: () => void; onChange: () => void }> = ({ card, onPropose, onChange }) => {
  const me = useMe();
  const name = useName();
  const scope = useScope();
  const title = name(card) || card.id;
  const places = card.context.geography_path;
  const trail = card.context.field_path.slice(0, -1);
  const q = card.quality;
  // One running line of text: as separate boxes, a long name pushes its separator onto a line of its own.
  const crumbs = { '& .MuiBreadcrumbs-ol': { display: 'block' }, '& .MuiBreadcrumbs-li': { display: 'inline' }, '& .MuiBreadcrumbs-li > p': { display: 'inline' }, '& .MuiBreadcrumbs-separator': { display: 'inline', mx: 0.75, color: 'text.secondary' } };
  const checked = [q.records ? t('{0} of {1} records verified', [num(q.verified), num(q.records)]) : '', q.verified_at && t('last verified {0}', [day(q.verified_at)]), q.source_count ? (q.source_count === 1 ? t('1 source') : t('{0} sources', [num(q.source_count)])) : '', q.last_updated && t('updated {0}', [day(q.last_updated)])].filter(Boolean).join(' · ');
  const identity: [string, React.ReactNode][] = [
    [t('Code'), <><Box component="span" sx={{ fontWeight: 600 }}>{card.id}<CopyCode code={card.id} /></Box>{card.code && <Box component="span" sx={{ display: 'block', color: 'text.secondary', fontSize: 12 }}>{t('code {0}', [card.code])}</Box>}</>],
    [t('Category'), [label(card.type.toLowerCase()), levelText(card.level)].filter(Boolean).join(' · ')],
    [t('Status'), <StatusChip status={q.status} group="card" />],
  ];
  const path = (head: string, items: React.ReactNode[]) => (
    <>
      <Typography component="dt" variant="body2" sx={{ fontWeight: 600 }}>{head}</Typography>
      <Box component="dd" sx={{ m: 0, minWidth: 0 }}><Breadcrumbs aria-label={head} separator="›" sx={crumbs}>{items}</Breadcrumbs></Box>
    </>
  );
  return (
    <Box component="header">
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', sm: '240px minmax(0, 1fr)', lg: '264px minmax(0, 1fr)' }, gap: { xs: 2, sm: 3 }, alignItems: 'start' }}>
        <Box sx={{ minWidth: 0 }}><CardPictures ceycode={card.id} title={title} images={card.images} main={card.primary_image} canAdd={can(me, 'propose')} onChange={onChange} /></Box>
        <Box sx={{ minWidth: 0, containerType: 'inline-size' }}>
          <Typography component="h1" sx={{ fontWeight: 600, fontSize: { xs: '1.5rem', md: '2rem' }, lineHeight: 1.2, letterSpacing: '-0.015em', textWrap: 'balance', overflowWrap: 'anywhere' }}>{title}</Typography>
          {/* Code | Category | Status on one line, as in the wireframe, wherever the column has room for it; two to a line otherwise. */}
          <Box component="dl" sx={{ m: 0, mt: 1.5, display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', rowGap: 1.5, columnGap: 3, justifyContent: 'start',
            '@container (min-width: 300px)': { gridTemplateColumns: 'repeat(2, max-content)' }, '@container (min-width: 380px)': { gridTemplateColumns: 'max-content minmax(0, max-content) max-content', columnGap: 0 } }}>
            {identity.map(([k, v], i) => (
              <Box key={k} sx={{ minWidth: 0, '@container (min-width: 380px)': i ? { px: 2, borderLeft: 1, borderColor: 'divider' } : { pr: 2 } }}>
                <Typography component="dt" variant="caption" color="text.secondary">{k}</Typography>
                <Typography component="dd" variant="body2" sx={{ m: 0, mt: 0.25, fontVariantNumeric: 'tabular-nums' }}>{v}</Typography>
              </Box>
            ))}
          </Box>
          {checked && <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>{checked}</Typography>}
          {card.description && name(card.description) && <Typography variant="body1" sx={{ mt: 1.5, maxWidth: '68ch', color: '#3d5649' }}>{name(card.description)}</Typography>}
        </Box>
      </Box>
      <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, mt: 2.5 }}>
        {can(me, 'propose') && <Button variant="contained" onClick={onPropose}>{t('Propose a link')}</Button>}
        <Button variant="outlined" startIcon={<AccountTreeOutlined />} component={RouterLink} to={`/ndi/administration/${encodeURIComponent(card.id)}`}>{t('Open in Administration Explorer')}</Button>
        <Button variant="outlined" component={RouterLink} to={`/ndi/reports?kind=factor&id=${encodeURIComponent(card.id)}`}>{t('Report')}</Button>
      </Stack>
      <Box component="dl" aria-label={t('Context')} sx={{ m: 0, mt: 2.5, py: 1.5, borderTop: 1, borderBottom: 1, borderColor: 'divider', display: 'grid', gridTemplateColumns: 'max-content minmax(0, 1fr)', columnGap: 2, rowGap: 0.75, alignItems: 'baseline' }}>
        {path(t('Geography'), places.map((u, i) => i === places.length - 1
          ? <Typography key={u.code} variant="body2" aria-current="true">{name(u)} ({LEVEL_LABEL[u.level]})</Typography>
          : <Link key={u.code} component="button" variant="body2" underline="hover" onClick={() => scope.setArea(u.level, u.code)}>{name(u)}</Link>))}
        {path(t('Field'), [
          <Link key="component" component={RouterLink} variant="body2" underline="hover" to={`/ndi/explorer${qs({ section: card.type })}`}>{label(card.type.toLowerCase())}</Link>,
          // A step the master gives no parent for came from the code: said in the title, as on the item page.
          ...trail.map((p, i) => p.ceycode ? <Link key={i} component={RouterLink} variant="body2" underline="hover" to={toItem(p.ceycode)} title={p.source === 'code' ? t('The master gives no parent here. The place comes from the classification code, which {0} rows share.', [num(p.shared_by ?? 1)]) : undefined}>{name(p) || p.ceycode}</Link> : <Typography key={i} variant="body2" color="text.secondary">{name(p) || p.code}</Typography>),
          <Typography key="item" variant="body2" aria-current="true">{title}</Typography>,
        ])}
      </Box>
      {card.context.mismatch === 'geography' && card.context.place && (
        <Alert severity="info" sx={{ mt: 2 }} action={<Button color="inherit" size="small" onClick={() => scope.setArea(card.context.place!.level, card.context.place!.code)}>{t('Show {0}', [name(card.context.place)])}</Button>}>{t('This item is the place {0}, which is not in {1}. It has no records there.', [name(card.context.place), name(places[places.length - 1])])}</Alert>
      )}
      <AnswerPanel card={card} title={title} onSaved={onChange} />
    </Box>
  );
};
export default CardHead;
