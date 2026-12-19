import React, { useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import { Alert, Autocomplete, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Link, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { Paged, download, qs, useAction, useNdiApi, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { Empty, ErrorNote, GeoOption, GeoPicker, Loading, Pager, SortCell, StatusChip, day, money, num, useName, useSorter } from '../ui';
import { label, lang, t, today } from '../i18n';
import EvidencePanel from './EvidencePanel';
import { DateField, FormDialog } from './FormDialog';
import { Pick } from './Pick';

export interface WorkItem { work_id: string; work_type: string; parent_id: string | null; name_en: string; name_si: string | null; name_ta: string | null; functional_area: string | null; source_document: string | null; source_pages: string | null; note: string | null }
export interface TaskStart { gn: GeoOption | { code: string; name_en: string; level: 'gn' } | null; work_id?: string; plan_id?: number; project_id?: number; title?: string }
const STATUSES = ['not_started', 'in_progress', 'on_hold', 'completed', 'cancelled'];
const statusOptions = () => STATUSES.map(s => [s, label(s, 'task')] as [string, string]);
const or = (v: unknown) => (v === null || v === undefined ? '' : String(v));
const n = (v: string) => (v === '' ? null : Number(v));
export const workName = (k: any) => ({ name_en: k.work_en, name_si: k.work_si, name_ta: k.work_ta });
const who = (k: any) => [k.responsible_name, k.organization !== k.responsible_name && k.organization].filter(Boolean).join(', ');

/** The activity, action or suggested task that a piece of work belongs to, grouped by process. */
const StepPick: React.FC<{ value: string; error?: string; onChange: (item: WorkItem | null) => void }> = ({ value, error, onChange }) => {
  const name = useName();
  const items = useNdiQuery<WorkItem[]>('/work-items').data ?? [];
  const byId = new Map(items.map(i => [i.work_id, i]));
  const process = (i: WorkItem): WorkItem => (i.work_type === 'process' || !i.parent_id || !byId.has(i.parent_id) ? i : process(byId.get(i.parent_id)!));
  return (
    <Autocomplete size="small" options={items.filter(i => ['activity', 'action', 'task'].includes(i.work_type))} value={byId.get(value) ?? null} groupBy={i => name(process(i))} getOptionLabel={i => name(i)} isOptionEqualToValue={(a, b) => a.work_id === b.work_id}
      renderOption={(props, i) => <li {...props} key={i.work_id}><Box><Typography variant="body2">{name(i)}</Typography><Typography variant="caption" color="text.secondary">{label(i.work_type, 'work')} · {i.work_id}</Typography></Box></li>}
      onChange={(_, v) => onChange(v)} renderInput={p => <TextField {...p} required label={t('Step it belongs to')} error={!!error} helperText={error} />} />
  );
};

/** Gives out a task, or changes what was asked. How far it is has its own place, because the person who has it reports that. */
export const TaskForm: React.FC<{ task?: any; start?: TaskStart; onClose: (saved: boolean) => void }> = ({ task, start, onClose }) => {
  const name = useName();
  const act = useAction();
  const f = act.fields;
  const [gn, setGn] = useState<any>(task ? { level: 'gn', code: task.gn_code, name_en: task.gn_name_en, name_si: task.gn_name_si, name_ta: task.gn_name_ta } : start?.gn ?? null);
  const [v, setV] = useState({
    work_id: task?.work_id ?? start?.work_id ?? '', title: task?.title ?? start?.title ?? '', plan_id: or(task?.plan_id ?? start?.plan_id), project_id: or(task?.project_id ?? start?.project_id),
    person: (task?.responsible_name ?? '') as string, member: '', organization: or(task?.responsible_organization_id), start_date: or(task?.start_date), due_date: or(task?.due_date),
    budget_lkr: or(task?.budget_lkr), beneficiaries: or(task?.beneficiaries), output: or(task?.output), note: or(task?.note), evidence_url: or(task?.evidence_url),
  });
  const set = (patch: Partial<typeof v>) => setV({ ...v, ...patch });
  const area = gn ? qs({ level: 'gn', code: gn.code }) : '';
  const people = useNdiQuery<{ id: number; name: string; organization_id: number; organization: string }[]>(gn ? `/tasks/people${qs({ gn_code: gn.code })}` : null);
  const plans = useNdiQuery<Paged<any>>(gn ? `/plans${area}` : null).data?.data ?? [];
  const projects = useNdiQuery<Paged<any>>(gn ? `/projects${area}` : null).data?.data ?? [];
  const orgs = useNdiQuery<{ organizations: { id: number; name: string }[] }>('/organizations').data?.organizations ?? [];
  const listed = (rows: [string, string][], value: string, title?: string) => (value && !rows.some(([k]) => k === value) ? [...rows, [value, title ?? `#${value}`] as [string, string]] : rows);
  const save = async () => {
    const body = { gn_code: gn?.code, work_id: v.work_id, title: v.title, plan_id: n(v.plan_id), project_id: n(v.project_id), responsible_member_id: n(v.member), responsible_name: v.person || null, responsible_organization_id: n(v.organization),
      start_date: v.start_date || null, due_date: v.due_date || null, budget_lkr: n(v.budget_lkr), beneficiaries: v.beneficiaries || null, output: v.output || null, note: v.note || null, evidence_url: v.evidence_url || null };
    if (await act.run(task ? `/tasks/${task.id}` : '/tasks', task ? 'PUT' : 'POST', body)) onClose(true);
  };
  const text = (key: 'beneficiaries' | 'output' | 'note' | 'evidence_url', title: string, more: object = {}) =>
    <TextField fullWidth size="small" label={title} value={v[key]} error={!!f[key]} helperText={f[key]} onChange={e => set({ [key]: e.target.value })} {...more} />;
  return (
    <FormDialog wide title={task ? t('Change the task') : t('Give out a task')} save={task ? t('Save') : t('Give out')} error={act.error} busy={act.busy} ready={!!gn && !!v.work_id && !!v.title.trim() && !!v.due_date && (!!v.person.trim() || !!v.organization)} onClose={() => onClose(false)} onSave={save}>
      {!task && !start?.gn && <GeoPicker onlyGn value={gn} onChange={x => { setGn(x); set({ plan_id: '', project_id: '', member: '', person: '' }); }} label={t('GN division')} />}
      <StepPick value={v.work_id} error={f.work_id} onChange={i => set({ work_id: i?.work_id ?? '', title: v.title || (i ? name(i) : '') })} />
      <TextField size="small" required label={t('What has to be done')} value={v.title} error={!!f.title} helperText={f.title} onChange={e => set({ title: e.target.value })} />
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
        <Autocomplete freeSolo fullWidth size="small" disabled={!gn} options={people.data ?? []} groupBy={p => p.organization} getOptionLabel={p => (typeof p === 'string' ? p : p.name)} inputValue={v.person}
          renderOption={(props, p) => <li {...props} key={`${p.id}`}>{p.name}</li>}
          onInputChange={(_, person, why) => { if (why !== 'reset') set({ person, member: '' }); }} onChange={(_, p) => { if (p && typeof p !== 'string') set({ person: p.name, member: String(p.id), organization: String(p.organization_id) }); }}
          renderInput={p => <TextField {...p} label={t('Person responsible')} error={!!(f.responsible_name || f.responsible_member_id)} helperText={f.responsible_name || f.responsible_member_id || (v.member ? t('This person will see the task in the Government Portal.') : t('Choose somebody with an account, or type a name.'))} />} />
        <Pick label={t('Organisation responsible')} value={orgs.length ? v.organization : ''} options={orgs.map(o => [String(o.id), o.name] as [string, string])} empty="—" error={f.responsible_organization_id} onChange={organization => set({ organization, member: '' })} />
      </Stack>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
        <DateField label={t('Start')} value={v.start_date} error={f.start_date} onChange={start_date => set({ start_date })} />
        <DateField label={t('Due on')} value={v.due_date} min={v.start_date || undefined} error={f.due_date} onChange={due_date => set({ due_date })} />
        <TextField fullWidth size="small" type="number" label={t('Budget ({0})', ['LKR'])} inputProps={{ min: 0 }} value={v.budget_lkr} error={!!f.budget_lkr} helperText={f.budget_lkr} onChange={e => set({ budget_lkr: e.target.value })} />
      </Stack>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
        <Pick label={t('Village plan')} value={v.plan_id} disabled={!gn || !!start?.plan_id} options={listed(plans.map(p => [String(p.id), `${p.title} (${p.period_start}–${p.period_end})`]), v.plan_id, task?.plan_title)} empty={t('Not part of a plan')} error={f.plan_id} onChange={plan_id => set({ plan_id })} />
        <Pick label={t('Project')} value={v.project_id} disabled={!gn} options={listed(projects.map(p => [String(p.id), p.title]), v.project_id, task?.project_title)} empty={t('Not part of a project')} error={f.project_id} onChange={project_id => set({ project_id })} />
      </Stack>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>{text('beneficiaries', t('Who it is for'))}{text('output', t('What it should produce'))}</Stack>
      {text('note', t('Note'), { multiline: true, minRows: 2 })}
      {task && text('evidence_url', t('Link to the result'), { placeholder: 'https://' })}
    </FormDialog>
  );
};

/** One task: what was asked, how far it is, and the files that show it. */
export const TaskDetail: React.FC<{ id: number; onClose: (changed: boolean) => void }> = ({ id, onClose }) => {
  const name = useName();
  const q = useNdiQuery<{ task: any; evidence: any[] }>(`/tasks/${id}`);
  const act = useAction();
  const [editing, setEditing] = useState(false);
  const [changed, setChanged] = useState(false);
  const [move, setMove] = useState<{ status: string; completed_on: string; note: string; output: string; evidence_url: string } | null>(null);
  const k = q.data?.task;
  const reload = () => { setChanged(true); q.reload(); };
  const rows: [string, React.ReactNode][] = k ? [
    [t('Step'), `${name(workName(k))} (${k.work_id})`], [t('Person responsible'), who(k)], [t('GN division'), `${name({ name_en: k.gn_name_en, name_si: k.gn_name_si, name_ta: k.gn_name_ta })}, ${label(k.ds_en, 'area')}`],
    [t('Dates'), [k.start_date && day(k.start_date), t('due {0}', [day(k.due_date)]), k.completed_on && t('finished {0}', [day(k.completed_on)])].filter(Boolean).join(' · ')],
    [t('Budget'), k.budget_lkr !== null && money(k.budget_lkr)], [t('Who it is for'), k.beneficiaries], [t('What it should produce'), k.output], [t('Note'), k.note],
    [t('Village plan'), k.plan_id && <Link component={RouterLink} to={`/ndi/plans?tab=plans&open=${k.plan_id}`}>{k.plan_title ?? `#${k.plan_id}`}</Link>],
    [t('Project'), k.project_id && <Link component={RouterLink} to={`/ndi/plans?tab=projects&open=${k.project_id}`}>{k.project_title ?? `#${k.project_id}`}</Link>],
    [t('Link to the result'), k.evidence_url && <Link href={k.evidence_url} target="_blank" rel="noopener noreferrer" sx={{ overflowWrap: 'anywhere' }}>{k.evidence_url}</Link>],
    [t('Given out by'), [k.created_by_name, day(k.created_at)].filter(Boolean).join(', ')],
  ] : [];
  const send = async () => {
    if (!move) return;
    const body = { status: move.status, completed_on: move.status === 'completed' ? move.completed_on || null : null, note: move.note || null, output: move.output || null, evidence_url: move.evidence_url || null };
    if (await act.run(`/tasks/${id}/progress`, 'POST', body)) { setMove(null); reload(); }
  };
  return (
    <Dialog open onClose={() => onClose(changed)} fullWidth maxWidth="sm">
      <DialogTitle>{k?.title ?? t('Task')}</DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={q.error} />
        {!k ? !q.error && <Loading /> : (
          <>
            <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5 }}><StatusChip status={k.status} group="task" />{k.overdue && <Typography variant="body2" color="error">{t('Overdue')}</Typography>}</Stack>
            {rows.map(([title, value]) => value && <Stack key={title} direction={{ xs: 'column', sm: 'row' }} spacing={{ sm: 2 }} sx={{ py: 0.75, borderTop: 1, borderColor: 'divider' }}><Typography variant="body2" color="text.secondary" sx={{ width: 170, flexShrink: 0 }}>{title}</Typography><Typography variant="body2" component="div" sx={{ whiteSpace: 'pre-wrap' }}>{value}</Typography></Stack>)}
            {move && (
              <Stack spacing={1.5} sx={{ mt: 2.5 }}>
                <Typography variant="h6" component="h3">{t('How far is it?')}</Typography>
                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                  <Pick label={t('Status')} value={move.status} options={statusOptions()} onChange={status => setMove({ ...move, status })} />
                  {move.status === 'completed' && <DateField label={t('Finished on')} max={today()} value={move.completed_on} error={act.fields.completed_on} onChange={completed_on => setMove({ ...move, completed_on })} />}
                </Stack>
                <TextField size="small" multiline minRows={2} required={['on_hold', 'cancelled'].includes(move.status)} label={['on_hold', 'cancelled'].includes(move.status) ? t('Why it stopped') : t('Note')} value={move.note} error={!!act.fields.note} helperText={act.fields.note} onChange={e => setMove({ ...move, note: e.target.value })} />
                {move.status === 'completed' && <>
                  <TextField size="small" label={t('What it produced')} value={move.output} onChange={e => setMove({ ...move, output: e.target.value })} />
                  <TextField size="small" label={t('Link to the result')} placeholder={'https://'} value={move.evidence_url} error={!!act.fields.evidence_url} helperText={act.fields.evidence_url} onChange={e => setMove({ ...move, evidence_url: e.target.value })} />
                </>}
                <Stack direction="row" spacing={1}><Button variant="contained" disabled={act.busy || (['on_hold', 'cancelled'].includes(move.status) && !move.note.trim())} onClick={send}>{t('Save')}</Button><Button onClick={() => { act.clear(); setMove(null); }}>{t('Cancel')}</Button></Stack>
              </Stack>
            )}
            {act.error && <Alert severity="error" sx={{ mt: 2 }}>{act.error}</Alert>}
            <Typography variant="h6" component="h3" sx={{ mt: 2.5, mb: 0.5 }}>{t('Files')}</Typography>
            <EvidencePanel owner="task" id={id} items={q.data!.evidence} canAdd={k.can_edit && k.status !== 'cancelled'} gnCode={k.gn_code} onChange={reload} />
          </>
        )}
      </DialogContent>
      <DialogActions>
        {k?.can_edit && <Button onClick={() => setEditing(true)}>{t('Change the task')}</Button>}
        {k?.can_update && !move && <Button variant="contained" onClick={() => { act.clear(); setMove({ status: k.status, completed_on: k.completed_on ?? today(), note: '', output: or(k.output), evidence_url: or(k.evidence_url) }); }}>{t('Update progress')}</Button>}
        <Button onClick={() => onClose(changed)}>{t('Close')}</Button>
      </DialogActions>
      {editing && <TaskForm task={k} onClose={saved => { setEditing(false); if (saved) reload(); }} />}
    </Dialog>
  );
};

/** The task register of an area, or with `mine` the tasks of the signed-in person. `?open=` opens one directly. */
const WorkTasks: React.FC<{ params: Record<string, string | number | null | undefined>; gn?: GeoOption | null; mine?: boolean; opened: number | null; open: (id: number | null) => void }> = ({ params, gn, mine, opened, open }) => {
  const me = useMe();
  const name = useName();
  const api = useNdiApi();
  const [filter, setFilter] = useState({ q: '', status: 'open' });
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const [error, setError] = useState('');
  const sorter = useSorter(() => setPage(1));
  const query = { ...params, ...(mine ? { mine: 1 } : {}), ...filter, sort: sorter.sort };
  const list = useNdiQuery<Paged<any> & { counts: { total: number; open: number; overdue: number } }>(`/tasks${qs({ ...query, page })}`);
  const set = (patch: Partial<typeof filter>) => { setFilter({ ...filter, ...patch }); setPage(1); };
  const save = async () => { setError(''); try { await download(await api<Response>(`/tasks/export${qs({ ...query, lang: lang() })}`), 'ndi_tasks.xlsx'); } catch (e) { setError((e as Error).message); } };
  const filtered = !!filter.q || filter.status !== 'open';
  return (
    <>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} sx={{ mb: 2 }}>
        <Box sx={{ minWidth: 190 }}><Pick label={t('Status')} value={filter.status} options={[['open', t('Still to finish')], ['overdue', t('Overdue')], ...statusOptions()]} empty={t('All')} onChange={status => set({ status })} /></Box>
        <TextField size="small" label={t('Search by task or person')} value={filter.q} onChange={e => set({ q: e.target.value })} sx={{ minWidth: 240 }} />
        <Box sx={{ flex: 1 }} />
        {can(me, 'export') && !mine && <Button onClick={save}>{t('Save as Excel')}</Button>}
        {can(me, 'submit') && !mine && <Button variant="contained" onClick={() => setCreating(true)}>{t('Give out a task')}</Button>}
      </Stack>
      <ErrorNote error={list.error || error} />
      {list.loading && !list.data && <Loading />}
      {list.data && (
        <Paper variant="outlined">
          <TableContainer><Table size="small">
            <TableHead><TableRow><SortCell sorter={sorter} id="title">{t('Task')}</SortCell><TableCell>{t('Person responsible')}</TableCell><SortCell sorter={sorter} id="gn">{t('GN division')}</SortCell><SortCell sorter={sorter} id="due">{t('Due on')}</SortCell><SortCell sorter={sorter} id="status">{t('Status')}</SortCell><SortCell sorter={sorter} id="budget" align="right">{t('Budget')}</SortCell></TableRow></TableHead>
            <TableBody>{list.data.data.map(k => (
              <TableRow key={k.id} hover>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => open(k.id)}>{k.title}</Link>{name(workName(k)) !== k.title && <Typography variant="caption" color="text.secondary" component="div">{name(workName(k))}</Typography>}</TableCell>
                <TableCell>{who(k)}</TableCell>
                <TableCell>{name({ name_en: k.gn_name_en, name_si: k.gn_name_si, name_ta: k.gn_name_ta })}<Typography variant="caption" color="text.secondary" component="div">{label(k.ds_en, 'area')}</Typography></TableCell>
                <TableCell sx={{ whiteSpace: 'nowrap' }}>{day(k.due_date)}{k.overdue && <Typography variant="caption" color="error" component="div">{t('Overdue')}</Typography>}</TableCell>
                <TableCell><StatusChip status={k.status} group="task" /></TableCell>
                <TableCell align="right">{money(k.budget_lkr)}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
          {!list.data.data.length && <Empty>{filtered ? t('No task matches.') : mine ? t('No task is waiting for you.') : t('No open tasks in this area. Give out a task to say who does what, and by when.')}</Empty>}
        </Paper>
      )}
      {list.data && list.data.counts.overdue > 0 && filter.status !== 'overdue' && <Typography variant="body2" color="error" sx={{ mt: 1 }}>{t('{0} of these tasks are overdue.', [num(list.data.counts.overdue)])}</Typography>}
      <Pager page={list.data} onPage={setPage} />
      {opened && <TaskDetail id={opened} onClose={changed => { open(null); if (changed) list.reload(); }} />}
      {creating && <TaskForm start={{ gn: gn ?? null }} onClose={saved => { setCreating(false); if (saved) list.reload(); }} />}
    </>
  );
};
export default WorkTasks;
