/**
 * Words, numbers and dates for the NDI screens in English, Sinhala and Tamil (UI/UX §13).
 *
 * The English text is the key: t('Save changes'). Sinhala and Tamil live in i18n/si.ts and i18n/ta.ts and load only when
 * chosen; scripts/check-ndi-i18n.mjs fails when a text has no translation. Stored codes (statuses, hazards, units …) get
 * their words from the server (/config), the same ones every export uses.
 *
 * The language is module state, set by NdiApp before it renders its children, so t() works anywhere at render time.
 */
export type Lang = 'en' | 'si' | 'ta';
export interface Config {
  date_format: 'iso' | 'dmy' | 'long'; number_format: 'thousands' | 'lakhs' | 'plain'; currency: string; currency_symbol: string; default_period: string; public_portal: boolean; boundary_version: string;
  units: Record<string, [string, string, string]>; labels: Record<string, string>; roles: { code: string; name: string; description: string }[]; periods: string[]; period: string | null;
  idle_minutes?: number; support_days?: number;
}
type Dict = Record<string, string>;
const state: { lang: Lang; dict: Dict; config: Partial<Config> } = { lang: 'en', dict: {}, config: {} };
const INDEX: Record<Lang, number> = { en: 0, si: 1, ta: 2 };

const loaders: Record<Lang, () => Promise<Dict>> = { en: async () => ({}), si: () => import('./i18n/si').then(m => m.default), ta: () => import('./i18n/ta').then(m => m.default) };
export const loadDictionary = (lang: Lang) => loaders[lang]();
export const setLocale = (lang: Lang, dict: Dict, config: Partial<Config> | null) => { state.lang = lang; state.dict = dict; state.config = config ?? {}; };
export const lang = () => state.lang;
export const config = () => state.config;

/** The text in the reader's language; {name} and {0} are filled from vars. */
export const t = (text: string, vars?: Record<string, unknown> | unknown[]): string => {
  const words = state.dict[text] ?? text;
  return vars ? words.replace(/\{(\w+)\}/g, (_, k) => String((vars as Record<string, unknown>)[k] ?? '')) : words;
};

/** Words for a stored code; `group` picks the meaning where one code has several ("org.farmer", "action.none"). */
export const label = (code: string | null | undefined, group?: string): string => {
  if (!code) return '—';
  const l = state.config.labels ?? {};
  return (group && l[`${group}.${code}`]) || l[code] || (code.charAt(0).toUpperCase() + code.slice(1)).replace(/_/g, ' ');
};

/** A level as the master writes it ("Level 2", in English only), in the reader's language. */
export const levelText = (level: string | null | undefined): string => {
  const n = /^Level (\d+)$/.exec(level ?? '')?.[1];
  return n ? t('Level {0}', [n]) : level ?? '';
};

/** English wording stored in the catalogue, translated while nobody has changed it. */
export const stored = (text: string | null | undefined): string => (text ? state.config.labels?.[`text.${text}`] ?? text : '');

const lazy = <K extends string>(keys: readonly K[], text: (k: K) => string) =>
  Object.defineProperties({}, Object.fromEntries(keys.map(k => [k, { enumerable: true, get: () => text(k) }]))) as Record<K, string>;
/** Code → words for lists declared once at the top of a file; read at render time, so they follow the language. */
export const labelled = <K extends string>(codes: readonly K[], group?: string) => lazy(codes, c => label(c, group));
export const texts = <K extends string>(map: Record<K, string>) => lazy(Object.keys(map) as K[], k => t(map[k]));

const LOCALE = { en: 'en-GB', si: 'si-LK', ta: 'ta-LK' };
export const num = (v: number | string | null | undefined, digits = 2): string => {
  if (v === null || v === undefined || v === '' || Number.isNaN(Number(v))) return '—';
  const f = state.config.number_format ?? 'thousands';
  return Number(v).toLocaleString(f === 'lakhs' ? 'en-IN' : 'en-US', { maximumFractionDigits: digits, useGrouping: f !== 'plain' });
};
export const pct = (v: number | string | null | undefined): string => (v === null || v === undefined || v === '' ? '—' : `${num(v, 1)}%`);
export const money = (v: number | string | null | undefined, currency?: string): string => {
  if (v === null || v === undefined || v === '') return '—';
  const own = !currency || currency === (state.config.currency ?? 'LKR');
  return `${own ? state.config.currency_symbol ?? 'Rs.' : currency} ${num(v, 0)}`;
};
export const unitLabel = (unit: string | null | undefined): string => (unit ? state.config.units?.[unit]?.[INDEX[state.lang]] ?? unit : '');

const parts = (v: string) => {
  // A plain date has no time zone; parsing it as UTC would show the day before in some zones.
  const d = /^\d{4}-\d{2}-\d{2}$/.test(v) ? new Date(`${v}T00:00:00`) : new Date(v);
  return Number.isNaN(d.getTime()) ? null : d;
};
export const day = (v: string | null | undefined): string => {
  const d = v ? parts(v) : null;
  if (!d) return '—';
  const [y, m, dd] = [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')];
  const f = state.config.date_format ?? 'iso';
  return f === 'dmy' ? `${dd}/${m}/${y}` : f === 'long' ? d.toLocaleDateString(LOCALE[state.lang], { day: 'numeric', month: 'long', year: 'numeric' }) : `${y}-${m}-${dd}`;
};
export const when = (v: string | null | undefined): string => {
  const d = v ? parts(v) : null;
  return d ? `${day(v)} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}` : '—';
};
/** Today in Sri Lanka, as the server counts it, wherever the reader is. */
export const today = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Colombo' });

/** The name in the reader's language, falling back to English, then to whichever exists. */
export const nameOf = (row: { name_en?: string | null; name_si?: string | null; name_ta?: string | null; title_en?: string | null; title_si?: string | null; title_ta?: string | null } | null | undefined): string => {
  if (!row) return '';
  const en = row.name_en ?? row.title_en ?? '';
  const local = state.lang === 'si' ? row.name_si ?? row.title_si : state.lang === 'ta' ? row.name_ta ?? row.title_ta : null;
  return local || en || row.name_si || '';
};
/** A Capital or Pillar: its registered name in this language, otherwise the working translation. */
export const frameworkName = (row: any, kind: 'capital' | 'pillar' | 'sdg'): string =>
  kind === 'sdg' ? nameOf(row) : (state.lang === 'si' ? row.name_si : state.lang === 'ta' ? row.name_ta : row.name_en) || label(row.code, kind);
