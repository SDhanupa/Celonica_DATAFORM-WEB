import React, { useEffect, useRef, useState } from 'react';
import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from '@mui/material';
import { useAuth } from '../../auth/AuthProvider';
import { config, t } from '../i18n';

const KEY = 'ndi_last_action';
const WARN = 60_000;
const last = () => { try { return Number(localStorage.getItem(KEY)) || 0; } catch { return 0; } };
const mark = () => { try { localStorage.setItem(KEY, String(Date.now())); } catch { /* storage is off: only this tab's own timer counts */ } };

/** Signs out after the time set by the steward without any action (UI/UX §16). Work in another tab counts; a minute's warning comes first. */
const IdleSignOut: React.FC = () => {
  const { logout } = useAuth();
  const limit = Number(config().idle_minutes ?? 0) * 60_000;
  const [left, setLeft] = useState<number | null>(null);
  const seen = useRef(Date.now());
  useEffect(() => {
    if (!limit) return;
    let warned = false, ended = false;
    seen.current = Date.now();
    mark();
    const active = () => { const now = Date.now(); if (warned || now - seen.current < 5_000) return; seen.current = now; mark(); };
    const events = ['pointerdown', 'keydown', 'wheel', 'touchstart'] as const;
    events.forEach(e => window.addEventListener(e, active, { passive: true }));
    // Compared with the clock, so a laptop that slept past the limit signs out when it wakes.
    const timer = setInterval(() => {
      const rest = Math.max(seen.current, last()) + limit - Date.now();
      warned = rest <= WARN;
      setLeft(warned ? Math.max(0, Math.ceil(rest / 1000)) : null);
      if (rest <= 0 && !ended) { ended = true; logout(); }
    }, 1000);
    return () => { clearInterval(timer); events.forEach(e => window.removeEventListener(e, active)); };
  }, [limit]); // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <Dialog open={left !== null} maxWidth="xs" fullWidth>
      <DialogTitle>{t('Are you still there?')}</DialogTitle>
      <DialogContent><Typography>{t('To protect the data you will be signed out in {0} seconds. Answers you have not saved will be lost.', [left ?? 0])}</Typography></DialogContent>
      <DialogActions><Button onClick={logout}>{t('Sign out now')}</Button><Button variant="contained" autoFocus onClick={() => { seen.current = Date.now(); mark(); setLeft(null); }}>{t('Stay signed in')}</Button></DialogActions>
    </Dialog>
  );
};
export default IdleSignOut;
