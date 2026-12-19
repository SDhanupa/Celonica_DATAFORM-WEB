import React from 'react';
import { Box, Typography } from '@mui/material';
import { human, when } from '../ui';
import { label, t } from '../i18n';

const parse = (v: unknown): Record<string, unknown> => (typeof v === 'string' ? JSON.parse(v || '{}') : (v as Record<string, unknown>)) ?? {};
const SKIP = new Set(['id', 'created_at', 'updated_at', 'collected_by_sub', 'verified_by_sub', 'reviewed_by_sub', 'submitted_by_sub', 'organization_id', 'geom', 'area_geom', 'area_ha', 'is_current', 'supersedes_id', 'source_table', 'source_key']);
/** Compared as text, because the same number can arrive as 5 or "5". */
const text = (v: unknown) => (v === null || v === undefined ? '' : typeof v === 'object' ? JSON.stringify(v) : String(v));
const show = (v: unknown): string => {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'boolean') return label(v ? 'yes' : 'no');
  if (typeof v === 'object' && 'coordinates' in v) return t('an outline with {0} corners', [String(JSON.stringify(v.coordinates).match(/\[-?[\d.]+,/g)?.length ?? 0)]);
  if (typeof v === 'object') return JSON.stringify(v).slice(0, 160);
  const s = String(v);
  return /^[a-z]+(_[a-z]+)*$/.test(s) ? label(s) : s.slice(0, 160);
};

/** Who changed what, when, from which state to which, and why (UI/UX §12 Audit timeline). Newest first. */
export const AuditTimeline: React.FC<{ rows: { table_name?: string; record_id?: string; action: string; actor_name: string | null; reason: string | null; created_at: string; old_values: unknown; new_values: unknown }[] }> = ({ rows }) => (
  <Box>
    {!rows.length && <Typography variant="body2" color="text.secondary">{t('No changes recorded.')}</Typography>}
    {rows.map((r, i) => {
      const before = parse(r.old_values), after = parse(r.new_values);
      const changed = Object.keys(after).filter(k => !SKIP.has(k) && text(after[k]) !== text(before[k]));
      return (
        <Box key={i} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
          <Typography variant="body2"><b>{human(r.action, 'audit')}</b> · {r.table_name && <>{human(r.table_name, 'table')} {r.record_id} · </>} {r.actor_name ?? t('System')} · {when(r.created_at)}</Typography>
          {r.reason && <Typography variant="body2" color="text.secondary">{r.reason}</Typography>}
          {r.old_values || r.table_name ? changed.slice(0, 14).map(k => <Typography key={k} variant="caption" color="text.secondary" component="div">{label(k, 'col')}: {show(before[k])} → {show(after[k])}</Typography>) : null}
        </Box>
      );
    })}
  </Box>
);

/** Every status a record has had, who gave it and why; append-only (Architecture §7). */
export const VerificationLog: React.FC<{ rows: { from_status: string | null; to_status: string; comment: string | null; created_at: string; actor_name: string | null; organization_name?: string | null }[] }> = ({ rows }) => (
  <Box>
    {!rows.length && <Typography variant="body2" color="text.secondary">{t('No status changes yet.')}</Typography>}
    {rows.map((l, i) => (
      <Box key={i} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
        <Typography variant="body2">{l.from_status ? `${human(l.from_status)} → ` : ''}<b>{human(l.to_status)}</b></Typography>
        <Typography variant="caption" color="text.secondary" component="div">{[l.actor_name, l.organization_name, when(l.created_at)].filter(Boolean).join(' · ')}</Typography>
        {l.comment && <Typography variant="body2" color="text.secondary">{l.comment}</Typography>}
      </Box>
    ))}
  </Box>
);
