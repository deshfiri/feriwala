import { useLayoutEffect, useMemo, useRef, type ElementType } from 'react';
import { markupOf } from '@/lib/skeleton/markup';
import type { Trace } from '@/lib/skeleton/trace';

/** On the server there is no layout, and nothing to scroll. */
const useScrolledBack =
    typeof window === 'undefined' ? () => {} : useLayoutEffect;

/**
 * A skeleton drawn from a trace: the real screen's own boxes, with bars where
 * its words were. It is scenery -- nothing in it can be pressed, focused or read
 * out; whoever shows it says that something is loading.
 *
 * `as` lets it stand where only certain elements may: the body of a table.
 */
export default function Traced({
    trace,
    className,
    as: Tag = 'div',
}: {
    trace: Trace;
    className?: string;
    as?: ElementType;
}) {
    const root = useRef<HTMLElement>(null);
    const markup = useMemo(() => ({ __html: markupOf(trace) }), [trace]);

    // Before it is painted: a row that was scrolled sideways is so again.
    useScrolledBack(() => {
        root.current
            ?.querySelectorAll<HTMLElement>('[data-scrolled]')
            .forEach((row) => {
                row.scrollLeft = Number(row.dataset.scrolled);
            });

        // A conversation opens at its newest message: in its own panel on a
        // computer, with the whole page on a phone.
        root.current
            ?.querySelectorAll<HTMLElement>('[data-opens-at-end]')
            .forEach((part) => {
                const scrolls =
                    getComputedStyle(part).overflowY === 'auto'
                        ? part
                        : root.current!;
                scrolls.scrollTop = scrolls.scrollHeight;
            });
    }, [markup]);

    return (
        <Tag
            ref={root}
            data-skeleton=""
            aria-hidden="true"
            inert
            className={className}
            dangerouslySetInnerHTML={markup}
        />
    );
}
