// @vitest-environment jsdom

import { cleanup, render } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useSlidingLine } from '@/hooks/use-sliding-line';

const animate = vi.fn();
let lessMotion = false;
let now = 0;

/** Where each tab stands: jsdom lays nothing out. */
const PLACES: Record<string, { left: number; width: number }> = {
    row: { left: 10, width: 300 },
    all: { left: 10, width: 60 },
    store: { left: 70, width: 120 },
    wholesale: { left: 190, width: 90 },
};

function Row({ open, name = 'orders' }: { open: string; name?: string }) {
    const row = useRef<HTMLDivElement>(null);

    useSlidingLine(row, name, open);

    return (
        <div ref={row} data-place="row">
            {['all', 'store', 'wholesale'].map((key) => (
                <button
                    key={key}
                    data-place={key}
                    aria-selected={key === open}
                />
            ))}
        </div>
    );
}

beforeEach(() => {
    now += 10_000;
    vi.spyOn(performance, 'now').mockImplementation(() => now);
    animate.mockImplementation(() => ({ currentTime: 0 }));
    Element.prototype.animate = animate as never;
    lessMotion = false;
    window.matchMedia = ((query: string) => ({
        matches: lessMotion && query.includes('reduce'),
    })) as never;
    vi.stubGlobal(
        'DOMMatrixReadOnly',
        class {
            a = 1;
            e = 0;
        },
    );
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(
        function (this: Element) {
            return PLACES[this.getAttribute('data-place') ?? 'row'] as DOMRect;
        },
    );
    vi.spyOn(window, 'getComputedStyle').mockImplementation(
        (element) =>
            ({
                left: '12px',
                width: `${PLACES[element.getAttribute('data-place') ?? 'row'].width - 24}px`,
                transform: 'none',
            }) as CSSStyleDeclaration,
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    animate.mockReset();
});

/** The line under the tabs slides to the one chosen (owner, 2026-12-31). */
describe('the line under the open tab', () => {
    it('is simply there when the page opens', () => {
        render(<Row open="all" />);

        expect(animate).not.toHaveBeenCalled();
    });

    it('slides from the tab left to the tab chosen', () => {
        const { rerender } = render(<Row open="all" />);
        rerender(<Row open="store" />);

        expect(animate).toHaveBeenCalledOnce();
        const [frames, options] = animate.mock.calls[0];
        // From All's own line: 60px to the left, 36px wide against 96px.
        expect(frames).toEqual([
            { transform: 'translateX(-60px) scaleX(0.375)' },
            { transform: 'none' },
        ]);
        expect(options).toMatchObject({
            duration: 240,
            easing: 'cubic-bezier(0.2, 0, 0, 1)',
            pseudoElement: '::after',
        });
    });

    it('goes on where it was on the page the tab opens', () => {
        const { rerender, unmount } = render(<Row open="all" />);
        rerender(<Row open="wholesale" />);
        unmount();
        now += 100;
        render(<Row open="wholesale" />);

        expect(animate).toHaveBeenCalledTimes(2);
        expect(animate.mock.calls[1][0]).toEqual(animate.mock.calls[0][0]);
        expect(animate.mock.results[1].value.currentTime).toBe(100);
    });

    it('does not start again on a page that comes once it has arrived', () => {
        const { rerender, unmount } = render(<Row open="all" />);
        rerender(<Row open="wholesale" />);
        unmount();
        now += 300;
        render(<Row open="wholesale" />);

        expect(animate).toHaveBeenCalledOnce();
    });

    it('stays still for somebody who asked for less motion', () => {
        lessMotion = true;
        const { rerender } = render(<Row open="all" />);
        rerender(<Row open="store" />);

        expect(animate).not.toHaveBeenCalled();
    });
});
