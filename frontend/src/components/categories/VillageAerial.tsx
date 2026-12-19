import React, { useEffect, useRef } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Box } from '@mui/material';

/** The village from above: satellite imagery with everything outside its boundary dimmed. A still picture, not a map to move. */
const VillageAerial: React.FC<{ outline: [number, number][][][] }> = ({ outline }) => {
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const el = box.current!;
    const map = L.map(el, { zoomControl: false, attributionControl: false, dragging: false, touchZoom: false, scrollWheelZoom: false, doubleClickZoom: false, boxZoom: false, keyboard: false, zoomSnap: 0.25, zoomAnimation: false });
    const shape = L.GeoJSON.coordsToLatLngs(outline, 2) as L.LatLng[][][];
    const area = L.polygon(shape).getBounds();
    const fit = () => {
      map.invalidateSize({ animate: false });
      const { x, y } = map.getSize();
      // Beside the words on a wide screen, above them on a narrow one.
      map.fitBounds(area, { animate: false, maxZoom: 17, ...(x >= 900 ? { paddingTopLeft: [x * 0.5, 48], paddingBottomRight: [x * 0.06, 48] } : { paddingTopLeft: [32, 68], paddingBottomRight: [32, y - 250] }) });
    };
    fit();
    L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17 }).addTo(map);
    const around = area.pad(40);
    const frame = [around.getNorthWest(), around.getNorthEast(), around.getSouthEast(), around.getSouthWest()];
    const shade = L.polygon([frame, ...shape.map(part => part[0])], { stroke: false, fillColor: '#04150e', fillOpacity: 0.6, interactive: false }).addTo(map);
    const line = L.polygon(shape, { color: '#ffffff', weight: 2, fill: false, interactive: false }).addTo(map);

    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      const path = line.getElement() as SVGPathElement | undefined;
      const length = path?.getTotalLength() ?? 0;
      const timing = { duration: 2200, easing: 'cubic-bezier(0.16, 1, 0.3, 1)', fill: 'backwards' as const };
      if (length) path!.animate([{ strokeDasharray: `${length}`, strokeDashoffset: length }, { strokeDasharray: `${length}`, strokeDashoffset: 0 }], timing);
      shade.getElement()?.animate([{ fillOpacity: 0.15 }, { fillOpacity: 0.6 }], timing);
    }

    let size = `${el.clientWidth}x${el.clientHeight}`;
    const watch = new ResizeObserver(() => { const now = `${el.clientWidth}x${el.clientHeight}`; if (now !== size) { size = now; fit(); } });
    watch.observe(el);
    return () => { watch.disconnect(); map.remove(); };
  }, [outline]);

  return <Box ref={box} aria-hidden sx={{ position: 'absolute', inset: 0, zIndex: 0, '&.leaflet-container': { bgcolor: '#0b2b1f' },
    // The imagery of wet-zone forest is very dark; tiles overlap by a pixel so that no seams show at a zoom between two steps.
    '& .leaflet-tile-pane': { filter: 'brightness(1.5) saturate(1.15)' }, '&.leaflet-container img.leaflet-tile': { width: '257px !important', height: '257px !important', mixBlendMode: 'normal' } }} />;
};

export default VillageAerial;
