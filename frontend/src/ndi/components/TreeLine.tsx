import React, { useEffect, useRef } from 'react';
import { Box, ButtonBase, Typography } from '@mui/material';
import { ChevronRight } from '@mui/icons-material';
import { t } from '../i18n';
import { EASE } from '../motion';

export const INDENT = 16;

/** One line of a navigator. The arrow only opens and closes the branch; the name chooses it (guideline §5). */
const TreeLine: React.FC<{ depth: number; name: string; note: string; on: boolean; inPath?: boolean; open: boolean; onToggle?: () => void; onSelect: () => void }> = ({ depth, name, note, on, inPath, open, onToggle, onSelect }) => {
  const line = useRef<HTMLDivElement>(null);
  // The chosen line may lie deep in a long list that has just opened around it.
  useEffect(() => { if (on) line.current?.scrollIntoView({ block: 'nearest' }); }, [on]);
  return (
    <Box ref={line} sx={{ display: 'flex', alignItems: 'stretch', position: 'relative', bgcolor: on ? 'primary.light' : 'transparent', transition: `background-color 140ms ${EASE}`, '&:hover': { bgcolor: on ? 'primary.light' : 'action.hover' },
      '&::before': { content: '""', position: 'absolute', left: 0, top: 0, bottom: 0, width: 3, bgcolor: 'primary.main', transform: on ? 'none' : 'scaleY(0)', transition: `transform 220ms ${EASE}` }, '@media (prefers-reduced-motion: reduce)': { transition: 'none', '&::before': { transition: 'none' } } }}>
      <Box sx={{ width: depth * INDENT, flexShrink: 0 }} />
      {onToggle
        ? <ButtonBase aria-label={open ? t('Close {0}', [name]) : t('Open {0}', [name])} aria-expanded={open} onClick={onToggle} sx={{ width: 28, flexShrink: 0 }}><ChevronRight fontSize="small" sx={{ transform: open ? 'rotate(90deg)' : 'none', transition: `transform 180ms ${EASE}`, '@media (prefers-reduced-motion: reduce)': { transition: 'none' } }} /></ButtonBase>
        : <Box sx={{ width: 28, flexShrink: 0 }} />}
      <ButtonBase onClick={onSelect} aria-current={on ? 'true' : undefined} sx={{ flex: 1, justifyContent: 'flex-start', textAlign: 'left', py: 0.6, pr: 1, minWidth: 0 }}>
        <Box sx={{ minWidth: 0 }}>
          <Typography variant="body2" sx={{ fontWeight: on || inPath ? 600 : 400, color: on ? 'primary.dark' : 'text.primary', overflowWrap: 'anywhere' }}>{name}</Typography>
          <Typography variant="caption" color="text.secondary" sx={{ fontVariantNumeric: 'tabular-nums' }}>{note}</Typography>
        </Box>
      </ButtonBase>
    </Box>
  );
};
export default TreeLine;
