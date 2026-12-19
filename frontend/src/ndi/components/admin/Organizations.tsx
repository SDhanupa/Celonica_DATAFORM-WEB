import React, { useState } from 'react';
import { Accordion, AccordionDetails, AccordionSummary, Alert, Box, Button, FormControlLabel, Grid, Stack, Switch, TextField, Typography } from '@mui/material';
import { ExpandMore } from '@mui/icons-material';
import { GeoLevel, LEVEL_LABEL, SECTIONS, useAction, useNdiQuery } from '../../api';
import { useMe } from '../../NdiApp';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, StatusChip, day, human, num } from '../../ui';
import { config, label, nameOf, t, today } from '../../i18n';
import FactorSearch from '../FactorSearch';
import { DateField, FormDialog } from '../FormDialog';
import { Pick } from '../Pick';

const TYPES = ['national_agency', 'provincial_council', 'district_secretariat', 'divisional_secretariat', 'gn_office', 'government_institution', 'cdc', 'expert_panel', 'ngo', 'other'];
const CLASSES = ['public', 'internal', 'restricted', 'confidential'];
/** The day before, as the server counts days; a membership or area that ends "now" ended yesterday. */
const yesterday = () => { const d = new Date(); d.setDate(d.getDate() - 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const active = (x: { valid_from: string; valid_to: string | null }) => x.valid_from <= today() && (!x.valid_to || x.valid_to >= today());
const dates = (x: { valid_from: string; valid_to: string | null }) => (x.valid_to ? t('{0} to {1}', [day(x.valid_from), day(x.valid_to)]) : t('since {0}', [day(x.valid_from)]));
const row = { py: 0.75, borderTop: 1, borderColor: 'divider' };

type Form = { kind: 'org'; id?: number; code: string; name: string; org_type: string; active: boolean }
  | { kind: 'member'; org: number; email: string; role: string; valid_from: string; valid_to: string }
  | { kind: 'scope'; org: number; national: boolean; area: GeoOption | null; limit: 'all' | 'factor' | 'group'; group: string; subject: string; subjectName: string; max_access_level: string; valid_from: string; valid_to: string };

/** Who works in NDI, for which organisation, where and on what (Proposal §14, Architecture §6). */
const Organizations: React.FC = () => {
  const me = useMe();
  const q = useNdiQuery<any>('/admin/organizations');
  const act = useAction();
  const [search, setSearch] = useState('');
  const [form, setForm] = useState<Form | null>(null);
  const f = act.fields;
  const roleName = (code: string) => label(code, 'role') === label(code) ? config().roles?.find(r => r.code === code)?.name ?? code : label(code, 'role');
  const open = (value: Form) => { act.clear(); setForm(value); };
  const done = (ok: unknown) => { if (ok) { setForm(null); q.reload(); } };
  if (q.loading && !q.data) return <Loading />;
  if (!q.data) return <ErrorNote error={q.error} />;
  const { organizations, members, scopes, can_manage_scopes: steward } = q.data;
  const words = search.trim().toLowerCase();
  const shown = organizations.filter((o: any) => !words || [o.name, o.code].some((v: string) => v.toLowerCase().includes(words)));

  const save = () => {
    if (form?.kind === 'org') return act.run(form.id ? `/admin/organizations/${form.id}` : '/admin/organizations', form.id ? 'PUT' : 'POST', form.id ? { name: form.name, active: form.active } : { code: form.code, name: form.name, org_type: form.org_type }).then(done);
    if (form?.kind === 'member') return act.run(`/admin/organizations/${form.org}/members`, 'POST', { email: form.email, role: form.role, valid_from: form.valid_from || null, valid_to: form.valid_to || null }).then(done);
    if (form?.kind === 'scope') return act.run(`/admin/organizations/${form.org}/scopes`, 'POST', { geo_level: form.national ? 'national' : form.area!.level, geo_code: form.national ? 'LK' : form.area!.code, subject_prefix: form.limit === 'factor' ? form.subject : null, indicator_group: form.limit === 'group' ? form.group : null, max_access_level: form.max_access_level, valid_from: form.valid_from || null, valid_to: form.valid_to || null }).then(done);
  };

  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} sx={{ mb: 2 }}>
        <TextField size="small" label={t('Search by name or code')} value={search} onChange={e => setSearch(e.target.value)} sx={{ minWidth: 260 }} />
        <Box sx={{ flex: 1 }} />
        {me?.steward && <Button variant="contained" onClick={() => open({ kind: 'org', code: '', name: '', org_type: 'divisional_secretariat', active: true })}>{t('New organisation')}</Button>}
      </Stack>
      {act.error && !form && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
      {!shown.length && <Empty>{organizations.length ? t('Nothing found') : t('No organisations are registered yet.')}</Empty>}
      {shown.map((o: any) => {
        const people = members.filter((m: any) => m.organization_id === o.id);
        const areas = scopes.filter((s: any) => s.organization_id === o.id);
        return (
          <Accordion key={o.id} variant="outlined" disableGutters square defaultExpanded={shown.length === 1} sx={{ mb: 1, '&:before': { display: 'none' }, opacity: o.active ? 1 : 0.7 }}>
            <AccordionSummary expandIcon={<ExpandMore />}>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={{ sm: 2 }} alignItems={{ sm: 'center' }} sx={{ width: '100%', pr: 2 }}>
                <Box sx={{ flex: 1 }}><Typography sx={{ fontWeight: 600 }}>{o.name}</Typography><Typography variant="caption" color="text.secondary">{[o.code, human(o.org_type), !o.active && t('switched off')].filter(Boolean).join(' · ')}</Typography></Box>
                <Typography variant="body2" color="text.secondary">{t('{0} people, {1} areas', [num(people.filter(active).length), num(areas.filter(active).length)])}</Typography>
              </Stack>
            </AccordionSummary>
            <AccordionDetails>
              <Grid container spacing={3}>
                <Grid item xs={12} md={6}>
                  <Typography variant="h6" component="h3">{t('People')}</Typography>
                  {!people.length && <Typography variant="body2" color="text.secondary">{t('Nobody yet.')}</Typography>}
                  {people.map((m: any) => (
                    <Stack key={m.id} direction="row" spacing={1} alignItems="center" sx={{ ...row, opacity: active(m) ? 1 : 0.6 }}>
                      <Box sx={{ flex: 1 }}><Typography variant="body2">{m.display_name ?? m.keycloak_sub}</Typography><Typography variant="caption" color="text.secondary">{roleName(m.role)} · {dates(m)}</Typography></Box>
                      {active(m) && <Button size="small" disabled={act.busy} onClick={() => act.run(`/admin/members/${m.id}`, 'PUT', { valid_from: m.valid_from < yesterday() ? m.valid_from : yesterday(), valid_to: yesterday() }).then(done)}>{t('End')}</Button>}
                    </Stack>
                  ))}
                  <Button size="small" variant="outlined" sx={{ mt: 1 }} onClick={() => open({ kind: 'member', org: o.id, email: '', role: 'contributor', valid_from: today(), valid_to: '' })}>{t('Add a person')}</Button>
                </Grid>
                <Grid item xs={12} md={6}>
                  <Typography variant="h6" component="h3">{t('Where and on what it works')}</Typography>
                  {!areas.length && <Typography variant="body2" color="text.secondary">{t('No area yet, so its people see public data only.')}</Typography>}
                  {areas.map((s: any) => (
                    <Stack key={s.id} direction="row" spacing={1} alignItems="center" sx={{ ...row, opacity: active(s) ? 1 : 0.6 }}>
                      <Box sx={{ flex: 1 }}>
                        <Typography variant="body2">{s.geo_level === 'national' ? t('Whole country') : `${s.geo_name ?? s.geo_code} (${LEVEL_LABEL[s.geo_level as GeoLevel]})`}</Typography>
                        <Typography variant="caption" color="text.secondary">{[s.subject_prefix ? t('{0} and everything below it', [nameOf({ name_en: s.subject_en, name_si: s.subject_si, name_ta: s.subject_ta }) || s.subject_prefix]) : s.indicator_group ? t('indicators of {0}', [human(s.indicator_group)]) : t('all subjects'), t('up to {0}', [human(s.max_access_level).toLowerCase()]), dates(s)].join(' · ')}</Typography>
                      </Box>
                      {active(s) && steward && <Button size="small" disabled={act.busy} onClick={() => act.run(`/admin/scopes/${s.id}/end`, 'POST').then(done)}>{t('End')}</Button>}
                    </Stack>
                  ))}
                  {steward && <Button size="small" variant="outlined" sx={{ mt: 1 }} onClick={() => open({ kind: 'scope', org: o.id, national: false, area: null, limit: 'all', group: 'food_security', subject: '', subjectName: '', max_access_level: 'internal', valid_from: today(), valid_to: '' })}>{t('Add an area')}</Button>}
                </Grid>
                {steward && <Grid item xs={12}><Button size="small" onClick={() => open({ kind: 'org', id: o.id, code: o.code, name: o.name, org_type: o.org_type, active: o.active })}>{t('Change the name or switch it off')}</Button></Grid>}
              </Grid>
            </AccordionDetails>
          </Accordion>
        );
      })}

      {form?.kind === 'org' && (
        <FormDialog title={form.id ? form.name : t('New organisation')} error={act.error} busy={act.busy} ready={!!form.name.trim() && !!form.code} onClose={() => setForm(null)} onSave={save}>
          {!form.id && <TextField size="small" label={t('Code')} value={form.code} error={!!f.code} helperText={f.code ?? t('Capital letters, digits, _ and -')} onChange={e => setForm({ ...form, code: e.target.value.toUpperCase() })} />}
          <TextField size="small" label={t('Name')} value={form.name} error={!!f.name} helperText={f.name} onChange={e => setForm({ ...form, name: e.target.value })} />
          {form.id ? <FormControlLabel control={<Switch checked={form.active} onChange={e => setForm({ ...form, active: e.target.checked })} />} label={t('In use. Switched off, none of its people can work in NDI.')} />
            : <><Pick label={t('Type')} value={form.org_type} options={TYPES} onChange={v => setForm({ ...form, org_type: v })} />
              <Typography variant="caption" color="text.secondary">{t('The type decides how its verifications count: a council verifies for the community, a government office officially, an expert panel as experts.')}</Typography></>}
        </FormDialog>
      )}
      {form?.kind === 'member' && (
        <FormDialog title={t('Add a person')} error={act.error} busy={act.busy} ready={!!form.email} onClose={() => setForm(null)} onSave={save}>
          <TextField size="small" type="email" label={t('E-mail address of their CEYSTEM account')} value={form.email} error={!!f.email} helperText={f.email ?? t('The person must have signed in to CEYSTEM once.')} onChange={e => setForm({ ...form, email: e.target.value })} />
          <Pick label={t('Role')} value={form.role} options={(config().roles ?? []).filter(r => me?.steward || r.code !== 'org_admin').map(r => [r.code, roleName(r.code)] as [string, string])} error={f.role} onChange={v => setForm({ ...form, role: v })} />
          <Stack direction="row" spacing={1.5}><DateField label={t('From')} value={form.valid_from} error={f.valid_from} onChange={v => setForm({ ...form, valid_from: v })} /><DateField label={t('Until (empty: no end)')} value={form.valid_to} error={f.valid_to} onChange={v => setForm({ ...form, valid_to: v })} /></Stack>
        </FormDialog>
      )}
      {form?.kind === 'scope' && (
        <FormDialog title={t('Add an area')} error={act.error} busy={act.busy} ready={(form.national || !!form.area) && (form.limit !== 'factor' || !!form.subject)} onClose={() => setForm(null)} onSave={save}>
          <FormControlLabel control={<Switch checked={form.national} onChange={e => setForm({ ...form, national: e.target.checked })} />} label={t('Whole country')} />
          {!form.national && <GeoPicker value={form.area} label={t('Province, district, DS or GN division')} onChange={v => setForm({ ...form, area: v })} />}
          <Pick label={t('Subjects')} value={form.limit} options={[['all', t('All subjects')], ['factor', t('One factor and everything below it')], ['group', t('One group of indicators')]]} onChange={v => setForm({ ...form, limit: v as 'all' | 'factor' | 'group' })} />
          {form.limit === 'factor' && <FactorSearch label={form.subject ? t('Factor: {0}', [form.subjectName || form.subject]) : t('Find the factor')} onPick={(code, name) => setForm({ ...form, subject: code, subjectName: name })} />}
          {form.limit === 'group' && <Pick label={t('Group of indicators')} value={form.group} options={SECTIONS} error={f.indicator_group} onChange={v => setForm({ ...form, group: v })} />}
          {form.limit !== 'all' && <Typography variant="caption" color="text.secondary">{t('With a limit its people cannot work on plans, councils or village profiles, which concern every subject.')}</Typography>}
          {f.subject_prefix && <Typography variant="caption" color="error">{f.subject_prefix}</Typography>}
          <Pick label={t('Highest data class its people may see')} value={form.max_access_level} options={CLASSES} onChange={v => setForm({ ...form, max_access_level: v })} />
          <Stack direction="row" spacing={1.5}><DateField label={t('From')} value={form.valid_from} error={f.valid_from} onChange={v => setForm({ ...form, valid_from: v })} /><DateField label={t('Until (empty: no end)')} value={form.valid_to} error={f.valid_to} onChange={v => setForm({ ...form, valid_to: v })} /></Stack>
        </FormDialog>
      )}
    </Box>
  );
};
export default Organizations;
