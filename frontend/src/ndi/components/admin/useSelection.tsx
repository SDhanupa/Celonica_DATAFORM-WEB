import React, { useState } from 'react';
import { Checkbox, FormControlLabel } from '@mui/material';
import { t } from '../../i18n';

/** Rows ticked on the page that is shown; a tick never reaches rows that are not visible. */
export const useSelection = (visible: number[]) => {
  const [ticked, setTicked] = useState<number[]>([]);
  const ids = ticked.filter(id => visible.includes(id));
  return {
    ids, has: (id: number) => ids.includes(id), clear: () => setTicked([]),
    toggle: (id: number) => setTicked(ids.includes(id) ? ids.filter(x => x !== id) : [...ids, id]),
    all: <FormControlLabel control={<Checkbox checked={!!visible.length && ids.length === visible.length} indeterminate={!!ids.length && ids.length < visible.length} onChange={e => setTicked(e.target.checked ? visible : [])} />} label={t('All on this page')} />,
  };
};
