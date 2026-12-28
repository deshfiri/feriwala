import { router, usePage } from '@inertiajs/react';
import { useEffect, useState, type RefObject } from 'react';
import { rememberLead, traceAtHand, traceFor } from '@/lib/skeleton/memory';
import type { Trace } from '@/lib/skeleton/trace';
import { keepsSomething } from '@/lib/skeleton/what-stays';

/**
 * How long a screen may take before its skeleton stands in: one that arrives in
 * a blink is never replaced by a placeholder first. A tenth of a second still
 * feels like the press itself.
 */
const PATIENCE_MS = 100;

/**
 * And where the menu that was pressed stays on the screen, its entry lit at once
 * already: only the part beside it waits, and a short wait is better not seen.
 */
const PATIENCE_BESIDE_A_MENU_MS = 200;

/** A screen being opened: its skeleton, its path, and the page it is opened from. */
export type Opening = { trace: Trace; path: string; from: string };

/** The address last asked for, until its page is shown: it may lead elsewhere. */
let asked: URL | null = null;

/**
 * The trace of the screen being opened, once the wait is long enough to deserve
 * a skeleton -- or null.
 *
 * Only a move to a *different* screen counts: a filter, a page turn, a form and
 * the realtime refresh all keep the screen they are on. It listens to `before`
 * rather than `start`, because a menu entry already being fetched since the
 * pointer came near it never starts again when it is pressed.
 *
 * The skeleton ends in the very render that brings the new page, not when the
 * visit is reported finished, so nothing of the page waits behind it.
 */
export function useOpeningScreen(
    shown: RefObject<HTMLElement | null>,
): Opening | null {
    const page = usePage();
    const here = `${page.component} ${page.url}`;
    const [opening, setOpening] = useState<Opening | null>(null);

    useEffect(() => {
        if (asked !== null) {
            rememberLead(asked, new URL(page.url, window.location.origin));
            asked = null;
        }

        // The page that is shown, not every refresh of it.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [here]);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        let current: string | null = null;
        let leavingBanij = false;

        const stop = () => {
            clearTimeout(timer);
            current = null;
            setOpening(null);
        };

        const offBefore = router.on('before', (event) => {
            const { visit } = event.detail;

            if (visit.prefetch || visit.async || visit.only.length > 0) {
                return;
            }

            stop();

            if (
                visit.method !== 'get' ||
                visit.url.origin !== window.location.origin ||
                visit.url.pathname === window.location.pathname
            ) {
                return;
            }

            const id = visit.id;
            const known = traceFor(visit.url);
            let found: Trace | null = null;
            void known.then((trace) => (found = trace));
            current = id;
            asked = visit.url;

            timer = setTimeout(() => {
                // Something asked to stay: nothing is being opened.
                if (event.defaultPrevented) {
                    stop();

                    return;
                }

                // By now it is wanted: what is at hand rather than nothing yet.
                const now = found ?? traceAtHand(visit.url);

                void (now ? Promise.resolve(now) : known).then((trace) => {
                    if (trace === null || current !== id) {
                        return;
                    }

                    const show = () =>
                        current === id &&
                        setOpening({
                            trace,
                            path: visit.url.pathname,
                            from: here,
                        });

                    if (
                        shown.current &&
                        keepsSomething(trace, shown.current, visit.url.pathname)
                    ) {
                        timer = setTimeout(
                            show,
                            PATIENCE_BESIDE_A_MENU_MS - PATIENCE_MS,
                        );
                    } else {
                        show();
                    }
                });
            }, PATIENCE_MS);
        });

        const offFinish = router.on('finish', (event) => {
            // The fetch a hover began finishes before its page is shown, and a
            // visit replaced by the next one is not the one waited for.
            if (event.detail.visit.id === current && !leavingBanij) {
                stop();
            }
        });

        // A new version is out: the browser is loading the page afresh, and the
        // skeleton stays until it does.
        const offLocation = router.on('location', () => {
            leavingBanij = true;
        });

        // Shown: said here too for a page fetched on hover, whose own visit is
        // never reported finished.
        const offSuccess = router.on('success', (event) => {
            if (event.detail.visitId === current) {
                stop();
            }
        });

        const others = (
            ['navigate', 'httpException', 'networkError'] as const
        ).map((name) => router.on(name, stop));

        return () => {
            clearTimeout(timer);
            offBefore();
            offFinish();
            offLocation();
            offSuccess();
            others.forEach((off) => off());
        };
    }, [here, shown]);

    return opening?.from === here ? opening : null;
}
