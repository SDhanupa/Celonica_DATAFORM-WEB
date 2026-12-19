import React from 'react';
import { Box, Button } from '@mui/material';
import CheckSharpIcon from '@mui/icons-material/CheckSharp';
import CloseSharpIcon from '@mui/icons-material/CloseSharp';
import HelpOutlineSharpIcon from '@mui/icons-material/HelpOutlineSharp';

export type Answer = 'yes' | 'no' | 'unsure';
const ANSWERS: [Answer, React.ReactNode, string][] = [['yes', <CheckSharpIcon />, 'Y'], ['no', <CloseSharpIcon />, 'N'], ['unsure', <HelpOutlineSharpIcon />, 'U']];
const INK = '#101814';

/**
 * Yes / No / Not sure: three equal buttons, the same on the Data Card and in Rapid Fire. `value` marks the answer already given
 * (`null` means none yet); without it the buttons only send, and `keys` shows the letter that does the same.
 */
const AnswerButtons: React.FC<{ labels: Record<Answer, string>; groupLabel: string; value?: Answer | null; accent: string; keys?: boolean; disabled?: boolean; onAnswer: (answer: Answer) => void }> = ({ labels, groupLabel, value, accent, keys, disabled, onAnswer }) => (
  <Box role="group" aria-label={groupLabel} sx={{ display: 'grid', gridTemplateColumns: 'repeat(3, minmax(min-content, 1fr))', gap: 1 }}>
    {ANSWERS.map(([answer, icon, key]) => {
      const on = value === answer;
      return (
        <Button key={answer} disabled={disabled} aria-pressed={value === undefined ? undefined : on} onClick={() => onAnswer(answer)}
          sx={{
            minHeight: 60, minWidth: 0, px: { xs: 0.5, sm: 1 }, py: 0.75, borderRadius: 0, boxShadow: 'none', textTransform: 'none', display: 'flex', flexDirection: { xs: 'column', sm: 'row' }, gap: { xs: 0.25, sm: 1 }, lineHeight: 1.25, fontWeight: 600, fontSize: { xs: '0.875rem', sm: '1rem' },
            color: on ? '#fff' : INK, bgcolor: on ? accent : '#fff', border: `1px solid ${on ? accent : '#6b766f'}`, '& svg': { fontSize: 22, color: on ? '#fff' : accent },
            transition: 'background-color 150ms ease, border-color 150ms ease',
            '&:hover': { bgcolor: on ? accent : 'rgba(16,24,20,0.05)', borderColor: on ? accent : INK, boxShadow: 'none', transform: 'none' },
            '&.Mui-disabled': { color: on ? '#fff' : 'rgba(16,24,20,0.5)', bgcolor: on ? accent : '#f3f5f3', opacity: on ? 0.8 : 1, '& svg': { color: 'inherit' } },
            '&:focus-visible': { outline: `2px solid ${INK}`, outlineOffset: 2 }, '@media (prefers-reduced-motion: reduce)': { transition: 'none' },
          }}>
          {icon}
          <span>{labels[answer]}{keys && <Box component="kbd" sx={{ ml: 1, display: { xs: 'none', md: 'inline' }, fontFamily: 'inherit', fontSize: '0.8125rem', fontWeight: 400, color: '#4B5650' }}>{key}</Box>}</span>
        </Button>
      );
    })}
  </Box>
);
export default AnswerButtons;
