import React, { useState } from 'react';
import { Alert, Box, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, Grid, Stack, TextField, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { AreaMap } from './AreaMap';
import { ErrorNote, GeoPicker, Loading, StatusChip, day, human, num, statusLabel } from '../ui';
import { nameOf, t, unitLabel } from '../i18n';
import EvidencePanel from './EvidencePanel';
import FeedbackPanel from './FeedbackPanel';
import { AuditTimeline, VerificationLog } from './Timeline';

export type RegisterKind = 'asset' | 'risk' | 'organization';

/** Verify or reject one register record at the caller's tier. */
export const VerifyDialog: React.FC<{ kind: RegisterKind; row: { id: number; settable: string[]; latitude?: string | null; micro_location?: string | null }; title: string; onClose: (changed: boolean) => void }> = ({ kind, row, title, onClose }) => {
  const act = useAction();
  const [comment, setComment] = useState('');
  const [location, setLocation] = useState(false);
  const located = kind !== 'organization' && (!!row.latitude || (kind === 'risk' && !!row.micro_location));
  const save = async (status: string) => { if (await act.run(`/register/${kind}/${row.id}/verify`, 'POST', { status, comment: comment || null, location_verified: located ? location : undefined })) onClose(true); };
  return (
    <Dialog open onClose={() => onClose(false)} fullWidth maxWidth="sm">
      <DialogTitle>{t('Verify {0}', [title])}</DialogTitle>
      <DialogContent>
        <Stack spacing={1.5} sx={{ mt: 1 }}>
          <TextField multiline minRows={2} label={t('Comment (needed to reject)')} value={comment} onChange={e => setComment(e.target.value)} />
          {located && <FormControlLabel control={<Checkbox checked={location} onChange={e => setLocation(e.target.checked)} />} label={t('I checked the location on the ground or on imagery')} />}
          {act.error && <Alert severity="error">{act.error}</Alert>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose(false)}>{t('Cancel')}</Button>
        {row.settable.includes('rejected') && <Button color="error" disabled={act.busy || !comment.trim()} onClick={() => save('rejected')}>{t('Reject')}</Button>}
        {row.settable.filter(s => s !== 'rejected').map(s => <Button key={s} variant="contained" disabled={act.busy} onClick={() => save(s)}>{t('Mark as: {0}', [statusLabel(s)])}</Button>)}
      </DialogActions>
    </Dialog>
  );
};

/** Retire a register record: it leaves lists and maps but stays in history. */
export const RetireDialog: React.FC<{ kind: RegisterKind; id: number; title: string; onClose: (changed: boolean) => void }> = ({ kind, id, title, onClose }) => {
  const act = useAction();
  const [reason, setReason] = useState('');
  return (
    <Dialog open onClose={() => onClose(false)} fullWidth maxWidth="sm">
      <DialogTitle>{t('Retire {0}?', [title])}</DialogTitle>
      <DialogContent>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('The record leaves the register and the maps. It stays in the history and is never deleted.')}</Typography>
        <TextField fullWidth autoFocus multiline minRows={2} label={t('Reason')} value={reason} error={!!act.fields.reason} helperText={act.fields.reason ?? t('At least 5 characters')} onChange={e => setReason(e.target.value)} />
        {act.error && !act.fields.reason && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose(false)}>{t('Cancel')}</Button>
        <Button color="error" variant="contained" disabled={act.busy || reason.trim().length < 5} onClick={async () => { if (await act.run(`/register/${kind}/${id}/retire`, 'POST', { reason })) onClose(true); }}>{t('Retire')}</Button>
      </DialogActions>
    </Dialog>
  );
};

export { Pick } from './Pick';

export interface Shared { id: number; name: string; gn_code: string; shared_ha: string | number }
/** Other records of the same kind that claim the same ground. Not an error: the totals count it once, but somebody should look. */
export const OverlapNote: React.FC<{ rows: Shared[]; onClose?: () => void }> = ({ rows, onClose }) => !rows.length ? null : (
  <Alert severity="warning" onClose={onClose} sx={{ mb: 1.5 }}>
    {t('Another record covers part of the same ground. The totals count shared ground once; check whether one of the outlines is wrong.')}
    {rows.map(o => <Typography key={o.id} variant="body2">{t('{0}: {1} hectares shared', [human(o.name), num(o.shared_ha, 2)])}</Typography>)}
  </Alert>
);

export interface Served { gn_code: string; name_en: string | null; name_si: string | null; name_ta: string | null }
/** The other GN divisions a resource, organisation or answer also covers (Architecture observation_geo). */
export const ServedDivisions: React.FC<{ value: Served[]; own: string; error?: string; onChange: (v: Served[]) => void }> = ({ value, own, error, onChange }) => (
  <Box>
    <Typography variant="body2" sx={{ mb: 0.75 }}>{t('Also serves these GN divisions')}</Typography>
    <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1, alignItems: 'center' }}>
      <GeoPicker onlyGn value={null} label={t('Add a GN division')} onChange={v => { if (v && v.code !== own && !value.some(x => x.gn_code === v.code)) onChange([...value, { gn_code: v.code, name_en: v.name_en, name_si: v.name_si ?? null, name_ta: v.name_ta ?? null }]); }} />
      {value.map(x => <Chip key={x.gn_code} size="small" label={nameOf(x) || x.gn_code} onDelete={() => onChange(value.filter(y => y !== x))} />)}
    </Stack>
    {error && <Typography variant="caption" color="error">{error}</Typography>}
  </Box>
);

/** One resource, risk or community organisation in full: details, areas served, files, status history, changes and feedback. */
export const RegisterRecord: React.FC<{ kind: RegisterKind; id: number; onClose: () => void }> = ({ kind, id, onClose }) => {
  const { data, error, reload } = useNdiQuery<any>(`/register/${kind}/${id}`);
  const r = data?.record;
  const title = !r ? '…' : kind === 'risk' ? human(r.hazard_type) : r.name;
  const rows: [string, React.ReactNode][] = !r ? [] : ([
    ...(kind === 'asset' ? [[t('Type'), human(r.asset_type, 'type')], [t('Section'), human(r.section)], [t('Quantity'), r.quantity === null ? null : `${num(r.quantity)} ${r.unit ?? ''}`], [t('Condition'), human(r.condition)], [t('In use'), human(r.operating_status)], [t('Ownership'), human(r.ownership)], [t('Capacity'), r.capacity]] : []),
    ...(kind === 'risk' ? [[t('What happens'), r.hazard_detail], [t('Severity'), human(r.severity)], [t('Likelihood'), human(r.likelihood)], [t('Households exposed'), num(r.households_exposed)], [t('Exposed sectors'), (r.exposed_sectors ?? []).join(', ')], [t('Protection in place'), r.mitigation_infrastructure], [t('Ability to respond'), r.response_capacity], [t('Action'), human(r.action_status, 'action')], [t('Period'), r.period]] : []),
    ...(kind === 'organization' ? [[t('Type'), human(r.org_type, 'org')], [t('Registration number'), r.registration_no], [t('Registered with'), r.registered_with], [t('Founded'), r.established_on && day(r.established_on)], [t('Members'), r.members_total === null ? null : t('{0}, of them {1} women', [num(r.members_total), num(r.members_female)])], [t('Activity'), human(r.activity_status)], [t('Last meeting'), r.last_meeting_on && day(r.last_meeting_on)], [t('Services'), r.services], [t('Works with'), r.linkage]] : []),
    [t('GN division'), nameOf({ name_en: r.gn_name_en, name_si: r.gn_name_si, name_ta: r.gn_name_ta })], [t('Place'), r.micro_location ?? r.location_name],
    [t('Position'), r.latitude ? `${r.latitude}, ${r.longitude}${r.approximate ? ` (${t('approximate location')})` : ''}${r.location_verified ? ` · ${t('checked')}` : ''}` : null],
    [t('Measured area'), r.area_ha === null || r.area_ha === undefined ? null : t('{0} hectares', [num(r.area_ha, 4)])],
    [t('Also serves'), (data.covers ?? []).map(nameOf).join(', ')], [t('Source'), [r.source_name, r.source_note].filter(Boolean).join(' · ')], [t('Collected'), [r.collected_by_name, r.collected_on && day(r.collected_on)].filter(Boolean).join(', ')], ['CEYCODE', r.ceycode],
    ...data.attributes.map((a: any) => [human(a.code), `${a.value}${a.unit ? ` ${unitLabel(a.unit)}` : ''}`]),
  ] as [string, React.ReactNode][]).filter(([, v]) => v !== null && v !== undefined && v !== '' && v !== '—');
  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="md">
      <DialogTitle>{title}{r && <Box component="span" sx={{ ml: 1 }}><StatusChip status={r.status} /></Box>}</DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={error} />
        {!data ? !error && <Loading /> : (
          <Grid container spacing={3}>
            <Grid item xs={12} md={6}>
              {r.description && <Typography sx={{ mb: 1.5 }}>{r.description}</Typography>}
              {rows.map(([k, v]) => <Stack key={k} direction="row" spacing={2} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}><Typography variant="body2" color="text.secondary" sx={{ width: 140, flexShrink: 0 }}>{k}</Typography><Typography variant="body2" sx={{ overflowWrap: 'anywhere' }}>{v}</Typography></Stack>)}
              {r.area && <Box sx={{ mt: 2 }}><AreaMap gnCode={r.gn_code} value={r.area} color={kind === 'risk' ? '#c62828' : undefined} /></Box>}
              <Box sx={{ mt: 1.5 }}><OverlapNote rows={data.overlaps ?? []} /></Box>
              {kind === 'organization' && (
                <>
                  <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Office holders')}</Typography>
                  {!data.roles_visible && <Typography variant="body2" color="text.secondary">{t('Names are personal data, outside your access.')}</Typography>}
                  {data.roles.map((x: any) => <Typography key={x.id} variant="body2" sx={{ py: 0.5 }}>{x.role}: {x.holder_name} <Typography component="span" variant="caption" color="text.secondary">{[x.started_on && day(x.started_on), x.ended_on && day(x.ended_on)].filter(Boolean).join(' – ')}</Typography></Typography>)}
                </>
              )}
              <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Evidence')}</Typography>
              <EvidencePanel owner={kind} id={id} items={data.evidence} canAdd={r.can_edit || r.can_verify} gnCode={r.gn_code} onChange={reload} />
            </Grid>
            <Grid item xs={12} md={6}>
              <Typography variant="h5" component="h3" sx={{ mb: 1 }}>{t('Verification')}</Typography>
              <VerificationLog rows={data.log} />
              <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Community validation')}</Typography>
              <FeedbackPanel target={kind} id={id} dense />
              <Typography variant="h5" component="h3" sx={{ mt: 3, mb: 1 }}>{t('Changes')}</Typography>
              <AuditTimeline rows={data.history} />
            </Grid>
          </Grid>
        )}
      </DialogContent>
      <DialogActions><Button onClick={onClose}>{t('Close')}</Button></DialogActions>
    </Dialog>
  );
};
