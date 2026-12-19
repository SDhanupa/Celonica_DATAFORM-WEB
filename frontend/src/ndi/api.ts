import { useCallback, useEffect, useState } from 'react';
import { useAuth } from '../auth/AuthProvider';
import { lang, labelled, t } from './i18n';

/** Thrown for a failed request; `fields` carries Laravel validation messages per field. */
export class NdiError extends Error {
  constructor(message: string, public status: number, public fields: Record<string, string> = {}, public body: unknown = undefined) { super(message); }
}

export function useNdiApi() {
  const { getToken } = useAuth();
  return useCallback(async <T = any>(path: string, init: RequestInit = {}): Promise<T> => {
    const token = await getToken();
    if (!token) throw new NdiError(t('Your session has expired. Sign in again.'), 401);
    const isForm = init.body instanceof FormData;
    const response = await fetch(`/api/ndi${path}`, {
      ...init,
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Accept-Language': lang(), ...(isForm ? {} : { 'Content-Type': 'application/json' }), ...(init.headers || {}) },
    });
    if (response.ok && !(response.headers.get('content-type') || '').includes('json')) return response as unknown as T;
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      const fields: Record<string, string> = {};
      if (!Array.isArray(result.errors)) Object.entries((result.errors || {}) as Record<string, string[] | string>).forEach(([k, v]) => { fields[k] = Array.isArray(v) ? v[0] : v; });
      const reason = response.status === 429 ? t('Too many requests. Wait a minute and try again.') : response.status >= 500 ? t('The server could not answer. Try again in a moment.') : '';
      throw new NdiError(reason || Object.values(fields)[0] || result.message || result.error || t('The request failed. Try again.'), response.status, fields, result);
    }
    return result as T;
  }, [getToken]);
}

/** Loads `path` whenever it changes; `path === null` means "nothing to load yet". */
export function useNdiQuery<T = any>(path: string | null) {
  const api = useNdiApi();
  // `status` is the HTTP status of a failed request (0 when the server was not reached), so a refusal can be told from a failure.
  const [state, setState] = useState<{ data: T | null; loading: boolean; error: string; status: number }>({ data: null, loading: path !== null, error: '', status: 0 });
  const [reloadKey, setReloadKey] = useState(0);
  useEffect(() => {
    if (path === null) { setState({ data: null, loading: false, error: '', status: 0 }); return; }
    let live = true;
    setState(s => ({ ...s, loading: true, error: '', status: 0 }));
    api<T>(path).then(data => live && setState({ data, loading: false, error: '', status: 0 }))
      .catch((e: Error) => live && setState({ data: null, loading: false, error: e.message, status: e instanceof NdiError ? e.status : 0 }));
    return () => { live = false; };
  }, [api, path, reloadKey]);
  return { ...state, reload: () => setReloadKey(k => k + 1) };
}

export const qs = (params: Record<string, string | number | boolean | null | undefined>) => {
  const p = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') p.set(k, String(v)); });
  const s = p.toString();
  return s ? `?${s}` : '';
};

export interface Me {
  signed_in: boolean; name: string | null; steward: boolean; actions: string[];
  grants: { organization_id: number; organization: string; org_type: string; role: string; geo_level: string; geo_code: string; subject_prefix: string | null; max_access_level: string }[];
}

export type GeoLevel = 'national' | 'province' | 'district' | 'ds' | 'gn';
export interface GeoUnit { level: GeoLevel; code: string; parent_code: string | null; name_en: string; name_si: string | null; name_ta: string | null; gn_count: number; /** GN divisions from /geo only: the main site's code. */ ccode?: string | null }

export interface Indicator {
  id: number; code: string; name_en: string; name_si: string | null; name_ta: string | null; definition: string | null; unit: string | null;
  value_type: 'number' | 'percent' | 'boolean' | 'category' | 'text'; direction: string; aggregation: string;
  numerator_id: number | null; denominator_id: number | null; weight_id: number | null; profile_section: string | null; ceycode: string | null;
  capital_id: number | null; pillar_id: number | null; sdg_indicator_id: number | null; access_level: string; min_public_sample: number; frequency: string; active: boolean;
  capital_name?: string | null; pillar_name?: string | null; options?: Option[] | string | null; sort_order?: number; category_id?: number | null; has_data?: boolean;
}

/** Result of one area as returned by the analytics API: a value, or why there is none. */
export interface AreaResult {
  state: 'value' | 'no_data' | 'not_applicable' | 'restricted'; reason?: string; value?: number | null; distribution?: Record<string, number> | null; sample_size?: number; numerator?: number | null; denominator?: number | null;
  expected_units?: number; na_units?: number; coverage_pct?: number; verified_share?: number | null; method?: string; calculated_at?: string; period?: string; previous?: { period: string; value: number } | null;
}

/** In the order of proposal Appendix 4. */
export const SECTIONS: Record<string, string> = labelled(['identification', 'natural', 'physical', 'human', 'financial', 'social', 'institutional', 'cultural', 'food_security', 'risk']);
export const LEVEL_LABEL: Record<GeoLevel, string> = labelled(['national', 'province', 'district', 'ds', 'gn']);
export interface Option { value: string; label_en: string; label_si?: string | null; label_ta?: string | null }
export const optionLabel = (o: Option) => (lang() === 'si' ? o.label_si : lang() === 'ta' ? o.label_ta : null) || o.label_en;

/** Laravel paginator payload. */
export interface Paged<T> { data: T[]; current_page: number; last_page: number; total: number; per_page: number }

/** Runs one write at a time; keeps the message and per-field errors for the form that called it. */
export function useAction() {
  const api = useNdiApi();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [fields, setFields] = useState<Record<string, string>>({});
  const run = useCallback(async <T = any>(path: string, method: string, body?: unknown): Promise<T | null> => {
    setBusy(true); setError(''); setFields({});
    try {
      return await api<T>(path, { method, body: body === undefined || body instanceof FormData ? body as FormData | undefined : JSON.stringify(body) });
    } catch (e) {
      setError((e as Error).message);
      if (e instanceof NdiError) setFields(e.fields);
      return null;
    } finally { setBusy(false); }
  }, [api]);
  return { run, busy, error, fields, clear: () => { setError(''); setFields({}); } };
}

/** Saves a file returned by the API (exports) under the name the server suggests. */
export async function download(response: Response, fallback: string) {
  const blob = await response.blob();
  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(response.headers.get('content-disposition') || '');
  const url = URL.createObjectURL(blob);
  const a = Object.assign(document.createElement('a'), { href: url, download: match ? decodeURIComponent(match[1]) : fallback });
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
