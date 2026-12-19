import React, { useEffect, useMemo, useRef, useState } from 'react';
import { GeoJSON, MapContainer, CircleMarker, Polyline, TileLayer, useMap, useMapEvents } from 'react-leaflet';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Box, Button, Stack, Typography } from '@mui/material';
import { useNdiQuery } from '../api';
import { num } from '../ui';
import { t } from '../i18n';

type Point = [number, number];
/** GeoJSON order: longitude first. A part is an outline with, possibly, holes. */
export interface Outline { type: 'Polygon' | 'MultiPolygon'; coordinates: any }
const RADIUS = 6378137;
const MAX_FILE = 2_000_000;
const partsOf = (v: Outline | null): Point[][][] => (!v ? [] : v.type === 'Polygon' ? [v.coordinates] : v.coordinates);
const outline = (parts: Point[][][]): Outline | null => (parts.length ? { type: 'MultiPolygon', coordinates: parts } : null);

/** Size on the globe for the person drawing. The server measures again on the ellipsoid, and that figure is the one kept. */
export const hectares = (v: Outline | null): number => {
  const rad = (d: number) => (d * Math.PI) / 180;
  const ring = (r: Point[]) => Math.abs(r.reduce((sum, [lng, lat], i) => { const [lng2, lat2] = r[(i + 1) % r.length]; return sum + rad(lng2 - lng) * (2 + Math.sin(rad(lat)) + Math.sin(rad(lat2))); }, 0) * RADIUS * RADIUS) / 2;
  return partsOf(v).reduce((sum, [outer, ...holes]) => sum + ring(outer) - holes.reduce((s, h) => s + ring(h), 0), 0) / 10000;
};

/** Every outline in a GeoJSON file, whether it holds a shape, a feature or a collection. */
const readFile = (json: any): Point[][][] => {
  if (!json || typeof json !== 'object') return [];
  if (Array.isArray(json.features)) return json.features.flatMap(readFile);
  if (Array.isArray(json.geometries)) return json.geometries.flatMap(readFile);
  if (json.type === 'Feature') return readFile(json.geometry);
  return ['Polygon', 'MultiPolygon'].includes(json.type) && Array.isArray(json.coordinates) ? partsOf(json) : [];
};

/** Shows the drawn area, or the division while nothing is drawn, and follows the size of the dialog around the map. */
const Frame: React.FC<{ focus: any }> = ({ focus }) => {
  const map = useMap();
  useEffect(() => {
    const fit = () => {
      map.invalidateSize({ animate: false });
      const b = focus && L.geoJSON(focus).getBounds();
      if (b?.isValid()) map.fitBounds(b, { padding: [24, 24], maxZoom: 17, animate: false });
    };
    fit();
    // A dialog or a hidden part of the page gives the map its real size only after it has opened.
    let width = map.getContainer().clientWidth;
    const watch = new ResizeObserver(() => { const now = map.getContainer().clientWidth; if (now && now !== width) { if (!width) fit(); else map.invalidateSize(); width = now; } });
    watch.observe(map.getContainer());
    return () => watch.disconnect();
  }, [map, focus]);
  return null;
};
const Clicks: React.FC<{ onPoint: (p: Point) => void; mapRef: React.MutableRefObject<L.Map | null> }> = ({ onPoint, mapRef }) => {
  const map = useMapEvents({ click: e => onPoint([Number(e.latlng.lng.toFixed(6)), Number(e.latlng.lat.toFixed(6))]) });
  useEffect(() => { mapRef.current = map; map.getContainer().style.cursor = 'crosshair'; }, [map, mapRef]);
  return null;
};

/** One GN division with the area of a record on it. */
export const AreaMap: React.FC<{ gnCode: string; value: Outline | null; color?: string; height?: number; children?: React.ReactNode }> = ({ gnCode, value, color = '#1565c0', height = 260, children }) => {
  const shapes = useNdiQuery<any>(`/map/shapes?level=gn&code=${encodeURIComponent(gnCode)}`);
  const own = useMemo(() => shapes.data && { type: 'FeatureCollection', features: shapes.data.features.filter((f: any) => f.properties.gn === gnCode) }, [shapes.data, gnCode]);
  // The view is set once, so the map does not jump while somebody draws.
  const [start] = useState(value);
  return (
    <Box sx={{ height, border: 1, borderColor: 'divider', position: 'relative', zIndex: 0 }}>
      <MapContainer center={[7.87, 80.77]} zoom={7} style={{ height: '100%', width: '100%' }}>
        <TileLayer attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors' url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png" />
        {own && <GeoJSON key={gnCode} data={own} interactive={false} style={{ color: '#202923', weight: 2, fill: false, dashArray: '6 4' }} />}
        {value && <GeoJSON key={JSON.stringify(value)} data={value as any} interactive={false} style={{ color, weight: 2, fillColor: color, fillOpacity: 0.3 }} />}
        <Frame focus={start ?? own} />
        {children}
      </MapContainer>
    </Box>
  );
};

/** Draws the area of a resource or a hazard: each click on the map is a corner, or a GeoJSON file brings the outline (Proposal §11, §12). */
const AreaDrawer: React.FC<{ gnCode: string; value: Outline | null; error?: string; color?: string; onChange: (v: Outline | null) => void }> = ({ gnCode, value, error, color = '#1565c0', onChange }) => {
  const [done, setDone] = useState<Point[][][]>(() => partsOf(value));
  const [corners, setCorners] = useState<Point[]>([]);
  const [open, setOpen] = useState(!!value);
  const [problem, setProblem] = useState('');
  const map = useRef<L.Map | null>(null);
  const file = useRef<HTMLInputElement>(null);
  // Every step is passed on at once, so an outline with enough corners is never lost by saving too early.
  const set = (parts: Point[][][], next: Point[]) => {
    setDone(parts); setCorners(next); setProblem('');
    onChange(outline(next.length >= 3 ? [...parts, [[...next, next[0]]]] : parts));
  };
  const add = (p: Point) => set(done, [...corners, p]);
  const load = async (f: File | undefined) => {
    if (!f) return;
    try {
      if (f.size > MAX_FILE) throw new Error('size');
      const parts = readFile(JSON.parse(await f.text()));
      if (!parts.length) throw new Error('empty');
      set([...done, ...parts], []);
      const b = L.geoJSON(outline(parts) as any).getBounds();
      if (b.isValid()) map.current?.fitBounds(b, { padding: [24, 24], animate: false });
    } catch (e) {
      setProblem((e as Error).message === 'size' ? t('The file is larger than 2 MB. Simplify the outline first.') : t('No outline was found in this file. Choose a GeoJSON file with a polygon.'));
    }
  };
  if (!open) return <Button variant="outlined" onClick={() => setOpen(true)}>{t('Draw its area on the map')}</Button>;
  const size = hectares(value);
  return (
    <Box>
      <Typography variant="body2" sx={{ mb: 0.75 }}>{t('Area on the map')}</Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('Click each corner of the area, going around it. The dashed line is the GN division.')}</Typography>
      <Box sx={{ position: 'relative' }}>
        <AreaMap gnCode={gnCode} value={value} color={color} height={360}>
          <Clicks onPoint={add} mapRef={map} />
          {corners.length > 1 && <Polyline positions={corners.map(([lng, lat]) => [lat, lng] as [number, number])} interactive={false} pathOptions={{ color, weight: 2 }} />}
          {corners.map(([lng, lat], i) => <CircleMarker key={i} center={[lat, lng]} radius={4} interactive={false} pathOptions={{ color: '#fff', weight: 1.5, fillColor: color, fillOpacity: 1 }} />)}
        </AreaMap>
        {/* Marks the middle for people who move the map with the keyboard. */}
        <Box aria-hidden sx={{ position: 'absolute', inset: 0, m: 'auto', width: 17, height: 17, pointerEvents: 'none', zIndex: 1, background: 'linear-gradient(#202923,#202923) center/1px 100% no-repeat, linear-gradient(#202923,#202923) center/100% 1px no-repeat' }} />
      </Box>
      <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, mt: 1, alignItems: 'center' }}>
        <Button size="small" onClick={() => { const c = map.current?.getCenter(); if (c) add([Number(c.lng.toFixed(6)), Number(c.lat.toFixed(6))]); }}>{t('Corner at the middle cross')}</Button>
        <Button size="small" disabled={!corners.length && !done.length} onClick={() => (corners.length ? set(done, corners.slice(0, -1)) : set(done.slice(0, -1), []))}>{corners.length || !done.length ? t('Undo last corner') : t('Remove last part')}</Button>
        <Button size="small" disabled={corners.length < 3} onClick={() => set([...done, [[...corners, corners[0]]]], [])}>{t('Start another part')}</Button>
        <Button size="small" onClick={() => file.current?.click()}>{t('Use a GeoJSON file')}</Button>
        <Button size="small" color="error" disabled={!corners.length && !done.length} onClick={() => set([], [])}>{t('Remove the area')}</Button>
        <input ref={file} type="file" hidden accept=".geojson,.json,application/geo+json,application/json" onChange={e => { load(e.target.files?.[0]); e.target.value = ''; }} />
      </Stack>
      <Typography variant="body2" aria-live="polite" sx={{ mt: 0.5 }}>
        {size > 0 ? t('About {0} hectares. The exact size is measured when you save.', [num(size, size < 10 ? 2 : 1)]) : corners.length ? t('Add at least {0} more corners.', [3 - corners.length]) : t('Nothing drawn yet.')}
      </Typography>
      {(problem || error) && <Typography variant="body2" color="error" role="alert">{problem || error}</Typography>}
    </Box>
  );
};
export default AreaDrawer;
