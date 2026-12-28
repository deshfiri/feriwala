import { Deferred, usePage } from '@inertiajs/react';
import { useEffect, useRef, type ReactNode } from 'react';
import {
    SectionSkeleton,
    useRememberSection,
    type Shape,
} from '@/components/skeleton/section-skeleton';
import { useHandover } from '@/hooks/use-handover';
import { keepShown, lastShown } from '@/lib/skeleton/last-shown';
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
 *
 * It waits in its skeleton once. When the page on the screen sends for the same
 * figures again -- a refresh, another period -- the ones it shows stay, a shade
 * lighter, until the new ones take their place.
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
    const { component, props, url } = usePage();
    const arrived = props[data] as { error?: boolean } | undefined;
    // The channel is each person's own: a page is never taken for another's.
    const page = `${props.realtimeChannel ?? ''} ${component} ${url.split(/[?#]/)[0]}`;
    const shown = arrived === undefined ? lastShown(page, data) : null;
    const waiting = arrived === undefined && shown === null;
    const leaving = useHandover(waiting);

    // A section that could not be worked out is no look to remember.
    const look = arrived?.error ? null : arrived;

    useRememberSection(section, name, look, shape);

    useEffect(() => {
        if (look) {
            keepShown(page, data, children);
        }
    });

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
            data-handover={leaving ? '' : undefined}
            data-refreshing={shown === null ? undefined : ''}
            aria-busy={arrived === undefined || undefined}
        >
            {(waiting || leaving) && (
                <SectionSkeleton
                    name={name}
                    shape={shape}
                    className={cn(className, leaving && 'skeleton-leaving')}
                />
            )}
            <Deferred data={data} fallback={shown ?? <></>}>
                {children}
            </Deferred>
        </div>
    );
}
