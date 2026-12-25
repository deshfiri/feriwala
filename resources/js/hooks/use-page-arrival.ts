import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef, type RefObject } from 'react';

/**
 * Short enough never to be waited for, at the pace Search's panel and every
 * menu open at (owner, 2026-12-25: "make the page transitions smooth like
 * this"): 0.24s on the same gentle curve.
 */
const ARRIVAL: KeyframeAnimationOptions = {
    duration: 240,
    easing: 'cubic-bezier(0.2, 0, 0, 1)',
};

/**
 * Faint at first, never blank, and a short rise into place, as a menu rises
 * from its button. The rise is a few pixels only, and leaves nothing behind:
 * once it ends, the part is where it always was.
 */
const ARRIVAL_FRAMES: Keyframe[] = [
    { opacity: 0.25, transform: 'translateY(0.25rem)' },
    { opacity: 1, transform: 'none' },
];

/** The longest a rise waits for the screen to be steady. */
const STEADY_CAP_MS = 300;

/**
 * Calls `go` once the screen is steady: two frames in a row on time, after
 * whatever drawing a new page or panel needed. A rise started while a frame
 * still took a tenth of a second skipped most of its way at once (found
 * 2026-12-25, opening a product's Pricing tab). Never longer than
 * {@link STEADY_CAP_MS}. Returns a way to stop waiting.
 */
function whenSteady(go: () => void): () => void {
    const began = performance.now();
    let last = began;
    let steady = 0;
    let frame = requestAnimationFrame(function tick(now) {
        steady = now - last < 25 ? steady + 1 : 0;
        last = now;

        if (steady >= 2 || now - began > STEADY_CAP_MS) {
            go();
        } else {
            frame = requestAnimationFrame(tick);
        }
    });

    return () => cancelAnimationFrame(frame);
}

/** On the server nothing arrives: the page is simply there. */
const useBeforePaint =
    typeof window === 'undefined' ? () => {} : useLayoutEffect;

/**
 * Brings something up softly where it stands. Only its opacity and a short rise
 * move, which the browser draws by itself while the page is still getting
 * ready, and it is there from the first frame: never a blank.
 */
export function arrive(parts: Iterable<Element | null>): void {
    if (
        typeof window === 'undefined' ||
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    ) {
        return;
    }

    const held: Animation[] = [];

    for (const part of parts) {
        if (typeof part?.animate === 'function') {
            const animation = part.animate(ARRIVAL_FRAMES, ARRIVAL);

            // Held at its faint first frame until the screen is steady:
            // drawing a new page takes a tenth of a second, and a rise
            // already running spent that unseen and showed up nearly done.
            if (animation && typeof animation.pause === 'function') {
                animation.pause();
                held.push(animation);
            }
        }
    }

    if (held.length > 0) {
        whenSteady(() => held.forEach((animation) => animation.play()));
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
            return arrivePage(content.current);
        }
    }, [here, content]);
}

/** How long a page may still be settling before its rise starts anyway. */
const SETTLING_MS = 150;

/**
 * A page's parts, held faint until the page has settled, then risen together.
 *
 * Just after a page is first drawn, its parts are put in again (found
 * 2026-12-25: the rise ran on parts already off the screen, and the page
 * snapped in). So the page is watched while it settles: parts put in again
 * are held faint before they are ever drawn, and the rise starts two frames
 * after the last of them, or once {@link SETTLING_MS} have gone by.
 */
function arrivePage(content: HTMLElement): (() => void) | undefined {
    if (
        typeof window === 'undefined' ||
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    ) {
        return;
    }

    const began = performance.now();
    const held = new Map<Element, Animation>();
    let stopWaiting = () => {};

    const hold = () => {
        for (const part of partsThatArrive(content)) {
            if (held.has(part) || typeof part.animate !== 'function') {
                continue;
            }

            const animation = part.animate(ARRIVAL_FRAMES, ARRIVAL);

            if (animation && typeof animation.pause === 'function') {
                animation.pause();
                held.set(part, animation);
            }
        }
    };

    let risen = false;

    const rise = () => {
        // Once only, however it is reached.
        if (risen) {
            return;
        }

        risen = true;
        watcher.disconnect();
        held.forEach((animation, part) =>
            part.isConnected ? animation.play() : animation.cancel(),
        );
    };

    const riseSoon = () => {
        stopWaiting();
        stopWaiting = whenSteady(rise);
    };

    const watcher = new MutationObserver(() => {
        hold();

        if (performance.now() - began < SETTLING_MS) {
            riseSoon();
        }
    });

    hold();
    watcher.observe(content, { childList: true, subtree: true });
    riseSoon();

    return () => {
        stopWaiting();
        rise();
    };
}
