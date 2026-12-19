import { Option, optionLabel } from '../api';
import { label } from '../i18n';
import { fmt } from '../ui';

type Value = { value_numeric: string | number | null; value_text: string | null; missing_reason: string | null };

/** An answer as people read it: the chosen option, yes or no, a number with its unit, or why there is none. */
export const answerText = (a: Value, q: { value_type?: string; unit?: string | null; options?: Option[] | string | null }): string => {
  if (a.missing_reason) return label(a.missing_reason);
  if (a.value_text !== null && a.value_text !== undefined) {
    const list: Option[] = typeof q.options === 'string' ? JSON.parse(q.options || '[]') : q.options ?? [];
    const o = list.find(x => x.value === a.value_text);
    return o ? optionLabel(o) : a.value_text;
  }
  if (q.value_type === 'boolean') return label(Number(a.value_numeric) ? 'yes' : 'no');
  return fmt(a.value_numeric === null ? null : Number(a.value_numeric), q.unit, q.value_type);
};
