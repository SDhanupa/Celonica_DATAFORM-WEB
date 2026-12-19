import React, { useState } from 'react';
import { Box, Button, Checkbox, FormControlLabel, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { CheckOutlined } from '@mui/icons-material';
import { useAction, useNdiQuery } from '../../api';
import { ErrorNote, Loading, num } from '../../ui';
import { label, stored, t } from '../../i18n';
import { FormDialog } from '../FormDialog';

interface Role { code: string; name: string; description: string; actions: string[]; members: number }
/** A role the system ships with has its name in three languages; one added here has the name it was given. */
export const roleTitle = (r: { code: string; name: string }) => (label(r.code, 'role') === label(r.code) ? r.name : label(r.code, 'role'));

/** Which role may do what (UI/UX §8). Where and on which subjects is set per organisation. */
const Roles: React.FC = () => {
  const q = useNdiQuery<{ permissions: { code: string }[]; roles: Role[] }>('/admin/roles');
  const act = useAction();
  const [form, setForm] = useState<(Omit<Role, 'members'> & { existing: boolean }) | null>(null);
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const { permissions, roles } = q.data;
  const open = (r?: Role) => { act.clear(); setForm(r ? { code: r.code, name: r.name, description: r.description, actions: r.actions, existing: true } : { code: '', name: '', description: '', actions: ['view'], existing: false }); };
  const save = async () => {
    const { existing, code, ...body } = form!;
    if (await act.run(existing ? `/admin/roles/${code}` : '/admin/roles', existing ? 'PUT' : 'POST', existing ? body : { code, ...body })) { setForm(null); q.reload(); }
  };
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('A role says what a person may do. Their organisation’s areas and subjects say where. A change applies at once to everybody with the role.')}</Typography>
        <Button variant="contained" onClick={() => open()}>{t('New role')}</Button>
      </Stack>
      <TableContainer><Table size="small">
        <TableHead><TableRow><TableCell>{t('Role')}</TableCell>{permissions.map(p => <TableCell key={p.code} align="center">{label(p.code, 'permission')}</TableCell>)}<TableCell align="right">{t('People')}</TableCell><TableCell /></TableRow></TableHead>
        <TableBody>{roles.map(r => (
          <TableRow key={r.code} hover>
            <TableCell sx={{ minWidth: 220 }}><Typography variant="body2" sx={{ fontWeight: 600 }}>{roleTitle(r)}</Typography><Typography variant="caption" color="text.secondary">{stored(r.description)}</Typography></TableCell>
            {permissions.map(p => <TableCell key={p.code} align="center">{r.actions.includes(p.code) ? <CheckOutlined fontSize="small" color="primary" titleAccess={label('yes')} /> : <span aria-label={label('no')}>–</span>}</TableCell>)}
            <TableCell align="right">{num(r.members)}</TableCell>
            <TableCell align="right"><Button size="small" onClick={() => open(r)}>{t('Change')}</Button></TableCell>
          </TableRow>
        ))}</TableBody>
      </Table></TableContainer>
      <Typography variant="body2" color="text.secondary" sx={{ mt: 2 }}>{t('Nobody can verify data they entered themselves, whatever their role.')}</Typography>
      {form && (
        <FormDialog title={form.existing ? form.name : t('New role')} error={act.error} busy={act.busy} ready={!!form.name.trim() && !!form.description.trim() && !!form.code} onClose={() => setForm(null)} onSave={save}>
          {!form.existing && <TextField size="small" label={t('Code')} value={form.code} error={!!f.code} helperText={f.code ?? t('Small letters and _, at most 16')} onChange={e => setForm({ ...form, code: e.target.value.toLowerCase() })} />}
          <TextField size="small" label={t('Name')} value={form.name} error={!!f.name} helperText={f.name} onChange={e => setForm({ ...form, name: e.target.value })} />
          <TextField size="small" label={t('Description')} value={form.description} error={!!f.description} helperText={f.description} onChange={e => setForm({ ...form, description: e.target.value })} />
          <Box>{permissions.map(p => (
            <FormControlLabel key={p.code} sx={{ display: 'flex' }} label={label(p.code, 'may')} control={<Checkbox size="small" disabled={p.code === 'view'} checked={form.actions.includes(p.code)}
              onChange={e => setForm({ ...form, actions: e.target.checked ? [...form.actions, p.code] : form.actions.filter(a => a !== p.code) })} />} />
          ))}</Box>
        </FormDialog>
      )}
    </Box>
  );
};
export default Roles;
