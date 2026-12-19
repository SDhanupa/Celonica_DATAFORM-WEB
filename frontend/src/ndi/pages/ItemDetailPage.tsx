import React, { useState } from 'react';
import { Link as RouterLink, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import {
  Alert, Box, Breadcrumbs, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Divider, LinearProgress, Link, MenuItem, Paper, Stack, TextField, Tooltip, Typography,
} from '@mui/material';
import {
  AccountTreeOutlined, AssignmentOutlined, CheckCircle, GavelOutlined, GroupsOutlined, Inventory2Outlined, LockOutlined, ManageAccountsOutlined, MenuBookOutlined,
  MiscellaneousServicesOutlined, PaymentsOutlined, PlaceOutlined, ScheduleOutlined, TuneOutlined,
} from '@mui/icons-material';
import { useAction, useNdiQuery } from '../api';
import { AccessChip, ErrorNote, GeoPicker, Loading, StatusChip, day, money, num, pct, useName } from '../ui';
import { label, levelText, stored, t, today, unitLabel } from '../i18n';
import EvidencePanel, { EvidenceFile } from '../components/EvidencePanel';
import { DateField } from '../components/FormDialog';
import { Pick } from '../components/Pick';

type Names = { name_en: string | null; name_si: string | null; name_ta: string | null };
interface Fact {
  id: number; value_text: string | null; value_numeric: number | null; latitude: number | null; longitude: number | null; unit: string | null; missing_reason: string | null;
  status: string; method: string; access_level: string; source_id: number | null; source_code: string | null; source_name: string | null; source_note: string | null;
  evidence_count: number; collected_by_name: string | null; collected_on: string | null; notes: string | null; is_current: boolean; created_at: string;
}
interface Field { key: string; label_en: string; label_si: string; type: 'text' | 'number' | 'point'; unit: string | null; access: string; state: string; fact: Fact | null; can_submit: boolean; settable: string[] }
interface LinkRow extends Names { ceycode: string; section: string; status: string; relation_type: string }
interface Section { key: string; title_en: string; title_si: string; components: string[]; own_component: boolean; links: LinkRow[]; fields: Field[] }
interface Step extends Names { ceycode: string; code: string | null; level: string | null; source: 'master' | 'code'; shared_by: number }
interface Dossier {
  item: Names & { ceycode: string; parent_ceycode: string | null; section: string; code: string | null; level: string | null; source_code: string | null; code_status: string | null; verification_status: string | null; industry_code: string | null; path: Step[] };
  gn: { gn_code: string; name_en: string; name_si: string | null; name_ta: string | null; ds_en: string; ds_si: string | null; ds_ta: string | null; dis_en: string; dis_si: string | null; dis_ta: string | null; pro_en: string; pro_si: string | null; pro_ta: string | null };
  sections: Section[];
  summary: { fields: number; visible: number; recorded: number; verified: number; awaiting_review: number; awaiting_source: number; rejected: number; restricted: number; completeness_pct: number | null; verification: string; review: string };
  sources: { id: number; code: string; name: string }[];
  linked: Record<'organisations' | 'persons' | 'goods' | 'services' | 'knowledge' | 'locations' | 'projects' | 'evidence', number>;
  ai: { links: number; mean_confidence: number } | null;
}
interface Version extends Fact { state: string; settable: string[]; log: { from_status: string | null; to_status: string; actor_name: string | null; organization_name: string | null; comment: string | null; created_at: string }[]; evidence: EvidenceFile[] }

const ICON: Record<string, React.ReactNode> = {
  activity: <AssignmentOutlined />, technical: <TuneOutlined />, sites: <PlaceOutlined />, goods: <Inventory2Outlined />, people: <GroupsOutlined />, process: <AccountTreeOutlined />,
  economic: <PaymentsOutlined />, time: <ScheduleOutlined />, management: <ManageAccountsOutlined />, knowledge: <MenuBookOutlined />, laws: <GavelOutlined />, services: <MiscellaneousServicesOutlined />,
};
// The words come from the shared label list; colour is never the only signal.
const STATE_COLOR: Record<string, string> = { awaiting_source: 'warning.dark', community_verified: 'success.dark', officially_verified: 'success.dark', expert_verified: 'success.dark', rejected: 'error.main' };
const MISSING = ['not_applicable', 'no_data', 'not_collected'];
const METHODS = ['survey', 'field_visit', 'administrative_record', 'census', 'community_meeting'];
const VERIFIED = ['community_verified', 'officially_verified', 'expert_verified'];
const COLOR: Record<string, 'success' | 'info' | 'warning' | 'error'> = { verified: 'success', partly_verified: 'info', needs_correction: 'error', pending: 'warning', up_to_date: 'success' };

const formatValue = (f: Fact) => {
  if (f.missing_reason) return label(f.missing_reason);
  if (f.latitude !== null && f.longitude !== null) return `${f.latitude.toFixed(5)}, ${f.longitude.toFixed(5)}`;
  if (f.value_numeric !== null) return f.unit === 'LKR' ? money(f.value_numeric) : `${num(f.value_numeric)} ${unitLabel(f.unit)}`.trim();
  return f.value_text;
};

/** A hairline matrix of label/value cells (codes, linked counts). */
const Cells: React.FC<{ cells: [string, React.ReactNode, (() => void)?][]; min?: number }> = ({ cells, min = 140 }) => (
  <Box sx={{ display: 'grid', gridTemplateColumns: `repeat(auto-fill, minmax(${min}px, 1fr))`, borderTop: 1, borderLeft: 1, borderColor: 'divider' }}>
    {cells.map(([title, value, onClick]) => (
      <Box key={title} component={onClick ? 'button' : 'div'} onClick={onClick}
        sx={{ bgcolor: 'background.paper', px: 1.5, py: 1, textAlign: 'left', border: 0, borderRight: 1, borderBottom: 1, borderColor: 'divider', font: 'inherit', cursor: onClick ? 'pointer' : 'default', '&:hover': onClick ? { bgcolor: 'action.hover' } : undefined }}>
        <Typography variant="caption" color="text.secondary" component="div" noWrap>{title}</Typography>
        <Typography variant="body2" sx={{ fontWeight: 600, fontVariantNumeric: 'tabular-nums', overflowWrap: 'anywhere' }}>{value ?? '—'}</Typography>
      </Box>
    ))}
  </Box>
);

const Rail: React.FC<{ title: string; children: React.ReactNode }> = ({ title, children }) => (
  <Paper variant="outlined" sx={{ mb: 2 }}>
    <Typography variant="subtitle2" sx={{ px: 1.5, py: 1, borderBottom: 1, borderColor: 'divider' }}>{title}</Typography>
    {children}
  </Paper>
);

const NavRow: React.FC<{ caption: string; label: string; current?: boolean; depth: number; onClick?: () => void; title?: string }> = ({ caption, label, current, depth, onClick, title }) => (
  <Box component={onClick ? 'button' : 'div'} onClick={onClick} title={title}
    sx={{ display: 'block', width: '100%', textAlign: 'left', border: 0, font: 'inherit', bgcolor: current ? 'action.selected' : 'transparent', cursor: onClick ? 'pointer' : 'default',
      pl: 1.5 + Math.min(depth, 6) * 1.25, pr: 1.5, py: 0.75, '&:hover': onClick ? { bgcolor: 'action.hover' } : undefined }}>
    <Typography variant="caption" color="text.secondary" component="div" noWrap>{caption}</Typography>
    <Stack direction="row" spacing={0.5} alignItems="center">
      <Typography variant="body2" sx={{ fontWeight: current ? 600 : 400, overflow: 'hidden', textOverflow: 'ellipsis', display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical' }}>{label}</Typography>
      {current && <CheckCircle color="primary" sx={{ fontSize: 16, flexShrink: 0 }} />}
    </Stack>
  </Box>
);

const FieldRow: React.FC<{ field: Field; title: string; onOpen: () => void }> = ({ field, title, onOpen }) => {
  const value = field.fact ? formatValue(field.fact) : null;
  const restricted = field.state === 'restricted';
  return (
    <Box component="button" type="button" data-field={field.key} onClick={onOpen} disabled={restricted} aria-label={`${title}: ${value ?? label(field.state)}`}
      sx={{ display: 'grid', gridTemplateColumns: 'minmax(96px, 38%) minmax(0, 1fr)', columnGap: 1.5, width: '100%', textAlign: 'left', border: 0, borderTop: 1, borderColor: 'divider',
        bgcolor: 'transparent', font: 'inherit', color: 'inherit', px: 1.5, py: 0.875, cursor: restricted ? 'default' : 'pointer', '&:hover': restricted ? undefined : { bgcolor: 'action.hover' } }}>
      <Typography variant="body2" color="text.secondary">{title}</Typography>
      <Box sx={{ minWidth: 0 }}>
        {value && !field.fact?.missing_reason && <Typography variant="body2" sx={{ overflow: 'hidden', textOverflow: 'ellipsis', display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical', textDecoration: field.state === 'rejected' ? 'line-through' : 'none' }}>{value}</Typography>}
        <Stack direction="row" spacing={0.5} alignItems="center" sx={{ color: STATE_COLOR[field.state] ?? 'text.secondary' }}>
          {restricted && <LockOutlined sx={{ fontSize: 14 }} />}
          {VERIFIED.includes(field.state) && <CheckCircle sx={{ fontSize: 14 }} />}
          <Typography variant={value ? 'caption' : 'body2'} sx={{ color: 'inherit' }}>{label(field.state)}</Typography>
        </Stack>
      </Box>
    </Box>
  );
};

const FieldDialog: React.FC<{ ceycode: string; gn: string; field: Field; section: string; onClose: (changed: boolean) => void }> = ({ ceycode, gn, field, section, onClose }) => {
  const at = `/items/${encodeURIComponent(ceycode)}/gn/${encodeURIComponent(gn)}`;
  const act = useAction();
  const history = useNdiQuery<{ versions: Version[] }>(`${at}/fields/${field.key}`);
  const sources = useNdiQuery<{ id: number; code: string; name: string; active: boolean }[]>(field.can_submit ? '/sources' : null);
  const f = field.fact;
  const [form, setForm] = useState({ mode: f?.missing_reason ? 'missing' : 'value', value: f?.value_text ?? (f?.value_numeric ?? '').toString(), latitude: f?.latitude?.toString() ?? '', longitude: f?.longitude?.toString() ?? '',
    missing_reason: f?.missing_reason ?? 'no_data', source_id: f?.source_id ? String(f.source_id) : '', source_note: f?.source_note ?? '', method: f?.method ?? 'survey', collected_on: '', notes: '' });
  const [comment, setComment] = useState('');
  const [changed, setChanged] = useState(false);
  const errors = act.fields;
  const set = (k: keyof typeof form) => (v: string | React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setForm({ ...form, [k]: typeof v === 'string' ? v : v.target.value });
  const record = async () => {
    const answer = form.mode === 'missing' ? { missing_reason: form.missing_reason } : field.type === 'point' ? { latitude: form.latitude, longitude: form.longitude } : { value: form.value };
    if (await act.run(`${at}/facts`, 'POST', { field_key: field.key, method: form.method, source_id: form.source_id ? Number(form.source_id) : null, source_note: form.source_note || null, collected_on: form.collected_on || null, notes: form.notes || null, ...answer })) onClose(true);
  };
  const current = history.data?.versions.find(v => v.is_current) ?? null;
  const settable = current?.settable ?? field.settable;
  const refresh = () => { setChanged(true); history.reload(); };
  const verify = async (to: string) => { if (await act.run(`/item-facts/${current!.id}/verify`, 'POST', { status: to, comment: comment || null })) { setComment(''); refresh(); } };

  return (
    <Dialog open onClose={() => onClose(changed)} fullWidth maxWidth="md">
      <DialogTitle sx={{ pb: 1 }}>{label(field.key, 'item')}
        <Stack direction="row" spacing={1} alignItems="center"><Typography variant="body2" color="text.secondary">{section}</Typography><AccessChip level={field.access} /></Stack>
      </DialogTitle>
      <DialogContent dividers>
        {act.error && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
        <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' }, gap: 3 }}>
          <Box>
            <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Current answer')}</Typography>
            {!current ? <Typography color="text.secondary" variant="body2">{t('Nothing is recorded for this GN division yet.')}</Typography> : (
              <Box sx={{ border: 1, borderColor: 'divider', p: 1.5 }}>
                <Typography sx={{ fontWeight: 600 }}>{formatValue(current)}</Typography>
                <Typography variant="body2" sx={{ color: STATE_COLOR[current.state] ?? 'text.secondary', mt: 0.5 }}>{label(current.state)}</Typography>
                <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>{[
                  current.source_code ? `${current.source_code} ${current.source_name}` : t('No source named'), current.source_note, label(current.method),
                  t('recorded by {0} on {1}', [current.collected_by_name ?? '—', day(current.created_at)]), current.collected_on && t('collected {0}', [day(current.collected_on)]),
                ].filter(Boolean).join(' · ')}</Typography>
                {current.notes && <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>{current.notes}</Typography>}
              </Box>
            )}
            {current && settable.length > 0 && (
              <Box sx={{ mt: 2 }}>
                <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Verify')}</Typography>
                {current.state === 'awaiting_source' && <Alert severity="warning" sx={{ mb: 1 }}>{t('This answer names no source and has no file. Ask for one, or reject it.')}</Alert>}
                <TextField fullWidth size="small" label={t('Comment')} multiline minRows={2} value={comment} onChange={e => setComment(e.target.value)} error={!!errors.comment} helperText={errors.comment ?? t('Needed to reject, and to verify your own record.')} />
                <Stack direction="row" sx={{ mt: 1, flexWrap: 'wrap', gap: 1 }}>
                  {settable.map(s => <Button key={s} size="small" disabled={act.busy} variant={s === 'rejected' ? 'outlined' : 'contained'} color={s === 'rejected' ? 'error' : 'primary'} onClick={() => verify(s)}>{s === 'rejected' ? t('Reject') : label(s)}</Button>)}
                </Stack>
              </Box>
            )}
            {current && <Box sx={{ mt: 2 }}><Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('Evidence')}</Typography><EvidencePanel owner="item_fact" id={current.id} items={current.evidence} gnCode={gn} canAdd={field.can_submit || settable.length > 0} onChange={refresh} /></Box>}
          </Box>
          <Box>
            {field.can_submit ? (
              <Stack spacing={1.5}>
                <Typography variant="subtitle2" component="h3">{current ? t('Record a new answer') : t('Record an answer')}</Typography>
                <Pick label={t('Answer')} value={form.mode} options={[['value', t('A value')], ['missing', t('No value, because …')]]} onChange={set('mode')} />
                {form.mode === 'missing' ? <Pick label={t('Reason')} value={form.missing_reason} options={MISSING} onChange={set('missing_reason')} /> : field.type === 'point' ? (
                  <Stack direction="row" spacing={1}>
                    <TextField size="small" fullWidth label={t('Latitude')} value={form.latitude} onChange={set('latitude')} error={!!errors.latitude} helperText={errors.latitude ?? t('{0} to {1}', ['5.8', '10.0'])} inputProps={{ inputMode: 'decimal' }} />
                    <TextField size="small" fullWidth label={t('Longitude')} value={form.longitude} onChange={set('longitude')} error={!!errors.longitude} helperText={errors.longitude ?? t('{0} to {1}', ['79.4', '82.0'])} inputProps={{ inputMode: 'decimal' }} />
                  </Stack>
                ) : (
                  <TextField size="small" label={field.unit ? `${t('Value')} (${unitLabel(field.unit)})` : t('Value')} value={form.value} onChange={set('value')} error={!!errors.value} helperText={errors.value}
                    multiline={field.type === 'text'} minRows={field.type === 'text' ? 2 : undefined} inputProps={field.type === 'number' ? { inputMode: 'decimal' } : { maxLength: 1000 }} />
                )}
                <Pick label={t('Data source')} value={sources.data ? form.source_id : ''} empty={t('None yet')} options={(sources.data ?? []).filter(s => s.active).map(s => [String(s.id), `${s.code} ${s.name}`] as [string, string])} onChange={set('source_id')} error={errors.source_id} />
                <Typography variant="caption" color="text.secondary">{t('An answer without a source or a file cannot be verified.')}</Typography>
                <TextField size="small" label={t('Where in the source (page, register or document number)')} value={form.source_note} onChange={set('source_note')} />
                <Stack direction="row" spacing={1}>
                  <Pick label={t('How it was collected')} value={form.method} options={METHODS} onChange={set('method')} />
                  <DateField label={t('Collected on')} max={today()} value={form.collected_on} onChange={set('collected_on')} error={errors.collected_on} />
                </Stack>
                <TextField size="small" label={t('Notes')} multiline minRows={2} value={form.notes} onChange={set('notes')} />
                {current && <Typography variant="caption" color="text.secondary">{t('The current answer stays in the history. The new one starts unverified.')}</Typography>}
              </Stack>
            ) : <Typography variant="body2" color="text.secondary">{t('To record an answer you need the contributor role in an organisation that covers this GN division.')}</Typography>}
          </Box>
        </Box>

        <Divider sx={{ my: 2.5 }} />
        <Typography variant="subtitle2" component="h3" sx={{ mb: 1 }}>{t('History')}</Typography>
        {history.loading && !history.data && <Loading />}
        <ErrorNote error={history.error} />
        {history.data?.versions.length === 0 && <Typography variant="body2" color="text.secondary">{t('No change recorded yet.')}</Typography>}
        {history.data?.versions.map(v => (
          <Box key={v.id} sx={{ borderTop: 1, borderColor: 'divider', py: 1 }}>
            <Stack direction="row" alignItems="center" sx={{ flexWrap: 'wrap', gap: 1 }}>
              <Typography variant="body2" sx={{ fontWeight: 600 }}>{formatValue(v)}</Typography><StatusChip status={v.status} />{!v.is_current && <Chip size="small" variant="outlined" label={label('superseded')} />}
            </Stack>
            {v.log.map((l, i) => (
              <Typography key={i} variant="caption" color="text.secondary" component="div">{[day(l.created_at), `${l.from_status ? `${label(l.from_status)} → ` : ''}${label(l.to_status)}`, l.actor_name, l.organization_name, l.comment && `“${l.comment}”`].filter(Boolean).join(' · ')}</Typography>
            ))}
          </Box>
        ))}
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose(changed)}>{t('Close')}</Button>
        {field.can_submit && <Button variant="contained" disabled={act.busy} onClick={record}>{t('Save')}</Button>}
      </DialogActions>
    </Dialog>
  );
};

const ItemDetailPage: React.FC = () => {
  const { ceycode = '', gn = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const name = useName();
  const { data, loading, error, reload } = useNdiQuery<Dossier>(`/items/${encodeURIComponent(ceycode)}/gn/${encodeURIComponent(gn)}`);
  const openKey = params.get('field');

  if (loading && !data) return <Loading />;
  if (!data) return <ErrorNote error={error} />;
  const { item, summary } = data;
  const g = data.gn;
  const open = openKey ? data.sections.flatMap(s => s.fields.map(f => ({ f, s }))).find(x => x.f.key === openKey) : null;
  const setOpen = (key: string | null) => { const next = new URLSearchParams(params); if (key) next.set('field', key); else next.delete('field'); setParams(next, { replace: true }); };
  const toItem = `/ndi/explorer/${encodeURIComponent(item.ceycode)}`;
  const geo: [string, string][] = [[t('Country'), t('Sri Lanka')], [label('province'), name({ name_en: g.pro_en, name_si: g.pro_si, name_ta: g.pro_ta })],
    [label('district'), name({ name_en: g.dis_en, name_si: g.dis_si, name_ta: g.dis_ta })], [label('ds'), name({ name_en: g.ds_en, name_si: g.ds_si, name_ta: g.ds_ta })]];

  return (
    <Box>
      <Breadcrumbs sx={{ mb: 1.5 }}>
        <Link component={RouterLink} to="/ndi/explorer" underline="hover">{t('Data Cards')}</Link>
        <Link component={RouterLink} to={toItem} underline="hover">{item.ceycode}</Link>
        <Typography color="text.primary">{name(g)}</Typography>
      </Breadcrumbs>

      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', lg: '264px minmax(0, 1fr)' }, gap: 2, alignItems: 'start' }}>
        <Box sx={{ position: { lg: 'sticky' }, top: { lg: 80 }, order: { xs: 2, lg: 0 } }}>
          <Rail title={t('Where')}>
            {geo.map(([c, n], i) => <NavRow key={c} caption={c} label={n} depth={i} />)}
            <NavRow caption={`${label('gn')} ${g.gn_code}`} label={name(g)} depth={4} current />
            <Box sx={{ p: 1.5, borderTop: 1, borderColor: 'divider', '& .MuiAutocomplete-root': { minWidth: 0 } }}><GeoPicker value={null} onChange={v => v && navigate(`/ndi/explorer/${encodeURIComponent(ceycode)}/gn/${encodeURIComponent(v.code)}`)} label={t('Change the GN division')} onlyGn /></Box>
          </Rail>
          <Rail title={t('In the classification')}>
            {item.path.map((p, i) => (
              <NavRow key={p.ceycode} depth={i} onClick={() => navigate(`/ndi/explorer/${encodeURIComponent(p.ceycode)}/gn/${encodeURIComponent(gn)}`)}
                caption={[levelText(p.level), p.code, p.source === 'code' && t('from the code')].filter(Boolean).join(' · ')} label={name(p) || p.ceycode}
                title={p.source === 'code' ? t('The master gives no parent here. The place comes from the classification code, which {0} rows share.', [num(p.shared_by)]) : undefined} />
            ))}
            <NavRow depth={item.path.length} current caption={[levelText(item.level), item.code].filter(Boolean).join(' · ')} label={name(item) || item.ceycode} />
          </Rail>
        </Box>

        <Box sx={{ minWidth: 0 }}>
          <Paper variant="outlined" sx={{ p: { xs: 2, md: 2.5 }, mb: 2 }}>
            <Box sx={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 2, '@media (min-width: 1380px)': { gridTemplateColumns: 'minmax(0, 1fr) 300px', gap: 3 } }}>
              <Box sx={{ minWidth: 0 }}>
                <Typography variant="h5" component="h1" sx={{ fontWeight: 600, lineHeight: 1.3 }}>{name(item) || item.ceycode}</Typography>
                {(item.name_si || item.name_ta) && <Typography color="text.secondary" sx={{ mt: 0.5 }}>{[item.name_en, item.name_si, item.name_ta].filter(n => n && n !== name(item)).join('  ·  ')}</Typography>}
                <Stack direction="row" spacing={1} alignItems="center" sx={{ mt: 1.5, mb: 1.5, flexWrap: 'wrap', gap: 1 }}>
                  <Typography variant="body2">{t('In {0}, {1}', [name(g), name({ name_en: g.ds_en, name_si: g.ds_si, name_ta: g.ds_ta })])}</Typography>
                  <Button size="small" component={RouterLink} to={toItem}>{t('See it in every component')}</Button>
                </Stack>
                <Cells cells={[[t('Code'), item.code], [t('Industry code'), item.industry_code], ['CEYCODE', item.ceycode], [t('Source code'), item.source_code],
                  [t('Parent'), item.parent_ceycode], [t('Component'), label(item.section.toLowerCase())], [t('Level'), levelText(item.level)], [t('Status in the master'), stored(item.verification_status)]]} />
              </Box>
              <Box>
                <Typography variant="subtitle2" sx={{ mb: 1 }}>{t('Sources and verification')}</Typography>
                {[
                  [t('Verification'), <Chip key="v" size="small" variant="outlined" color={COLOR[summary.verification] ?? 'default'} label={label(summary.verification)} />],
                  [t('Review'), <Chip key="r" size="small" variant="outlined" color={COLOR[summary.review] ?? 'default'} label={label(summary.review)} />],
                  [t('Recorded'), t('{0} of {1} fields', [num(summary.recorded), num(summary.visible)])],
                  [t('Verified'), t('{0} of {1}', [num(summary.verified), num(summary.recorded)])],
                  [t('Waiting'), [summary.awaiting_source && t('{0} for a source', [num(summary.awaiting_source)]), summary.awaiting_review && t('{0} for review', [num(summary.awaiting_review)]), summary.rejected && t('{0} to correct', [num(summary.rejected)])].filter(Boolean).join(' · ') || '—'],
                  [t('Sources'), data.sources.map(s => s.code).join(', ') || '—'],
                  [t('AI confidence'), data.ai ? <Tooltip key="ai" title={t('Average over {0} approved links that AI first suggested', [num(data.ai.links)])}><span>{pct(Math.round(data.ai.mean_confidence * 100))}</span></Tooltip> : '—'],
                ].map(([k, v]) => (
                  <Stack key={k as string} direction="row" spacing={1.5} alignItems="center" sx={{ py: 0.5, borderTop: 1, borderColor: 'divider' }}>
                    <Typography variant="body2" color="text.secondary" sx={{ width: 120, flexShrink: 0, overflowWrap: 'anywhere' }}>{k}</Typography>
                    <Typography variant="body2" component="div" sx={{ minWidth: 0, fontVariantNumeric: 'tabular-nums' }}>{v}</Typography>
                  </Stack>
                ))}
                <LinearProgress variant="determinate" value={summary.completeness_pct ?? 0} sx={{ mt: 1, height: 6 }} aria-label={t('{0} of the fields are recorded', [pct(summary.completeness_pct ?? 0)])} />
                {summary.restricted > 0 && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 0.5 }}>{t('{0} fields are outside your access.', [num(summary.restricted)])}</Typography>}
              </Box>
            </Box>
          </Paper>

          <Box sx={{ mb: 2 }}>
            <Typography variant="subtitle2" sx={{ mb: 1 }}>{t('Linked to this item')}</Typography>
            <Cells min={104} cells={[
              [label('organisation'), data.linked.organisations, () => navigate(toItem)], [label('person'), data.linked.persons, () => navigate(toItem)], [label('goods'), data.linked.goods, () => navigate(toItem)],
              [label('services'), data.linked.services, () => navigate(toItem)], [label('knowledge'), data.linked.knowledge, () => navigate(toItem)], [label('location'), data.linked.locations, () => navigate(toItem)],
              [t('Projects here'), data.linked.projects], [t('Files'), data.linked.evidence],
            ]} />
          </Box>

          <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(min(100%, 380px), 1fr))', gap: 2 }}>
            {data.sections.map(s => {
              const recorded = s.fields.filter(f => !['not_recorded', 'restricted'].includes(f.state)).length;
              return (
                <Paper key={s.key} variant="outlined" sx={{ display: 'flex', flexDirection: 'column' }}>
                  <Stack direction="row" spacing={1} alignItems="center" sx={{ px: 1.5, py: 1 }}>
                    <Box sx={{ color: 'text.secondary', display: 'flex', '& svg': { fontSize: 20 } }}>{ICON[s.key]}</Box>
                    <Box sx={{ flex: 1, minWidth: 0 }}>
                      <Typography variant="subtitle2" noWrap>{label(s.key, 'item')}</Typography>
                    </Box>
                    <Typography variant="caption" color="text.secondary" sx={{ fontVariantNumeric: 'tabular-nums', flexShrink: 0 }}>{recorded}/{s.fields.length}</Typography>
                  </Stack>
                  {s.components.length > 0 && (
                    <Box sx={{ px: 1.5, pb: 1 }}>
                      {s.own_component ? <Typography variant="caption" color="text.secondary">{t('This item belongs to this component.')}</Typography>
                        : s.links.length === 0 ? <Typography variant="caption" color="text.secondary">{t('No approved link.')}</Typography>
                          : (
                            <Stack direction="row" spacing={0.5} sx={{ flexWrap: 'wrap', gap: 0.5 }}>
                              {s.links.slice(0, 6).map(l => <Chip key={l.ceycode} size="small" variant="outlined" label={name(l) || l.ceycode} onClick={() => navigate(`/ndi/explorer/${encodeURIComponent(l.ceycode)}/gn/${encodeURIComponent(gn)}`)} />)}
                              {s.links.length > 6 && <Chip size="small" label={`+${s.links.length - 6}`} onClick={() => navigate(toItem)} />}
                            </Stack>
                          )}
                    </Box>
                  )}
                  {s.fields.map(f => <FieldRow key={f.key} field={f} title={label(f.key, 'item')} onOpen={() => setOpen(f.key)} />)}
                </Paper>
              );
            })}
          </Box>
        </Box>
      </Box>
      {open && <FieldDialog key={open.f.key} ceycode={item.ceycode} gn={g.gn_code} field={open.f} section={[label(open.s.key, 'item'), name(item), name(g)].join(' · ')}
        onClose={changed => { setOpen(null); if (changed) reload(); }} />}
    </Box>
  );
};
export default ItemDetailPage;
