import React from 'react';
import { useSearchParams } from 'react-router-dom';
import { Alert, Box, List, ListItemButton, ListItemText, ListSubheader, MenuItem, TextField, Typography } from '@mui/material';
import { useMe } from '../NdiApp';
import { Loading, PageHead } from '../ui';
import { t } from '../i18n';
import { DataSources, QualityFlags } from '../components/AdminExtras';
import Frameworks from '../components/admin/Frameworks';
import { Documents, Positions } from '../components/admin/Governance';
import Indicators from '../components/admin/Indicators';
import Mappings from '../components/admin/Mappings';
import Pictures from '../components/admin/Pictures';
import Organizations from '../components/admin/Organizations';
import { Agreements, CalculationRules, PilotAreas } from '../components/admin/Programme';
import Proposals from '../components/admin/Proposals';
import Roles from '../components/admin/Roles';
import Settings from '../components/admin/Settings';
import { AuditLog, SystemHealth } from '../components/admin/System';
import { SupportList } from '../components/Support';

type Item = { key: string; title: string; show: boolean; screen: React.ReactElement };

/** Administration, one job per entry; everybody sees only what their permissions let them use. */
const AdminPage: React.FC = () => {
  const me = useMe();
  const [params, setParams] = useSearchParams();
  if (!me) return <Loading />;
  const steward = me.steward;
  const may = (action: string) => steward || me.actions.includes(action);
  const groups: { title: string; items: Item[] }[] = [
    { title: t('Data'), items: [
      { key: 'indicators', title: t('Indicators'), show: steward, screen: <Indicators /> },
      { key: 'rules', title: t('Calculation rules'), show: steward, screen: <CalculationRules /> },
      { key: 'flags', title: t('Quality flags'), show: may('verify'), screen: <QualityFlags /> },
      { key: 'sources', title: t('Data sources'), show: steward, screen: <DataSources /> },
    ] },
    { title: t('Classification'), items: [
      { key: 'mappings', title: t('Links to review'), show: may('propose'), screen: <Mappings steward={steward} /> },
      { key: 'pictures', title: t('Pictures to check'), show: steward, screen: <Pictures /> },
      { key: 'proposals', title: t('Proposed items'), show: may('propose'), screen: <Proposals /> },
      { key: 'frameworks', title: t('Capitals and Pillars'), show: steward, screen: <Frameworks /> },
    ] },
    { title: t('People and access'), items: [
      { key: 'orgs', title: t('Organisations'), show: may('manage'), screen: <Organizations /> },
      { key: 'roles', title: t('Roles'), show: steward, screen: <Roles /> },
      { key: 'support', title: t('Help requests'), show: may('manage'), screen: <SupportList box="desk" /> },
    ] },
    { title: t('Official basis'), items: [
      { key: 'documents', title: t('Official documents'), show: steward, screen: <Documents /> },
      { key: 'agreements', title: t('Data-sharing agreements'), show: steward, screen: <Agreements /> },
      { key: 'pilot', title: t('Pilot areas'), show: steward, screen: <PilotAreas /> },
      { key: 'positions', title: t('Council positions'), show: steward, screen: <Positions /> },
    ] },
    { title: t('System'), items: [
      { key: 'settings', title: t('Settings'), show: steward, screen: <Settings /> },
      { key: 'system', title: t('Health and jobs'), show: steward, screen: <SystemHealth /> },
      { key: 'audit', title: t('Audit log'), show: steward, screen: <AuditLog /> },
    ] },
  ].map(g => ({ ...g, items: g.items.filter(i => i.show) })).filter(g => g.items.length);
  const items = groups.flatMap(g => g.items);
  if (!items.length) return <Alert severity="info">{t('Your role has no administration tasks.')}</Alert>;
  const current = items.find(i => i.key === params.get('tab')) ?? items[0];
  const open = (key: string) => setParams({ tab: key });
  return (
    <Box>
      <PageHead title={current.title} crumbs={[[t('Administration'), '/ndi/admin']]} />
      <Box sx={{ display: { md: 'grid' }, gridTemplateColumns: '200px minmax(0, 1fr)', gap: 4 }}>
        <TextField select fullWidth size="small" label={t('Administration')} value={current.key} onChange={e => open(e.target.value)} sx={{ display: { md: 'none' }, mb: 2.5 }}>
          {items.map(i => <MenuItem key={i.key} value={i.key}>{i.title}</MenuItem>)}
        </TextField>
        <Box component="nav" aria-label={t('Administration')} sx={{ display: { xs: 'none', md: 'block' } }}>
          {groups.map(g => (
            <List key={g.title} dense disablePadding sx={{ mb: 2 }} subheader={<ListSubheader disableSticky disableGutters sx={{ lineHeight: 2, bgcolor: 'transparent' }}>{g.title}</ListSubheader>}>
              {g.items.map(i => (
                <ListItemButton key={i.key} selected={i.key === current.key} aria-current={i.key === current.key ? 'page' : undefined} onClick={() => open(i.key)} sx={{ px: 1, py: 0.5 }}>
                  <ListItemText primary={i.title} primaryTypographyProps={{ variant: 'body2', fontWeight: i.key === current.key ? 600 : 400 }} />
                </ListItemButton>
              ))}
            </List>
          ))}
        </Box>
        <Box sx={{ minWidth: 0 }}>
          {current.screen}
          <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 3 }}>{t('Every change made here is kept in the audit log.')}</Typography>
        </Box>
      </Box>
    </Box>
  );
};
export default AdminPage;
