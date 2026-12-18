import { buildScales, linePath, plottableRuns, seriesColor } from '@/lib/chart';
import type { ChartSeries } from '@/types';

/**
 * A line the size of a word: which way something has been going, with no axis to
 * read a figure off. What it shows is said in words beside it.
 */
export default function Sparkline({
    series,
    width = 88,
    height = 20,
}: {
    series: ChartSeries;
    width?: number;
    height?: number;
}) {
    const frame = { width, height, left: 1, right: 1, top: 2, bottom: 2 };
    const scales = buildScales([series], frame, series.points.length);

    return (
        <svg
            aria-hidden="true"
            data-chart="sparkline"
            width={width}
            height={height}
            className="shrink-0"
        >
            {plottableRuns(series, series.points.length).map((run) => (
                <path
                    key={run[0].index}
                    d={linePath(run, scales)}
                    fill="none"
                    stroke={seriesColor(series)}
                    strokeWidth={1.5}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            ))}
        </svg>
    );
}
