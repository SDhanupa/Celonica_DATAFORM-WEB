import React, { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Autocomplete, Box, Button, Divider, Popover, Stack, TextField, Typography } from '@mui/material';
import { ArrowDropDown, PlaceOutlined } from '@mui/icons-material';
import { GeoLevel, GeoUnit, LEVEL_LABEL, Me, qs, useNdiQuery } from './api';
import { GeoPicker } from './ui';
import { config, nameOf, num, t } from './i18n';

/**
 * The area and period the reader is working in, kept while moving between screens (UI/UX §12: "preserve selected geography
 * across tabs"). A link that names an area sets it; officers start in the area their organisation is responsible for.
 */
interface Scope {
  level: GeoLevel; code: string; unit: GeoUnit | null; breadcrumb: GeoUnit[]; period: string;
  /** For API calls: empty for the whole country. */
  params: { level: GeoLevel | null; code: string | null };
  setArea: (level: GeoLevel, code: string) => void; setPeriod: (period: string) => void;
}
const ScopeContext = createContext<Scope | null>(null);
export const useScope = () => useContext(ScopeContext)!;
const KEY = 'ndi_scope';
const LEVELS: GeoLevel[] = ['province', 'district', 'ds', 'gn'];

export const ScopeProvider: React.FC<{ me: Me; children: React.ReactNode }> = ({ me, children }) => {
  const navigate = useNavigate();
  const location = useLocation();
  const [area, setAreaState] = useState<{ level: GeoLevel; code: string }>(() => {
    try { const saved = JSON.parse(sessionStorage.getItem(KEY) ?? ''); if (saved?.level && saved?.code) return saved; } catch { /* nothing saved yet */ }
    const own = me.grants.find(g => g.geo_level !== 'national');
    return own && !me.steward ? { level: own.geo_level as GeoLevel, code: own.geo_code } : { level: 'national', code: 'LK' };
  });
  const [period, setPeriod] = useState('');
  // A shared link carries its area; the newest link wins over the remembered one.
  useEffect(() => {
    const p = new URLSearchParams(location.search);
    const level = p.get('level') as GeoLevel | null;
    if (level && (level === 'national' || p.get('code'))) setAreaState(a => (a.level === level && a.code === (p.get('code') ?? 'LK') ? a : { level, code: p.get('code') ?? 'LK' }));
    if (p.get('period')) setPeriod(p.get('period')!);
  }, [location.search]);
  const setArea = useCallback((level: GeoLevel, code: string) => {
    setAreaState({ level, code: level === 'national' ? 'LK' : code });
    const p = new URLSearchParams(location.search);
    p.set('level', level); p.set('code', level === 'national' ? 'LK' : code);
    navigate({ pathname: location.pathname, search: p.toString() });
  }, [location.pathname, location.search, navigate]);
  const geo = useNdiQuery<{ unit: GeoUnit; breadcrumb: GeoUnit[] }>(`/geo${qs({ level: area.level, code: area.level === 'national' ? null : area.code })}`);
  // Only an area that exists is remembered, so a mistyped link cannot follow the reader around.
  useEffect(() => { if (geo.data) sessionStorage.setItem(KEY, JSON.stringify({ level: geo.data.unit.level, code: geo.data.unit.code })); }, [geo.data]);
  const national = area.level === 'national';
  const value = useMemo<Scope>(() => ({
    ...area, period: period || config().period || '', unit: geo.data?.unit ?? null, breadcrumb: geo.data?.breadcrumb ?? [],
    params: { level: national ? null : area.level, code: national ? null : area.code }, setArea, setPeriod,
  }), [area, period, geo.data, national, setArea]);
  return <ScopeContext.Provider value={value}>{children}</ScopeContext.Provider>;
};

/** One level of the cascade: the children of the area chosen above it. */
const Level: React.FC<{ level: GeoLevel; parent: GeoUnit | null; value: GeoUnit | null; onPick: (u: GeoUnit | null) => void }> = ({ level, parent, value, onPick }) => {
  const list = useNdiQuery<{ children: GeoUnit[] }>(parent ? `/geo${qs({ level: parent.level, code: parent.level === 'national' ? null : parent.code })}` : null);
  return (
    <Autocomplete size="small" disabled={!parent} options={list.data?.children ?? []} loading={list.loading} value={value} getOptionLabel={nameOf} isOptionEqualToValue={(a, b) => a.code === b.code}
      onChange={(_, v) => onPick(v)} renderInput={p => <TextField {...p} label={LEVEL_LABEL[level]} />}
      renderOption={(props, o) => <Box component="li" {...props} key={o.code} sx={{ justifyContent: 'space-between !important' }}><Typography variant="body2">{nameOf(o)}</Typography>{o.level !== 'gn' && <Typography variant="caption" color="text.secondary">{t('{0} GN', [num(o.gn_count)])}</Typography>}</Box>} />
  );
};

/** Province → district → DS → GN, or straight to a place by name or code. */
export const AreaSelector: React.FC = () => {
  const scope = useScope();
  const [anchor, setAnchor] = useState<HTMLElement | null>(null);
  const [chain, setChain] = useState<(GeoUnit | null)[]>([null, null, null, null]);
  const country = useMemo<GeoUnit>(() => ({ level: 'national', code: 'LK', parent_code: null, name_en: 'Sri Lanka', name_si: 'ශ්‍රී ලංකාව', name_ta: 'இலங்கை', gn_count: 0 }), []);
  useEffect(() => {
    const known = [...scope.breadcrumb, ...(scope.unit ? [scope.unit] : [])];
    setChain(LEVELS.map(l => known.find(u => u.level === l) ?? null));
  }, [scope.unit, scope.breadcrumb, anchor]);
  const deepest = [...chain].reverse().find(Boolean) ?? country;
  const go = (level: GeoLevel, code: string) => { scope.setArea(level, code); setAnchor(null); };
  return (
    <>
      <Button variant="outlined" color="inherit" startIcon={<PlaceOutlined />} endIcon={<ArrowDropDown />} onClick={e => setAnchor(e.currentTarget)} aria-haspopup="dialog" sx={{ borderColor: 'divider', maxWidth: 280, height: 40, '& .MuiButton-startIcon': { mr: 0.75 } }}>
        <Box component="span" sx={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{scope.level === 'national' ? nameOf(country) : nameOf(scope.unit) || scope.code}</Box>
      </Button>
      <Popover open={!!anchor} anchorEl={anchor} onClose={() => setAnchor(null)} anchorOrigin={{ vertical: 'bottom', horizontal: 'left' }} slotProps={{ paper: { sx: { width: 360, maxWidth: '94vw', p: 2 }, role: 'dialog', 'aria-label': t('Choose an area') } }}>
        <GeoPicker value={null} label={t('Find a place')} onChange={v => v && go(v.level, v.code)} />
        <Divider sx={{ my: 2 }} />
        <Stack spacing={1.25}>
          {LEVELS.map((l, i) => <Level key={l} level={l} parent={i === 0 ? country : chain[i - 1]} value={chain[i]} onPick={u => setChain(chain.map((c, j) => (j < i ? c : j === i ? u : null)))} />)}
        </Stack>
        <Stack direction="row" justifyContent="space-between" sx={{ mt: 2 }}>
          <Button onClick={() => go('national', 'LK')}>{t('Whole country')}</Button>
          <Button variant="contained" disabled={deepest.code === scope.code} onClick={() => go(deepest.level, deepest.code)}>{t('Show {0}', [nameOf(deepest)])}</Button>
        </Stack>
      </Popover>
    </>
  );
};

export const PeriodSelect: React.FC = () => {
  const { period, setPeriod } = useScope();
  const periods = Array.from(new Set([...(config().periods ?? []), period].filter(Boolean))).sort().reverse();
  if (!periods.length) return null;
  return (
    <TextField select size="small" label={t('Period')} value={period} onChange={e => setPeriod(e.target.value)} SelectProps={{ native: true }} sx={{ width: 108 }}>
      {periods.map(p => <option key={p} value={p}>{p}</option>)}
    </TextField>
  );
};
