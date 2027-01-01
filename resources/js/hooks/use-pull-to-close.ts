import { useEffect, type RefObject } from 'react';

/** How far a slow pull goes before letting go shuts the sheet. */
const FAR_ENOUGH = 96;
/** A quick flick shuts it sooner: this far, at this many pixels a millisecond. */
const FLICK = 32;
const FLICK_SPEED = 0.5;

/**
 * Pulls a bottom sheet shut with a finger, as a phone's own sheets do. The
 * sheet follows the finger down; let go far enough, or with a flick, it goes,
 * and otherwise it springs back.
 *
 * `inside` is what fills the sheet; the sheet itself, its parent, is what
 * moves. A list in it stamped `data-scrolls` keeps its own scrolling: the sheet
 * is only pulled from there once the list is at its top.
 */
export function usePullToClose(
    inside: RefObject<HTMLElement | null>,
    onClose: () => void,
): void {
    useEffect(() => {
        const element = inside.current;
        const sheet = element?.parentElement;

        if (!element || !sheet) {
            return;
        }

        let start: { x: number; y: number; at: number } | null = null;
        let pulled = 0;

        const begin = (event: TouchEvent) => {
            const list = (event.target as Element).closest('[data-scrolls]');
            const touch = event.touches[0];

            pulled = 0;
            start =
                event.touches.length === 1 && (list?.scrollTop ?? 0) <= 0
                    ? {
                          x: touch.clientX,
                          y: touch.clientY,
                          at: event.timeStamp,
                      }
                    : null;
        };

        const move = (event: TouchEvent) => {
            if (!start) {
                return;
            }

            const down = event.touches[0].clientY - start.y;
            const across = Math.abs(event.touches[0].clientX - start.x);

            // Scrolling the list, or a sideways move: not a pull.
            if (pulled === 0 && (down < 0 || across > down)) {
                start = null;

                return;
            }

            // Said from the first pixel, or the browser starts scrolling.
            if (event.cancelable) {
                event.preventDefault();
            }

            pulled = Math.max(0, down);
            sheet.style.transition = 'none';
            sheet.style.translate = `0 ${pulled}px`;
        };

        const end = (event: TouchEvent) => {
            if (!start || pulled === 0) {
                return;
            }

            const speed = pulled / Math.max(1, event.timeStamp - start.at);

            start = null;

            if (
                event.type === 'touchend' &&
                (pulled > FAR_ENOUGH || (pulled > FLICK && speed > FLICK_SPEED))
            ) {
                // It slides away from where the finger left it.
                onClose();

                return;
            }

            sheet.style.transition = 'translate 0.2s ease-out';
            sheet.style.translate = '';
        };

        element.addEventListener('touchstart', begin, { passive: true });
        element.addEventListener('touchmove', move, { passive: false });
        element.addEventListener('touchend', end);
        element.addEventListener('touchcancel', end);

        return () => {
            element.removeEventListener('touchstart', begin);
            element.removeEventListener('touchmove', move);
            element.removeEventListener('touchend', end);
            element.removeEventListener('touchcancel', end);
        };
    }, [inside, onClose]);
}
