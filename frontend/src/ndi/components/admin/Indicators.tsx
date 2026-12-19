import React, { useState } from 'react';
import { Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, Grid, IconButton, Link, Paper, Stack, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography } from '@mui/material';
import { DeleteOutline } from '@mui/icons-material';
import { Indicator, Option, SECTIONS, optionLabel, useAction, useNdiQuery } from '../../api';
import { AccessChip, Empty, ErrorNote, Loading, human, num, useName } from '../../ui';
import { label, t, texts, unitLabel } from '../../i18n';
import FactorSearch from '../FactorSearch';
import { frameworkOptions, IndicatorPick, Pick } from '../Pick';

const RULES = ['sum', 'count_true', 'mean', 'median', 'weighted_mean', 'ratio', 'distribution', 'none'];
const NUMBERS = ['sort_order', 'min_public_sample', 'numerator_id', 'denominator_id', 'weight_id', 'capital_id', 'pillar_id', 'sdg_indicator_id', 'category_id', 'min_value', 'max_value'];
const OPTION = texts({ value: 'Stored value', label_en: 'English', label_si: 'Sinhala', label_ta: 'Tamil' });
const blank = {
  code: '', name_en: '', name_si: '', name_ta: '', definition: '', unit: '', value_type: 'number', direction: 'neutral', aggregation: 'sum', numerator_id: '', denominator_id: '', weight_id: '', profile_section: '', category_id: '', ceycode: '', capital_id: '', pillar_id: '', sdg_indicator_id: '',
  access_level: 'public', min_public_sample: '1', frequency: 'annual', active: true, question_en: '', question_si: '', question_ta: '', required: false, evidence_required: false, sort_order: '0', min_value: '', max_value: '', condition: '', expected: '', above: '0',
  calculation_method: '', denominator_note: '', disaggregation: '', data_owner: '', verifying_authority: '', options: [] as Record<keyof typeof OPTION, string>[],
};
const parse = (v: any) => (typeof v === 'string' && v ? JSON.parse(v) : v || null);
const toForm = (i: any) => {
  const rule = parse(i.show_if);
  return { ...blank, ...Object.fromEntries(Object.entries(i).filter(([k]) => k in blank).map(([k, v]) => [k, typeof v === 'boolean' ? v : String(v ?? '')])), id: i.id, locked: i.value_type,
    options: ((parse(i.options) ?? []) as Option[]).map(o => ({ value: o.value, label_en: o.label_en, label_si: o.label_si ?? '', label_ta: o.label_ta ?? '' })), condition: rule?.indicator_code ?? '', expected: rule?.equals ?? '', above: String(rule?.above ?? '0') };
};

/** The indicator dictionary (Architecture §4, Appendix 4.5): what is asked, how it is measured, and how GN values add up. */
const Indicators: React.FC = () => {
  const name = useName();
  const [off, setOff] = useState(false);
  const list = useNdiQuery<Indicator[]>(`/indicators${off ? '?all=1' : ''}`);
  const fw = useNdiQuery<any>('/frameworks').data;
  const categories = useNdiQuery<any[]>('/categories');
  const sdg = useNdiQuery<any[]>('/sdg/indicators').data;
  const act = useAction();
  const [q, setQ] = useState('');
  const [section, setSection] = useState('');
  const [form, setForm] = useState<any>(null);
  const f = act.fields;
  const all = list.data ?? [];
  const words = q.trim().toLowerCase();
  const shown = all.filter(i => (!section || (section === 'none' ? !i.profile_section : i.profile_section === section)) && (!words || [i.code, i.name_en, i.name_si, i.name_ta].some(v => v?.toLowerCase().includes(words))));
  const set = (patch: Record<string, unknown>) => setForm({ ...form, ...patch });
  const open = (value: any) => { act.clear(); setForm(value); };

  const parent: any = form && all.find(i => i.code === form.condition);
  const parents = form ? all.filter(i => i.id !== form.id && form.profile_section && i.profile_section === form.profile_section && ['boolean', 'category', 'number', 'percent'].includes(i.value_type)) : [];
  const summed = all.filter(i => i.value_type === 'number' && i.aggregation === 'sum' && i.id !== form?.id);
  const byAmount = !!parent && ['number', 'percent'].includes(parent.value_type);

  const save = async () => {
    const { id, locked, condition, expected, above, ...b } = form; void locked;
    const body: Record<string, unknown> = Object.fromEntries(Object.entries(b).map(([k, v]) => [k, v === '' ? null : NUMBERS.includes(k) ? Number(v) : v]));
    body.options = b.value_type === 'category' && b.options.length ? b.options.map((o: any) => ({ value: o.value.trim(), label_en: o.label_en.trim(), label_si: o.label_si || null, label_ta: o.label_ta || null })) : null;
    body.show_if = !condition ? null : byAmount ? { indicator_code: condition, above: Number(above) } : { indicator_code: condition, equals: expected };
    if (await act.run(id ? `/admin/indicators/${id}` : '/admin/indicators', id ? 'PUT' : 'POST', body)) { setForm(null); list.reload(); categories.reload(); }
  };

  const text = (k: string, title: string, props: any = {}) => <TextField fullWidth size="small" label={title} value={form[k]} error={!!f[k]} {...props} helperText={f[k] ?? props.helperText} onChange={e => set({ [k]: props.upper ? e.target.value.toUpperCase() : e.target.value })} inputProps={props.inputProps} />;
  const toggle = (k: string, title: string) => <FormControlLabel control={<Switch checked={!!form[k]} onChange={e => set({ [k]: e.target.checked })} />} label={title} />;
  const heading = (title: string, note?: string) => <Grid item xs={12}><Typography variant="h6" component="h3" sx={{ mt: 1.5 }}>{title}</Typography>{note && <Typography variant="body2" color="text.secondary">{note}</Typography>}</Grid>;

  return (
    <Box>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ mb: 2 }}>
        <TextField size="small" label={t('Search by name or code')} value={q} onChange={e => setQ(e.target.value)} sx={{ minWidth: 240 }} />
        <Box sx={{ minWidth: 220 }}><Pick label={t('Section')} value={section} options={[...Object.entries(SECTIONS), ['none', t('Not in the questionnaire')]] as [string, string][]} empty={t('All')} onChange={setSection} /></Box>
        <FormControlLabel control={<Switch checked={off} onChange={e => setOff(e.target.checked)} />} label={t('Also the ones switched off')} />
        <Box sx={{ flex: 1 }} />
        <Button variant="contained" onClick={() => open({ ...blank })}>{t('New indicator')}</Button>
      </Stack>
      <ErrorNote error={list.error} />
      {list.loading && !list.data && <Loading />}
      {list.data && (
        <Paper variant="outlined">
          <TableContainer sx={{ maxHeight: '70vh' }}><Table size="small" stickyHeader>
            <TableHead><TableRow><TableCell>{t('Indicator')}</TableCell><TableCell>{t('Section')}</TableCell><TableCell>{t('Kind of answer')}</TableCell><TableCell>{t('How divisions add up')}</TableCell><TableCell>{t('Linked to')}</TableCell></TableRow></TableHead>
            <TableBody>{shown.map(i => (
              <TableRow key={i.id} hover sx={{ opacity: i.active ? 1 : 0.6 }}>
                <TableCell><Link component="button" underline="hover" color="inherit" sx={{ fontWeight: 500, textAlign: 'left' }} onClick={() => open(toForm(i))}>{name(i)}</Link>
                  <Stack direction="row" spacing={1} alignItems="center"><Typography variant="caption" color="text.secondary">{[i.code, unitLabel(i.unit), !i.active && t('switched off')].filter(Boolean).join(' · ')}</Typography><AccessChip level={i.access_level} /></Stack></TableCell>
                <TableCell>{i.profile_section ? SECTIONS[i.profile_section] : '—'}</TableCell>
                <TableCell>{human(i.value_type)}</TableCell>
                <TableCell>{label(i.aggregation, 'rule')}</TableCell>
                <TableCell>{[frameworkOptions(fw?.capitals, 'capital').find(([k]) => k === String(i.capital_id))?.[1], frameworkOptions(fw?.pillars, 'pillar').find(([k]) => k === String(i.pillar_id))?.[1], i.ceycode].filter(Boolean).join(' · ') || '—'}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table></TableContainer>
          {!shown.length && <Empty>{t('Nothing found')}</Empty>}
        </Paper>
      )}
      {list.data && <Typography variant="caption" color="text.secondary" component="div" sx={{ mt: 1 }}>{t('{0} of {1} indicators', [num(shown.length), num(all.length)])}</Typography>}

      {form && (
        <Dialog open onClose={() => setForm(null)} fullWidth maxWidth="md">
          <DialogTitle>{form.id ? form.name_en : t('New indicator')}</DialogTitle>
          <DialogContent dividers>
            <Grid container spacing={1.5}>
              <Grid item xs={12} sm={4}>{text('code', t('Code'), { required: true, upper: true, helperText: t('Capital letters, digits and _ . -') })}</Grid>
              <Grid item xs={12} sm={8}>{text('name_en', t('Name in English'), { required: true })}</Grid>
              <Grid item xs={12} sm={6}>{text('name_si', t('Name in Sinhala'))}</Grid>
              <Grid item xs={12} sm={6}>{text('name_ta', t('Name in Tamil'))}</Grid>
              <Grid item xs={12}>{text('definition', t('Definition'), { multiline: true, minRows: 2 })}</Grid>

              {heading(t('How it is measured'))}
              <Grid item xs={6} sm={4}><Pick label={t('Kind of answer')} value={form.value_type} options={['number', 'percent', 'boolean', 'category', 'text']} error={f.value_type} onChange={v => set({ value_type: v, aggregation: v === 'boolean' ? 'count_true' : v === 'category' ? 'distribution' : v === 'text' ? 'none' : v === 'percent' ? 'ratio' : 'sum' })} /></Grid>
              <Grid item xs={6} sm={4}>{text('unit', t('Unit'), { helperText: t('As listed in the settings, so it is translated') })}</Grid>
              <Grid item xs={12} sm={4}><Pick label={t('How often')} value={form.frequency} options={['annual', 'monthly', 'once']} onChange={v => set({ frequency: v })} /></Grid>
              <Grid item xs={12} sm={6}><Pick label={t('How divisions add up')} group="rule" value={form.aggregation} options={RULES} error={f.aggregation} onChange={v => set({ aggregation: v })} /></Grid>
              <Grid item xs={12} sm={6}><Pick label={t('What is better')} value={form.direction} options={['higher_better', 'lower_better', 'neutral']} onChange={v => set({ direction: v })} /></Grid>
              {form.aggregation === 'ratio' && <>
                <Grid item xs={12} sm={6}><IndicatorPick list={summed} label={t('Part (counted)')} value={form.numerator_id} error={f.numerator_id} onChange={v => set({ numerator_id: v })} /></Grid>
                <Grid item xs={12} sm={6}><IndicatorPick list={summed} label={t('Total (out of)')} value={form.denominator_id} error={f.denominator_id} onChange={v => set({ denominator_id: v })} /></Grid>
              </>}
              {form.aggregation === 'weighted_mean' && <Grid item xs={12}><IndicatorPick list={summed} label={t('Weighted by')} value={form.weight_id} error={f.weight_id} onChange={v => set({ weight_id: v })} /></Grid>}
              {['number', 'percent'].includes(form.value_type) && <>
                <Grid item xs={6} sm={3}>{text('min_value', t('Lowest allowed value'), { type: 'number' })}</Grid>
                <Grid item xs={6} sm={3}>{text('max_value', t('Highest allowed value'), { type: 'number' })}</Grid>
              </>}

              {heading(t('In the Village Resource Profile'), t('An indicator with a section becomes a question of the profile.'))}
              <Grid item xs={12} sm={6}><Pick label={t('Section')} value={form.profile_section} options={SECTIONS} empty={t('Not in the questionnaire')} onChange={v => set({ profile_section: v, category_id: '', condition: '' })} /></Grid>
              <Grid item xs={12} sm={6}><Pick label={t('Heading')} value={categories.data ? form.category_id : ''} disabled={!form.profile_section} options={(categories.data ?? []).filter(c => c.section === form.profile_section).map(c => [String(c.id), c.status === 'awaiting_definition' ? t('{0} (no question yet)', [name(c)]) : name(c)] as [string, string])} empty="—" error={f.category_id} onChange={v => set({ category_id: v })} /></Grid>
              {form.profile_section && <>
                <Grid item xs={12}>{text('question_en', t('Question in English'), { multiline: true })}</Grid>
                <Grid item xs={12} sm={6}>{text('question_si', t('Question in Sinhala'), { multiline: true })}</Grid>
                <Grid item xs={12} sm={6}>{text('question_ta', t('Question in Tamil'), { multiline: true })}</Grid>
                <Grid item xs={12} sm={4}>{text('sort_order', t('Place in the section'), { type: 'number' })}</Grid>
                <Grid item xs={6} sm={4}>{toggle('required', t('Must be answered'))}</Grid>
                <Grid item xs={6} sm={4}>{toggle('evidence_required', t('Needs a file as evidence'))}</Grid>
                <Grid item xs={12} sm={8}><Pick label={t('Ask only after this question')} value={parent ? form.condition : ''} options={parents.map(i => [i.code, name(i)] as [string, string])} empty={t('Always ask')} error={f.show_if} onChange={v => set({ condition: v, expected: '', above: '0' })} /></Grid>
                {parent && <Grid item xs={12} sm={4}>{byAmount ? text('above', t('when it is above'), { type: 'number' })
                  : <Pick label={t('when the answer is')} value={form.expected} options={parent.value_type === 'boolean' ? ['yes', 'no'] : ((parse(parent.options) ?? []) as Option[]).map(o => [o.value, optionLabel(o)] as [string, string])} onChange={v => set({ expected: v })} />}</Grid>}
              </>}

              {form.value_type === 'category' && <>
                {heading(t('Answers to choose from'))}
                <Grid item xs={12}>
                  {f.options && <Typography variant="caption" color="error" component="div">{f.options}</Typography>}
                  {form.options.map((o: any, i: number) => (
                    <Stack key={i} direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ mb: 1 }}>
                      {(Object.keys(OPTION) as (keyof typeof OPTION)[]).map(k => <TextField key={k} fullWidth size="small" label={OPTION[k]} value={o[k]} error={!!f[`options.${i}.${k}`]} helperText={f[`options.${i}.${k}`]} onChange={e => set({ options: form.options.map((x: any, j: number) => (j === i ? { ...x, [k]: e.target.value } : x)) })} />)}
                      <IconButton aria-label={t('Remove')} onClick={() => set({ options: form.options.filter((_: any, j: number) => j !== i) })}><DeleteOutline /></IconButton>
                    </Stack>
                  ))}
                  <Button size="small" onClick={() => set({ options: [...form.options, { value: '', label_en: '', label_si: '', label_ta: '' }] })}>{t('Add an answer')}</Button>
                </Grid>
              </>}

              {heading(t('What it belongs to'))}
              <Grid item xs={12} sm={6}><FactorSearch label={t('Administration factor')} onPick={code => set({ ceycode: code })} /></Grid>
              <Grid item xs={12} sm={6} sx={{ display: 'flex', alignItems: 'center' }}>{form.ceycode ? <Chip label={form.ceycode} onDelete={() => set({ ceycode: '' })} /> : <Typography variant="body2" color="text.secondary">{t('No factor chosen')}</Typography>}{f.ceycode && <Typography variant="caption" color="error">{f.ceycode}</Typography>}</Grid>
              <Grid item xs={12} sm={4}><Pick label={t('Capital')} value={fw ? form.capital_id : ''} options={frameworkOptions(fw?.capitals, 'capital')} empty="—" onChange={v => set({ capital_id: v })} /></Grid>
              <Grid item xs={12} sm={4}><Pick label={t('Pillar')} value={fw ? form.pillar_id : ''} options={frameworkOptions(fw?.pillars, 'pillar')} empty="—" onChange={v => set({ pillar_id: v })} /></Grid>
              <Grid item xs={12} sm={4}><Pick label={t('SDG indicator')} value={sdg ? form.sdg_indicator_id : ''} options={(sdg ?? []).map(x => [String(x.id), `${x.code} · ${String(x.description_en).slice(0, 80)}`] as [string, string])} empty="—" onChange={v => set({ sdg_indicator_id: v })} /></Grid>

              {heading(t('Who may see it'))}
              <Grid item xs={12} sm={4}><Pick label={t('Data class')} value={form.access_level} options={['public', 'internal', 'restricted', 'confidential']} onChange={v => set({ access_level: v })} /></Grid>
              <Grid item xs={12} sm={4}>{text('min_public_sample', t('Fewest divisions to publish'), { type: 'number', helperText: t('With fewer divisions the public sees no figure') })}</Grid>
              <Grid item xs={12} sm={4}>{toggle('active', t('In use'))}</Grid>

              {heading(t('For the data dictionary'))}
              <Grid item xs={12} sm={6}>{text('calculation_method', t('How it is calculated'), { multiline: true })}</Grid>
              <Grid item xs={12} sm={6}>{text('denominator_note', t('What it is a share of'), { multiline: true })}</Grid>
              <Grid item xs={12} sm={4}>{text('disaggregation', t('Broken down by'))}</Grid>
              <Grid item xs={12} sm={4}>{text('data_owner', t('Who owns the data'))}</Grid>
              <Grid item xs={12} sm={4}>{text('verifying_authority', t('Who verifies it'))}</Grid>
            </Grid>
            {form.id && form.locked !== form.value_type && <Alert severity="warning" sx={{ mt: 2 }}>{t('The kind of answer can only change while nobody has answered yet.')}</Alert>}
            {act.error && <Alert severity="error" sx={{ mt: 2 }}>{act.error}</Alert>}
          </DialogContent>
          <DialogActions><Button onClick={() => setForm(null)}>{t('Cancel')}</Button><Button variant="contained" disabled={act.busy || !form.code || !form.name_en.trim() || (!!parent && !byAmount && !form.expected)} onClick={save}>{t('Save')}</Button></DialogActions>
        </Dialog>
      )}
    </Box>
  );
};
export default Indicators;
