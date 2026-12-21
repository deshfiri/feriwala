import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef, type RefObject } from 'react';

/** Short enough never to be waited for. */
const ARRIVAL: KeyframeAnimationOptions = {
    duration: 180,
    easing: 'cubic-bezier(0.2, 0, 0, 1)',
};

/** On the server nothing arrives: the page is simply there. */
const useBeforePaint =
    typeof window === 'undefined' ? () => {} : useLayoutEffect;

/**
 * Brings something up softly where it stands. Only its opacity moves, which the
 * browser draws by itself while the page is still getting ready, and it is there
 * from the first frame: never a blank, and nothing changes place.
 */
export function arrive(parts: Iterable<Element | null>): void {
    if (
        typeof window === 'undefined' ||
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    ) {
        return;
    }

    for (const part of parts) {
        if (typeof part?.animate === 'function') {
            part.animate([{ opacity: 0.35 }, { opacity: 1 }], ARRIVAL);
        }
    }
}

/**
 * As a `ref`: a part that is put on the screen later (a block just added, a line
 * that says how a download goes) comes up as everything else does.
 */
export const arriving = (part: Element | null): void => arrive([part]);

/**
 * A section that came after its page (a dashboard's figures, a list fetched on
 * its own) comes up softly in the place of its skeleton.
 */
export function useSectionArrival(
    section: RefObject<Element | null>,
    waiting: boolean,
): void {
    const waited = useRef(waiting);

    useBeforePaint(() => {
        if (waiting) {
            waited.current = true;
        } else if (waited.current) {
            waited.current = false;
            arrive([section.current]);
        }
    }, [waiting, section]);
}

/**
 * The parts of a page that are new on it. A menu marked `data-stays` is the same
 * one as before, so it is left out, and what is beside it is taken piece by piece.
 */
export function partsThatArrive(page: Element): Element[] {
    return Array.from(page.children).flatMap((part) => {
        if (part.matches('[data-stays]')) {
            return [];
        }

        return part.querySelector('[data-stays]')
            ? partsThatArrive(part)
            : [part];
    });
}

/**
 * A page that was opened comes up softly in the place of the last one, rather than
 * replacing it between two frames.
 *
 * A filter, a page turn or a refresh is the same page still ({@see arrive}).
 */
export function usePageArrival(content: RefObject<HTMLElement | null>): void {
    const page = usePage();
    const here = `${page.component} ${page.url.split(/[?#]/)[0]}`;
    const last = useRef(here);

    useBeforePaint(() => {
        if (last.current === here) {
            return;
        }

        last.current = here;

        if (content.current) {
            arrive(partsThatArrive(content.current));
        }
    }, [here, content]);
}
