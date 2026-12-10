"use client";

import { formatGbp, MetalRate } from "@/lib/api";

export function SpotChart({ points, label = "24ct Gold per Troy Ounce (GBP)" }: { points: MetalRate[]; label?: string }) {
  if (!points || points.length < 2) {
    return <div className="py-8 text-xs text-slate-400">Not enough historical snapshots yet.</div>;
  }

  const vals = points.map((p) => Number(p.xau_gbp_oz));
  const min = Math.min(...vals);
  const max = Math.max(...vals);
  const span = max - min || 1;
  const w = 720;
  const h = 210;
  const padX = 14;
  const padY = 18;

  const coords = points.map((p, idx) => {
    const x = padX + (idx / (points.length - 1)) * (w - padX * 2);
    const y = h - padY - ((Number(p.xau_gbp_oz) - min) / span) * (h - padY * 2);
    return [x, y] as const;
  });

  const linePath = coords.map(([x, y], i) => `${i === 0 ? "M" : "L"}${x.toFixed(1)},${y.toFixed(1)}`).join(" ");
  const areaPath = `${linePath} L${coords[coords.length - 1][0].toFixed(1)},${h - padY} L${coords[0][0].toFixed(1)},${h - padY} Z`;

  return (
    <div className="w-full">
      <div className="flex items-center justify-between text-xs mb-2">
        <span className="text-slate-400">{label}</span>
        <span>
          Range: <strong>{formatGbp(min)}</strong> – <strong>{formatGbp(max)}</strong>
        </span>
      </div>
      <svg viewBox={`0 0 ${w} ${h}`} className="w-full h-auto block">
        <defs>
          <linearGradient id="auTrendGrad" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stopColor="#E7B452" stopOpacity="0.35" />
            <stop offset="100%" stopColor="#C9A227" stopOpacity="0.02" />
          </linearGradient>
        </defs>
        <line x1={padX} y1={padY} x2={w - padX} y2={padY} stroke="currentColor" strokeOpacity="0.08" />
        <line x1={padX} y1={h / 2} x2={w - padX} y2={h / 2} stroke="currentColor" strokeOpacity="0.08" />
        <line x1={padX} y1={h - padY} x2={w - padX} y2={h - padY} stroke="currentColor" strokeOpacity="0.12" />
        <path d={areaPath} fill="url(#auTrendGrad)" />
        <path d={linePath} fill="none" stroke="#E7B452" strokeWidth="2.5" strokeLinejoin="round" />
        <circle cx={coords[coords.length - 1][0]} cy={coords[coords.length - 1][1]} r="4.5" fill="#C9A227" stroke="#FFF8EA" strokeWidth="1.2" />
      </svg>
      <div className="flex justify-between text-[11px] text-slate-400 mt-1">
        <span>{new Date(points[0].fetched_at).toLocaleString()}</span>
        <span>{new Date(points[points.length - 1].fetched_at).toLocaleString()}</span>
      </div>
    </div>
  );
}
