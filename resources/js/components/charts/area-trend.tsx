import { useState, useSyncExternalStore } from 'react';
import ChartTooltip from '@/components/charts/chart-tooltip';
import { useMeasuredWidth } from '@/hooks/use-measured-width';
import {
    areaPath,
    buildScales,
    hasPlottableData,
    linePath,
    niceTicks,
    plottableRuns,
    seriesColor,
} from '@/lib/chart';
import type { ChartAxisTick, ChartSeries } from '@/types';

/** A phone's screen: Tailwind's `sm`, written the same way. */
const PHONE_QUERY = '(width < 40rem)';

/** How tall a chart may be on a phone, whatever height it asks for. */
const PHONE_HEIGHT = 220;

/** The size of the axis labels, as their class (`text-[11px]`) sets it. */
const AXIS_FONT_SIZE = '11px';

function subscribeToPhoneQuery(onChange: () => void): () => void {
    if (typeof window.matchMedia !== 'function') {
        return () => {};
    }

    const query = window.matchMedia(PHONE_QUERY);
    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}

function onPhone(): boolean {
    return (
        typeof window.matchMedia === 'function' &&
        window.matchMedia(PHONE_QUERY).matches
    );
}

let measure: CanvasRenderingContext2D | null | undefined;

/**
 * How wide the widest axis label is, in the axis' own type.
 *
 * The labels are the server's strings, so their length is not known until
 * they arrive: a fixed margin cut the currency sign off a six-figure amount.
 * Without a canvas to measure on, a generous guess per character.
 */
function widestLabel(labels: string[]): number {
    if (measure === undefined) {
        measure = document.createElement('canvas').getContext('2d');
    }

    const context = measure;

    if (context === null) {
        return Math.max(0, ...labels.map((label) => label.length * 6.5));
    }

    // The page's own face: Poppins, or the Bangla one on a Bangla page.
    context.font = `${AXIS_FONT_SIZE} ${getComputedStyle(document.body).fontFamily}`;

    return Math.max(
        0,
        ...labels.map((label) => context.measureText(label).width),
    );
}

/**
 * A value over time (§33.3).
 *
 * Drawn as plain SVG. A charting library would bring a second layout engine and
 * a second palette into a page that already has both, for a line, a fill and an
 * axis — and this one is scaled by the same tokens as everything around it, so
 * it re-themes in dark mode without being told.
 *
 * The fill is flat, not a gradient. §33.1 rules gradients out, and a fade adds
 * nothing here anyway — the line carries the shape and the fill only says which
 * side of it is "under".
 *
 * `ticks` come from the server for money axes, already carrying their labels, so
 * an amount is never assembled in the browser (§36.1). Without them the axis
 * picks round numbers itself, which is right for counts. The axis is as wide as
 * its longest label needs, so none is cut off at the card's edge.
 *
 * A series marked `comparison` is the period before: a dashed line in the quiet
 * ink, with no fill, drawn behind the one being read.
 *
 * On a phone it is at most 220px tall, and a finger works it the way a pointer
 * does (mobile redesign, 2026-12-15): touch the plot to read the nearest point,
 * slide sideways along it to read the others, lift to let go. Scrolling the
 * page up and down over it still works.
 */
export default function AreaTrend({
    series,
    ticks,
    height: askedHeight = 240,
    emptyMessage,
}: {
    series: ChartSeries[];
    ticks?: ChartAxisTick[];
    height?: number;
    emptyMessage: string;
}) {
    const { ref, width } = useMeasuredWidth<HTMLDivElement>();
    const [hovered, setHovered] = useState<number | null>(null);
    const phone = useSyncExternalStore(
        subscribeToPhoneQuery,
        onPhone,
        () => false,
    );
    const height = phone ? Math.min(askedHeight, PHONE_HEIGHT) : askedHeight;

    if (!hasPlottableData(series)) {
        return (
            <p
                className="text-muted-foreground flex items-center justify-center text-center text-sm"
                style={{ height }}
            >
                {emptyMessage}
            </p>
        );
    }

    const length = Math.max(...series.map((one) => one.points.length));

    // The scale's range does not depend on the frame, so the ticks — and so
    // the room their labels need — are known before the frame is.
    const range = buildScales(
        series,
        { width: 0, height: 0, left: 0, right: 0, top: 0, bottom: 0 },
        length,
    );

    const axisTicks =
        ticks ??
        niceTicks(range.min, range.max).map((value) => ({
            value,
            label: String(value),
        }));

    // Only once there is a page to measure against: never on the server.
    const labelRoom =
        width > 0
            ? Math.ceil(widestLabel(axisTicks.map((tick) => tick.label))) + 10
            : 0;

    const frame = {
        width,
        height,
        left: Math.max(ticks ? 68 : 44, labelRoom),
        right: 8,
        top: 8,
        bottom: 26,
    };

    const scales = buildScales(
        series,
        frame,
        length,
        ticks?.map((tick) => tick.value),
    );

    // Every series shares the x axis, so the labels come from whichever one runs
    // the full width of it.
    const labels =
        series.find((one) => one.points.length === length)?.points ?? [];

    const plotWidth = Math.max(0, frame.width - frame.left - frame.right);
    const slot = length > 1 ? plotWidth / (length - 1) : plotWidth;

    /** Which point the pointer is nearest, or null once it leaves. */
    const trackPointer = (event: React.PointerEvent<SVGSVGElement>) => {
        const bounds = event.currentTarget.getBoundingClientRect();
        const offset = event.clientX - bounds.left - frame.left;

        const index = Math.round(offset / (slot || 1));

        setHovered(index >= 0 && index < length ? index : null);
    };

    const active = hovered === null ? null : labels[hovered];

    return (
        <div ref={ref} className="relative" style={{ height }}>
            {width > 0 && (
                <svg
                    width={width}
                    height={height}
                    role="img"
                    aria-label={series.map((one) => one.label).join(', ')}
                    data-chart="trend"
                    // Sideways movement is the chart's; up and down still
                    // scrolls the page.
                    className="touch-pan-y"
                    onPointerDown={trackPointer}
                    onPointerMove={trackPointer}
                    onPointerLeave={() => setHovered(null)}
                >
                    {/* Horizontal rules only. Vertical ones would fence off each
                        month without helping anyone read a value off the axis. */}
                    {axisTicks.map((tick) => (
                        <g key={`grid-${tick.value}`}>
                            <line
                                x1={frame.left}
                                x2={width - frame.right}
                                y1={scales.y(tick.value)}
                                y2={scales.y(tick.value)}
                                stroke="var(--color-border)"
                            />
                            <text
                                x={frame.left - 8}
                                y={scales.y(tick.value)}
                                textAnchor="end"
                                dominantBaseline="middle"
                                className="fill-muted-foreground text-[11px]"
                            >
                                {tick.label}
                            </text>
                        </g>
                    ))}

                    {labels.map((point, index) => {
                        // Thin out labels rather than let them collide; the
                        // tooltip names the exact month on hover regardless.
                        const every = Math.ceil(
                            length / Math.max(1, plotWidth / 64),
                        );

                        // The last one is always written, so whatever would run
                        // into it is left out.
                        const last = index === length - 1;

                        if (
                            !last &&
                            (index % every !== 0 || length - 1 - index < every)
                        ) {
                            return null;
                        }

                        return (
                            <text
                                key={`label-${point.label}-${index}`}
                                x={scales.x(index)}
                                y={height - 8}
                                // The end labels anchor inward. Centred, the
                                // first and last sit half off the plot and get
                                // clipped by the card.
                                textAnchor={
                                    index === 0
                                        ? 'start'
                                        : index === length - 1
                                          ? 'end'
                                          : 'middle'
                                }
                                className="fill-muted-foreground text-[11px]"
                            >
                                {point.label}
                            </text>
                        );
                    })}

                    {/* The comparison first, so it lies behind. */}
                    {[...series]
                        .sort(
                            (one, other) =>
                                Number(other.comparison ?? false) -
                                Number(one.comparison ?? false),
                        )
                        .map((one) =>
                            plottableRuns(one, length).map((run, position) => (
                                <g key={`${one.key}-${position}`}>
                                    {!one.comparison && (
                                        <path
                                            d={areaPath(run, scales)}
                                            fill={seriesColor(one)}
                                            fillOpacity={0.1}
                                        />
                                    )}
                                    <path
                                        d={linePath(run, scales)}
                                        fill="none"
                                        stroke={seriesColor(one)}
                                        strokeWidth={one.comparison ? 1.5 : 2}
                                        strokeDasharray={
                                            one.comparison ? '4 4' : undefined
                                        }
                                        strokeOpacity={
                                            one.comparison ? 0.55 : undefined
                                        }
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                </g>
                            )),
                        )}

                    {hovered !== null && (
                        <g>
                            <line
                                x1={scales.x(hovered)}
                                x2={scales.x(hovered)}
                                y1={frame.top}
                                y2={height - frame.bottom}
                                stroke="var(--color-border)"
                            />

                            {series.map((one) => {
                                const point = one.points[hovered];

                                if (point === undefined) {
                                    return null;
                                }

                                return (
                                    <circle
                                        key={`dot-${one.key}`}
                                        cx={scales.x(hovered)}
                                        cy={scales.y(point.value)}
                                        r={4}
                                        fill={seriesColor(one)}
                                        // A ring in the surface colour keeps the
                                        // dot legible where it crosses its line.
                                        stroke="var(--color-card)"
                                        strokeWidth={2}
                                    />
                                );
                            })}
                        </g>
                    )}
                </svg>
            )}

            {hovered !== null && active && (
                <div
                    className="pointer-events-none absolute top-0 z-10 -translate-x-1/2"
                    style={{
                        // Kept inside the plot, so a tooltip on the last month
                        // does not hang off the edge of the card.
                        left: Math.min(
                            Math.max(scales.x(hovered), frame.left + 60),
                            width - 60,
                        ),
                    }}
                >
                    <ChartTooltip
                        label={active.label}
                        entries={series.flatMap((one) => {
                            const point = one.points[hovered];

                            return point === undefined
                                ? []
                                : [
                                      {
                                          key: one.key,
                                          // The period before names its own
                                          // date, as the heading is this one's.
                                          name: one.comparison
                                              ? point.label
                                              : one.label,
                                          color: seriesColor(one),
                                          value: point.formatted,
                                      },
                                  ];
                        })}
                    />
                </div>
            )}
        </div>
    );
}
