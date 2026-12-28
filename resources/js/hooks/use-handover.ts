import { useEffect, useState } from 'react';

/** As long as `skeleton-leaving` in `skeleton.css` takes. */
const HANDOVER_MS = 160;

/** Somebody who asked for less motion, or a device short of power, sees none. */
const still = () =>
    typeof window === 'undefined' ||
    window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true ||
    document.documentElement.hasAttribute('data-lite');

/**
 * True for the moment after a wait has ended, while the skeleton comes off what
 * it stood for.
 *
 * What was waited for is there at once, whole, under its skeleton, and the
 * skeleton dissolves off it. Raising the page from faint instead, as one that had
 * no skeleton is ({@see usePageArrival}), made every card and line fade out and in
 * again between the two: a blink on every page that was waited for (2026-12-28).
 */
export function useHandover(waiting: boolean): boolean {
    const [stage, setStage] = useState<'none' | 'waiting' | 'leaving'>(
        waiting ? 'waiting' : 'none',
    );

    if (waiting && stage !== 'waiting') {
        setStage('waiting');
    } else if (!waiting && stage === 'waiting') {
        setStage(still() ? 'none' : 'leaving');
    }

    useEffect(() => {
        if (stage !== 'leaving') {
            return;
        }

        const timer = setTimeout(() => setStage('none'), HANDOVER_MS);

        return () => clearTimeout(timer);
    }, [stage]);

    return !waiting && stage === 'leaving';
}
