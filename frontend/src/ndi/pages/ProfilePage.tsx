import React, { useEffect, useMemo, useState } from 'react';
import {
  Alert, Box, Button, ButtonBase, LinearProgress, MenuItem, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, ToggleButton, ToggleButtonGroup, Typography,
} from '@mui/material';
import { AttachFile } from '@mui/icons-material';
import { Indicator, Option, Paged, SECTIONS, optionLabel, qs, useAction, useNdiQuery } from '../api';
import { can, useMe } from '../NdiApp';
import { Empty, ErrorNote, GeoPicker, Loading, PageHead, Pager, StatusChip, day, human, num, useName } from '../ui';
import { label, labelled, lang, stored as storedText, t, today, unitLabel } from '../i18n';
import { useScope } from '../Scope';
import FeedbackPanel from '../components/FeedbackPanel';
import ObservationDialog from '../components/ObservationDialog';
import { answerText } from '../components/answerText';
import OrganizationRegister from '../components/OrganizationRegister';
import ResourceRegister, { Source } from '../components/ResourceRegister';
import RiskRegister from '../components/RiskRegister';
import VillageReport from '../components/VillageReport';
import { Pick } from '../components/Pick';

interface Question extends Omit<Indicator, 'options'> {
  question_en: string | null; question_si: string | null; question_ta: string | null; required: boolean; sort_order: number; min_value: string | null; max_value: string | null; evidence_required: boolean;
  options: Option[] | null; show_if: { indicator_code: string; equals?: string; above?: number } | null;
}
interface Current { id: number; value_numeric: string | null; value_text: string | null; missing_reason: string | null; status: string; source: string; source_id: number | null; collected_by_name: string | null; lower_bound: string | null; upper_bound: string | null; evidence_count: number }
interface Previous { period: string; value_numeric: string | null; value_text: string | null; missing_reason: string | null }
interface Row { indicator: Question; current: Current | null; previous: Previous | null; can_view: boolean; can_submit: boolean }
interface Profile { id: number; gn_code: string; period: string; life_code: string | null; status: string; submitted_by_name: string | null; submitted_at: string | null; reviewed_by_name: string | null; review_note: string | null }
interface Category { id: number; section: string; name_en: string; name_si: string | null; name_ta: string | null; status: string }
interface ProfileResponse {
  gn: { gn_code: string; name_en: string; name_si: string | null; name_ta: string | null; ds_en: string; dis_en: string }; period: string; categories: Category[];
  rows: Row[]; profile: Profile | null; sources: Source[]; can_submit_profile: boolean; can_review_profile: boolean;
}
interface Answer { value: string; missing_reason: string; lower: string; upper: string }
const NONE: Answer = { value: '', missing_reason: '', lower: '', upper: '' };

const MISSING = labelled(['not_applicable', 'no_data', 'not_collected']);
const METHODS = ['survey', 'field_visit', 'community_meeting', 'administrative_record', 'census'];
const RESPONDENTS = ['household', 'resident', 'farmer', 'community_leader', 'cdc_member', 'gn_officer', 'field_officer', 'institution', 'other'];
// Mirrors VillageProfiles::FLOW on the server; the server re-checks every move.
const REVIEW_TO: Record<string, string[]> = { submitted: ['community_validated', 'verified', 'needs_correction'], community_validated: ['verified', 'needs_correction'], verified: ['needs_correction'] };
const GRID = { xs: '1fr', lg: 'minmax(0, 1fr) 420px 190px' };

/** The value a question has now (unsaved edit first, then the stored answer) in the form the server compares; undefined = unanswered. */
const valueOf = (row: Row | undefined, edit?: Answer): string | null | undefined => {
  if (!row) return undefined;
  if (edit && (edit.value !== '' || edit.missing_reason)) return edit.missing_reason ? null : row.indicator.value_type === 'boolean' ? (edit.value === 'yes' ? '1' : '0') : edit.value;
  const c = row.current;
  if (!c) return undefined;
  if (c.missing_reason) return null;
  return c.value_text ?? (c.value_numeric === null ? null : String(Number(c.value_numeric)));
};
/** The same rule as VillageProfiles::conditionMet: equal to the expected answer, or above the given amount. */
const met = (value: string | null | undefined, rule: NonNullable<Question['show_if']>) => {
  if (value === null || value === undefined) return false;
  if (rule.above !== undefined) return Number(value) > Number(rule.above);
  const expected = String(rule.equals ?? '');
  const e = ['yes', 'true'].includes(expected.toLowerCase()) ? '1' : ['no', 'false'].includes(expected.toLowerCase()) ? '0' : expected;
  return value === e || (e !== '' && value !== '' && !isNaN(Number(e)) && !isNaN(Number(value)) && Number(value) === Number(e));
};
const questionText = (q: Question, fallback: string) => (lang() === 'si' ? q.question_si : lang() === 'ta' ? q.question_ta : null) || q.question_en || fallback;

const Questionnaire: React.FC<{ data: ProfileResponse; gnCode: string; period: string; reload: () => void }> = ({ data, gnCode, period, reload }) => {
  const name = useName();
  const act = useAction();
  const [section, setSection] = useState('');
  const [edits, setEdits] = useState<Record<number, Answer>>({});
  const [meta, setMeta] = useState({ source_id: '' as number | '', source: '', method: 'survey', collected_on: '', respondent_role: '' });
  const [rowErrors, setRowErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const [open, setOpen] = useState<number | null>(null);

  // A saved draft is loaded back into the form so its author keeps editing it.
  useEffect(() => {
    const drafts: Record<number, Answer> = {};
    data.rows.forEach(r => {
      const c = r.current;
      if (c?.status !== 'draft') return;
      drafts[r.indicator.id] = { missing_reason: c.missing_reason ?? '', lower: c.lower_bound === null ? '' : String(Number(c.lower_bound)), upper: c.upper_bound === null ? '' : String(Number(c.upper_bound)),
        value: c.missing_reason ? '' : r.indicator.value_type === 'boolean' ? (Number(c.value_numeric) === 1 ? 'yes' : 'no') : c.value_text ?? (c.value_numeric === null ? '' : String(Number(c.value_numeric))) };
    });
    setEdits(drafts); setRowErrors({});
  }, [data]);

  const byCode = useMemo(() => Object.fromEntries(data.rows.map(r => [r.indicator.code, r])), [data.rows]);
  const applies = (r: Row) => {
    const rule = r.indicator.show_if;
    if (!rule) return true;
    const parent = byCode[rule.indicator_code];
    return met(valueOf(parent, parent ? edits[parent.indicator.id] : undefined), rule);
  };
  const answered = (r: Row) => valueOf(r, edits[r.indicator.id]) !== undefined;
  // Appendix 4 order (the SECTIONS key order), not alphabetical.
  const sections = useMemo(() => {
    const order = Object.keys(SECTIONS);
    return (Array.from(new Set(data.rows.map(r => r.indicator.profile_section).filter(Boolean))) as string[]).sort((a, b) => order.indexOf(a) - order.indexOf(b));
  }, [data.rows]);
  useEffect(() => { if (!section || !sections.includes(section)) setSection(sections[0] ?? ''); }, [sections, section]);

  const live = data.rows.filter(applies);
  const required = live.filter(r => r.indicator.required);
  const requiredDone = required.filter(answered).length;
  const editable = !data.profile || ['draft', 'needs_correction'].includes(data.profile.status);
  const pending = Object.entries(edits).filter(([id, d]) => {
    const row = data.rows.find(r => r.indicator.id === Number(id));
    return row && row.can_submit && applies(row) && (d.value !== '' || d.missing_reason !== '');
  });
  const hasSource = !!meta.source_id || !!meta.source.trim();

  const save = async (draft: boolean) => {
    setNotice(null); setRowErrors({});
    const source = meta.source.trim() || data.sources.find(s => s.id === meta.source_id)?.name || '';
    const result = await act.run<{ saved: number[]; errors: Record<string, string> }>('/observations/batch', 'POST', {
      gn_code: gnCode, period, draft, source, source_id: meta.source_id || null, method: meta.method, collected_on: meta.collected_on || null, respondent_role: meta.respondent_role || null,
      answers: pending.map(([id, d]) => ({ indicator_id: Number(id), value: d.missing_reason ? null : d.value, missing_reason: d.missing_reason || null, lower_bound: d.missing_reason || d.lower === '' ? null : Number(d.lower), upper_bound: d.missing_reason || d.upper === '' ? null : Number(d.upper) })),
    });
    if (!result) return;
    setRowErrors(result.errors);
    const failed = Object.keys(result.errors).length;
    setNotice({ type: failed ? 'error' : 'success', text: [draft ? t('{0} answers saved as draft.', [result.saved.length]) : t('{0} answers published; they now wait for verification.', [result.saved.length]), failed ? t('{0} need correcting, see the notes beside them.', [failed]) : ''].join(' ') });
    reload();
  };

  const input = (row: Row) => {
    const q = row.indicator;
    const d = edits[q.id] ?? NONE;
    const update = (patch: Partial<Answer>) => setEdits({ ...edits, [q.id]: { ...d, ...patch } });
    const off = !row.can_submit || !editable;
    const numeric = q.value_type === 'number' || q.value_type === 'percent';
    const title = q.unit && q.value_type !== 'boolean' ? t('Answer ({0})', [unitLabel(q.unit)]) : t('Answer');
    const estimate = numeric && d.value !== '' && (d.lower !== '' || d.upper !== '');
    return (
      <Box>
        <Box sx={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 1 }}>
          {q.value_type === 'boolean' || (q.value_type === 'category' && q.options) ? (
            <TextField select size="small" label={title} value={d.value} disabled={off || !!d.missing_reason} onChange={e => update({ value: e.target.value })}>
              <MenuItem value="">—</MenuItem>
              {q.value_type === 'boolean' ? ['yes', 'no'].map(v => <MenuItem key={v} value={v}>{label(v)}</MenuItem>) : q.options!.map(o => <MenuItem key={o.value} value={o.value}>{optionLabel(o)}</MenuItem>)}
            </TextField>
          ) : (
            <TextField size="small" label={title} value={d.value} disabled={off || !!d.missing_reason} multiline={q.value_type === 'text'} type={numeric ? 'number' : 'text'}
              inputProps={numeric ? { step: 'any', min: q.min_value ?? (q.value_type === 'percent' ? 0 : undefined), max: q.max_value ?? (q.value_type === 'percent' ? 100 : undefined) } : {}} onChange={e => update({ value: e.target.value })} />
          )}
          <TextField select size="small" label={t('No answer because')} value={d.missing_reason} disabled={off} onChange={e => update({ ...NONE, missing_reason: e.target.value })}>
            <MenuItem value="">—</MenuItem>{Object.entries(MISSING).map(([k, v]) => <MenuItem key={k} value={k}>{v}</MenuItem>)}
          </TextField>
        </Box>
        {estimate && (
          <Box sx={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 1, mt: 1 }}>
            <TextField size="small" type="number" label={t('At least')} inputProps={{ step: 'any' }} value={d.lower} disabled={off} onChange={e => update({ lower: e.target.value })} />
            <TextField size="small" type="number" label={t('At most')} inputProps={{ step: 'any' }} value={d.upper} disabled={off} onChange={e => update({ upper: e.target.value })} />
          </Box>
        )}
        {numeric && !off && d.value !== '' && !estimate && <Button size="small" sx={{ px: 0, minHeight: 28 }} onClick={() => update({ lower: d.value, upper: d.value })}>{t('This is an estimate')}</Button>}
      </Box>
    );
  };

  const stored = (row: Row) => {
    const c = row.current;
    const before = row.previous && <Typography variant="caption" color="text.secondary" component="div">{t('{0}: {1}', [row.previous.period, answerText(row.previous, row.indicator)])}</Typography>;
    if (!c) return <Box><Typography variant="body2" color="text.secondary">{row.can_view ? t('Not answered') : human('restricted')}</Typography>{before}</Box>;
    return (
      <Stack spacing={0.5} alignItems="flex-start">
        <Typography variant="body2" sx={{ fontVariantNumeric: 'tabular-nums' }}>{answerText(c, row.indicator)}</Typography>
        <StatusChip status={c.status} />
        {before}
        {c.status !== 'draft' && <Button size="small" startIcon={<AttachFile fontSize="small" />} sx={{ px: 0, minHeight: 28 }} onClick={() => setOpen(c.id)}>{c.evidence_count ? t('{0} files', [num(c.evidence_count)]) : t('Details and files')}</Button>}
      </Stack>
    );
  };

  if (!data.rows.length) return <Box sx={{ p: 3 }}><Alert severity="info">{t('The questionnaire is empty. The data steward adds questions under Administration, Indicators.')}</Alert></Box>;
  const rows = live.filter(r => r.indicator.profile_section === section);
  // The headings of the proposal's questionnaire, in its order; a heading without questions says so instead of disappearing.
  const groups: { category: Category | null; rows: Row[] }[] = data.categories.filter(c => c.section === section).map(c => ({ category: c, rows: rows.filter(r => r.indicator.category_id === c.id) }))
    .filter(g => g.rows.length || g.category.status === 'awaiting_definition');
  const loose = rows.filter(r => !r.indicator.category_id);
  if (loose.length) groups.push({ category: null, rows: loose });
  const reason = (q: Question) => {
    const parent = q.show_if && byCode[q.show_if.indicator_code];
    return parent ? t('Asked because of your answer to "{0}".', [name(parent.indicator)]) : '';
  };

  return (
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '232px minmax(0, 1fr)' } }}>
      {/* Section rail: where you are and how much is left, per section. */}
      <Box component="nav" aria-label={t('Sections of the questionnaire')} sx={{ borderRight: { md: 1 }, borderBottom: { xs: 1, md: 0 }, borderColor: { xs: 'divider', md: 'divider' }, py: 1.5 }}>
        <Box sx={{ px: 2, pb: 1.5 }}>
          <Typography variant="body2" sx={{ fontWeight: 600 }}>{t('{0} of {1} answered', [num(live.filter(answered).length), num(live.length)])}</Typography>
          <LinearProgress variant="determinate" value={live.length ? (live.filter(answered).length / live.length) * 100 : 0} sx={{ mt: 0.75, mb: 0.5 }} aria-label={t('Questions answered')} />
          <Typography variant="caption" color="text.secondary">{required.length ? t('{0} of {1} required questions', [requiredDone, required.length]) : t('No question is required')}</Typography>
        </Box>
        {sections.map(s => {
          const inSection = live.filter(r => r.indicator.profile_section === s);
          const done = inSection.filter(answered).length;
          const on = s === section;
          return (
            <ButtonBase key={s} onClick={() => setSection(s)} aria-current={on ? 'true' : undefined}
              sx={{ width: '100%', justifyContent: 'space-between', px: 2, py: 1, textAlign: 'left', bgcolor: on ? 'primary.light' : 'transparent', '&:hover': { bgcolor: on ? 'primary.light' : 'action.hover' }, '&.Mui-focusVisible': { outline: 2, outlineColor: 'primary.main', outlineOffset: -2 } }}>
              <Typography variant="body2" sx={{ fontWeight: on ? 600 : 400, color: on ? 'primary.dark' : 'text.primary' }}>{SECTIONS[s] ?? s}</Typography>
              <Typography variant="caption" sx={{ ml: 1, fontVariantNumeric: 'tabular-nums', color: done === inSection.length ? 'primary.dark' : 'text.secondary' }}>{done}/{inSection.length}</Typography>
            </ButtonBase>
          );
        })}
      </Box>

      <Box sx={{ minWidth: 0, display: 'flex', flexDirection: 'column' }}>
        {!editable && <Alert severity="info" sx={{ border: 0, borderBottom: 1, borderColor: 'divider' }}>{t('This profile is closed for changes: {0}. A reviewer can send it back for correction.', [human(data.profile!.status)])}</Alert>}
        {editable && (
          <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr 1fr', lg: '1.2fr 1.3fr 0.9fr 0.9fr 0.9fr' }, gap: 1.25, px: 2, py: 1.75, borderBottom: 1, borderColor: 'divider', bgcolor: 'grey.50' }}>
            <Pick label={t('Source')} value={String(meta.source_id)} options={Object.fromEntries(data.sources.map(s => [String(s.id), s.name]))} empty={t('Other (describe)')} onChange={v => setMeta({ ...meta, source_id: v ? Number(v) : '' })} />
            <TextField fullWidth size="small" label={meta.source_id ? t('Detail (optional)') : t('Describe the source')} required={!meta.source_id} placeholder={t('for example GN office register 2026')} value={meta.source} onChange={e => setMeta({ ...meta, source: e.target.value })} />
            <Pick label={t('How it was collected')} value={meta.method} options={METHODS} onChange={v => setMeta({ ...meta, method: v })} />
            <Pick label={t('Answered by')} value={meta.respondent_role} options={RESPONDENTS} empty="—" onChange={v => setMeta({ ...meta, respondent_role: v })} />
            <TextField fullWidth size="small" type="date" label={t('Collected on')} InputLabelProps={{ shrink: true }} inputProps={{ max: today() }} value={meta.collected_on} onChange={e => setMeta({ ...meta, collected_on: e.target.value })} />
          </Box>
        )}

        <Box sx={{ display: { xs: 'none', lg: 'grid' }, gridTemplateColumns: GRID, gap: 2, px: 2, py: 1, borderBottom: 1, borderColor: 'divider' }}>
          {[t('Question'), t('Your answer'), t('Stored')].map(h => <Typography key={h} variant="caption" color="text.secondary" sx={{ fontWeight: 500 }}>{h}</Typography>)}
        </Box>
        <Box sx={{ flex: 1 }}>
          {groups.map(g => (
            <Box key={g.category?.id ?? 'other'} component="section">
              {g.category && <Typography component="h3" variant="body2" sx={{ px: 2, py: 1, fontWeight: 600, bgcolor: 'grey.50', borderBottom: 1, borderColor: 'divider' }}>{name(g.category)}</Typography>}
              {!g.rows.length && <Typography variant="body2" color="text.secondary" sx={{ px: 2, py: 1.5, borderBottom: 1, borderColor: 'divider' }}>{t('The questionnaire names this heading but its questions have not been defined yet.')}</Typography>}
              {g.rows.map(row => (
                <Box key={row.indicator.id} sx={{ display: 'grid', gridTemplateColumns: GRID, gap: { xs: 1.25, lg: 2 }, alignItems: 'start', px: 2, py: 1.5, borderBottom: 1, borderColor: 'divider' }}>
                  <Box sx={{ minWidth: 0 }}>
                    <Typography variant="body2" sx={{ fontWeight: 500 }}>{questionText(row.indicator, name(row.indicator))}{row.indicator.required && <Typography component="span" color="error.main" aria-label={t('required')}> *</Typography>}</Typography>
                    <Typography variant="caption" color="text.secondary" component="div">
                      {[storedText(row.indicator.definition), reason(row.indicator), row.indicator.evidence_required && t('Needs a supporting file before official verification.'), !row.can_submit && t('Outside what you may enter.')].filter(Boolean).join(' ')}
                    </Typography>
                  </Box>
                  <Box>{input(row)}{rowErrors[row.indicator.id] && <Typography variant="caption" color="error" component="div" role="alert" sx={{ mt: 0.5 }}>{rowErrors[row.indicator.id]}</Typography>}</Box>
                  <Box>{stored(row)}</Box>
                </Box>
              ))}
            </Box>
          ))}
        </Box>

        {(notice || act.error) && <Alert severity={act.error ? 'error' : notice!.type} sx={{ border: 0, borderTop: 1, borderColor: 'divider' }}>{act.error || notice!.text}</Alert>}
        {editable && (
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }}
            sx={{ position: 'sticky', bottom: 0, zIndex: 2, px: 2, py: 1.25, borderTop: 1, borderColor: 'divider', bgcolor: 'background.paper' }}>
            <Typography variant="body2" color="text.secondary" sx={{ flex: 1 }}>{!pending.length ? t('No unsaved answers') : hasSource ? t('{0} answers not saved yet', [pending.length]) : t('{0} answers not saved yet. Choose a source first.', [pending.length])}</Typography>
            <Button variant="outlined" disabled={act.busy || !pending.length || !hasSource} onClick={() => save(true)}>{t('Save draft')}</Button>
            <Button variant="contained" disableElevation disabled={act.busy || !pending.length || !hasSource} onClick={() => save(false)}>{t('Save and publish')}</Button>
          </Stack>
        )}
      </Box>
      {open && <ObservationDialog id={open} onClose={changed => { setOpen(null); if (changed) reload(); }} />}
    </Box>
  );
};

/** One-line profile state: who it belongs to, where it is in the review flow, and the next action. */
const ProfileStatus: React.FC<{ data: ProfileResponse; gnCode: string; period: string; reload: () => void }> = ({ data, gnCode, period, reload }) => {
  const name = useName();
  const act = useAction();
  const p = data.profile;
  const [life, setLife] = useState(p?.life_code ?? '');
  const [note, setNote] = useState('');
  useEffect(() => setLife(p?.life_code ?? ''), [p?.life_code]);
  const open = async () => { if (await act.run('/profiles', 'POST', { gn_code: gnCode, period, life_code: life.trim() || null })) reload(); };
  const submit = async () => { if (p && await act.run(`/profiles/${p.id}/submit`, 'POST')) reload(); };
  const review = async (status: string) => { if (p && await act.run(`/profiles/${p.id}/review`, 'POST', { status, note: note || null })) { setNote(''); reload(); } };
  const reviewable = p && data.can_review_profile ? REVIEW_TO[p.status] ?? [] : [];
  const meta = [`${label(data.gn.ds_en, 'area')}, ${label(data.gn.dis_en, 'area')}`, period, p?.submitted_at && t('submitted by {0}, {1}', [p.submitted_by_name ?? '—', day(p.submitted_at)])].filter(Boolean).join(' · ');

  return (
    <Box sx={{ py: 2, borderBottom: 1, borderColor: 'divider' }}>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} alignItems={{ md: 'center' }}>
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Stack direction="row" spacing={1.25} alignItems="center">
            <Typography variant="h5" component="h2" noWrap>{name(data.gn)}</Typography>
            {p ? <StatusChip status={p.status} /> : <Typography variant="body2" color="text.secondary">{t('not started')}</Typography>}
          </Stack>
          <Typography variant="body2" color="text.secondary" sx={{ mt: 0.25 }}>{meta}</Typography>
          {p?.review_note && <Typography variant="body2" sx={{ mt: 0.5 }}>{t('Reviewer {0}: {1}', [p.reviewed_by_name ?? '—', p.review_note])}</Typography>}
        </Box>
        {data.can_submit_profile && (
          <Stack direction="row" spacing={1} alignItems="center" sx={{ flexWrap: 'wrap', rowGap: 1 }}>
            <TextField size="small" label={t('LIFe code')} value={life} error={!!act.fields.life_code} helperText={act.fields.life_code} onChange={e => setLife(e.target.value)} sx={{ width: 150 }} />
            {(!p || life !== (p.life_code ?? '')) && <Button variant={p ? 'outlined' : 'contained'} disableElevation disabled={act.busy} onClick={open}>{p ? t('Save LIFe code') : t('Start the profile')}</Button>}
            {p && ['draft', 'needs_correction'].includes(p.status) && <Button variant="contained" disableElevation disabled={act.busy} onClick={submit}>{t('Submit for review')}</Button>}
          </Stack>
        )}
      </Stack>
      {reviewable.length > 0 && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mt: 1.5 }}>
          <TextField size="small" fullWidth label={t('Note (needed to send it back)')} value={note} onChange={e => setNote(e.target.value)} />
          {reviewable.filter(s => s !== 'needs_correction').map(s => <Button key={s} variant="contained" disableElevation sx={{ whiteSpace: 'nowrap' }} disabled={act.busy} onClick={() => review(s)}>{t('Mark as: {0}', [human(s)])}</Button>)}
          <Button variant="outlined" color="error" sx={{ whiteSpace: 'nowrap' }} disabled={act.busy || !note.trim()} onClick={() => review('needs_correction')}>{t('Send back')}</Button>
        </Stack>
      )}
      {act.error && <Alert severity="error" sx={{ mt: 1.5 }}>{act.error}</Alert>}
    </Box>
  );
};

/** Profiles waiting for the caller's review, oldest submission first. */
const ReviewQueue: React.FC<{ onOpen: (gnCode: string, period: string) => void }> = ({ onOpen }) => {
  const name = useName();
  const scope = useScope();
  const [status, setStatus] = useState('submitted');
  const [page, setPage] = useState(1);
  const list = useNdiQuery<Paged<any>>(`/profiles${qs({ ...scope.params, status, page })}`);
  return (
    <Box sx={{ border: 1, borderColor: 'divider', bgcolor: 'background.paper' }}>
      <Box sx={{ px: 2, py: 1.5, borderBottom: 1, borderColor: 'divider', maxWidth: 300 }}>
        <Pick label={t('Status')} value={status} options={['submitted', 'community_validated', 'needs_correction', 'verified', 'draft']} onChange={v => { setStatus(v); setPage(1); }} />
      </Box>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && !list.data.data.length && <Empty>{t('No profiles with this status in the area you chose.')}</Empty>}
      {!!list.data?.data.length && (
        <TableContainer>
          <Table size="small">
            <TableHead><TableRow><TableCell>{t('GN division')}</TableCell><TableCell>{t('Period')}</TableCell><TableCell align="right">{t('Answers')}</TableCell><TableCell>{t('Submitted by')}</TableCell><TableCell>{t('Status')}</TableCell><TableCell /></TableRow></TableHead>
            <TableBody>
              {list.data.data.map(p => (
                <TableRow key={p.id} hover>
                  <TableCell><Typography variant="body2" sx={{ fontWeight: 500 }}>{name({ name_en: p.gn_name_en, name_si: p.gn_name_si, name_ta: p.gn_name_ta })}</Typography><Typography variant="caption" color="text.secondary">{[`${label(p.ds_en, 'area')}, ${label(p.dis_en, 'area')}`, p.open_feedback > 0 && t('{0} comments to answer', [num(p.open_feedback)])].filter(Boolean).join(' · ')}</Typography></TableCell>
                  <TableCell>{p.period}</TableCell>
                  <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{num(p.answers)}</TableCell>
                  <TableCell>{p.submitted_by_name ?? '—'}</TableCell>
                  <TableCell><StatusChip status={p.status} /></TableCell>
                  <TableCell align="right"><Button size="small" onClick={() => onOpen(p.gn_code, p.period)}>{p.can_review ? t('Review') : t('Open')}</Button></TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </TableContainer>
      )}
      <Box sx={{ px: 2, pb: 1 }}><Pager page={list.data} onPage={setPage} /></Box>
    </Box>
  );
};

const ProfilePage: React.FC = () => {
  const me = useMe();
  const scope = useScope();
  const [view, setView] = useState<'workspace' | 'queue'>('workspace');
  const [tab, setTab] = useState(() => (new URLSearchParams(window.location.search).get('tab') === 'risks' ? 'risks' : 'questions'));
  const [period, setPeriod] = useState(String(new Date().getFullYear()));
  const gn = scope.level === 'gn' ? scope.code : null;
  const validPeriod = /^\d{4}(-(0[1-9]|1[0-2]))?$/.test(period);
  const profile = useNdiQuery<ProfileResponse>(gn && validPeriod ? `/profile${qs({ gn_code: gn, period })}` : null);

  return (
    <Box>
      <PageHead title={t('Village Resource Profile')} note={t('One profile for each GN division and period: questions, resources, organisations and risks.')}>
        <TextField size="small" label={t('Period')} value={period} onChange={e => setPeriod(e.target.value)} error={!validPeriod} helperText={validPeriod ? undefined : t('2026 or 2026-05')} sx={{ width: 120 }} />
        {can(me, 'verify') && (
          <ToggleButtonGroup size="small" exclusive value={view} onChange={(_, v) => v && setView(v)} aria-label={t('View')}>
            <ToggleButton value="workspace">{t('Workspace')}</ToggleButton><ToggleButton value="queue">{t('To review')}</ToggleButton>
          </ToggleButtonGroup>
        )}
      </PageHead>

      {view === 'queue' ? <ReviewQueue onOpen={(code, p) => { scope.setArea('gn', code); setPeriod(p); setView('workspace'); setTab('questions'); }} /> : (
        <>
          {!gn && (
            <Box sx={{ py: 5, px: 3, border: 1, borderColor: 'divider', bgcolor: 'background.paper', display: 'grid', justifyItems: 'center', gap: 1.5 }}>
              <Typography sx={{ fontWeight: 500 }}>{t('Choose the GN division you are recording')}</Typography>
              <Box sx={{ width: 'min(420px, 100%)' }}><GeoPicker onlyGn value={null} label={t('GN division')} onChange={v => v && scope.setArea('gn', v.code)} /></Box>
            </Box>
          )}
          <ErrorNote error={profile.error} />
          {profile.loading && !profile.data && <Loading />}
          {profile.data && gn && (
            <>
              <ProfileStatus data={profile.data} gnCode={gn} period={period} reload={profile.reload} />
              <Box sx={{ mt: 2, border: 1, borderColor: 'divider', bgcolor: 'background.paper' }}>
                <Tabs value={tab} onChange={(_, v) => setTab(v)} variant="scrollable" sx={{ px: 1, borderBottom: 1, borderColor: 'divider' }}>
                  <Tab value="questions" label={t('Questionnaire')} /><Tab value="assets" label={t('Resources')} /><Tab value="organizations" label={t('Organisations')} /><Tab value="risks" label={t('Risks')} />
                  <Tab value="feedback" label={t('Community validation')} disabled={!profile.data.profile} /><Tab value="report" label={t('Report')} />
                </Tabs>
                {tab === 'questions' && <Questionnaire data={profile.data} gnCode={gn} period={period} reload={profile.reload} />}
                {tab !== 'questions' && (
                  <Box sx={{ p: { xs: 1.5, md: 2.5 } }}>
                    {tab === 'assets' && <ResourceRegister gnCode={gn} sources={profile.data.sources} canAdd={profile.data.can_submit_profile} />}
                    {tab === 'organizations' && <OrganizationRegister gnCode={gn} sources={profile.data.sources} canAdd={profile.data.can_submit_profile} />}
                    {tab === 'risks' && <RiskRegister gnCode={gn} period={period} sources={profile.data.sources} canAdd={profile.data.can_submit_profile} />}
                    {tab === 'feedback' && profile.data.profile && <FeedbackPanel target="profile" id={profile.data.profile.id} />}
                    {tab === 'report' && <VillageReport gnCode={gn} period={period} />}
                  </Box>
                )}
              </Box>
            </>
          )}
        </>
      )}
    </Box>
  );
};
export default ProfilePage;
