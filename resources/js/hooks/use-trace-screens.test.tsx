// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const { fetchShipped, bringSectionsToHand } = vi.hoisted(() => ({
    fetchShipped: vi.fn(() => Promise.resolve()),
    bringSectionsToHand: vi.fn(() => Promise.resolve()),
}));

vi.mock('@inertiajs/react', () => ({
    router: { on: vi.fn(() => () => {}) },
}));

vi.mock('@/lib/skeleton/memory', () => ({
    bringSectionsToHand,
    fetchShipped,
    panelOf: () => 'admin',
    patternOf: (path: string) => path,
    remember: vi.fn(),
}));

const { useTraceScreens } = await import('./use-trace-screens');

function TracedScreen() {
    const content = useRef<HTMLDivElement>(null);
    useTraceScreens(content);

    return <div ref={content}>A screen</div>;
}

describe('useTraceScreens', () => {
    afterEach(() => {
        vi.useRealTimers();
        fetchShipped.mockClear();
        bringSectionsToHand.mockClear();
    });

    it('does nothing once the screen has gone, though the idle moment comes later', () => {
        vi.useFakeTimers();
        const idle = window.requestIdleCallback;
        // The fallback timer, so the test decides when "idle" comes.
        delete (window as { requestIdleCallback?: unknown })
            .requestIdleCallback;

        const { unmount } = render(<TracedScreen />);
        unmount();
        vi.runAllTimers();

        expect(fetchShipped).not.toHaveBeenCalled();
        expect(bringSectionsToHand).not.toHaveBeenCalled();

        (window as { requestIdleCallback?: unknown }).requestIdleCallback =
            idle;
    });

    it('fetches the shipped skeletons when the browser is idle', () => {
        vi.useFakeTimers();
        delete (window as { requestIdleCallback?: unknown })
            .requestIdleCallback;

        render(<TracedScreen />);
        vi.advanceTimersByTime(250);

        expect(fetchShipped).toHaveBeenCalledWith('admin');
        expect(bringSectionsToHand).toHaveBeenCalled();
    });
});
