import React, { useEffect, useState } from 'react';
import { Box, Typography } from '@mui/material';
import { GeoLevel, GeoUnit, LEVEL_LABEL, qs, useNdiQuery } from '../api';
import { useName } from '../ui';
import { num, t } from '../i18n';
import { useScope } from '../Scope';
import TreeLine, { INDENT } from './TreeLine';

const Children: React.FC<{ unit: GeoUnit; depth: number; path: string[]; onPick: (level: GeoLevel, code: string) => void }> = ({ unit, depth, path, onPick }) => {
  const { data, error } = useNdiQuery<{ children: GeoUnit[] }>(`/geo${qs({ level: unit.level, code: unit.level === 'national' ? null : unit.code })}`);
  if (!data) return <Typography variant="caption" color={error ? 'error' : 'text.secondary'} sx={{ pl: `${depth * INDENT + 28}px`, display: 'block', py: 0.5 }}>{error || t('Loading…')}</Typography>;
  return <>{data.children.map(c => <Place key={c.code} unit={c} depth={depth} path={path} onPick={onPick} />)}</>;
};

const Place: React.FC<{ unit: GeoUnit; depth: number; path: string[]; onPick: (level: GeoLevel, code: string) => void }> = ({ unit, depth, path, onPick }) => {
  const name = useName();
  const at = path.indexOf(unit.code);
  const on = at >= 0 && at === path.length - 1;
  const [open, setOpen] = useState(unit.level === 'national' || (at >= 0 && !on));
  useEffect(() => { if (at >= 0 && !on) setOpen(true); }, [at, on]);
  return (
    <>
      <TreeLine depth={depth} name={name(unit)} on={on} inPath={at >= 0} open={open} onToggle={unit.level === 'gn' ? undefined : () => setOpen(!open)} onSelect={() => onPick(unit.level, unit.code)}
        note={[LEVEL_LABEL[unit.level], unit.level !== 'gn' && unit.gn_count ? t('{0} GN', [num(unit.gn_count)]) : unit.code].join(' · ')} />
      {open && <Children unit={unit} depth={depth + 1} path={path} onPick={onPick} />}
    </>
  );
};

/** Country → province → district → DS → GN division. Choosing one sets the place for every screen; the branch to it opens by itself. */
const GeographyTree: React.FC<{ onPick: (level: GeoLevel, code: string) => void }> = ({ onPick }) => {
  const scope = useScope();
  const country: GeoUnit = { level: 'national', code: 'LK', parent_code: null, name_en: 'Sri Lanka', name_si: 'ශ්‍රී ලංකාව', name_ta: 'இலங்கை', gn_count: 0 };
  const path = scope.level === 'national' ? ['LK'] : ['LK', ...[...scope.breadcrumb, ...(scope.unit ? [scope.unit] : [])].map(u => u.code).filter(c => c !== 'LK')];
  return <Box role="group" aria-label={t('Places')}><Place unit={country} depth={0} path={path} onPick={onPick} /></Box>;
};
export default GeographyTree;
