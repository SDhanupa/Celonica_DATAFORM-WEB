import React, { useState } from 'react';
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack, Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, Typography } from '@mui/material';
import { useAction, useNdiQuery } from '../api';
import { ErrorNote, Loading, StatusChip, day, num, useName } from '../ui';
import { label, t } from '../i18n';
import CdcExtras from './CdcExtras';
import { Complaints, Nominations } from './CdcHearing';
import CdcMeetings from './CdcMeetings';
import CdcMembers from './CdcMembers';

const STATE = { met: ['success.dark', () => t('Met')], not_met: ['error.main', () => t('Not met')], unknown: ['text.secondary', () => t('Not known yet')] } as const;

/** What the official council guideline asks, beside what is recorded. */
const Rules: React.FC<{ rules: any[] }> = ({ rules }) => (
  <>
    <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5, maxWidth: '80ch' }}>{t('Checked against the council guideline PS/DAD/PSS/01/25/G of 10 September 2025. “Not known yet” means the records do not say.')}</Typography>
    <TableContainer><Table size="small">
      <TableHead><TableRow><TableCell>{t('Rule')}</TableCell><TableCell>{t('Result')}</TableCell><TableCell align="right">{t('Recorded')}</TableCell><TableCell align="right">{t('Asked for')}</TableCell><TableCell>{t('Clause')}</TableCell></TableRow></TableHead>
      <TableBody>{rules.map(r => (
        <TableRow key={r.code}>
          <TableCell component="th" scope="row">{label(r.code, 'rule')}</TableCell>
          <TableCell sx={{ color: STATE[r.state as keyof typeof STATE][0], fontWeight: r.state === 'unknown' ? 400 : 600 }}>{STATE[r.state as keyof typeof STATE][1]()}</TableCell>
          <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{r.code === 'term' ? day(r.actual) : typeof r.actual === 'number' ? num(r.actual) : r.actual ?? '—'}</TableCell>
          <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' }}>{r.needed || '—'}</TableCell>
          <TableCell sx={{ whiteSpace: 'nowrap' }}>{r.clause}</TableCell>
        </TableRow>
      ))}</TableBody>
    </Table></TableContainer>
  </>
);

/** One Community Development Council: whether it meets its rules, who sits on it, how it meets and decides, and how people join it or complain about it. */
const CdcDetail: React.FC<{ id: number; onClose: () => void }> = ({ id, onClose }) => {
  const name = useName();
  const { data, error, reload } = useNdiQuery<any>(`/cdcs/${id}`);
  const act = useAction();
  const [tab, setTab] = useState('rules');
  const done = (ok: unknown) => { if (ok) reload(); return !!ok; };
  const part = { id, data, act, done, reload };
  const missed = data?.rules.filter((r: any) => r.state === 'not_met').length;

  return (
    <Dialog open onClose={onClose} fullWidth maxWidth="lg">
      <DialogTitle>{data?.cdc.name ?? t('Community Development Council')}</DialogTitle>
      <DialogContent dividers>
        <ErrorNote error={error} />
        {!data ? !error && <Loading /> : (
          <>
            <Stack direction="row" alignItems="center" sx={{ mb: 1.5, flexWrap: 'wrap', gap: 1 }}>
              <StatusChip status={data.cdc.status} />
              <Typography variant="body2" color="text.secondary">{[name({ name_en: data.cdc.gn_name_en, name_si: data.cdc.gn_name_si, name_ta: data.cdc.gn_name_ta }), label(data.cdc.ds_en, 'area'), label(data.cdc.dis_en, 'area'), data.cdc.established_on ? t('founded {0}', [day(data.cdc.established_on)]) : t('founding date not recorded')].filter(Boolean).join(' · ')}</Typography>
            </Stack>
            <Tabs value={tab} onChange={(_, v) => { act.clear(); setTab(v); }} variant="scrollable" sx={{ mb: 2, borderBottom: 1, borderColor: 'divider' }}>
              <Tab value="rules" label={missed ? t('Rules ({0} not met)', [num(missed)]) : t('Rules')} /><Tab value="members" label={t('Members')} /><Tab value="nominations" label={t('Nominations')} />
              <Tab value="meetings" label={t('Meetings and decisions')} /><Tab value="work" label={t('Proposals and audits')} /><Tab value="complaints" label={t('Complaints')} /><Tab value="links" label={t('Plans and organisations')} />
            </Tabs>
            {act.error && <Alert severity="error" sx={{ mb: 2 }}>{act.error}</Alert>}
            {tab === 'rules' && <Rules rules={data.rules} />}
            {tab === 'members' && <><CdcMembers {...part} /><Box sx={{ mt: 4 }}><CdcExtras {...part} part="subcommittees" /></Box></>}
            {tab === 'nominations' && <Nominations {...part} />}
            {tab === 'meetings' && <><CdcMeetings {...part} /><Box sx={{ mt: 4 }}><CdcExtras {...part} part="decisions" /></Box></>}
            {tab === 'work' && <CdcExtras {...part} part="work" />}
            {tab === 'complaints' && <Complaints {...part} />}
            {tab === 'links' && <CdcExtras {...part} part="links" />}
          </>
        )}
      </DialogContent>
      <DialogActions><Button onClick={onClose}>{t('Close')}</Button></DialogActions>
    </Dialog>
  );
};
export default CdcDetail;
