import { useLayoutEffect, useRef, useState, type CSSProperties, type PointerEvent as ReactPointerEvent } from 'react';
import styles from './lite-charts.module.css';

/*
 * Small SVG charts for the dashboard: an area trend and a donut, drawn by hand in the Fiori chart
 * look (theme colors, dashed grid, a tooltip on hover). They replace @ui5/webcomponents-react-charts
 * there, which pulled recharts, d3 and lodash in — ~530 KB (gzip) for two charts.
 */

const ORDERED_COLORS = Array.from({ length: 12 }, (_, i) => `var(--sapChart_OrderedColor_${i + 1})`);

/** the element's width, kept up to date (the charts draw in real pixels so text never stretches) */
function useWidth<T extends HTMLElement>() {
    const ref = useRef<T>(null);
    const [width, setWidth] = useState(0);
    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;
        const update = () => setWidth(Math.floor(el.getBoundingClientRect().width));
        update();
        const observer = new ResizeObserver(update);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    return [ref, width] as const;
}

/** round axis maximum and its ticks: 0, step, 2·step … ≥ max (steps of 1, 2, 2.5 or 5 × 10ⁿ) */
export function niceTicks(max: number, count = 4): number[] {
    if (!(max > 0)) return [0, 1];
    const raw = max / count;
    const magnitude = 10 ** Math.floor(Math.log10(raw));
    const step = ([1, 2, 2.5, 5, 10].find((m) => m * magnitude >= raw) ?? 10) * magnitude;
    const top = Math.ceil(max / step) * step;
    const ticks: number[] = [];
    for (let v = 0; v <= top + step / 1e6; v += step) ticks.push(Number(v.toPrecision(12)));
    return ticks;
}

const formatNumber = (value: number) => value.toLocaleString();

export interface AreaTrendPoint {
    label: string;
    value: number;
}

export function AreaTrendChart({
    data,
    seriesLabel,
    height = 260,
    color = 'var(--sapBrandColor)',
    style,
}: {
    data: AreaTrendPoint[];
    seriesLabel: string;
    height?: number;
    color?: string;
    style?: CSSProperties;
}) {
    const [ref, width] = useWidth<HTMLDivElement>();
    const [hover, setHover] = useState<number | null>(null);

    const margin = { top: 20, right: 20, bottom: 28, left: 44 };
    const plotW = Math.max(0, width - margin.left - margin.right);
    const plotH = Math.max(0, height - margin.top - margin.bottom);
    const ticks = niceTicks(Math.max(0, ...data.map((d) => d.value)));
    const top = ticks[ticks.length - 1] || 1;
    const x = (i: number) => margin.left + (data.length <= 1 ? plotW / 2 : (i / (data.length - 1)) * plotW);
    const y = (v: number) => margin.top + plotH - (v / top) * plotH;

    const line = data.map((d, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(d.value).toFixed(1)}`).join('');
    const area = data.length ? `${line}L${x(data.length - 1).toFixed(1)},${y(0)}L${x(0).toFixed(1)},${y(0)}Z` : '';
    // as many x labels as fit (~56px each), always including the last point
    const labelEvery = Math.max(1, Math.ceil(data.length / Math.max(1, Math.floor(plotW / 56))));

    const onPointer = (e: ReactPointerEvent<SVGRectElement>) => {
        if (!data.length || plotW <= 0) return;
        const box = e.currentTarget.getBoundingClientRect();
        const ratio = (e.clientX - box.left) / box.width;
        setHover(Math.min(data.length - 1, Math.max(0, Math.round(ratio * (data.length - 1)))));
    };

    const total = data.reduce((sum, d) => sum + d.value, 0);
    const point = hover !== null ? data[hover] : null;

    return (
        <div ref={ref} className={styles.chart} style={{ height, ...style }}>
            {width > 0 && (
                <svg width={width} height={height} role="img" aria-label={`${seriesLabel}: ${formatNumber(total)}`}>
                    {ticks.map((t) => (
                        <g key={t}>
                            <line className={styles.grid} x1={margin.left} x2={margin.left + plotW} y1={y(t)} y2={y(t)} />
                            <text className={styles.axisText} x={margin.left - 8} y={y(t)} textAnchor="end" dominantBaseline="middle">
                                {formatNumber(t)}
                            </text>
                        </g>
                    ))}
                    {data.map((d, i) =>
                        i % labelEvery === 0 || i === data.length - 1 ? (
                            <text key={i} className={styles.axisText} x={x(i)} y={height - 8} textAnchor="middle">
                                {d.label}
                            </text>
                        ) : null,
                    )}
                    <path d={area} fill={color} className={styles.area} />
                    <path d={line} stroke={color} className={styles.line} />
                    {point && hover !== null && (
                        <g>
                            <line className={styles.cursor} x1={x(hover)} x2={x(hover)} y1={margin.top} y2={margin.top + plotH} />
                            <circle cx={x(hover)} cy={y(point.value)} r={4.5} fill={color} className={styles.dot} />
                        </g>
                    )}
                    <rect
                        x={margin.left}
                        y={margin.top}
                        width={plotW}
                        height={plotH}
                        fill="transparent"
                        onPointerMove={onPointer}
                        onPointerDown={onPointer}
                        onPointerLeave={() => setHover(null)}
                    />
                </svg>
            )}
            {point && hover !== null && (
                <div
                    className={styles.tooltip}
                    style={{ left: Math.min(Math.max(x(hover), 70), width - 70), top: Math.max(0, y(point.value) - 12) }}
                    role="status"
                >
                    <div className={styles.tooltipTitle}>{point.label}</div>
                    <div className={styles.tooltipRow}>
                        <span className={styles.swatch} style={{ background: color }} />
                        {seriesLabel}: <b>{formatNumber(point.value)}</b>
                    </div>
                </div>
            )}
        </div>
    );
}

export interface DonutSlice {
    label: string;
    value: number;
}

export function DonutChart({ data, height = 260, style }: { data: DonutSlice[]; height?: number; style?: CSSProperties }) {
    const [hover, setHover] = useState<number | null>(null);
    const total = data.reduce((sum, d) => sum + Math.max(0, d.value), 0);
    // drawn in a 200×200 viewBox that scales into whatever height the legend leaves
    const size = 200;
    const radius = size / 2 - 6;
    const thickness = radius * 0.38;
    const center = size / 2;

    // one arc per slice, clockwise from 12 o'clock
    let angle = -Math.PI / 2;
    const arcs = data.map((d, i) => {
        const sweep = total > 0 ? (Math.max(0, d.value) / total) * Math.PI * 2 : 0;
        const start = angle;
        angle += sweep;
        return { ...d, i, start, end: angle, sweep };
    });
    const point = (a: number, r: number) => `${(center + r * Math.cos(a)).toFixed(2)},${(center + r * Math.sin(a)).toFixed(2)}`;
    const arcPath = (start: number, end: number, outer: number, inner: number) => {
        const large = end - start > Math.PI ? 1 : 0;
        return `M${point(start, outer)}A${outer},${outer} 0 ${large} 1 ${point(end, outer)}L${point(end, inner)}A${inner},${inner} 0 ${large} 0 ${point(start, inner)}Z`;
    };
    const active = hover !== null ? arcs[hover] : null;

    return (
        <div className={styles.chart} style={{ height, ...style }}>
            <div className={styles.donutArea}>
                <svg
                    viewBox={`0 0 ${size} ${size}`}
                    className={styles.donutSvg}
                    role="img"
                    aria-label={data.map((d) => `${d.label}: ${formatNumber(d.value)}`).join(', ')}
                    onPointerLeave={() => setHover(null)}
                >
                    {arcs.map((a) =>
                        a.sweep <= 0 ? null : a.sweep >= Math.PI * 2 - 1e-6 ? (
                            // a single 100 % slice: a ring (an arc can't start and end at the same point)
                            <circle
                                key={a.i}
                                cx={center}
                                cy={center}
                                r={radius - thickness / 2}
                                fill="none"
                                stroke={ORDERED_COLORS[a.i % ORDERED_COLORS.length]}
                                strokeWidth={thickness}
                                onPointerEnter={() => setHover(a.i)}
                            />
                        ) : (
                            <path
                                key={a.i}
                                d={arcPath(a.start, a.end, hover === a.i ? radius + 3 : radius, radius - thickness)}
                                fill={ORDERED_COLORS[a.i % ORDERED_COLORS.length]}
                                className={styles.slice}
                                onPointerEnter={() => setHover(a.i)}
                                onPointerDown={() => setHover(a.i)}
                            />
                        ),
                    )}
                    <text className={styles.donutTotal} x={center} y={center} textAnchor="middle" dominantBaseline="middle">
                        {active ? `${Math.round((active.value / (total || 1)) * 100)}%` : formatNumber(total)}
                    </text>
                </svg>
                {active && (
                    <div className={styles.tooltip} style={{ left: '50%', top: 0 }} role="status">
                        <div className={styles.tooltipRow}>
                            <span className={styles.swatch} style={{ background: ORDERED_COLORS[active.i % ORDERED_COLORS.length] }} />
                            {active.label}: <b>{formatNumber(active.value)}</b>
                        </div>
                    </div>
                )}
            </div>
            <ul className={styles.legend}>
                {data.map((d, i) => (
                    <li
                        key={i}
                        className={hover !== null && hover !== i ? styles.legendDim : undefined}
                        onPointerEnter={() => setHover(i)}
                        onPointerLeave={() => setHover(null)}
                    >
                        <span className={styles.swatch} style={{ background: ORDERED_COLORS[i % ORDERED_COLORS.length] }} />
                        {d.label}
                    </li>
                ))}
            </ul>
        </div>
    );
}
