import { keyframes } from '@emotion/react';

/**
 * Motion for the NDI screens. One easing, short durations, and nothing at all for readers who ask the system for less motion.
 * Movement only says where something came from or that it changed; it never delays reading.
 */
export const EASE = 'cubic-bezier(0.2, 0, 0, 1)';
const still = { '@media (prefers-reduced-motion: reduce)': { animation: 'none', transition: 'none' } };

const riseIn = keyframes`from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; }`;
const fadeIn = keyframes`from { opacity: 0; } to { opacity: 1; }`;

/** A screen, panel or tab arriving. */
export const rise = { animation: `${riseIn} 280ms ${EASE} both`, ...still };
/** Content that replaces content in the same place, where moving it would only distract. */
export const fade = { animation: `${fadeIn} 200ms ${EASE} both`, ...still };

/** Children of a list arrive one after another; only the first twelve wait, so a long list is never slow. */
export const cascade = {
  '& > *': { animation: `${riseIn} 240ms ${EASE} both` },
  ...Object.fromEntries(Array.from({ length: 12 }, (_, i) => [`& > *:nth-of-type(${i + 2})`, { animationDelay: `${(i + 1) * 24}ms` }])),
  '& > *:nth-of-type(n+14)': { animationDelay: '312ms' },
  '@media (prefers-reduced-motion: reduce)': { '& > *': { animation: 'none' } },
};

const settleIn = keyframes`from { opacity: 0.35; transform: scale(1.08); filter: blur(10px); } to { opacity: 1; transform: none; filter: none; }`;
const growIn = keyframes`from { transform: scaleX(0); } to { transform: none; }`;

/** The card's one authored moment: its picture comes into focus as the card opens. */
export const settle = { animation: `${settleIn} 1100ms ${EASE} both`, ...still };
/** The title and facts over the picture follow it. */
export const follow = (delay: number) => ({ animation: `${riseIn} 520ms ${EASE} ${delay}ms both`, ...still });
/** A measured bar fills from its start; `delay` keeps a row of them in reading order. */
export const grow = (delay: number) => ({ transformOrigin: 'left', animation: `${growIn} 560ms ${EASE} ${delay}ms both`, ...still });
