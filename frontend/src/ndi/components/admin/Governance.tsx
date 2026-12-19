import React, { useState } from 'react';
import { Accordion, AccordionDetails, AccordionSummary, Box, Button, FormControlLabel, Link, Stack, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { ExpandMore } from '@mui/icons-material';
import { LEVEL_LABEL, useAction, useNdiQuery } from '../../api';
import { Empty, ErrorNote, Loading, StatusChip, day, human, num, useName } from '../../ui';
import { stored, t } from '../../i18n';
import EvidencePanel from '../EvidencePanel';
import { DateField, FormDialog } from '../FormDialog';
import { Pick } from '../Pick';

const TYPES = ['circular', 'guideline', 'act', 'gazette', 'policy', 'agreement', 'other'];
/** Blank inputs are sent as "not given". */
const given = (form: Record<string, any>, keys: string[]) => Object.fromEntries(keys.map(k => [k, form[k] === '' || form[k] === undefined ? null : form[k]]));
const DOC = ['code', 'title', 'doc_type', 'issued_by', 'issued_on', 'effective_from', 'effective_to', 'amends_id', 'summary', 'uri', 'status'];
const PROVISION = ['provision_no', 'body', 'geo_level', 'responsible', 'amended_by_id', 'status'];
const filled = (row: any, keys: string[]) => ({ id: row.id, ...Object.fromEntries(keys.map(k => [k, row[k] === null || row[k] === undefined ? '' : String(row[k])])) }) as Record<string, any>;

/** Circulars, guidelines and laws the councils and plans rest on, with their provisions (Proposal §6.2). */
export const Documents: React.FC = () => {
  const q = useNdiQuery<{ documents: any[]; can_edit: boolean }>('/governance-documents');
  const act = useAction();
  const [doc, setDoc] = useState<Record<string, any> | null>(null);
  const [prov, setProv] = useState<Record<string, any> | null>(null);
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const { documents, can_edit } = q.data;
  const done = (ok: unknown) => { if (ok) { setDoc(null); setProv(null); q.reload(); } };
  const all = documents.flatMap(d => d.provisions.map((p: any) => [String(p.id), `${d.code}, ${p.provision_no}`] as [string, string]));
  const field = (form: any, set: (v: any) => void, k: string, title: string, more: object = {}) =>
    <TextField size="small" fullWidth label={title} value={form[k]} error={!!f[k]} helperText={f[k]} onChange={e => set({ ...form, [k]: e.target.value })} {...more} />;
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('A document counts as verified once its issue date is known and its official copy is attached or linked. Positions and provisions rest on verified documents.')}</Typography>
        {can_edit && <Button variant="contained" onClick={() => { act.clear(); setDoc({ ...filled({}, DOC), doc_type: 'circular', status: 'proposed' }); }}>{t('Add a document')}</Button>}
      </Stack>
      {!documents.length && <Empty>{t('No official documents are registered yet. Start with the circular and the guideline that set up the councils.')}</Empty>}
      {documents.map(d => (
        <Accordion key={d.id} variant="outlined" disableGutters square sx={{ mb: 1, '&:before': { display: 'none' } }}>
          <AccordionSummary expandIcon={<ExpandMore />}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={{ sm: 2 }} alignItems={{ sm: 'center' }} sx={{ width: '100%', pr: 2 }}>
              <Box sx={{ flex: 1 }}><Typography sx={{ fontWeight: 600 }}>{stored(d.title)}</Typography><Typography variant="caption" color="text.secondary">{[human(d.doc_type), d.code, d.issued_by, d.issued_on && day(d.issued_on)].filter(Boolean).join(' · ')}</Typography></Box>
              <StatusChip status={d.status} />
            </Stack>
          </AccordionSummary>
          <AccordionDetails>
            {d.summary && <Typography variant="body2" sx={{ mb: 1 }}>{stored(d.summary)}</Typography>}
            <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>
              {[d.effective_from && t('In force from {0}', [day(d.effective_from)]), d.effective_to && t('until {0}', [day(d.effective_to)]), d.amends_code && t('amends {0}', [d.amends_code]), d.verified_by_name && t('checked by {0}', [d.verified_by_name])].filter(Boolean).join(' · ')}
              {d.uri && <> <Link href={d.uri} target="_blank" rel="noopener noreferrer">{t('Open the web address')}</Link></>}
            </Typography>
            {can_edit && <Button size="small" onClick={() => { act.clear(); setDoc(filled(d, DOC)); }}>{t('Change')}</Button>}
            <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Official copy')}</Typography>
            <EvidencePanel owner="governance_document" id={d.id} items={d.files} canAdd={can_edit} onChange={q.reload} />
            <Typography variant="h6" component="h3" sx={{ mt: 2 }}>{t('Provisions')}</Typography>
            {!d.provisions.length && <Typography variant="body2" color="text.secondary">{t('None entered.')}</Typography>}
            {d.provisions.map((p: any) => (
              <Stack key={p.id} direction="row" spacing={1.5} sx={{ py: 1, borderTop: 1, borderColor: 'divider' }}>
                <Typography variant="body2" sx={{ fontWeight: 600, minWidth: 56 }}>{p.provision_no}</Typography>
                <Box sx={{ flex: 1 }}>
                  <Typography variant="body2" sx={{ whiteSpace: 'pre-line' }}>{stored(p.body)}</Typography>
                  <Typography variant="caption" color="text.secondary">{[p.geo_level && LEVEL_LABEL[p.geo_level as keyof typeof LEVEL_LABEL], stored(p.responsible), p.amended_by_no && t('amended by {0}, {1}', [p.amended_by_document, p.amended_by_no])].filter(Boolean).join(' · ')}</Typography>
                </Box>
                <Box><StatusChip status={p.status} /></Box>
                {can_edit && <Box><Button size="small" onClick={() => { act.clear(); setProv({ ...filled(p, PROVISION), document: d.id }); }}>{t('Change')}</Button></Box>}
              </Stack>
            ))}
            {can_edit && <Button size="small" variant="outlined" sx={{ mt: 1 }} onClick={() => { act.clear(); setProv({ ...filled({}, PROVISION), status: 'proposed', document: d.id }); }}>{t('Add a provision')}</Button>}
          </AccordionDetails>
        </Accordion>
      ))}
      {doc && (
        <FormDialog wide title={doc.id ? doc.title : t('Add a document')} error={act.error} busy={act.busy} ready={!!doc.code.trim() && !!doc.title.trim()} onClose={() => setDoc(null)}
          onSave={() => act.run(doc.id ? `/governance-documents/${doc.id}` : '/governance-documents', doc.id ? 'PUT' : 'POST', given(doc, DOC)).then(done)}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>{field(doc, setDoc, 'code', t('Number on the document'))}<Pick label={t('Type')} value={doc.doc_type} options={TYPES} onChange={v => setDoc({ ...doc, doc_type: v })} /></Stack>
          {field(doc, setDoc, 'title', t('Title'))}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>{field(doc, setDoc, 'issued_by', t('Issued by'))}<DateField label={t('Issued on')} value={doc.issued_on} error={f.issued_on} onChange={v => setDoc({ ...doc, issued_on: v })} /></Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}><DateField label={t('In force from')} value={doc.effective_from} error={f.effective_from} onChange={v => setDoc({ ...doc, effective_from: v })} /><DateField label={t('In force until (empty: no end)')} value={doc.effective_to} error={f.effective_to} onChange={v => setDoc({ ...doc, effective_to: v })} /></Stack>
          <Pick label={t('Amends')} value={doc.amends_id} options={documents.filter(d => d.id !== doc.id).map(d => [String(d.id), `${d.code}: ${d.title}`] as [string, string])} empty={t('No other document')} error={f.amends_id} onChange={v => setDoc({ ...doc, amends_id: v })} />
          {field(doc, setDoc, 'summary', t('Summary'), { multiline: true, minRows: 3 })}
          {field(doc, setDoc, 'uri', t('Web address of the official copy'))}
          <Pick label={t('Status')} value={doc.status} options={['proposed', 'verified', 'superseded']} error={f.status} onChange={v => setDoc({ ...doc, status: v })} />
        </FormDialog>
      )}
      {prov && (
        <FormDialog title={prov.id ? t('Provision {0}', [prov.provision_no]) : t('Add a provision')} error={act.error} busy={act.busy} ready={!!prov.provision_no.trim() && !!prov.body.trim()} onClose={() => setProv(null)}
          onSave={() => act.run(`/governance-documents/${prov.document}/provisions${prov.id ? `/${prov.id}` : ''}`, prov.id ? 'PUT' : 'POST', given(prov, PROVISION)).then(done)}>
          {field(prov, setProv, 'provision_no', t('Number of the section or paragraph'))}
          {field(prov, setProv, 'body', t('Text'), { multiline: true, minRows: 4 })}
          <Pick label={t('Applies at')} value={prov.geo_level} options={{ ...LEVEL_LABEL }} empty={t('Not stated')} onChange={v => setProv({ ...prov, geo_level: v })} />
          {field(prov, setProv, 'responsible', t('Who is responsible'))}
          <Pick label={t('Amended by')} value={prov.amended_by_id} options={all.filter(([id]) => id !== String(prov.id))} empty={t('Not amended')} error={f.amended_by_id} onChange={v => setProv({ ...prov, amended_by_id: v })} />
          <Pick label={t('Status')} value={prov.status} options={['proposed', 'verified']} error={f.status} onChange={v => setProv({ ...prov, status: v })} />
        </FormDialog>
      )}
    </Box>
  );
};

const ROLE = ['code', 'name_en', 'name_si', 'name_ta', 'responsibility', 'term_months', 'max_holders', 'member_group', 'source_document_id', 'source_provision', 'status'];

/** Positions of a Community Development Council; they stay proposed until a verified official document names them (Proposal §6.3). */
export const Positions: React.FC = () => {
  const name = useName();
  const q = useNdiQuery<any[]>('/cdc-roles');
  const docs = useNdiQuery<{ documents: any[] }>('/governance-documents').data?.documents ?? [];
  const act = useAction();
  const [form, setForm] = useState<Record<string, any> | null>(null);
  const f = act.fields;
  if (!q.data) return q.error ? <ErrorNote error={q.error} /> : <Loading />;
  const field = (k: string, title: string, more: object = {}) => <TextField size="small" fullWidth label={title} value={form![k]} error={!!f[k]} helperText={f[k]} onChange={e => setForm({ ...form, [k]: e.target.value })} {...more} />;
  return (
    <Box>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ mb: 2 }} alignItems={{ sm: 'center' }}>
        <Typography color="text.secondary" sx={{ flex: 1 }}>{t('Councils choose from these positions when they register members. A position is verified against a verified official document.')}</Typography>
        <Button variant="contained" onClick={() => { act.clear(); setForm({ ...filled({}, ROLE), status: 'proposed', active: true }); }}>{t('New position')}</Button>
      </Stack>
      {!q.data.length && <Empty>{t('No positions yet.')}</Empty>}
      {q.data.length > 0 && <TableContainer><Table size="small">
        <TableHead><TableRow><TableCell>{t('Position')}</TableCell><TableCell>{t('Term')}</TableCell><TableCell align="right">{t('Holders now')}</TableCell><TableCell>{t('Source')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell /></TableRow></TableHead>
        <TableBody>{q.data.map(r => (
          <TableRow key={r.id} hover sx={{ opacity: r.active ? 1 : 0.6 }}>
            <TableCell><Typography variant="body2" sx={{ fontWeight: 600 }}>{name(r)}</Typography><Typography variant="caption" color="text.secondary">{stored(r.responsibility)}{r.active ? '' : ` · ${t('no longer used')}`}</Typography></TableCell>
            <TableCell>{r.term_months ? t('{0} months', [num(r.term_months)]) : '—'}</TableCell>
            <TableCell align="right">{num(r.holders)}</TableCell>
            <TableCell>{[r.source_code, r.source_provision].filter(Boolean).join(', ') || '—'}</TableCell>
            <TableCell><StatusChip status={r.status} /></TableCell>
            <TableCell align="right"><Button size="small" onClick={() => { act.clear(); setForm({ ...filled(r, ROLE), active: !!r.active }); }}>{t('Change')}</Button></TableCell>
          </TableRow>
        ))}</TableBody>
      </Table></TableContainer>}
      {form && (
        <FormDialog title={form.id ? form.name_en : t('New position')} error={act.error} busy={act.busy} ready={!!form.code && !!form.name_en.trim() && !!form.responsibility.trim()} onClose={() => setForm(null)}
          onSave={async () => { if (await act.run(form.id ? `/cdc-roles/${form.id}` : '/cdc-roles', form.id ? 'PUT' : 'POST', { ...given(form, ROLE), active: form.active })) { setForm(null); q.reload(); } }}>
          {field('code', t('Code'), { helperText: f.code ?? t('Capital letters, digits and _'), onChange: (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, code: e.target.value.toUpperCase() }) })}
          {field('name_en', t('Name in English'))}
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>{field('name_si', t('Name in Sinhala'))}{field('name_ta', t('Name in Tamil'))}</Stack>
          {field('responsibility', t('Responsibility'), { multiline: true, minRows: 2 })}
          <Stack direction="row" spacing={1.5}>{field('term_months', t('Term in months'), { type: 'number' })}{field('max_holders', t('Most holders in one council'), { type: 'number' })}</Stack>
          <Pick label={t('Group')} value={form.member_group} options={['executive', 'community', 'strategic']} empty="—" error={f.member_group} onChange={v => setForm({ ...form, member_group: v })} />
          <Pick label={t('Official document')} value={form.source_document_id} options={docs.map(d => [String(d.id), `${d.code}: ${d.title}`] as [string, string])} empty={t('None yet')} error={f.source_document_id} onChange={v => setForm({ ...form, source_document_id: v })} />
          {field('source_provision', t('Section or paragraph'))}
          <Pick label={t('Status')} value={form.status} options={['proposed', 'verified']} error={f.status} onChange={v => setForm({ ...form, status: v })} />
          <FormControlLabel control={<Switch checked={form.active} onChange={e => setForm({ ...form, active: e.target.checked })} />} label={t('Councils can choose this position')} />
        </FormDialog>
      )}
    </Box>
  );
};
