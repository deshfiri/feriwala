import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef, type RefObject } from 'react';

/**
 * Short enough never to be waited for, at the pace Search's panel and every
 * menu open at (owner, 2026-12-25: "make the page transitions smooth like
 * this"): 0.24s on the same gentle curve. The line under the tabs moves at it
 * too ({@see useSlidingLine}).
 */
export const SETTLE = {
    duration: 240,
    easing: 'cubic-bezier(0.2, 0, 0, 1)',
};

const ARRIVAL: KeyframeAnimationOptions = SETTLE;

/**
 * Faint at first, never blank, and a short rise into place, as a menu rises
 * from its button. The rise is a few pixels only, and leaves nothing behind:
 * once it ends, the part is where it always was.
 */
const ARRIVAL_FRAMES: Keyframe[] = [
    { opacity: 0.25, transform: 'translateY(0.25rem)' },
    { opacity: 1, transform: 'none' },
];

/**
 * The longest a part is held faint while its page is drawn (owner, 2026-12-28:
 * "make everything smooth, stable in every situation", after pages felt slow
 * on a slow phone). Past this, it is simply shown: a page is never kept from
 * being read for the sake of its rise. A device that draws on time is steady
 * well within it.
 */
const HOLD_CAP_MS = 120;

/** A frame this long has visibly stuttered: three frames missed. */
const STUTTER_MS = 50;

/** Two stutters in a row and this many risings are skipped before one is tried again. */
const REST_AFTER_STUTTERS = 8;

/**
 * How this device has been drawing the rises. One that stutters twice in a row
 * shows the next {@link REST_AFTER_STUTTERS} at once, then tries one again: a
 * device that was only busy for a while (a big page, a download) moves again,
 * and one that stays slow is never made to wait.
 */
const drawing = { stutters: 0, resting: 0 };

/** For the tests: start as a device that has drawn nothing yet. */
export function forgetHowRisesWent(): void {
    drawing.stutters = 0;
    drawing.resting = 0;
}

function stuttered(): void {
    drawing.stutters += 1;

    if (drawing.stutters >= 2) {
        drawing.resting = REST_AFTER_STUTTERS;
        // One more stutter after the rest, and it rests again.
        drawing.stutters = 1;
    }
}

/**
 * For somebody who asked for less motion, and on a device that has the lite look
 * (short of power or data), nothing moves.
 */
export function movesLess(): boolean {
    return (
        typeof window === 'undefined' ||
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ||
        document.documentElement.hasAttribute('data-lite')
    );
}

/** Whether anything may rise now: nor does it while this device is resting from stutters. */
function mayRise(): boolean {
    if (movesLess()) {
        return false;
    }

    if (drawing.resting > 0) {
        drawing.resting -= 1;

        return false;
    }

    return true;
}

/**
 * Calls `go` once the screen is steady: two frames in a row on time, after
 * whatever drawing a new page or panel needed. A rise started while a frame
 * still took a tenth of a second skipped most of its way at once (found
 * 2026-12-25, opening a product's Pricing tab). If it is not steady by
 * `deadline`, it calls `giveUp` instead, and a timer does so too when the
 * browser draws no frames at all (a tab in the background). Returns a way to
 * stop waiting.
 */
function whenSteady(
    go: () => void,
    giveUp: () => void,
    deadline: number,
): () => void {
    let last = performance.now();
    let steady = 0;
    let done = false;

    const end = (how: () => void) => {
        if (!done) {
            done = true;
            cancelAnimationFrame(frame);
            clearTimeout(timer);
            how();
        }
    };

    let frame = requestAnimationFrame(function tick(now) {
        steady = now - last < 25 ? steady + 1 : 0;
        last = now;

        if (steady >= 2) {
            end(go);
        } else if (now >= deadline) {
            end(giveUp);
        } else {
            frame = requestAnimationFrame(tick);
        }
    });

    const timer = setTimeout(
        () => end(giveUp),
        Math.max(0, deadline - performance.now()) + 50,
    );

    return () => {
        done = true;
        cancelAnimationFrame(frame);
        clearTimeout(timer);
    };
}

/** Shows every part at once, where it always was. */
function showAtOnce(animations: Iterable<Animation>): void {
    for (const animation of animations) {
        animation.cancel?.();
    }
}

/**
 * Plays the rises, and watches them: should a frame stutter on the way, every
 * part is shown at once rather than juddering into place, and the device is
 * noted as one that stutters. A rise that ran smoothly clears that note.
 */
function rise(animations: Animation[]): void {
    animations.forEach((animation) => animation.play());

    const began = performance.now();
    let last = began;

    requestAnimationFrame(function watch(now) {
        if (now - last >= STUTTER_MS) {
            showAtOnce(animations);
            stuttered();
        } else if (now - began <= Number(ARRIVAL.duration)) {
            last = now;
            requestAnimationFrame(watch);
        } else {
            drawing.stutters = 0;
        }
    });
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
    if (!mayRise()) {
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
        whenSteady(
            () => rise(held),
            () => {
                showAtOnce(held);
                stuttered();
            },
            performance.now() + HOLD_CAP_MS,
        );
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
 * A filter, a page turn or a refresh is the same page still ({@see arrive}). Nor
 * does one rise whose skeleton stood for it: that dissolves off it instead.
 */
export function usePageArrival(
    content: RefObject<HTMLElement | null>,
    stoodFor?: RefObject<boolean>,
): void {
    const page = usePage();
    const here = `${page.component} ${page.url.split(/[?#]/)[0]}`;
    const last = useRef(here);

    useBeforePaint(() => {
        if (last.current === here) {
            return;
        }

        last.current = here;

        if (content.current && !stoodFor?.current) {
            return arrivePage(content.current);
        }
    }, [here, content, stoodFor]);
}

/** How long a page may still be settling and have the parts it puts in again held too. */
const SETTLING_MS = 100;

/**
 * A page's parts, held faint until the page has settled, then risen together.
 *
 * Just after a page is first drawn, its parts are put in again (found
 * 2026-12-25: the rise ran on parts already off the screen, and the page
 * snapped in). So the page is watched while it settles: parts put in again
 * are held faint before they are ever drawn, and the rise starts two frames
 * after the last of them. Held no longer than {@link HOLD_CAP_MS} in all: a
 * page that is not steady by then is simply shown.
 */
function arrivePage(content: HTMLElement): (() => void) | undefined {
    if (!mayRise()) {
        return;
    }

    const began = performance.now();
    const deadline = began + HOLD_CAP_MS;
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

    let over = false;

    /** Once only, however it is reached: a part taken out is let go. */
    const settle = (how: (animations: Animation[]) => void) => {
        if (over) {
            return;
        }

        over = true;
        stopWaiting();
        watcher.disconnect();

        const shown: Animation[] = [];

        held.forEach((animation, part) =>
            part.isConnected ? shown.push(animation) : animation.cancel?.(),
        );
        how(shown);
    };

    const riseSoon = () => {
        stopWaiting();
        stopWaiting = whenSteady(
            () => settle(rise),
            () =>
                settle((animations) => {
                    showAtOnce(animations);
                    stuttered();
                }),
            deadline,
        );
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

    // Left before it rose: what is still held is shown where it is.
    return () => settle(showAtOnce);
}

/**
 * The same soft rise for what is in a card that itself stays: the next sign-in
 * page, the next step of one. `shown` says what is in it now. What was there
 * when the card came does not rise again.
 */
export function useArrivalOfNext(
    card: RefObject<HTMLElement | null>,
    shown: string,
): void {
    const before = useRef(shown);

    useBeforePaint(() => {
        if (before.current === shown) {
            return;
        }

        before.current = shown;

        if (card.current instanceof HTMLElement) {
            return arrivePage(card.current);
        }
        // The card is the same one throughout.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [shown]);
}
