import React, { createContext, Suspense, useContext, useEffect, useState } from 'react';
import { Link as RouterLink, Navigate, Route, Routes, useLocation, useParams } from 'react-router-dom';
import { Alert, AppBar, Box, Button, Drawer, IconButton, Link, List, ListItemButton, ListItemIcon, ListItemText, ListSubheader, MenuItem, Select, Toolbar, Typography, useMediaQuery } from '@mui/material';
import { createTheme, ThemeProvider } from '@mui/material/styles';
import {
  AccountTreeOutlined, AdminPanelSettingsOutlined, AssessmentOutlined, AssignmentOutlined, BusinessOutlined, FactCheckOutlined, HelpOutline, HomeOutlined, HubOutlined, MapOutlined, MenuOutlined, PlaceOutlined, StyleOutlined, TrendingUpOutlined, WorkOutlineOutlined,
} from '@mui/icons-material';
import adminTheme from '../theme/adminTheme';
import { useLanguage } from '../context/LanguageContext';
import { Me, qs, useNdiApi, useNdiQuery } from './api';
import { Config, Lang, label, loadDictionary, pct, setLocale, t, texts, when } from './i18n';
import { AreaSelector, PeriodSelect, ScopeProvider, useScope } from './Scope';
import { Loading } from './ui';
import { EASE, rise } from './motion';
import PageGuide, { GuideButton, GuideProvider } from './components/PageGuide';
import SiteSearch from './components/SiteSearch';
import IdleSignOut from './components/IdleSignOut';

const OverviewPage = React.lazy(() => import('./pages/OverviewPage'));
const AreaPage = React.lazy(() => import('./pages/AreaPage'));
const GeographyPage = React.lazy(() => import('./pages/GeographyPage'));
const FindingsPage = React.lazy(() => import('./pages/FindingsPage'));
const ExplorerPage = React.lazy(() => import('./pages/ExplorerPage'));
const AdministrationExplorerPage = React.lazy(() => import('./pages/AdministrationExplorerPage'));
const ItemDetailPage = React.lazy(() => import('./pages/ItemDetailPage'));
const FrameworksPage = React.lazy(() => import('./pages/FrameworksPage'));
const ProfilePage = React.lazy(() => import('./pages/ProfilePage'));
const RecordsPage = React.lazy(() => import('./pages/RecordsPage'));
const PlansPage = React.lazy(() => import('./pages/PlansPage'));
const AdminPage = React.lazy(() => import('./pages/AdminPage'));
const PortalPage = React.lazy(() => import('./pages/PortalPage'));
const ReportsPage = React.lazy(() => import('./pages/ReportsPage'));
const HelpPage = React.lazy(() => import('./pages/HelpPage'));

// NDI is a dense operational workspace: square corners throughout (decided with the owner for /ndi), compact rows.
const square = { borderRadius: 0 };
// Also for dialogs and menus, which render outside the app's own box.
const font = "'Poppins', 'Noto Sans Sinhala', 'Noto Sans Tamil', sans-serif";
export const ndiTheme = createTheme(adminTheme, {
  typography: { fontFamily: font, ...Object.fromEntries(Object.entries(adminTheme.typography).filter(([, v]) => v && typeof v === 'object').map(([k, v]) => [k, { ...(v as object), fontFamily: font, ...(k === 'h4' ? { fontSize: '1.75rem', lineHeight: 1.25, letterSpacing: '-0.02em' } : {}) }])) },
  shape: { borderRadius: 0 },
  components: {
    MuiButton: { styleOverrides: { root: { ...square, minHeight: 36, paddingInline: 14, textTransform: 'none', transition: `background-color 160ms ${EASE}, border-color 160ms ${EASE}, color 160ms ${EASE}, transform 160ms ${EASE}`, '&:active': { transform: 'scale(0.98)' }, '@media (prefers-reduced-motion: reduce)': { transition: 'none', '&:active': { transform: 'none' } } } } },
    MuiPaper: { styleOverrides: { rounded: square } },
    MuiOutlinedInput: { styleOverrides: { root: square } },
    // Sinhala and Tamil letters are taller than the label box, which would cut them off; sideways a long label still ends inside its own field.
    MuiInputLabel: { styleOverrides: { shrink: { overflowX: 'clip', overflowY: 'visible' } } },
    MuiDialog: { styleOverrides: { paper: { ...square, [adminTheme.breakpoints.down('sm')]: { margin: 12, width: 'calc(100% - 24px)', maxWidth: 'calc(100% - 24px) !important', maxHeight: 'calc(100% - 24px)' } } } },
    // An error in a long form stays in sight, wherever the reader has scrolled.
    MuiDialogContent: { styleOverrides: { root: { '& .MuiAlert-standardError': { position: 'sticky', top: 0, bottom: 0, zIndex: 2 } } } },
    MuiChip: { styleOverrides: { root: square } },
    MuiAlert: { styleOverrides: { root: square } },
    MuiLinearProgress: { styleOverrides: { root: square, bar: square } },
    MuiToggleButton: { styleOverrides: { root: { ...square, textTransform: 'none' } } },
    MuiToggleButtonGroup: { styleOverrides: { grouped: square } },
    MuiMenu: { styleOverrides: { paper: square } },
    MuiTooltip: { styleOverrides: { tooltip: square } },
    MuiListItemButton: { styleOverrides: { root: { ...square, '&.Mui-selected, &.Mui-selected:hover': { backgroundColor: adminTheme.palette.primary.light } } } },
    MuiTab: { styleOverrides: { root: { minHeight: 44, textTransform: 'none', fontWeight: 500 } } },
    MuiTabs: { styleOverrides: { root: { minHeight: 44 } } },
    MuiTableCell: { styleOverrides: { root: { padding: '10px 14px' } } },
  },
});

const MeContext = createContext<Me | null>(null);
export const useMe = () => useContext(MeContext);
export const can = (me: Me | null, action: string) => !!me && (me.steward || me.actions.includes(action));

const everyone = () => true;
// `section` starts a new group of the menu.
const NAV: { to: string; label: string; section?: string; icon: React.ReactNode; show: (me: Me | null) => boolean }[] = [
  { to: '/ndi', label: 'Home', icon: <HomeOutlined />, show: everyone },
  { to: '/ndi/area', section: 'find', label: 'Area profile', icon: <PlaceOutlined />, show: everyone },
  { to: '/ndi/geography', section: 'find', label: 'Map and comparison', icon: <MapOutlined />, show: everyone },
  { to: '/ndi/findings', section: 'find', label: 'Trends and risks', icon: <TrendingUpOutlined />, show: everyone },
  { to: '/ndi/reports', section: 'find', label: 'Reports', icon: <AssessmentOutlined />, show: everyone },
  { to: '/ndi/profile', section: 'work', label: 'Village Resource Profile', icon: <AssignmentOutlined />, show: me => can(me, 'submit') || can(me, 'verify') },
  { to: '/ndi/records', section: 'work', label: 'Records and verification', icon: <FactCheckOutlined />, show: me => can(me, 'view') },
  { to: '/ndi/plans', section: 'work', label: 'Plans, projects and CDCs', icon: <WorkOutlineOutlined />, show: everyone },
  { to: '/ndi/portal', section: 'work', label: 'Government Portal', icon: <BusinessOutlined />, show: me => !!me && (me.steward || me.grants.length > 0) },
  { to: '/ndi/administration', section: 'reference', label: 'Administration Explorer', icon: <AccountTreeOutlined />, show: everyone },
  { to: '/ndi/explorer', section: 'reference', label: 'Data Cards', icon: <StyleOutlined />, show: everyone },
  { to: '/ndi/frameworks', section: 'reference', label: 'Capitals, Pillars and SDGs', icon: <HubOutlined />, show: everyone },
  { to: '/ndi/admin', section: 'system', label: 'Administration', icon: <AdminPanelSettingsOutlined />, show: me => ['manage', 'propose', 'verify'].some(a => can(me, a)) },
  { to: '/ndi/help', section: 'system', label: 'Help', icon: <HelpOutline />, show: everyone },
];
const SECTION_TITLE: Record<string, string> = texts({ find: 'Find information', work: 'Data and plans', reference: 'Lists and goals', system: 'Settings and help' });
const WIDTH = 256;

/** The addresses suggested in the proposal (UI/UX §2), each leading to the screen that does that job. */
const ALIASES: Record<string, string> = {
  intelligence: 'findings', 'intelligence/sdg': 'frameworks?tab=monitoring', 'intelligence/capitals': 'frameworks?tab=capital', 'intelligence/pillars': 'frameworks?tab=pillar',
  resources: 'profile', projects: 'plans?tab=projects', government: 'portal', 'government/subjects': 'portal?tab=subjects', 'government/reports': 'portal?tab=reports',
  'admin/mappings': 'admin?tab=mappings', 'admin/indicators': 'admin?tab=indicators', 'admin/access': 'admin?tab=orgs', 'admin/quality': 'admin?tab=flags',
};
const Factor: React.FC = () => <Navigate to={`/ndi/explorer/${encodeURIComponent(useParams().id ?? '')}`} replace />;

/** Source, age, verification and coverage of the figures on screen, under every page (UI/UX §3). */
const StatusLine: React.FC = () => {
  const scope = useScope();
  const { pathname, search } = useLocation();
  const s = useNdiQuery<{ records: number; updated_at: string | null; verified_pct: number | null; coverage_pct: number | null; sources: string[] }>(`/area-status${qs({ ...scope.params, period: scope.period })}`).data;
  const facts: [string, string][] = [
    [t('Source'), s?.sources.length ? s.sources.join(', ') : '—'], [t('Last updated'), when(s?.updated_at)], [t('Verified'), pct(s?.verified_pct)], [t('Data coverage'), pct(s?.coverage_pct)],
  ];
  return (
    <Box component="footer" className="ndi-noprint" sx={{ mt: 5, pt: 1.5, borderTop: 1, borderColor: 'divider', display: 'flex', flexWrap: 'wrap', columnGap: 3, rowGap: 0.5 }}>
      {facts.map(([k, v]) => <Typography key={k} variant="caption" color="text.secondary">{k}: <Box component="span" sx={{ color: 'text.primary' }}>{v}</Box></Typography>)}
      <Link component={RouterLink} to="/ndi/help" variant="caption" underline="hover">{t('Help')}</Link>
      <Link component={RouterLink} to={`/ndi/help?from=${encodeURIComponent(pathname + search)}#ask`} variant="caption" underline="hover">{t('Ask for help')}</Link>
    </Box>
  );
};

const Shell: React.FC<{ me: Me }> = ({ me }) => {
  const { language, setLanguage } = useLanguage();
  const { pathname } = useLocation();
  const { unit } = useScope();
  // Back to the village the reader came from, or is looking at now; from a wider area to the start of the main site.
  const mainSite = unit?.ccode ? `/gnpage/${encodeURIComponent(unit.name_en.replace(/ /g, '-'))}/${encodeURIComponent(unit.ccode)}/location-1-11-1` : '/gnpage';
  const mobile = useMediaQuery(adminTheme.breakpoints.down('md'));
  const [open, setOpen] = useState(false);
  // Whole parts of the address only: /ndi/admin must not light up on /ndi/administration.
  const active = (to: string) => (to === '/ndi' ? /^\/ndi\/?$/.test(pathname) : pathname === to || pathname.startsWith(`${to}/`));
  const grant = me.grants[0];
  const role = me.steward ? label('steward') : grant ? `${grant.organization} · ${label(grant.role, 'role')}${me.grants.length > 1 ? ` +${me.grants.length - 1}` : ''}` : t('Public data only');

  const groups = Object.entries(NAV.filter(n => n.show(me)).reduce<Record<string, typeof NAV>>((g, n) => { (g[n.section ?? ''] ??= []).push(n); return g; }, {}));

  const nav = (
    <Box sx={{ width: WIDTH, p: 1.5, boxSizing: 'border-box', display: 'flex', flexDirection: 'column', minHeight: '100%' }}>
      <Box sx={{ px: 1.5, py: 2 }}>
        <Typography sx={{ fontWeight: 700, letterSpacing: '-0.02em' }}>CEYSTEM</Typography>
        <Typography variant="body2" color="text.secondary">{t('National Development Intelligence')}</Typography>
      </Box>
      {groups.map(([section, items]) => (
        <List key={section} dense disablePadding sx={{ mb: 1.25 }} aria-labelledby={section && `ndi-nav-${section}`}
          subheader={section ? <ListSubheader id={`ndi-nav-${section}`} disableSticky disableGutters sx={{ px: 2, lineHeight: 2.4, bgcolor: 'transparent', color: 'text.secondary', fontSize: 13 }}>{SECTION_TITLE[section]}</ListSubheader> : undefined}>
          {items.map(n => (
            <ListItemButton key={n.to} component={RouterLink} to={n.to} selected={active(n.to)} aria-current={active(n.to) ? 'page' : undefined} onClick={() => setOpen(false)} sx={{ mb: 0.25, position: 'relative', transition: `background-color 160ms ${EASE}, color 160ms ${EASE}`, '&::before': { content: '""', position: 'absolute', left: 0, top: 6, bottom: 6, width: 3, bgcolor: 'primary.main', transform: 'scaleY(0)', transition: `transform 220ms ${EASE}` }, '&.Mui-selected': { bgcolor: 'primary.light', color: 'primary.dark' }, '&.Mui-selected::before': { transform: 'scaleY(1)' }, '@media (prefers-reduced-motion: reduce)': { transition: 'none', '&::before': { transition: 'none' } } }}>
              <ListItemIcon sx={{ minWidth: 36, color: active(n.to) ? 'primary.dark' : 'text.secondary' }}>{n.icon}</ListItemIcon>
              <ListItemText primary={t(n.label)} />
            </ListItemButton>
          ))}
        </List>
      ))}
      <Box sx={{ mt: 'auto', px: 1.5, pt: 2 }}>
        <Typography variant="caption" color="text.secondary" component="div">{me.name}</Typography>
        <Typography variant="caption" color="text.secondary" component="div" sx={{ mb: 1 }}>{role}</Typography>
        <Button component={RouterLink} to={mainSite} size="small" variant="text" sx={{ px: 0 }}>{t('Back to CEYSTEM')}</Button>
      </Box>
    </Box>
  );

  return (
    <Box sx={{ display: 'flex', minHeight: '100dvh', bgcolor: 'background.default', caretColor: '#087f5b', scrollbarColor: '#b8c8bf transparent', '& ::selection': { backgroundColor: '#bfe5d2', color: '#0b2b1f' } }}>
      {mobile
        ? <Drawer open={open} onClose={() => setOpen(false)}>{nav}</Drawer>
        : <Box component="nav" aria-label={t('Main navigation')} className="ndi-noprint" sx={{ width: WIDTH, flexShrink: 0, borderRight: 1, borderColor: 'divider', bgcolor: 'background.paper', position: 'sticky', top: 0, height: '100dvh', overflowY: 'auto', overflowX: 'hidden' }}>{nav}</Box>}
      <Box sx={{ flex: 1, minWidth: 0 }}>
        <AppBar position="sticky" elevation={0} color="inherit" className="ndi-noprint" sx={{ position: { xs: 'static', md: 'sticky' }, borderBottom: 1, borderColor: 'divider', bgcolor: 'background.paper', color: 'text.primary', backgroundImage: 'none', boxShadow: 'none' }}>
          <Toolbar sx={{ columnGap: 1.25, rowGap: 1.75, py: { xs: 1, md: 0 }, flexWrap: { xs: 'wrap', md: 'nowrap' } }}>
            {mobile && <IconButton aria-label={t('Open navigation')} onClick={() => setOpen(true)} edge="start"><MenuOutlined /></IconButton>}
            <Box sx={{ flex: { xs: '1 1 200px', md: '0 1 380px' }, minWidth: 0 }}><SiteSearch /></Box>
            <AreaSelector />
            <PeriodSelect />
            <Box sx={{ flex: 1, display: { xs: 'none', md: 'block' } }} />
            <GuideButton />
            <Select size="small" value={language} onChange={e => setLanguage(e.target.value as Lang)} inputProps={{ 'aria-label': t('Language') }}>
              <MenuItem value="en">English</MenuItem><MenuItem value="si">සිංහල</MenuItem><MenuItem value="ta">தமிழ்</MenuItem>
            </Select>
          </Toolbar>
        </AppBar>
        <Box component="main" sx={{ p: { xs: 2, md: 3.5 }, maxWidth: 1440, mx: 'auto' }}>
          <PageGuide />
          <Suspense fallback={<Loading />}>
            <Box key={pathname.split('/')[2] ?? ''} sx={rise}>
            <Routes>
              <Route index element={<OverviewPage />} />
              <Route path="area" element={<AreaPage />} />
              <Route path="geography" element={<GeographyPage />} />
              <Route path="findings" element={<FindingsPage />} />
              <Route path="explorer" element={<ExplorerPage />} />
              <Route path="explorer/:ceycode" element={<ExplorerPage />} />
              <Route path="explorer/:ceycode/gn/:gn" element={<ItemDetailPage />} />
              <Route path="administration" element={<AdministrationExplorerPage />} />
              <Route path="administration/:ceycode" element={<AdministrationExplorerPage />} />
              <Route path="frameworks" element={<FrameworksPage />} />
              <Route path="frameworks/:type/:id" element={<FrameworksPage />} />
              <Route path="profile" element={<ProfilePage />} />
              <Route path="records" element={<RecordsPage />} />
              <Route path="plans" element={<PlansPage />} />
              <Route path="reports" element={<ReportsPage />} />
              <Route path="portal" element={<PortalPage />} />
              <Route path="admin" element={<AdminPage />} />
              <Route path="help" element={<HelpPage />} />
              <Route path="explorer/factor/:id" element={<Factor />} />
              {Object.entries(ALIASES).map(([from, to]) => <Route key={from} path={from} element={<Navigate to={`/ndi/${to}`} replace />} />)}
              <Route path="*" element={<Navigate to="/ndi" replace />} />
            </Routes>
            </Box>
          </Suspense>
          <StatusLine />
        </Box>
      </Box>
    </Box>
  );
};

/** Loads the texts and settings for the chosen language through `get`; true once they are in place. */
export const useWords = (get: <T>(path: string) => Promise<T>) => {
  const { language } = useLanguage();
  const [words, setWords] = useState<{ language: Lang; dict: Record<string, string>; config: Config | null } | null>(null);
  // Texts and settings change together, and the old language stays up until both have arrived.
  useEffect(() => {
    let live = true;
    Promise.all([loadDictionary(language).catch(() => ({})), get<Config>(`/config?lang=${language}`).catch(() => null)]).then(([dict, config]) => live && setWords({ language, dict, config }));
    return () => { live = false; };
  }, [get, language]);
  // Set before the children render, so every text on this pass is in the chosen language.
  if (words) setLocale(words.language, words.dict, words.config);
  return !!words;
};

/** Theme, focus, selection and print rules shared by the NDI workspace and the public village page. */
export const NdiFrame: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <ThemeProvider theme={ndiTheme}>
    <Box sx={{
      fontFamily: font,
      '& ::selection': { bgcolor: 'primary.main', color: 'common.white' }, '& a:focus-visible, & button:focus-visible, & [tabindex]:focus-visible': { outline: '2px solid', outlineColor: 'primary.main', outlineOffset: 2 },
      '@media print': { '& .ndi-noprint': { display: 'none !important' }, '& main': { p: 0, maxWidth: 'none' } },
    }}>{children}</Box>
  </ThemeProvider>
);

const NdiApp: React.FC = () => {
  const words = useWords(useNdiApi());
  const me = useNdiQuery<Me>('/me');
  return (
    <NdiFrame>
      {me.error && <Alert severity="error" sx={{ m: 2 }} action={<Button color="inherit" size="small" onClick={me.reload}>{t('Try again')}</Button>}>{me.error}</Alert>}
      {words && me.data ? <MeContext.Provider value={me.data}><ScopeProvider me={me.data}><GuideProvider><Shell me={me.data} /><IdleSignOut /></GuideProvider></ScopeProvider></MeContext.Provider> : !me.error && <Loading />}
    </NdiFrame>
  );
};
export default NdiApp;
