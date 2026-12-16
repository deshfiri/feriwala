import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { traceFor } from '@/lib/skeleton/memory';
import type { Trace } from '@/lib/skeleton/trace';

/**
 * How long a screen may take before its skeleton stands in: one that arrives in
 * a blink is never replaced by a placeholder first.
 */
const PATIENCE_MS = 150;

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
export function useOpeningScreen(): Trace | null {
    const page = usePage();
    const here = `${page.component} ${page.url}`;
    const [opening, setOpening] = useState<{
        trace: Trace;
        from: string;
    } | null>(null);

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
            current = id;

            timer = setTimeout(() => {
                // Something asked to stay: nothing is being opened.
                if (event.defaultPrevented) {
                    stop();

                    return;
                }

                void known.then((trace) => {
                    if (trace !== null && current === id) {
                        setOpening({ trace, from: here });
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
    }, [here]);

    return opening?.from === here ? opening.trace : null;
}
