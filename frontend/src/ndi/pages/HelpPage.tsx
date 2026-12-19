import React from 'react';
import { Box, Link, Typography } from '@mui/material';
import { PageHead, human } from '../ui';
import { config, t } from '../i18n';
import { AskForHelp } from '../components/Support';

const VERIFICATION = ['unverified', 'community_verified', 'officially_verified', 'expert_verified'] as const;

/** How to read and use NDI, in the reader's language. The full guides are in the project's docs folder. */
const HelpPage: React.FC = () => {
  const meaning: Record<string, string> = {
    unverified: t('Entered, not yet checked by anyone else.'), community_verified: t('Checked by the Community Development Council of the village.'),
    officially_verified: t('Checked by the responsible government office.'), expert_verified: t('Checked by a subject expert.'),
  };
  const sections: [string, string, React.ReactNode[]][] = [
    ['words', t('Words used here'), [
      [t('GN division'), t('The smallest area in the country, run by a Grama Niladhari. Most people would call it a village.')],
      [t('DS division'), t('A group of GN divisions under one Divisional Secretariat. Several of them make a district.')],
      [t('Indicator'), t('One thing that is measured, such as the number of people or the share of children.')],
      [t('Coverage'), t('How many of the GN divisions have answered. 100% means all of them.')],
      [t('Verified'), t('Another person has checked the answer.')],
      ['CDC', t('Community Development Council: the people chosen to speak and plan for a village.')],
      ['VDP', t('Village Development Plan: what a village wants to achieve and how.')],
      [t('Capital'), t('One of eight kinds of resources a village has, such as people, land or money.')],
      [t('Pillar'), t('One of the main areas of national development that projects belong to.')],
      ['SDG', t('Sustainable Development Goal: one of 17 goals that countries agreed at the United Nations.')],
      ['CEYCODE', t('The short code that names one item in the CEYSTEM list, such as a product or a service.')],
    ].map(([word, text]) => <React.Fragment key={word}><b>{word}</b>: {text}</React.Fragment>)],
    ['reading', t('Reading the figures'), [
      t('Every figure is calculated from records of GN divisions. Nothing is typed in at DS, district, province or national level.'),
      t('Coverage says how many of the divisions where a question applies have answered it. Treat a figure with low coverage as a first impression.'),
      t('Percentages are recalculated from their counts, never averaged.'),
      t('An empty figure says why: no data, not collected yet, not applicable, awaiting verification or restricted. A real zero is shown as 0.'),
    ]],
    ['area', t('Choosing an area and a period'), [
      t('The area and period at the top of the screen apply to every page. Go down from province to GN division, or search by name, P-code or CCODE.'),
      t('On the map, choose an area to open it. Choosing a GN division opens its profile.'),
    ]],
    ['entering', t('Entering data for a village'), [
      t('Open Village Resource Profile, choose the GN division and the year, name your source and answer section by section. Save as draft as often as you like.'),
      t('When a question has no answer, choose the reason. Do not enter 0 for "we do not know".'),
      t('Submit the profile when the required questions are answered. The answers then wait for verification.'),
      t('To enter many answers at once, download the spreadsheet template under Records and verification, fill it in and check it before importing.'),
    ]],
    ['checking', t('Verification'), [
      ...VERIFICATION.map(v => <React.Fragment key={v}><b>{human(v)}</b>: {meaning[v]}</React.Fragment>),
      t('Nobody verifies their own data. A rejection always has a reason, and the corrected answer is kept as a new version beside the old one.'),
    ]],
    ['plans', t('From profile to plan to project'), [
      t('A Village Development Plan suggests problems and opportunities from the village profile. You decide which ones enter the plan.'),
      t('The council validates the plan, the responsible office approves it, and projects are linked to its objectives.'),
      t('A budget that covers several divisions is shared between them, so totals never count it twice.'),
      t('Open a plan and choose Step by step to see what is recorded and what is missing. Any step can be given to somebody as a task with a date.'),
      t('After each year the council writes an annual report. Then the plan can be updated. The earlier version is kept, and the public reads it until the new one is approved.'),
    ]],
    ['privacy', t('What others can see'), [
      t('Public data is open to everyone. Internal and restricted data is shown only to organisations whose area, subject and data class cover it.'),
      t('Names of council members and office holders are personal data. Looking at them is recorded.'),
      t('Never enter a national identity card number.'),
    ]],
    ['problems', t('When something looks wrong'), [
      t('Open the record and use Community validation to confirm, dispute or correct it. Every comment gets an answer from a verifier.'),
      t('If you cannot see something you need for your work, ask the administrator of your organisation to check your role, area and subjects.'),
    ]],
  ];
  return (
    <Box>
      <PageHead title={t('Help')} note={t('How to read, enter and check the data. Every page also has a button at the top: How to use this page.')} />
      <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: '220px minmax(0, 72ch)' }, gap: { xs: 2, md: 5 } }}>
        <Box component="nav" aria-label={t('On this page')} sx={{ position: { md: 'sticky' }, top: 88, alignSelf: 'start' }}>
          {[...sections.map(([id, title]) => [id, title]), ['ask', t('Ask for help')]].map(([id, title]) => <Link key={id} href={`#${id}`} underline="hover" color="inherit" variant="body2" sx={{ display: 'block', py: 0.5 }}>{title}</Link>)}
        </Box>
        <Box>
          {sections.map(([id, title, items]) => (
            <Box component="section" key={id} id={id} sx={{ mb: 4, scrollMarginTop: 88 }}>
              <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{title}</Typography>
              <Box component="ul" sx={{ m: 0, pl: 2.5, '& li': { mb: 0.75 } }}>{items.map((x, i) => <Typography component="li" key={i}>{x}</Typography>)}</Box>
            </Box>
          ))}
          <Box component="section" id="ask" sx={{ mb: 4, scrollMarginTop: 88 }}>
            <Typography variant="h5" component="h2" sx={{ mb: 1 }}>{t('Ask for help')}</Typography>
            <Typography sx={{ mb: 2 }}>{t('Could not find it here? Write to the help desk. Only you, the managers of your organisation and the data steward can read it.')}</Typography>
            <AskForHelp />
          </Box>
          {config().public_portal && <Typography variant="body2" color="text.secondary">{t('Residents can read the public data of their village without signing in, at /village/ followed by the P-code.')}</Typography>}
        </Box>
      </Box>
    </Box>
  );
};
export default HelpPage;
