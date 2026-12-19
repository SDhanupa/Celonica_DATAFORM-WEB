import React, { useEffect, useMemo, useState } from 'react';
import { MapContainer, TileLayer, GeoJSON, CircleMarker, Tooltip as LTooltip, useMap } from 'react-leaflet';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Autocomplete, Box, FormControlLabel, Checkbox, Grid, Stack, TextField, Typography } from '@mui/material';
import { AreaResult, GeoLevel, Paged, SECTIONS, qs, useNdiApi, useNdiQuery } from '../api';
import { fmt, human, num, pct } from '../ui';
import { config, frameworkName, nameOf, t } from '../i18n';
import { Pick } from './Pick';
import { HAZARDS } from './RiskRegister';

type Child = AreaResult & { level: GeoLevel; code: string; name_en: string; name_si?: string | null; name_ta?: string | null };
const PROP: Record<GeoLevel, string> = { national: 'gn', province: 'province', district: 'district', ds: 'ds', gn: 'gn' };
// Sequential emerald ramp (light → dark) from the admin theme's primary; 5 quantile classes.
const RAMP = ['#d3ecdf', '#a3d6bf', '#6fc0a0', '#2f9a72', '#087f5b'];
const NO_DATA = '#eceff1';
const NOT_APPLICABLE = '#ffffff';
const RESTRICTED = '#90a4ae';
const POINT_COLOR = { assets: '#1565c0', risks: '#c62828', projects: '#6a1b9a' };
type Layer = keyof typeof POINT_COLOR;

const FitBounds: React.FC<{ data: any }> = ({ data }) => {
  const map = useMap();
  useEffect(() => {
    if (!data?.features?.length) return;
    const b = L.geoJSON(data).getBounds();
    if (b.isValid()) map.fitBounds(b, { padding: [12, 12], animate: false });
  }, [data, map]);
  return null;
};

/**
 * Choropleth for one indicator (UI/UX §7): GN polygons coloured by the child area they belong to. Measured, unverified,
 * missing, not applicable and restricted each look different and are named in the legend; the table view beside the map
 * stays the accessible alternative. With `layers`, registered resources, risks and projects can be laid over it and filtered.
 */
const ChoroplethMap: React.FC<{
  level: GeoLevel; code: string; childLevel: GeoLevel | null; children: Child[]; unit?: string | null; valueType?: string;
  onSelect: (level: GeoLevel, code: string) => void;
  /** The value is not survey data (e.g. coverage), so verification styling does not apply. */
  plain?: boolean;
  layers?: boolean; frameworks?: any; period?: string | null;
}> = ({ level, code, childLevel, children, unit, valueType, onSelect, plain, layers, frameworks, period }) => {
  const api = useNdiApi();
  const [shapes, setShapes] = useState<any>(null);
  const [error, setError] = useState('');
  const [on, setOn] = useState<Record<Layer, boolean>>({ assets: false, risks: false, projects: false });
  const [filter, setFilter] = useState({ capital_id: '', pillar_id: '', goal: '', ceycode: '', verified: false, section: '', hazard_type: '', project_id: '' });
  const [find, setFind] = useState('');
  const area = { level, code: level === 'national' ? null : code };
  useEffect(() => {
    let live = true;
    setError('');
    api<any>(`/map/shapes${qs({ level, code: level === 'national' ? null : code })}`).then(d => live && setShapes(d)).catch(e => live && setError(e.message));
    return () => { live = false; };
  }, [api, level, code]);

  const prop = PROP[childLevel ?? 'gn'];
  const byCode = useMemo(() => Object.fromEntries(children.map(c => [c.code, c])), [children]);
  const breaks = useMemo(() => {
    const values = children.filter(c => c.state === 'value' && typeof c.value === 'number').map(c => c.value as number).sort((a, b) => a - b);
    if (!values.length) return [];
    return [0.2, 0.4, 0.6, 0.8].map(q => values[Math.min(values.length - 1, Math.floor(q * values.length))]);
  }, [children]);
  const classOf = (v: number) => breaks.filter(b => v > b).length;

  const style = (feature: any): L.PathOptions => {
    const c = byCode[feature.properties[prop]];
    const mine = !childLevel && feature.properties.gn === code;
    const edge = mine ? { color: '#202923', weight: 2.5, dashArray: undefined } : {};
    if (c?.state === 'not_applicable') return { fillColor: NOT_APPLICABLE, fillOpacity: 0.9, color: '#90a4ae', weight: 0.8, ...edge };
    if (c?.state === 'restricted') return { fillColor: RESTRICTED, fillOpacity: 0.6, color: '#78909c', weight: 0.4, dashArray: '2 3', ...edge };
    if (!c || c.state !== 'value' || c.value === null || c.value === undefined) return { fillColor: NO_DATA, fillOpacity: 0.85, color: '#b0bec5', weight: 0.4, ...edge };
    const unverified = !plain && !c.verified_share;
    // Each polygon is a GN division. Above that level their thousands of outlines would hide the colours, so they take the colour of the area.
    const fill = RAMP[classOf(c.value)];
    if (childLevel && childLevel !== 'gn') return { fillColor: fill, fillOpacity: unverified ? 0.75 : 0.95, color: fill, weight: 0.6, opacity: unverified ? 0.75 : 0.95 };
    return { fillColor: fill, fillOpacity: unverified ? 0.55 : 0.9, color: unverified ? '#5d4037' : '#ffffff', weight: unverified ? 0.8 : 0.4, dashArray: unverified ? '3 2' : undefined, ...edge };
  };
  const describe = (c: Child | undefined) => {
    if (!c) return human('no_data');
    if (c.state === 'restricted') return human('restricted');
    if (c.state !== 'value') return human(c.state === 'not_applicable' ? 'not_applicable' : c.reason ?? 'no_data');
    return `${fmt(c.value ?? null, unit, valueType)}${plain ? '' : ` · ${c.verified_share ? t('{0} verified', [pct(c.verified_share)]) : human('unverified')}`}`;
  };
  const onEach = (feature: any, layer: L.Layer) => {
    const c = byCode[feature.properties[prop]];
    // Built as elements, not as an HTML string, so a name can never be read as markup.
    const box = document.createElement('div');
    const title = box.appendChild(document.createElement('b'));
    title.textContent = nameOf(c ?? feature.properties);
    box.appendChild(document.createElement('br'));
    box.append(childLevel || c ? describe(c) : '');
    layer.bindTooltip(box, { sticky: true });
    layer.on('click', () => (childLevel ? c && onSelect(childLevel, c.code) : feature.properties.gn !== code && onSelect('gn', feature.properties.gn)));
  };

  const query = (layer: Layer) => (on[layer] ? `/map/points${qs({ layer, ...area, period: layer === 'risks' ? period : null, ...filter, verified: filter.verified && layer !== 'projects' ? 1 : null })}` : null);
  const points: Record<Layer, ReturnType<typeof useNdiQuery<any>>> = { assets: useNdiQuery<any>(query('assets')), risks: useNdiQuery<any>(query('risks')), projects: useNdiQuery<any>(query('projects')) };
  // Found by typing, because an area can have thousands of projects.
  const projects = useNdiQuery<Paged<{ id: number; title: string; code: string }>>(on.projects ? `/projects${qs({ ...area, q: find.trim() })}` : null);
  const title: Record<Layer, string> = { assets: t('Resources'), risks: t('Risks'), projects: t('Projects') };

  const legend = [
    ...RAMP.map((c, i) => ({ swatch: { bgcolor: c }, label: breaks.length ? (i === 0 ? `≤ ${fmt(breaks[0], unit, valueType)}` : i === 4 ? `> ${fmt(breaks[3], unit, valueType)}` : `${fmt(breaks[i - 1], unit, valueType)} – ${fmt(breaks[i], unit, valueType)}`) : '' })).filter((l, i) => l.label && !(i > 0 && i < 4 && breaks[i - 1] === breaks[i])),
    ...(plain ? [] : [{ swatch: { bgcolor: RAMP[2], opacity: 0.55, border: '1px dashed #5d4037' }, label: human('unverified') }].filter(() => !childLevel || childLevel === 'gn')),
    { swatch: { bgcolor: NO_DATA, border: '1px solid #b0bec5' }, label: t('No data (not zero)') },
    ...(plain ? [] : [{ swatch: { bgcolor: NOT_APPLICABLE, border: '1px solid #90a4ae' }, label: human('not_applicable') }, { swatch: { bgcolor: RESTRICTED, border: '1px dashed #78909c' }, label: human('restricted') }]),
  ];

  return (
    <Box>
      {layers && (
        <Box sx={{ mb: 1.5 }}>
          <Stack direction="row" sx={{ flexWrap: 'wrap', columnGap: 1 }}>
            {(Object.keys(on) as Layer[]).map(k => (
              <FormControlLabel key={k} control={<Checkbox size="small" checked={on[k]} onChange={e => setOn({ ...on, [k]: e.target.checked })} sx={{ color: POINT_COLOR[k], '&.Mui-checked': { color: POINT_COLOR[k] } }} />}
                label={<Typography variant="body2">{title[k]}{points[k].data ? ` (${num(points[k].data.points.length)})` : ''}</Typography>} />
            ))}
          </Stack>
          {Object.values(on).some(Boolean) && (
            <Grid container spacing={1} alignItems="center">
              <Grid item xs={6} md={2.5}><Pick label={t('Capital')} value={filter.capital_id} empty={t('All')} options={Object.fromEntries((frameworks?.capitals ?? []).map((c: any) => [String(c.id), frameworkName(c, 'capital')]))} onChange={v => setFilter({ ...filter, capital_id: v })} /></Grid>
              <Grid item xs={6} md={2.5}><Pick label={t('Pillar')} value={filter.pillar_id} empty={t('All')} options={Object.fromEntries((frameworks?.pillars ?? []).map((c: any) => [String(c.id), frameworkName(c, 'pillar')]))} onChange={v => setFilter({ ...filter, pillar_id: v })} /></Grid>
              <Grid item xs={6} md={2.5}><Pick label={t('SDG')} value={filter.goal} empty={t('All')} options={Object.fromEntries((frameworks?.sdg_goals ?? []).map((g: any) => [String(g.id), `${g.id}. ${nameOf(g)}`]))} onChange={v => setFilter({ ...filter, goal: v })} /></Grid>
              <Grid item xs={6} md={2}><TextField fullWidth size="small" label="CEYCODE" value={filter.ceycode} onChange={e => setFilter({ ...filter, ceycode: e.target.value.toUpperCase().slice(0, 6) })} /></Grid>
              <Grid item xs={12} md={2.5}><FormControlLabel control={<Checkbox size="small" checked={filter.verified} onChange={e => setFilter({ ...filter, verified: e.target.checked })} />} label={<Typography variant="body2">{t('Verified only')}</Typography>} /></Grid>
              {on.assets && <Grid item xs={6} md={3}><Pick label={t('Kind of resource')} value={filter.section} empty={t('All')} options={Object.fromEntries(Object.entries(SECTIONS).filter(([k]) => !['identification', 'risk'].includes(k)))} onChange={v => setFilter({ ...filter, section: v })} /></Grid>}
              {on.risks && <Grid item xs={6} md={3}><Pick label={t('Hazard')} value={filter.hazard_type} empty={t('All')} options={HAZARDS} onChange={v => setFilter({ ...filter, hazard_type: v })} /></Grid>}
              {on.projects && <Grid item xs={12} md={6}><Autocomplete size="small" options={projects.data?.data ?? []} loading={projects.loading} filterOptions={x => x} getOptionLabel={p => `${p.code}: ${p.title}`} isOptionEqualToValue={(a, b) => a.id === b.id}
                onInputChange={(_, v, why) => why !== 'reset' && setFind(v)} onChange={(_, v) => setFilter({ ...filter, project_id: v ? String(v.id) : '' })} renderInput={p => <TextField {...p} label={t('One project')} placeholder={t('All')} />} /></Grid>}
            </Grid>
          )}
        </Box>
      )}
      <Box sx={{ height: { xs: 360, md: 520 }, overflow: 'hidden', border: 1, borderColor: 'divider', position: 'relative', zIndex: 0 }}>
        {error && <Typography color="error" sx={{ p: 2 }}>{error}</Typography>}
        <MapContainer center={[7.87, 80.77]} zoom={7} zoomSnap={0.25} preferCanvas style={{ height: '100%', width: '100%' }} scrollWheelZoom={false}>
          <TileLayer attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors' url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png" opacity={0.5} />
          {shapes && <GeoJSON key={`${level}-${code}-${children.length}-${breaks.join(',')}-${children.map(c => `${c.state[0]}${c.verified_share ? 1 : 0}`).join('')}`} data={shapes} style={style} onEachFeature={onEach} />}
          <FitBounds data={shapes} />
          {(['assets', 'risks'] as Layer[]).map(k => on[k] && points[k].data?.points.filter((p: any) => p.area).map((p: any) => (
            <GeoJSON key={`${k}${p.id}${p.status}`} data={p.area} style={{ color: POINT_COLOR[k], weight: 1.5, fillColor: POINT_COLOR[k], fillOpacity: 0.3 }}>
              <LTooltip sticky>{[k === 'risks' ? human(p.name) : p.name, t('{0} hectares', [num(p.area_ha)]), human(p.status)].join(' · ')}</LTooltip>
            </GeoJSON>
          )))}
          {(Object.keys(points) as Layer[]).map(k => on[k] && points[k].data?.points.filter((p: any) => !p.area).map((p: any) => (
            <CircleMarker key={`${k}${p.id}${p.gn_code}`} center={[Number(p.lat), Number(p.lng)]} radius={5} pathOptions={{ color: '#fff', weight: 1, fillColor: POINT_COLOR[k], fillOpacity: 0.9 }}>
              <LTooltip>{[k === 'risks' ? human(p.name) : p.name, human(p.status), k === 'projects' ? t('shown at the centre of the division') : p.approximate ? t('approximate location') : ''].filter(Boolean).join(' · ')}</LTooltip>
            </CircleMarker>
          )))}
        </MapContainer>
        {!shapes && !error && <Typography variant="body2" color="text.secondary" sx={{ position: 'absolute', top: 12, left: 56, zIndex: 500, bgcolor: 'background.paper', px: 1 }}>{t('Loading boundaries…')}</Typography>}
      </Box>
      <Stack direction="row" sx={{ flexWrap: 'wrap', columnGap: 2, rowGap: 0.5, mt: 1.25 }} role="list" aria-label={t('Map legend')}>
        {legend.map(l => <Stack key={l.label} role="listitem" direction="row" spacing={0.75} alignItems="center"><Box sx={{ width: 14, height: 14, flexShrink: 0, ...l.swatch }} /><Typography variant="caption">{l.label}</Typography></Stack>)}
      </Stack>
      {config().boundary_version && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 0.5 }}>{t('Boundaries: {0}', [config().boundary_version])}</Typography>}
    </Box>
  );
};
export default ChoroplethMap;
