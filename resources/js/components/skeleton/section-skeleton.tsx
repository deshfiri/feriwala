import {
    useEffect,
    useState,
    useSyncExternalStore,
    type ElementType,
    type RefObject,
} from 'react';
import Traced from '@/components/skeleton/traced';
import { cn } from '@/lib/utils';
import { recall, remember, sectionKey } from '@/lib/skeleton/memory';
import { keepHeight } from '@/lib/skeleton/section-heights';
import { traceOf, type Trace } from '@/lib/skeleton/trace';

/**
 * The trace of a section shipped with Banij, from `resources/js/skeletons`:
 * what it looks like until this browser has shown it once. `cards` is its shape
 * on a phone, where that is drawn by a script rather than by the stylesheet.
 */
export type Shape = { table: Trace; cards?: Trace };

const never = () => () => {};

const prints = new WeakMap<Shape, string>();

/**
 * A few letters that change when the shipped shape does: what this browser
 * remembers of a section is of the old one from then on, and is let go.
 */
function printOf(shape: Shape): string {
    let print = prints.get(shape);

    if (print === undefined) {
        let sum = 5381;

        for (const letter of JSON.stringify(shape)) {
            sum = (Math.imul(sum, 33) ^ letter.charCodeAt(0)) >>> 0;
        }

        print = sum.toString(36);
        prints.set(shape, print);
    }

    return print;
}

/** The skeleton of part of a page: as last shown here, or as shipped. */
export function SectionSkeleton({
    name,
    shape,
    className,
    as,
}: {
    name: string;
    shape: Shape;
    className?: string;
    as?: ElementType;
}) {
    // What the server painted is kept as it is; only a page opened from within
    // Banij can start from what this browser remembers.
    const painted = useSyncExternalStore(
        never,
        () => false,
        () => true,
    );
    const [fromServer] = useState(painted);
    const remembered = fromServer
        ? null
        : recall(sectionKey(name), printOf(shape));

    if (remembered || !shape.cards) {
        return (
            <Traced
                as={as}
                trace={remembered ?? shape.table}
                className={className}
            />
        );
    }

    return (
        <>
            <Traced
                as={as}
                trace={shape.cards}
                className={cn('md:hidden', className)}
            />
            <Traced
                as={as}
                trace={shape.table}
                className={cn('max-md:hidden', className)}
            />
        </>
    );
}

/**
 * Remembers how a section looks once what it waited for is there, for the next
 * time it has to wait. `content` is that thing: a new one is a new look.
 */
export function useRememberSection(
    section: RefObject<HTMLElement | null>,
    name: string,
    content: unknown,
    shape: Shape,
): void {
    useEffect(() => {
        if (!content) {
            return;
        }

        const timer = setTimeout(() => {
            const element = section.current;

            if (!element || element.querySelector('[data-skeleton]')) {
                return;
            }

            remember(sectionKey(name), traceOf(element), printOf(shape));
            keepHeight(name, element.getBoundingClientRect().height);
        }, 500);

        return () => clearTimeout(timer);
    }, [section, name, content, shape]);
}
