import React from 'react';
import { Box, Paper, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';
import { useNdiQuery } from '../api';
import { ErrorNote, Loading, useName } from '../ui';
import { label, lang, t, texts } from '../i18n';
import { WorkItem } from './WorkTasks';

/** What each level means (Type_Definitions of the client's workbook). */
const MEANING = texts({
  programme: 'A wide aim or a programme of policy', project: 'Limited work with a time, a cost, people who benefit and results', process: 'A group of work done in order to reach an aim', activity: 'A main piece of work inside a process that can be managed',
  action: 'One definite thing done to complete an activity', task: 'A unit of work given to a person or group, with responsibility, a due date and a status', output: 'What is produced directly when the work is finished', outcome: 'The lasting change that the output brings',
});

/** The whole list of work steps: what belongs under what, and which document and page it comes from. */
const WorkBreakdown: React.FC = () => {
  const name = useName();
  const q = useNdiQuery<WorkItem[]>('/work-items');
  if (q.error) return <ErrorNote error={q.error} />;
  if (!q.data) return <Loading />;
  const depth = { programme: 0, process: 0, activity: 1, action: 2, task: 3 } as Record<string, number>;
  return (
    <>
      <Typography variant="body2" sx={{ mb: 2, maxWidth: '75ch' }}>{t('How the work of the councils and village plans is divided. Open a village plan and choose Step by step to see how far that village is.')}</Typography>
      <Paper variant="outlined" sx={{ mb: 3 }}>
        <TableContainer><Table size="small">
          <TableHead><TableRow><TableCell>{t('Step')}</TableCell><TableCell>{t('Level')}</TableCell><TableCell>{t('Source')}</TableCell></TableRow></TableHead>
          <TableBody>{q.data.map(i => (
            <TableRow key={i.work_id} hover sx={i.work_type === 'process' ? { bgcolor: 'action.hover' } : undefined}>
              <TableCell sx={{ pl: 2 + depth[i.work_type] * 3 }}><Typography variant="body2" sx={{ fontWeight: depth[i.work_type] ? 400 : 600 }}>{name(i)}</Typography><Typography variant="caption" color="text.secondary">{[i.work_id, lang() === 'si' && i.functional_area].filter(Boolean).join(' · ')}</Typography></TableCell>
              <TableCell>{label(i.work_type, 'work')}</TableCell>
              <TableCell>{i.source_document ? <>{i.source_document}<Typography variant="caption" color="text.secondary" component="div">{t('page {0}', [i.source_pages])}</Typography></> : t('Suggested, not from a document')}</TableCell>
            </TableRow>
          ))}</TableBody>
        </Table></TableContainer>
      </Paper>
      <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('What the levels mean')}</Typography>
      <Box component="dl" sx={{ m: 0, display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '140px 1fr' }, columnGap: 2, rowGap: { xs: 0.25, sm: 1 } }}>
        {(Object.keys(MEANING) as (keyof typeof MEANING)[]).map(k => <React.Fragment key={k}><Typography component="dt" variant="body2" sx={{ fontWeight: 600 }}>{label(k, 'work')}</Typography><Typography component="dd" variant="body2" sx={{ m: 0, mb: { xs: 1, sm: 0 } }}>{MEANING[k]}</Typography></React.Fragment>)}
      </Box>
      <Typography variant="body2" color="text.secondary" sx={{ mt: 2, maxWidth: '75ch' }}>{t('The numbers of the steps are internal to this system. They are not CEYCODEs.')}</Typography>
    </>
  );
};
export default WorkBreakdown;
