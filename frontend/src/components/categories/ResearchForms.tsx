import React, { useEffect, useState } from 'react';
import { Alert, Box, Button, CircularProgress, Dialog, DialogContent, DialogTitle, IconButton, Skeleton, Typography } from '@mui/material';
import CloseRoundedIcon from '@mui/icons-material/CloseRounded';
import AssignmentRoundedIcon from '@mui/icons-material/AssignmentRounded';
import { useAuth } from '../../auth/AuthProvider';
import { useLanguage } from '../../context/LanguageContext';

type Lang = 'en' | 'si' | 'ta';
interface ResearchForm { id: string; title: string; description?: string; questions: number; published_at?: string }

const TEXT = {
  en: { heading: 'Research forms', help: 'Questionnaires from CEYSTEM researchers. Your answers are saved with this GN division.', questions: 'questions', fill: 'Fill this form', signIn: 'Sign in to fill', answered: 'You have already answered this form. Thank you!', error: 'The form could not be opened. Please try again.', close: 'Close' },
  si: { heading: 'පර්යේෂණ පෝරම', help: 'CEYSTEM පර්යේෂකයින්ගේ ප්‍රශ්නාවලි. ඔබේ පිළිතුරු මෙම ග්‍රාම නිලධාරී වසම සමඟ සුරැකේ.', questions: 'ප්‍රශ්න', fill: 'මෙම පෝරමය පුරවන්න', signIn: 'පිරවීමට පුරනය වන්න', answered: 'ඔබ දැනටමත් මෙම පෝරමයට පිළිතුරු දී ඇත. ස්තූතියි!', error: 'පෝරමය විවෘත කළ නොහැකි විය. නැවත උත්සාහ කරන්න.', close: 'වසන්න' },
  ta: { heading: 'ஆராய்ச்சிப் படிவங்கள்', help: 'CEYSTEM ஆராய்ச்சியாளர்களின் வினாக்கொத்துகள். உங்கள் பதில்கள் இந்தக் கிராம அலுவலர் பிரிவுடன் சேமிக்கப்படும்.', questions: 'கேள்விகள்', fill: 'இந்தப் படிவத்தை நிரப்பு', signIn: 'நிரப்ப உள்நுழையவும்', answered: 'நீங்கள் ஏற்கனவே இந்தப் படிவத்திற்கு பதிலளித்துள்ளீர்கள். நன்றி!', error: 'படிவத்தைத் திறக்க முடியவில்லை. மீண்டும் முயற்சிக்கவும்.', close: 'மூடு' },
};

/** Research forms published from the CEYSTEM form builder, on a GN page's Resources & Research
 *  category. Anyone sees the list; signing in is needed to fill one, and the answers are saved in the
 *  form builder together with the user and this GN division. */
const ResearchForms: React.FC<{ gnCode: string; gnName: string; isDarkMode: boolean }> = ({ gnCode, gnName, isDarkMode }) => {
  const { language } = useLanguage();
  const t = TEXT[(language === 'si' || language === 'ta' ? language : 'en') as Lang];
  const { isAuthenticated, login, getToken } = useAuth();
  const [forms, setForms] = useState<ResearchForm[] | null>(null);
  const [opening, setOpening] = useState<string | null>(null);
  const [open, setOpen] = useState<{ form: ResearchForm; url: string } | null>(null);
  const [notice, setNotice] = useState<{ id: string; severity: 'success' | 'error'; text: string } | null>(null);

  useEffect(() => {
    let live = true;
    fetch('/api/research-forms').then((r) => r.json()).then((d) => { if (live) setForms(Array.isArray(d?.data) ? d.data : []); }).catch(() => live && setForms([]));
    return () => { live = false; };
  }, []);

  const fill = async (form: ResearchForm) => {
    if (!isAuthenticated) { login(window.location.href); return; }
    setOpening(form.id);
    setNotice(null);
    try {
      const token = await getToken();
      const res = await fetch(`/api/research-forms/${encodeURIComponent(form.id)}/session`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
        body: JSON.stringify({ gn_code: gnCode, gn_name: gnName }),
      });
      const d = await res.json().catch(() => ({}));
      if (res.status === 401) { login(window.location.href); return; }
      if (!res.ok) throw new Error(d?.error || t.error);
      if (d.status === 'answered') setNotice({ id: form.id, severity: 'success', text: t.answered });
      else if (d.fill_url) setOpen({ form, url: d.fill_url });
      else throw new Error(t.error);
    } catch (e) {
      setNotice({ id: form.id, severity: 'error', text: e instanceof Error && e.message ? e.message : t.error });
    } finally {
      setOpening(null);
    }
  };

  const c = {
    card: isDarkMode ? '#111827' : '#ffffff', text: isDarkMode ? '#f1f5f9' : '#0f172a', muted: isDarkMode ? '#94a3b8' : '#64748b',
    border: isDarkMode ? 'rgba(255,255,255,0.08)' : '#e6eaf0', accent: '#14b8a6',
  };

  if (forms === null) return <Skeleton variant="rounded" height={120} sx={{ borderRadius: '20px', mb: 4 }} />;
  if (forms.length === 0) return null;

  return (
    <Box component="section" aria-labelledby="research-forms-heading" sx={{ bgcolor: c.card, border: `1px solid ${c.border}`, borderRadius: '20px', p: { xs: 2, md: 3 }, mb: 4 }}>
      <Typography id="research-forms-heading" component="h2" sx={{ fontSize: '1.15rem', fontWeight: 800, color: c.text }}>{t.heading}</Typography>
      <Typography sx={{ fontSize: '0.88rem', color: c.muted, mt: 0.5, mb: 2 }}>{t.help}</Typography>
      <Box sx={{ display: 'grid', gap: 1.5, gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' } }}>
        {forms.map((f) => (
          <Box key={f.id} sx={{ border: `1px solid ${c.border}`, borderRadius: '14px', p: 2, display: 'flex', flexDirection: 'column', gap: 1 }}>
            <Box sx={{ display: 'flex', gap: 1.25, alignItems: 'flex-start' }}>
              <AssignmentRoundedIcon sx={{ color: c.accent, mt: 0.25 }} />
              <Box sx={{ minWidth: 0 }}>
                <Typography sx={{ fontWeight: 700, color: c.text, lineHeight: 1.3 }}>{f.title}</Typography>
                {f.description && <Typography sx={{ fontSize: '0.85rem', color: c.muted, mt: 0.25 }}>{f.description}</Typography>}
                <Typography sx={{ fontSize: '0.78rem', color: c.muted, mt: 0.5 }}>{f.questions} {t.questions}</Typography>
              </Box>
            </Box>
            {notice?.id === f.id && <Alert severity={notice.severity} sx={{ py: 0 }}>{notice.text}</Alert>}
            <Button variant="contained" onClick={() => fill(f)} disabled={opening === f.id}
              sx={{ alignSelf: 'flex-start', bgcolor: c.accent, '&:hover': { bgcolor: '#0d9488' }, textTransform: 'none', fontWeight: 700, borderRadius: '10px' }}
              startIcon={opening === f.id ? <CircularProgress size={16} color="inherit" /> : undefined}>
              {isAuthenticated ? t.fill : t.signIn}
            </Button>
          </Box>
        ))}
      </Box>

      <Dialog open={!!open} onClose={() => setOpen(null)} fullWidth maxWidth="md" fullScreen={typeof window !== 'undefined' && window.innerWidth < 700}>
        <DialogTitle sx={{ display: 'flex', alignItems: 'center', gap: 1, pr: 1 }}>
          <Box sx={{ flex: 1, minWidth: 0, fontWeight: 700 }}>{open?.form.title}</Box>
          <IconButton onClick={() => setOpen(null)} aria-label={t.close}><CloseRoundedIcon /></IconButton>
        </DialogTitle>
        <DialogContent dividers sx={{ p: 0 }}>
          {open && <Box component="iframe" src={open.url} title={open.form.title} sx={{ width: '100%', height: { xs: 'calc(100vh - 70px)', md: '75vh' }, border: 0, display: 'block' }} />}
        </DialogContent>
      </Dialog>
    </Box>
  );
};

export default ResearchForms;
