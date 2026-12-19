/** Colours and corners of a category page. `land` is the look of Resources & Research: emerald, warm neutrals and square corners. */
export const pageColors = (dark: boolean, land: boolean) => ({
  ...(land ? {
    bg: dark ? '#0c1512' : '#f7f9f7', card: dark ? '#12201a' : '#ffffff', text: dark ? '#eaf3ee' : '#10211a', muted: dark ? '#a3b9ae' : '#4d6158', faint: dark ? '#8ea49a' : '#5f7269',
    border: dark ? 'rgba(234,243,238,0.16)' : '#d3ddd7', tint: dark ? 'rgba(92,201,160,0.14)' : '#e6f3ec', chipBg: dark ? 'rgba(234,243,238,0.07)' : '#edf2ef', nav: dark ? 'rgba(12,21,18,0.94)' : 'rgba(255,255,255,0.94)',
    accent: dark ? '#6fd0aa' : '#087f5b', accentBg: '#087f5b', accentHover: '#066447',
  } : {
    bg: dark ? '#0b1120' : '#f7f9fc', card: dark ? '#111827' : '#ffffff', text: dark ? '#f1f5f9' : '#0f172a', muted: dark ? '#94a3b8' : '#64748b', faint: dark ? '#64748b' : '#94a3b8',
    border: dark ? 'rgba(255,255,255,0.08)' : '#e6eaf0', tint: dark ? 'rgba(37,99,235,0.16)' : 'rgba(37,99,235,0.08)', chipBg: dark ? 'rgba(255,255,255,0.06)' : '#f1f5f9', nav: dark ? 'rgba(11,17,32,0.9)' : 'rgba(255,255,255,0.9)',
    accent: '#2563eb', accentBg: '#2563eb', accentHover: '#1d4ed8',
  }),
  land,
  round: (radius: string) => (land ? 0 : radius),
});
export type PageColors = ReturnType<typeof pageColors>;
