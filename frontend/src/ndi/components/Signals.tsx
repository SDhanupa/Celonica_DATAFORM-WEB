import React from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';
import { CheckCircleOutline, RadioButtonUnchecked } from '@mui/icons-material';
import { GeoLevel, GeoUnit, LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { useScope } from '../Scope';
import { ErrorNote, Loading, Section, StatusChip, fmt, human, num, pct, useName, when } from '../ui';
import { t } from '../i18n';
import Findings from './Findings';

interface Names { name_en: string; name_si: string | null; name_ta: string | null }
interface Place extends Names { code: string; value: number }
interface Measure extends Names { id: number; code: string; unit: string | null; value_type: string }
interface Standout { indicator: Measure; period: string; typical: number; compared: number; highest: Place; lowest: Place; above: Place[]; above_count: number; below: Place[]; below_count: number; here: (Place & { rank: number }) | null }
interface Change { indicator: Measure; from: { period: string; value: number }; to: { period: string; value: number }; change_pct: number | null; assessment: 'improving' | 'worsening' | null }
interface Hazard { hazard_type: string; divisions: number; severe: number; households: string | null; without_action: number }
interface SignalsData { area: GeoUnit; period: string | null; peer_level: GeoLevel; periods: string[]; periods_needed: number; standouts: Standout[]; changes: Change[]; risks: { period: string | null; hazards: Hazard[] }; checked_at: string | null }
const right = { fontVariantNumeric: 'tabular-nums' as const };
const rule = { borderTop: 1, borderColor: 'divider' };

/** One measure: which areas are far from the rest, in words, with the highest, the typical and the lowest drawn to one scale. */
const StandoutRow: React.FC<{ s: Standout; level: GeoLevel; onOpen: (code: string) => void }> = ({ s, level, onOpen }) => {
  const name = useName();
  const show = (v: number) => fmt(v, s.indicator.unit, s.indicator.value_type);
  const list = (title: string, places: Place[], count: number) => count > 0 && (
    <Box sx={{ mb: 1 }}>
      <Typography variant="body2" color="text.secondary">{title}</Typography>
      <Typography variant="body2" component="div">
        {places.map((p, i) => <React.Fragment key={p.code}>{i > 0 && ', '}<Link component="button" type="button" sx={{ verticalAlign: 'baseline', font: 'inherit', fontWeight: 600, textAlign: 'left' }} onClick={() => onOpen(p.code)}>{name(p)}</Link> {show(p.value)}</React.Fragment>)}
        {count > places.length && ` ${t('and {0} more', [count - places.length])}`}
      </Typography>
    </Box>
  );
  const bars: { title: string; value: number; kind?: 'here' | 'typical' }[] = [
    { title: name(s.highest), value: s.highest.value }, ...(s.here ? [{ title: name(s.here), value: s.here.value, kind: 'here' as const }] : []),
    { title: t('Typical area'), value: s.typical, kind: 'typical' }, { title: name(s.lowest), value: s.lowest.value },
  ];
  return (
    <Box sx={{ py: 2.5, ...rule, display: 'grid', gridTemplateColumns: { xs: '1fr', md: 'minmax(0, 1fr) minmax(0, 1fr)' }, columnGap: 5, rowGap: 2 }}>
      <Box>
        <Typography component="h3" sx={{ fontWeight: 600, mb: 0.75 }}>{name(s.indicator)}</Typography>
        {s.here && <Typography variant="body2" sx={{ mb: 1 }}>{t('{0} is number {1} of {2}, counted from the highest.', [name(s.here), num(s.here.rank), num(s.compared)])}</Typography>}
        {list(t('Much higher than the others'), s.above, s.above_count)}
        {list(t('Much lower than the others'), s.below, s.below_count)}
        {s.above_count + s.below_count === 0 && <Typography variant="body2">{t('Nothing unusual. All {0} areas are close to each other.', [num(s.compared)])}</Typography>}
        <Button component={RouterLink} size="small" sx={{ px: 0, mt: 0.5 }} to={`/ndi/geography?indicator=${s.indicator.id}`}>{t('See it on the map')}</Button>
      </Box>
      <Box>
        <Box component="dl" sx={{ m: 0, display: 'grid', gridTemplateColumns: 'minmax(90px, 34%) 1fr auto', alignItems: 'center', columnGap: 1.5, rowGap: 1 }}>
          {bars.map((b, i) => (
            <React.Fragment key={i}>
              <Typography component="dt" variant="body2" sx={{ fontWeight: b.kind === 'here' ? 600 : 400, overflowWrap: 'anywhere' }}>{b.title}</Typography>
              <Box aria-hidden sx={{ height: 10, width: `${s.highest.value > 0 ? Math.max(1, (100 * b.value) / s.highest.value) : 0}%`, bgcolor: b.kind === 'here' ? 'primary.dark' : b.kind === 'typical' ? '#a9b5ad' : 'primary.main' }} />
              <Typography component="dd" variant="body2" sx={{ ...right, m: 0, textAlign: 'right', fontWeight: b.kind === 'here' ? 600 : 400 }}>{show(b.value)}</Typography>
            </React.Fragment>
          ))}
        </Box>
        <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1.25 }}>{t('{0} areas compared ({1}), {2}', [num(s.compared), LEVEL_LABEL[level], s.period])}</Typography>
      </Box>
    </Box>
  );
};

/** Why nothing can be said about change yet, and what to do about it. */
const YearsReady: React.FC<{ d: SignalsData }> = ({ d }) => {
  const me = useMe();
  const have = d.periods.slice(-d.periods_needed);
  return (
    <Box sx={{ ...rule, pt: 2.5 }}>
      <Typography sx={{ fontWeight: 600 }}>{d.periods.length ? t('More years are needed to see change') : t('This area has no figures yet')}</Typography>
      <Typography variant="body2" sx={{ mt: 0.5, maxWidth: '70ch' }}>{t('Two years show what changed. Three years show whether it is a trend. Both appear here by themselves once the figures are in.')}</Typography>
      <Stack component="ul" direction={{ xs: 'column', sm: 'row' }} sx={{ listStyle: 'none', p: 0, my: 2, columnGap: 4, rowGap: 1 }}>
        {Array.from({ length: d.periods_needed }, (_, i) => (
          <Stack key={i} component="li" direction="row" spacing={1} alignItems="center">
            {have[i] ? <CheckCircleOutline color="primary" /> : <RadioButtonUnchecked sx={{ color: 'text.secondary' }} />}
            <Typography variant="body2" sx={{ fontWeight: have[i] ? 600 : 400 }}>{have[i] ? t('{0}: figures are in', [have[i]]) : i === 0 ? t('One year: missing') : t('One more year: missing')}</Typography>
          </Stack>
        ))}
      </Stack>
      {can(me, 'submit') && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems="flex-start">
          <Button variant="contained" component={RouterLink} to="/ndi/records?view=import">{t('Add a year from a spreadsheet')}</Button>
          <Button component={RouterLink} to="/ndi/profile">{t('Fill in one village')}</Button>
        </Stack>
      )}
    </Box>
  );
};

const useSignals = () => { const scope = useScope(); return useNdiQuery<SignalsData>(`/signals${qs({ ...scope.params, period: scope.period })}`); };

/** The first unusual things about an area, for the home page. */
export const WorthKnowing: React.FC = () => {
  const { data } = useSignals();
  const scope = useScope();
  const unusual = (data?.standouts ?? []).filter(s => s.above_count + s.below_count > 0).slice(0, 2);
  if (!data || !unusual.length) return null;
  return (
    <Section title={t('What stands out')} action={<Button component={RouterLink} to="/ndi/findings">{t('See all')}</Button>}>
      {unusual.map(s => <StandoutRow key={s.indicator.id} s={s} level={data.peer_level} onOpen={c => scope.setArea(data.peer_level, c)} />)}
    </Section>
  );
};

/** What is unusual, what is changing and what is dangerous in the chosen area; then what a person still has to decide. */
const Signals: React.FC = () => {
  const me = useMe();
  const scope = useScope();
  const name = useName();
  const { data: d, loading, error, reload } = useSignals();
  if (loading && !d) return <Loading />;
  if (!d) return <ErrorNote error={error} />;
  const record = <Button variant="outlined" component={RouterLink} to="/ndi/profile?tab=risks">{t('Record a risk')}</Button>;
  return (
    <>
      <Section title={t('What stands out')}>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 2, maxWidth: '75ch' }}>{d.area.level === 'gn' ? t('This GN division beside the others in its DS division. High or low is not good or bad: it shows where to look.') : t('Areas that are far from what is usual. High or low is not good or bad: it shows where to look.')}</Typography>
        {d.standouts.map(s => <StandoutRow key={s.indicator.id} s={s} level={d.peer_level} onOpen={c => scope.setArea(d.peer_level, c)} />)}
        {!d.standouts.length && <Typography variant="body2" sx={{ ...rule, pt: 2 }}>{t('Too few areas have figures here to compare. At least 5 are needed, each with half of its GN divisions reporting.')}</Typography>}
      </Section>

      <Section title={t('What is changing')}>
        {d.periods.length < 2 ? <YearsReady d={d} /> : !d.changes.length ? <Typography variant="body2" sx={{ ...rule, pt: 2 }}>{t('No figure moved by 5% or more between the two newest years that can be compared.')}</Typography> : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell align="right">{t('Before')}</TableCell><TableCell align="right">{t('Now')}</TableCell><TableCell align="right">{t('Change')}</TableCell><TableCell /></TableRow></TableHead>
            <TableBody>{d.changes.map(c => {
              const cell = (x: Change['from']) => <TableCell align="right" sx={right}>{fmt(x.value, c.indicator.unit, c.indicator.value_type)}<Typography variant="caption" color="text.secondary" component="div">{x.period}</Typography></TableCell>;
              return (
                <TableRow key={c.indicator.id} hover>
                  <TableCell><Link component={RouterLink} to={`/ndi/geography?indicator=${c.indicator.id}`} underline="hover" color="inherit">{name(c.indicator)}</Link></TableCell>
                  {cell(c.from)}{cell(c.to)}
                  <TableCell align="right" sx={{ ...right, whiteSpace: 'nowrap' }}>{c.to.value > c.from.value ? t('Up') : t('Down')}{c.change_pct !== null && ` ${pct(Math.abs(c.change_pct))}`}</TableCell>
                  <TableCell>{c.assessment && <StatusChip status={c.assessment} />}</TableCell>
                </TableRow>
              );
            })}</TableBody>
          </Table></TableContainer>
        )}
      </Section>

      <Section title={d.risks.period ? t('Risks, {0}', [d.risks.period]) : t('Risks')} action={can(me, 'submit') && record}>
        {!d.risks.hazards.length ? (
          <Box sx={{ ...rule, pt: 2.5 }}>
            <Typography sx={{ fontWeight: 600 }}>{t('Nobody has recorded a risk here yet')}</Typography>
            <Typography variant="body2" sx={{ mt: 0.5, maxWidth: '70ch' }}>{t('This does not mean that the area is safe. Floods, droughts and other hazards are recorded in the village profile. When two divisions of one DS division record the same serious hazard, it is listed below to be checked.')}</Typography>
          </Box>
        ) : (
          <TableContainer><Table size="small">
            <TableHead><TableRow><TableCell>{t('Hazard')}</TableCell><TableCell align="right">{t('Divisions')}</TableCell><TableCell align="right">{t('High or critical')}</TableCell><TableCell align="right">{t('Households exposed')}</TableCell><TableCell align="right">{t('No action yet')}</TableCell></TableRow></TableHead>
            <TableBody>{d.risks.hazards.map(r => (
              <TableRow key={r.hazard_type}><TableCell sx={{ fontWeight: 500 }}>{human(r.hazard_type)}</TableCell><TableCell align="right" sx={right}>{num(r.divisions)}</TableCell><TableCell align="right" sx={{ ...right, color: r.severe ? 'error.dark' : undefined }}>{num(r.severe)}</TableCell><TableCell align="right" sx={right}>{num(r.households)}</TableCell><TableCell align="right" sx={{ ...right, color: r.without_action ? 'warning.dark' : undefined }}>{num(r.without_action)}</TableCell></TableRow>
            ))}</TableBody>
          </Table></TableContainer>
        )}
      </Section>

      <Findings onScanned={reload} checkedAt={d.checked_at ? when(d.checked_at) : null} />
    </>
  );
};
export default Signals;
