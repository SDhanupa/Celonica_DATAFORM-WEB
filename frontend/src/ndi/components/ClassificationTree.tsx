import React, { useEffect, useState } from 'react';
import { Box, Button, ButtonBase, Collapse, Typography } from '@mui/material';
import { ChevronRight, ExpandMore } from '@mui/icons-material';
import { qs, useNdiQuery } from '../api';
import { useName } from '../ui';
import { label, levelText, num, t } from '../i18n';
import TreeLine, { INDENT } from './TreeLine';
import { cascade } from '../motion';

export interface TreeRow { ceycode: string; parent_ceycode: string | null; cey_level: number | null; level: string | null; section: string; name_en: string | null; name_si: string | null; name_ta: string | null; code: string | null; child_count: number; mapping_count?: number }
interface Page { count: number; offset: number; data: TreeRow[]; sections: { section: string; count: number; unlinked: number }[] }

/** One page of rows (200) plus a "show more" that mounts the next page, so long levels never load all at once. */
const Rows: React.FC<{ params: Record<string, string | number | null>; depth: number; path: string[]; want?: string; onOpen: (c: string) => void; offset?: number }> = ({ params, depth, path, want, onOpen, offset = 0 }) => {
  const { data, loading, error } = useNdiQuery<Page>(`/factors${qs({ ...params, offset: offset || null })}`);
  const [asked, setMore] = useState(false);
  if (error) return <Typography variant="caption" color="error" sx={{ pl: depth * INDENT + 3, display: 'block' }}>{error}</Typography>;
  if (!data) return loading ? <Typography variant="caption" color="text.secondary" sx={{ pl: depth * INDENT + 3, display: 'block', py: 0.5 }}>{t('Loading…')}</Typography> : null;
  const next = offset + data.data.length;
  // The branch to the chosen item opens by itself, also when its next step is on a later page.
  const more = asked || (!!want && !data.data.some(r => r.ceycode === want));
  return (
    <Box sx={cascade}>
      {data.data.map(r => <div key={r.ceycode}><Node row={r} depth={depth} path={path} onOpen={onOpen} /></div>)}
      {next < data.count && (more
        ? <Rows params={params} depth={depth} path={path} want={want} onOpen={onOpen} offset={next} />
        : <Button size="small" sx={{ ml: depth * INDENT / 8 + 3 }} onClick={() => setMore(true)}>{t('Show {0} more of {1}', [num(Math.min(200, data.count - next)), num(data.count - next)])}</Button>)}
    </Box>
  );
};

const Node: React.FC<{ row: TreeRow; depth: number; path: string[]; onOpen: (c: string) => void }> = ({ row, depth, path, onOpen }) => {
  const name = useName();
  const at = path.indexOf(row.ceycode);
  const on = at >= 0 && at === path.length - 1;
  const [open, setOpen] = useState(at >= 0 && !on);
  useEffect(() => { if (at >= 0 && !on) setOpen(true); }, [at, on]);
  return (
    <>
      <TreeLine depth={depth} name={name(row) || row.ceycode} on={on} inPath={at >= 0} open={open} onToggle={row.child_count > 0 ? () => setOpen(!open) : undefined} onSelect={() => onOpen(row.ceycode)}
        note={[row.ceycode, levelText(row.level), row.child_count ? t('{0} below', [num(row.child_count)]) : '', row.mapping_count ? t('{0} links', [num(row.mapping_count)]) : ''].filter(Boolean).join(' · ')} />
      {open && <Rows params={{ parent: row.ceycode }} depth={depth + 1} path={path} want={at >= 0 ? path[at + 1] : undefined} onOpen={onOpen} />}
    </>
  );
};

/** A component (Location, Person, …): its true level-1 roots, then the rows the master gives no parent, kept apart. */
const Component: React.FC<{ section: string; count: number; unlinked: number; path: string[]; chosen: boolean; apart: boolean; onOpen: (c: string) => void; startOpen: boolean }> = ({ section, count, unlinked, path, chosen, apart, onOpen, startOpen }) => {
  const [open, setOpen] = useState(startOpen || chosen);
  useEffect(() => { if (chosen) setOpen(true); }, [chosen]);
  const [showUnlinked, setShowUnlinked] = useState(false);
  // Only where the list is one page long: the others hold thousands of rows.
  const reachable = chosen && apart && unlinked <= 200;
  useEffect(() => { if (reachable) setShowUnlinked(true); }, [reachable]);
  return (
    <Box sx={{ borderTop: 1, borderColor: 'divider' }}>
      <ButtonBase onClick={() => setOpen(!open)} aria-expanded={open} sx={{ width: '100%', justifyContent: 'space-between', px: 1, py: 1 }}>
        <Box sx={{ display: 'flex', alignItems: 'center', gap: 0.5 }}>
          {open ? <ExpandMore fontSize="small" /> : <ChevronRight fontSize="small" />}
          <Typography variant="body2" sx={{ fontWeight: 600 }}>{label(section.toLowerCase())}</Typography>
        </Box>
        <Typography variant="caption" color="text.secondary" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(count)}</Typography>
      </ButtonBase>
      <Collapse in={open} unmountOnExit>
        <Rows params={{ section }} depth={1} path={path} want={chosen && !apart ? path[0] : undefined} onOpen={onOpen} />
        {unlinked > 0 && (
          <>
            <ButtonBase onClick={() => setShowUnlinked(!showUnlinked)} aria-expanded={showUnlinked} sx={{ width: '100%', justifyContent: 'flex-start', pl: `${INDENT}px`, py: 0.75 }}>
              {showUnlinked ? <ExpandMore fontSize="small" /> : <ChevronRight fontSize="small" />}
              <Typography variant="body2" color="text.secondary" sx={{ ml: 0.5 }}>{t('No parent in the master ({0})', [num(unlinked)])}</Typography>
            </ButtonBase>
            {showUnlinked && <Rows params={{ section, unlinked: 1 }} depth={2} path={path} onOpen={onOpen} />}
          </>
        )}
      </Collapse>
    </Box>
  );
};

/** Classification tree (UI/UX §5, §12): the existing levels and parent links exactly as stored, never re-parented. `path` leads to the chosen item, itself last; `apart` says that it starts at a row the master gives no parent. */
const ClassificationTree: React.FC<{ sections: Page['sections']; only?: string; path: string[]; section?: string; apart?: boolean; onOpen: (c: string) => void }> = ({ sections, only, path, section, apart = false, onOpen }) => (
  <Box role="group" aria-label={t('Administration classification')}>
    {sections.filter(s => !only || s.section === only).map(s => (
      <Component key={s.section} section={s.section} count={s.count} unlinked={s.unlinked} path={path} chosen={s.section === section} apart={apart} onOpen={onOpen} startOpen={!!only} />
    ))}
  </Box>
);
export default ClassificationTree;
