import React, { createContext, useContext, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { Box, Button, Typography } from '@mui/material';
import { HelpOutline } from '@mui/icons-material';
import { t } from '../i18n';

/** Three steps for each screen, in the words of somebody who has never used it. Looked up by the first part of the address. */
const guides = (): Record<string, string[]> => ({
  '': [t('Choose an area at the top, or type its name in the search box. The whole page then describes that area.'), t('Select a figure, such as population, to see it on the map.'), t('Select an area on the map or in the list to look inside it.')],
  area: [t('Choose an area. It can be a province, a district, a DS division or a single GN division. To change it, use the area button at the top.'), t('Read its figures. Coverage says how many of its GN divisions have answered.'), t('Select the name of a figure to see it on the map.')],
  geography: [t('Choose what to measure in the first box. Measures that have figures come first.'), t('Darker colours mean higher values. Point at an area to read its figure.'), t('Select an area to go inside it, or choose Compare to put several areas side by side.')],
  findings: [t('What stands out: areas that are far above or below the others.'), t('What is changing: the newest year beside the years before it.'), t('Risks: floods, droughts and other hazards that have been recorded.')],
  explorer: [t('Choose a place, then a subject. You can change either one without losing the other.'), t('Read what is recorded there. Anything without records says so.'), t('Say yes, no or not sure when the card asks whether something is in your village.')],
  administration: [t('Open a component, then a group, to walk down the classification. Or type a name or CEYCODE to find an item.'), t('Choose an item to see everything linked to it: indicators, Capitals, Pillars, SDGs, resources and risks.'), t('Open its Data Card to read what is recorded about it in one place.')],
  frameworks: [t('Choose a group: eight Capitals, six Pillars or the 17 global goals.'), t('Open one to see its indicators and projects.'), t('Open SDG progress to see how far the country is from each goal.')],
  profile: [t('Choose the GN division and the year.'), t('Answer the questions section by section. Save a draft and come back whenever you like.'), t('Submit it when the required questions are answered. Another person then checks it.')],
  records: [t('Use the filters to find the answers you want to check.'), t('Open an answer to see its source, files and history.'), t('Confirm it, or send it back with a reason.')],
  plans: [t('A village plan says what a GN division wants to achieve.'), t('Projects carry out the plan. Tasks say who does what, and by when.'), t('The Development Council of the village owns the plan and follows its projects.')],
  reports: [t('Choose the kind of report.'), t('Choose the area or subject it is about.'), t('Read it on screen, print it or save it. Success measures show how far the work is from its targets.')],
  portal: [t('This is the workplace of your organisation. It shows only your areas and subjects.'), t('Start with My dashboard: it lists the work that is waiting for you.'), t('Ask other organisations for figures under Data requests.')],
  admin: [t('Choose a topic from the list.'), t('A change applies to everybody at once.'), t('Every change is kept in the audit log with your name.')],
});
const KEY = 'ndi_guides_closed';
const closed = (): string[] => { try { const v = JSON.parse(localStorage.getItem(KEY) ?? '[]'); return Array.isArray(v) ? v : []; } catch { return []; } };

const Guide = createContext<{ open: boolean; toggle: () => void; steps?: string[] }>({ open: false, toggle: () => undefined });

/** Open on the first visit to a screen, then remembered as closed; the button in the top bar brings it back. */
export const GuideProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const page = useLocation().pathname.replace(/^\/ndi\/?/, '').split('/')[0];
  const [shut, setShut] = useState(closed);
  const toggle = () => {
    const next = shut.includes(page) ? shut.filter(p => p !== page) : [...shut, page];
    setShut(next);
    try { localStorage.setItem(KEY, JSON.stringify(next)); } catch { /* storage is off: forgotten when the page closes */ }
  };
  const steps = guides()[page];
  return <Guide.Provider value={{ open: !!steps && !shut.includes(page), toggle, steps }}>{children}</Guide.Provider>;
};

export const GuideButton: React.FC = () => {
  const { open, toggle, steps } = useContext(Guide);
  return steps ? <Button startIcon={<HelpOutline />} aria-label={t('How to use this page')} onClick={toggle} aria-expanded={open} aria-controls="ndi-guide" sx={{ whiteSpace: 'nowrap', height: 40, minWidth: 40, px: 0.5, '& .MuiButton-startIcon': { mx: 0 }, '& > .words': { display: 'none' }, '@media (min-width: 1400px)': { px: 1.75, '& .MuiButton-startIcon': { mr: 1 }, '& > .words': { display: 'inline' } } }}><Box component="span" className="words">{t('How to use this page')}</Box></Button> : null;
};

const PageGuide: React.FC = () => {
  const { open, toggle, steps } = useContext(Guide);
  return (
    <Box id="ndi-guide" className="ndi-noprint">
      {open && steps && (
        <Box component="section" aria-label={t('How to use this page')} sx={{ bgcolor: 'primary.light', p: { xs: 2, md: 2.5 }, mb: 3 }}>
          <Box sx={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 2, mb: 1 }}>
            <Typography variant="h5" component="h2">{t('How to use this page')}</Typography>
            <Button size="small" onClick={toggle}>{t('Got it')}</Button>
          </Box>
          <Box component="ol" sx={{ m: 0, p: 0, listStyle: 'none', display: 'grid', gridTemplateColumns: { xs: '1fr', md: 'repeat(3, 1fr)' }, columnGap: 4, rowGap: 1.5 }}>
            {steps.map((s, i) => (
              <Box component="li" key={s} sx={{ display: 'flex', gap: 1.5 }}>
                <Typography aria-hidden variant="body2" sx={{ color: 'primary.dark', fontWeight: 700, lineHeight: 1.6 }}>{i + 1}</Typography>
                <Typography variant="body2" sx={{ lineHeight: 1.6 }}>{s}</Typography>
              </Box>
            ))}
          </Box>
        </Box>
      )}
    </Box>
  );
};
export default PageGuide;
