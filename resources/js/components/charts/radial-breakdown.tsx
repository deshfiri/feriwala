import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { ringPath, toneColor } from '@/lib/chart';
import type { ChartSlice } from '@/types';

/**
 * How a total divides between a handful of parts (§33.3).
 *
 * The rings are the summary; the list beneath them is the answer. Reading a
 * value off a radial is guesswork at the best of times, and impossible for
 * anyone who cannot separate the colours — so every slice states its label and
 * its figure in text, and the rings only rank them at a glance (§33.9).
 *
 * Each ring is that slice's share of the whole rather than its share of the
 * largest slice, so a ring that looks half full is half the spend. Ranking
 * against the biggest slice would make the runner-up look enormous whenever the
 * leader was small.
 *
 * Deliberately capped in practice: past five or six rings they stop ranking
 * anything and a table does this job better.
 *
 * On a phone the list runs the full width under the rings rather than beside
 * them, so a label is cut short only when it really is too long for the
 * screen; so does it in a panel too narrow to hold both side by side (under
 * 19rem), where the list beside the rings cut "Delivered" and "Delivery
 * failed" to the same few letters.
 */
export default function RadialBreakdown({
    slices,
    size = 180,
    emptyMessage,
}: {
    slices: ChartSlice[];
    size?: number;
    emptyMessage: string;
}) {
    const plottable = slices.filter((slice) => slice.value > 0);

    if (plottable.length === 0) {
        return (
            <p
                className="text-muted-foreground flex items-center justify-center text-center text-sm"
                style={{ minHeight: size }}
            >
                {emptyMessage}
            </p>
        );
    }

    const total = plottable.reduce((sum, slice) => sum + slice.value, 0);

    const centre = size / 2;
    const thickness = Math.max(6, size / (plottable.length * 3.2));
    const gap = 4;

    const toneFor = (slice: ChartSlice, index: number) =>
        toneColor(slice.tone ?? (((index % 5) + 1) as ChartSlice['tone']));

    return (
        <div className="@container">
            <div className="flex flex-col items-center gap-4 sm:@min-[19rem]:flex-row sm:@min-[19rem]:gap-6">
                {/*
                 * Hidden from assistive technology on purpose: the list beside it
                 * carries the same information as text, and announcing the rings too
                 * would read every figure twice.
                 */}
                <svg
                    aria-hidden="true"
                    data-chart="rings"
                    width={size}
                    height={size}
                    className="shrink-0"
                >
                    {plottable.map((slice, index) => {
                        const radius =
                            centre - thickness / 2 - index * (thickness + gap);

                        if (radius <= 0) {
                            return null;
                        }

                        return (
                            <g key={slice.key}>
                                {/* The unfilled remainder, so a small share reads as
                                a short arc on a full ring rather than a stray
                                mark floating in space. */}
                                <circle
                                    cx={centre}
                                    cy={centre}
                                    r={radius}
                                    fill="none"
                                    stroke="var(--color-muted)"
                                    strokeWidth={thickness}
                                />

                                <path
                                    d={ringPath(
                                        centre,
                                        radius,
                                        slice.value / total,
                                    )}
                                    fill="none"
                                    stroke={toneFor(slice, index)}
                                    strokeWidth={thickness}
                                    strokeLinecap="round"
                                />
                            </g>
                        );
                    })}
                </svg>

                <ul className="w-full min-w-0 flex-1 space-y-2">
                    {plottable.map((slice, index) => (
                        <li
                            key={slice.key}
                            className="flex items-center gap-2 text-sm"
                        >
                            <span
                                aria-hidden="true"
                                className="size-2 shrink-0 rounded-full"
                                style={{
                                    backgroundColor: toneFor(slice, index),
                                }}
                            />
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <span
                                        tabIndex={0}
                                        title={slice.label}
                                        className="text-muted-foreground focus-visible:ring-ring min-w-0 flex-1 truncate rounded-sm focus-visible:ring-2 focus-visible:outline-none"
                                    >
                                        {slice.label}
                                    </span>
                                </TooltipTrigger>
                                {/*
                                 * Only needed once the label is actually cut off —
                                 * a screen reader already gets the full text from
                                 * this same span regardless of CSS truncation, so
                                 * this is purely for a sighted mouse/keyboard user
                                 * who cannot see past the ellipsis.
                                 */}
                                <TooltipContent>{slice.label}</TooltipContent>
                            </Tooltip>
                            <span className="shrink-0 font-medium tabular-nums">
                                {slice.formatted}
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}
