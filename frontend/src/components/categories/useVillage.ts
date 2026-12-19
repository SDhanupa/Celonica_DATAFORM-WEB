import { useEffect, useState } from 'react';
import { getGuestToken } from '../../api/apolloClient';

export type Lang = 'en' | 'si' | 'ta';
export interface Village {
  gn_code: string; public_page: boolean; period: string | null; records: number; verified: number;
  name_en: string; name_si: string; name_ta: string; ds_en: string; ds_si: string; ds_ta: string;
  dis_en: string; dis_si: string; dis_ta: string; pro_en: string; pro_si: string; pro_ta: string;
  area_km2: number | null;
  /** MultiPolygon coordinates, longitude first. */
  outline: [number, number][][][] | null;
}
/** undefined: still asking; null: could not be asked; 'unknown': there is no such village. */
export type VillageAnswer = Village | null | 'unknown' | undefined;

/** What is public about the village of a main-site page. This site knows it by its CCODE and NDI by its P-code; the server translates. */
export const useVillage = (ccode: string | undefined): VillageAnswer => {
  const [village, setVillage] = useState<VillageAnswer>(undefined);
  useEffect(() => {
    setVillage(undefined);
    if (!ccode) return;
    const stop = new AbortController();
    (async () => {
      try {
        const r = await fetch(`/api/ndi/village/${encodeURIComponent(ccode)}/summary`, { signal: stop.signal, headers: { Accept: 'application/json', Authorization: `Bearer ${await getGuestToken() ?? ''}` } });
        const answer = r.ok ? await r.json() : r.status === 404 ? 'unknown' : null;
        if (!stop.signal.aborted) setVillage(answer);
      } catch {
        if (!stop.signal.aborted) setVillage(null);
      }
    })();
    return () => stop.abort();
  }, [ccode]);
  return village;
};
