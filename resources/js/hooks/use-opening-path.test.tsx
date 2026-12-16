// @vitest-environment jsdom

import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

type Listener = (event: { detail: unknown; defaultPrevented: boolean }) => void;

const { listeners } = vi.hoisted(() => ({
    listeners: new Map<string, Set<Listener>>(),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, listener: Listener) => {
            const all = listeners.get(name) ?? new Set();
            all.add(listener);
            listeners.set(name, all);

            return () => all.delete(listener);
        },
    },
}));

const { useOpeningPath } = await import('./use-opening-path');

const say = (name: string, detail: unknown = {}, defaultPrevented = false) =>
    act(async () => {
        listeners
            .get(name)
            ?.forEach((listener) => listener({ detail, defaultPrevented }));
        await Promise.resolve();
    });
const visit = (path: string, more: object = {}) => ({
    visit: {
        id: path,
        url: new URL(path, 'http://localhost'),
        method: 'get',
        prefetch: false,
        async: false,
        ...more,
    },
});

describe('the page being opened', () => {
    afterEach(() => listeners.clear());

    it('is known from the press until it is there', async () => {
        const { result } = renderHook(() => useOpeningPath());
        expect(result.current).toBeNull();

        await say('before', visit('/settings/appearance'));
        expect(result.current).toBe('/settings/appearance');

        await say('navigate');
        expect(result.current).toBeNull();
    });

    it.each(['httpException', 'networkError'])(
        'is let go when it does not arrive: %s',
        async (failure) => {
            const { result } = renderHook(() => useOpeningPath());

            await say('before', visit('/settings/appearance'));
            await say(failure);

            expect(result.current).toBeNull();
        },
    );

    it('is let go when the person chose to stay, and not for an older visit that ends', async () => {
        const { result } = renderHook(() => useOpeningPath());

        await say('before', visit('/settings/appearance'), true);
        expect(result.current).toBeNull();

        await say('before', visit('/settings/security'));
        await say('finish', visit('/settings/profile'));
        expect(result.current).toBe('/settings/security');
        await say('finish', visit('/settings/security'));
        expect(result.current).toBeNull();
    });

    it('is none for a link only passed over, a refresh or a form', async () => {
        const { result } = renderHook(() => useOpeningPath());

        await say('before', visit('/a', { prefetch: true, async: true }));
        await say('before', visit('/b', { async: true }));
        await say('before', visit('/c', { method: 'post' }));

        expect(result.current).toBeNull();
    });
});
