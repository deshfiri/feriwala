import { useLayoutEffect, useRef, type RefObject } from 'react';
import { movesLess, SETTLE } from '@/hooks/use-page-arrival';

/** The open tab, whether the row narrows a page or leads to pages of its own. */
const OPEN = '[aria-selected="true"], [aria-current="page"]';

/** Where a tab's line lies in its row, however far the row is scrolled. */
type Line = { x: number; width: number };

/**
 * The slide under way. A tab that opens a page puts a new row on the screen, often
 * before the line has arrived: that row takes the slide over where it was, so
 * the line never jumps the rest of the way.
 */
let slide: { row: string; to: string; from: Line; began: number } | null = null;

function lineOf(row: HTMLElement, tab: HTMLElement): Line | null {
    const box = tab.getBoundingClientRect();

    if (box.width === 0) {
        return null;
    }

    const style = getComputedStyle(tab, '::after');
    const width = parseFloat(style.width);
    const left = parseFloat(style.left);
    // A line still on its way is where it has got to, not where it was going.
    const moved = new DOMMatrixReadOnly(
        style.transform === 'none' ? '' : style.transform,
    );

    return width > 0 && !Number.isNaN(left)
        ? {
              x:
                  box.left -
                  row.getBoundingClientRect().left +
                  row.scrollLeft +
                  left +
                  moved.e,
              width: width * moved.a,
          }
        : null;
}

/** Ends whatever still moves this tab's own line. */
function rest(tab: HTMLElement): void {
    tab.getAnimations?.({ subtree: true }).forEach((animation) => {
        const effect = animation.effect;

        if (
            effect instanceof KeyframeEffect &&
            effect.target === tab &&
            effect.pseudoElement === '::after' &&
            animation.id === 'tab-line'
        ) {
            animation.cancel();
        }
    });
}

/**
 * The line under the open tab slides to the one just chosen (owner, 2026-12-31:
 * "animation and smoothness consistent"), on the curve and in the time that
 * every page and panel arrives. Only the line is moved, by the browser itself,
 * so nothing is laid out again. It is simply there when the page opens, and
 * for somebody who asked for less motion.
 *
 * `name` is the same for a row on every page that shows it; `open` changes with
 * the choice.
 */
export function useSlidingLine(
    rowRef: RefObject<HTMLElement | null>,
    name: string,
    open: string | undefined,
): void {
    const last = useRef<HTMLElement | null>(null);

    useLayoutEffect(() => {
        const row = rowRef.current;
        const tab = row?.querySelector<HTMLElement>(OPEN) ?? null;
        const before = last.current;

        last.current = tab;

        if (!row || !tab || !open || before === tab || movesLess()) {
            return;
        }

        const now = performance.now();
        let from: Line | null = null;
        let began = now;

        if (before) {
            from = row.contains(before) ? lineOf(row, before) : null;
            rest(before);
        } else if (
            slide?.row === name &&
            slide.to === open &&
            now - slide.began < SETTLE.duration
        ) {
            ({ from, began } = slide);
        }

        rest(tab);

        const to = lineOf(row, tab);

        if (!from || !to || typeof tab.animate !== 'function') {
            return;
        }

        const animation = tab.animate(
            [
                {
                    transform: `translateX(${from.x - to.x}px) scaleX(${from.width / to.width})`,
                },
                { transform: 'none' },
            ],
            { ...SETTLE, id: 'tab-line', pseudoElement: '::after' },
        );

        animation.currentTime = now - began;
        slide = { row: name, to: open, from, began };
    }, [rowRef, name, open]);
}
