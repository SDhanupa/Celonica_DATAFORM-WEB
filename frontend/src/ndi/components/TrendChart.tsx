import React from 'react';
import { Box } from '@mui/material';
import { LineChart } from '@mui/x-charts/LineChart';
import { fmt } from '../ui';
import { num } from '../i18n';

// Checked for colour-blind separation as a set (worst pair ΔE 7.0), so lines also carry a legend and every chart has its table.
const COLORS = ['#087f5b', '#d9601c', '#2f7fe0', '#e07aa8'];

/** One measure over time for up to four areas. A period without a figure leaves a gap; it is never drawn as zero. */
const TrendChart: React.FC<{ periods: string[]; series: { id: string; name: string; values: (number | null)[] }[]; unit?: string | null; valueType?: string; height?: number; title: string }> = ({ periods, series, unit, valueType, height = 240, title }) => (
  <Box role="img" aria-label={title} sx={{ width: '100%', '& .MuiLineElement-root': { strokeWidth: 2 }, '& .MuiChartsGrid-line': { stroke: '#e9ede9' }, '& .MuiChartsAxis-tickLabel': { fill: '#606b64 !important' }, '& .MuiChartsAxis-line, & .MuiChartsAxis-tick': { stroke: '#c9d1cb' } }}>
    <LineChart height={height} grid={{ horizontal: true }} margin={{ left: 64, right: 24, top: series.length > 1 ? 48 : 16, bottom: 28 }}
      xAxis={[{ scaleType: 'point', data: periods }]} yAxis={[{ valueFormatter: (v: number) => num(v) }]}
      series={series.slice(0, COLORS.length).map((s, i) => ({ id: s.id, label: s.name, data: s.values, color: COLORS[i], showMark: true, curve: 'linear' as const, connectNulls: false, valueFormatter: (v: number | null) => fmt(v, unit, valueType) }))}
      slotProps={{ legend: { hidden: series.length < 2, position: { vertical: 'top', horizontal: 'left' }, labelStyle: { fontSize: 13 }, itemMarkHeight: 3, itemMarkWidth: 16 } }} />
  </Box>
);
export default TrendChart;
