import React, { useState } from 'react';
import { Stack } from '@mui/material';
import { SECTIONS, useNdiQuery } from '../api';
import { nameOf, t } from '../i18n';
import { Pick } from './Pick';
import ReportView from './ReportView';

const STATUS = ['verified', 'unverified', 'community_verified', 'officially_verified', 'expert_verified'];

/** The Village Resource Profile as a report, filtered by section, category and verification (UI/UX §11). */
const VillageReport: React.FC<{ gnCode: string; period: string }> = ({ gnCode, period }) => {
  const categories = useNdiQuery<{ id: number; section: string; name_en: string; name_si: string | null; name_ta: string | null }[]>('/categories');
  const [f, setF] = useState({ section: '', category_id: '', status: '' });
  return (
    <>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} className="ndi-noprint" sx={{ mb: 2, maxWidth: 820 }}>
        <Pick label={t('Section')} value={f.section} options={SECTIONS} empty={t('All sections')} onChange={v => setF({ ...f, section: v, category_id: '' })} />
        <Pick label={t('Category')} value={f.category_id} empty={t('All categories')} options={Object.fromEntries((categories.data ?? []).filter(c => !f.section || c.section === f.section).map(c => [String(c.id), nameOf(c)]))} onChange={v => setF({ ...f, category_id: v })} />
        <Pick label={t('Verification')} value={f.status} options={STATUS} empty={t('All')} onChange={v => setF({ ...f, status: v })} />
      </Stack>
      <ReportView kind="village" params={{ id: gnCode, period, ...f }} />
    </>
  );
};
export default VillageReport;
