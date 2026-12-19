import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Box, Button, Link, Stack, Tooltip, Typography } from '@mui/material';
import { useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { ErrorNote, Loading, MappingBadge, useName } from '../ui';
import { label, num, t, texts } from '../i18n';
import { ProposeComponentLink } from './ProposeMapping';
import { EASE, cascade } from '../motion';

interface Named { ceycode: string; name_en: string | null; name_si: string | null; name_ta: string | null; level?: string | null }
interface LinkRow extends Named { mapping_id: number | null; kb_record_id?: number; section: string; relation_type: string; relevance: string; rationale: string; status: string; path: Named[] }
interface Component { section: string; in_master: boolean; item_count: number; own: boolean; links: LinkRow[] }
interface GridResponse { factor: Named & { section: string; path: Named[] }; components: Component[]; linked_components: number }

// What each of the nine components holds (Component structure §2).
const HOLDS = texts({
  Location: 'Places, land and boundaries, for example a village or a water source', Person: 'People and who they are, for example a farmer or a worker', Organisation: 'Government, community, private and civil bodies, for example a school or a farmers’ association',
  Goods: 'Products and resources, for example rice or tea leaves', Services: 'Public and private services, for example health or education', Knowledge: 'Subject, local and technical knowledge',
  Process: 'Activities and steps, for example cultivation or distribution', Time: 'Periods and schedules, for example a growing season', Management: 'Governance, responsibilities, budgets and monitoring',
});
const holds = (section: string) => HOLDS[section as keyof typeof HOLDS] ?? '';
const title = (section: string) => label(section.toLowerCase());

// 1px hairlines between cells: the grid reads as one matrix, not nine cards.
const matrix = { display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', sm: 'repeat(2, minmax(0, 1fr))', lg: 'repeat(3, minmax(0, 1fr))' }, gap: '1px', bgcolor: 'divider', border: 1, borderColor: 'divider' } as const;

/** The item's place in its component: what it belongs to one per line, indented by depth (capped so deep trees keep their width), the item itself last. */
const Hierarchy: React.FC<{ path: Named[]; item: Named; current?: boolean }> = ({ path, item, current }) => {
  const name = useName();
  const rows = [...path, item];
  return (
    <Box component="ol" sx={{ listStyle: 'none', m: 0, p: 0 }}>
      {rows.map((r, i) => {
        const last = i === rows.length - 1;
        const text = name(r) || r.ceycode;
        return (
          <Box component="li" key={r.ceycode} sx={{ pl: `${Math.min(i, 4) * 10}px`, lineHeight: 1.35, minWidth: 0 }}>
            {last && current
              ? <Typography variant="body2" sx={{ fontWeight: 600 }} aria-current="true">{text}</Typography>
              : <Link component={RouterLink} to={`/ndi/explorer/${encodeURIComponent(r.ceycode)}`} underline="hover" title={text}
                  sx={last ? { color: 'text.primary', fontWeight: 600, fontSize: '0.875rem', overflowWrap: 'anywhere' }
                    : { color: 'text.secondary', fontSize: '0.78rem', display: 'block', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{text}</Link>}
          </Box>
        );
      })}
    </Box>
  );
};

/**
 * The component grid for one item (client request: show a unit, e.g. a chair, in every component it relates to).
 * Its own component shows where it sits in that hierarchy; every other component shows the linked items with theirs.
 */
export const ComponentGrid: React.FC<{ ceycode: string; onChanged?: () => void }> = ({ ceycode, onChanged }) => {
  const me = useMe();
  const name = useName();
  const { data, loading, error, reload } = useNdiQuery<GridResponse>(`/factors/${encodeURIComponent(ceycode)}/components`);
  const [linking, setLinking] = useState<string | null>(null);
  if (loading && !data) return <Loading />;
  if (!data) return <ErrorNote error={error} />;
  const proposer = can(me, 'propose');
  const waiting = data.components.reduce((n, c) => n + c.links.filter(l => l.status !== 'approved').length, 0);
  const others = data.components.filter(c => c.in_master && !c.own).map(c => c.section);
  const cell = (c: Component) => {
    if (c.own) return <Hierarchy path={data.factor.path} item={data.factor} current />;
    if (!c.in_master) return <Typography variant="body2" color="text.secondary">{t('The Administration master has no items here yet, so nothing can be linked.')}</Typography>;
    if (!c.links.length) return <Typography variant="body2" color="text.secondary">{t('No linked item.')}</Typography>;
    return c.links.map(l => (
      <Box key={l.mapping_id ?? `kb${l.kb_record_id}`} sx={{ pt: 1, borderTop: 1, borderColor: 'divider', '&:first-of-type': { pt: 0, borderTop: 0 } }}>
        <Hierarchy path={l.path} item={l} />
        <Box sx={{ mt: 0.75 }}><MappingBadge relation={l.relation_type} status={l.status} relevance={l.relevance} /></Box>
        <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 0.5 }}>{l.mapping_id === null ? `${t('Found by the web research')}: ${l.rationale ?? ''}` : l.rationale}</Typography>
      </Box>
    ));
  };
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1} sx={{ mb: 1.5 }}>
        <Typography variant="body2" color="text.secondary">{data.linked_components ? t('Linked in {0} of {1} other components. Links that wait for approval are marked and not counted.', [data.linked_components, others.length]) : waiting ? t('{0} possible links wait for a decision.', [num(waiting)]) : t('Not linked to another component yet.')}</Typography>
        {proposer && others.length > 0 && <Button variant="outlined" size="small" sx={{ whiteSpace: 'nowrap', flexShrink: 0 }} onClick={() => setLinking('')}>{t('Link an item')}</Button>}
      </Stack>
      <Box sx={matrix}>
        {data.components.map(c => (
          <Box key={c.section} sx={{ bgcolor: c.own ? 'primary.light' : c.in_master ? 'background.paper' : 'grey.50', p: 2, minHeight: 168, display: 'flex', flexDirection: 'column', gap: 1.25 }}>
            <Stack direction="row" alignItems="baseline" justifyContent="space-between" spacing={1}>
              <Tooltip title={holds(c.section)} placement="top-start"><Typography component="h3" sx={{ fontWeight: 600, fontSize: '0.95rem', color: c.in_master ? 'text.primary' : 'text.secondary' }}>{title(c.section)}</Typography></Tooltip>
              {c.own ? <Typography variant="caption" color="primary.dark">{t('This item')}</Typography>
                : c.in_master && proposer && <Button size="small" sx={{ minWidth: 0, px: 1 }} onClick={() => setLinking(c.section)} aria-label={t('Link an item in {0}', [title(c.section)])}>{t('Link')}</Button>}
            </Stack>
            {cell(c)}
          </Box>
        ))}
      </Box>
      {linking !== null && <ProposeComponentLink ceycode={ceycode} title={name(data.factor) || ceycode} components={others} component={linking} onClose={saved => { setLinking(null); if (saved) { reload(); onChanged?.(); } }} />}
    </Box>
  );
};

/** Landing view of the Explorer: the nine components as one grid, with what the master holds in each. */
export const ComponentOverview: React.FC<{ sections: { section: string; count: number }[]; onPick: (section: string) => void }> = ({ sections, onPick }) => {
  const counts = Object.fromEntries(sections.map(s => [s.section, Number(s.count)]));
  return (
    <Box>
      <Typography variant="h6" component="h2" sx={{ fontWeight: 600, mb: 0.5 }}>{t('The nine components')}</Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('Open an item to see it in every component it belongs with: a chair in Goods, its carpenters in Person, furniture repair in Services.')}</Typography>
      <Box sx={{ ...matrix, ...cascade }}>
        {Object.keys(HOLDS).map(section => {
          const n = counts[section];
          return (
            <Box key={section} component={n ? 'button' : 'div'} onClick={n ? () => onPick(section) : undefined}
              sx={{ all: 'unset', boxSizing: 'border-box', display: 'flex', flexDirection: 'column', textAlign: 'left', width: '100%', p: 2, minHeight: 120, bgcolor: n ? 'background.paper' : 'grey.50', cursor: n ? 'pointer' : 'default', position: 'relative', overflow: 'hidden',
                transition: `background-color 160ms ${EASE}`, '&::after': n ? { content: '""', position: 'absolute', left: 0, right: 0, bottom: 0, height: 2, bgcolor: 'primary.main', transform: 'scaleX(0)', transformOrigin: 'left', transition: `transform 240ms ${EASE}` } : undefined,
                '&:hover': n ? { bgcolor: 'primary.light' } : undefined, '&:hover::after, &:focus-visible::after': { transform: 'scaleX(1)' }, '@media (prefers-reduced-motion: reduce)': { transition: 'none', '&::after': { transition: 'none' } }, '&:focus-visible': { outline: 2, outlineColor: 'primary.main', outlineOffset: -2 } }}>
              <Stack direction="row" justifyContent="space-between" alignItems="baseline" sx={{ flexWrap: 'wrap', columnGap: 1 }}>
                <Typography sx={{ fontWeight: 600, color: n ? 'text.primary' : 'text.secondary' }}>{title(section)}</Typography>
                {n ? <Typography variant="body2" color="text.secondary" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(n)}</Typography> : <Typography variant="caption" color="text.secondary">{t('not in the master yet')}</Typography>}
              </Stack>
              <Typography variant="body2" color="text.secondary" sx={{ mt: 0.75 }}>{holds(section)}</Typography>
            </Box>
          );
        })}
      </Box>
    </Box>
  );
};
