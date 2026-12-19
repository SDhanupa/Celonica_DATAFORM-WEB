import React, { useState } from 'react';
import { Box, Typography } from '@mui/material';
import ImageOutlined from '@mui/icons-material/ImageOutlined';

export interface CardImage { url: string; alt_text?: string | null; owner?: string | null; licence_version?: string | null; origin?: string; of?: Record<'name_en' | 'name_si' | 'name_ta', string | null> | null }

/** Who made the picture and under which licence, as open licences ask for. */
export const creditText = (image: CardImage) => [image.owner, image.licence_version].filter(Boolean).join(' · ');

/** The picture of an item, always 16:9, or the one standard placeholder when it has none or the file cannot be shown. */
export const CardPicture: React.FC<{ image?: CardImage | null; emptyText: string; icon?: React.ReactNode; sx?: object }> = ({ image, emptyText, icon, sx }) => {
  const [broken, setBroken] = useState('');
  const frame = { width: '100%', aspectRatio: '16 / 9', display: 'block', overflow: 'hidden', ...sx };
  if (image && broken !== image.url) return <Box component="img" src={image.url} alt={image.alt_text ?? ''} loading="lazy" decoding="async" draggable={false} onError={() => setBroken(image.url)} sx={{ ...frame, objectFit: image.origin === 'category' ? 'contain' : 'cover', bgcolor: '#eef2ef' }} />;
  return (
    <Box sx={{ ...frame, display: 'grid', placeItems: 'center', bgcolor: '#eef2ef', color: '#4B5650' }}>
      <Box sx={{ textAlign: 'center', '& svg': { fontSize: 32, display: 'block', mx: 'auto' } }}>
        {icon ?? <ImageOutlined />}
        <Typography sx={{ color: 'inherit', fontSize: '0.75rem', mt: 0.5 }}>{emptyText}</Typography>
      </Box>
    </Box>
  );
};

/**
 * The face of a Universal Data Card: picture, where the item belongs, its name, and what stands below the name. The Data Card
 * and Rapid Fire show the same face, so an item looks the same wherever people meet it. `wide` puts the picture beside the text
 * where there is room; `titleSx` lets each screen keep its own type size.
 */
const CardFace: React.FC<{ picture: React.ReactNode; above?: React.ReactNode; title: string; heading?: 'h1' | 'h2'; titleSx?: object; wide?: boolean; sx?: object; children?: React.ReactNode }> = ({ picture, above, title, heading = 'h2', titleSx, wide, sx, children }) => (
  <Box sx={wide ? { display: 'grid', gridTemplateColumns: { xs: 'minmax(0, 1fr)', sm: '240px minmax(0, 1fr)', xl: '300px minmax(0, 1fr)' }, gap: { xs: 2, sm: 3 }, alignItems: 'start' } : undefined}>
    <Box sx={{ minWidth: 0 }}>{picture}</Box>
    <Box sx={{ minWidth: 0, ...sx }}>
      {above}
      <Typography component={heading} sx={{ fontWeight: 600, overflowWrap: 'anywhere', ...titleSx }}>{title}</Typography>
      {children}
    </Box>
  </Box>
);
export default CardFace;
