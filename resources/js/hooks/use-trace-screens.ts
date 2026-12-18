import { router } from '@inertiajs/react';
import { useEffect, type RefObject } from 'react';
import {
    bringSectionsToHand,
    fetchShipped,
    panelOf,
    patternOf,
    remember,
} from '@/lib/skeleton/memory';
import { traceOf } from '@/lib/skeleton/trace';

/** After the last change of the page: long enough for late sections to settle. */
const SETTLED_MS = 400;

/**
 * A screen of thousands of rows would keep a slow phone busy for a blink; what is
 * in view of it is drawn well enough from the trace shipped for it.
 */
const MOST_ELEMENTS = 6000;

const whenIdle = (task: () => void) =>
    typeof requestIdleCallback === 'function'
        ? requestIdleCallback(task, { timeout: 3000 })
        : setTimeout(task, 200);

/**
 * Traces every screen once it has settled, so the next visit to one like it is
 * drawn from what it really looks like ({@see traceOf}).
 *
 * It runs when the browser is idle and takes some milliseconds. A screen still
 * waiting for part of its data is left until that has come.
 */
export function useTraceScreens(content: RefObject<HTMLElement | null>): void {
    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        /** The address already traced, until something else is shown. */
        let done: string | null = null;
        /**
         * False once the screen has gone. An idle callback or the fonts'
         * promise can still fire after that, and must then do nothing: in a
         * test the window itself is gone by then (2026-12-19).
         */
        let mounted = true;

        const look = () => {
            const root = content.current;

            if (
                !mounted ||
                !root ||
                document.hidden ||
                root.hasAttribute('inert') ||
                root.querySelector('[data-skeleton]') ||
                root.getElementsByTagName('*').length > MOST_ELEMENTS
            ) {
                return;
            }

            const trace = traceOf(root);

            if (trace.pieces.length === 0) {
                return;
            }

            const { pathname, search } = window.location;

            remember(patternOf(pathname), trace);
            remember(pathname + search, trace, false);
            done = window.location.href;
        };

        const soon = () => {
            // A page that asks for news every few seconds looks as it did.
            if (done === window.location.href) {
                return;
            }

            clearTimeout(timer);
            timer = setTimeout(
                () => void document.fonts?.ready.then(() => whenIdle(look)),
                SETTLED_MS,
            );
        };

        soon();
        whenIdle(() => {
            if (!mounted) {
                return;
            }

            void fetchShipped(panelOf(window.location.pathname));
            void bringSectionsToHand();
        });

        // A page, a late section, a refresh: each ends with one of these.
        const offs = [router.on('navigate', soon), router.on('finish', soon)];

        return () => {
            mounted = false;
            clearTimeout(timer);
            offs.forEach((off) => off());
        };
    }, [content]);
}
