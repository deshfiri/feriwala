// @vitest-environment jsdom

import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PageErrorBoundary from '@/components/errors/page-error-boundary';
import { isStaleCode, reloadOnce } from '@/lib/reload-once';

const listeners = vi.hoisted(() => new Map<string, () => void>());

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (event: string, callback: () => void) => {
            listeners.set(event, callback);

            return () => listeners.delete(event);
        },
    },
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;
let broken = true;

function Page() {
    if (broken) {
        throw new Error('Cannot read properties of undefined');
    }

    return <p>The page</p>;
}

beforeEach(() => {
    broken = true;
    vi.spyOn(console, 'error').mockImplementation(() => {});
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
    vi.restoreAllMocks();
    sessionStorage.clear();
});

describe('PageErrorBoundary', () => {
    it('shows a way to reload instead of a white screen, and the next page starts afresh', () => {
        act(() =>
            root.render(
                <PageErrorBoundary>
                    <Page />
                </PageErrorBoundary>,
            ),
        );

        expect(
            container.querySelector('[data-test="page-error"]'),
        ).not.toBeNull();
        expect(container.querySelector('button')?.textContent).toContain(
            'Reload',
        );

        broken = false;
        act(() => listeners.get('navigate')?.());

        expect(container.textContent).toBe('The page');
    });
});

describe('reloadOnce', () => {
    it('reloads once, never twice in a row', () => {
        const reload = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue({
            reload,
        } as unknown as Location);

        expect(reloadOnce()).toBe(true);
        expect(reloadOnce()).toBe(false);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('knows code that could not be fetched from any other error', () => {
        expect(
            isStaleCode(
                new TypeError(
                    'Failed to fetch dynamically imported module: /build/assets/show-1.js',
                ),
            ),
        ).toBe(true);
        expect(isStaleCode(new Error('Something else'))).toBe(false);
    });
});
