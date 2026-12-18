import { Deferred, usePage } from '@inertiajs/react';
import { useRef, type ReactNode } from 'react';
import {
    SectionSkeleton,
    useRememberSection,
    type Shape,
} from '@/components/skeleton/section-skeleton';
import { useSectionArrival } from '@/hooks/use-page-arrival';
import { cn } from '@/lib/utils';

/**
 * A part of a page whose data comes after the page itself (a deferred prop),
 * standing in its own skeleton until then.
 *
 * The skeleton is traced from the section as this browser last showed it; on a
 * first visit, and on a page loaded afresh, from the one shipped with Banij. The
 * box round both is the same element, as tall as the section was the last time,
 * so nothing under it moves when the data comes. A section with nothing to show
 * takes no room at all.
 */
export default function LateSection({
    name,
    shape,
    data,
    className,
    children,
}: {
    /** Plain words and hyphens: it names a style property too. */
    name: string;
    shape: Shape;
    /** The deferred prop it waits for. */
    data: string;
    /** The spacing of the section's own parts, when it has several. */
    className?: string;
    children: ReactNode;
}) {
    const section = useRef<HTMLDivElement>(null);
    const arrived = usePage().props[data] as { error?: boolean } | undefined;
    const waiting = arrived === undefined;

    // A section that could not be worked out is no look to remember.
    useRememberSection(section, name, arrived?.error ? null : arrived);
    useSectionArrival(section, waiting);

    return (
        <div
            ref={section}
            className={cn(
                'min-w-0 not-last:empty:hidden [.grid>&]:empty:hidden',
                // At the foot of a page an empty one gives back the gap above it.
                'last:empty:-mt-4 sm:last:empty:-mt-6',
                waiting && 'overflow-clip [overflow-clip-margin:0.5rem]',
                className,
            )}
            style={waiting ? { height: `var(--late-${name})` } : undefined}
        >
            <Deferred
                data={data}
                fallback={
                    <SectionSkeleton
                        name={name}
                        shape={shape}
                        className={className}
                    />
                }
            >
                {children}
            </Deferred>
        </div>
    );
}
