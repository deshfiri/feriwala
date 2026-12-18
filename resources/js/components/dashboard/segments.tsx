import { Link } from '@inertiajs/react';
import { Change } from '@/components/dashboard/figure';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { toneColor } from '@/lib/chart';
import { cn } from '@/lib/utils';
import type { Segment, SegmentTone } from '@/types/business-dashboard';

/** Every colour from its token, so the admin's accent and dark mode both carry. */
function paint(tone: SegmentTone): string {
    if (typeof tone === 'number') {
        return toneColor(tone);
    }

    return tone === 'neutral'
        ? 'var(--color-neutral-status)'
        : `var(--color-${tone})`;
}

/**
 * One whole and its parts: a thin bar, and beneath it each part by name with its
 * figure. The bar only ranks them; the list is the answer, so nothing rests on
 * telling two colours apart (§33.9). A part with nothing in it stays in the list
 * and takes no room in the bar.
 */
export default function Segments({ segments }: { segments: Segment[] }) {
    const drawn = segments.filter((segment) => segment.value > 0);

    return (
        <div className="space-y-4">
            <div aria-hidden="true" className="flex h-2 gap-0.5">
                {drawn.length === 0 ? (
                    <span className="bg-muted w-full rounded-full" />
                ) : (
                    drawn.map((segment) => (
                        <Tooltip key={segment.key}>
                            <TooltipTrigger asChild>
                                <span
                                    className="h-full min-w-1 rounded-xs first:rounded-s-full last:rounded-e-full"
                                    style={{
                                        flexGrow: segment.value,
                                        flexBasis: 0,
                                        backgroundColor: paint(segment.tone),
                                    }}
                                />
                            </TooltipTrigger>
                            <TooltipContent>
                                {segment.label} · {segment.formatted}
                            </TooltipContent>
                        </Tooltip>
                    ))
                )}
            </div>

            <ul className="divide-y text-sm">
                {segments.map((segment) => (
                    <li
                        key={segment.key}
                        className={cn(
                            'relative flex items-center gap-2.5 py-2 first:pt-0 last:pb-0',
                            segment.value === 0 && 'text-muted-foreground',
                        )}
                    >
                        <span
                            aria-hidden="true"
                            className={cn(
                                'size-2 shrink-0 rounded-full',
                                segment.value === 0 && 'opacity-40',
                            )}
                            style={{ backgroundColor: paint(segment.tone) }}
                        />
                        <span className="min-w-0 flex-1 text-pretty">
                            {segment.href ? (
                                <Link
                                    href={segment.href}
                                    className="underline-offset-4 after:absolute after:inset-0 hover:underline"
                                >
                                    {segment.label}
                                </Link>
                            ) : (
                                segment.label
                            )}
                        </span>
                        <Change change={segment.change} />
                        <span className="tabular shrink-0 font-semibold">
                            {segment.formatted}
                        </span>
                        {segment.share !== undefined && (
                            <span className="tabular text-muted-foreground w-12 shrink-0 text-end text-xs">
                                {segment.share === null
                                    ? '—'
                                    : `${segment.share}%`}
                            </span>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}
