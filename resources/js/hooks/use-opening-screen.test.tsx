// @vitest-environment jsdom

import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const listeners = vi.hoisted(() => new Map<string, (event: unknown) => void>());

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'dashboard', url: '/dashboard', props: {} }),
    router: {
        on: (name: string, listener: (event: unknown) => void) => {
            listeners.set(name, listener);

            return () => listeners.delete(name);
        },
    },
}));

// A browser whose storage is busy: it is asked, and does not answer.
vi.stubGlobal('indexedDB', { open: () => ({}) });

const { useOpeningScreen } = await import('./use-opening-screen');
const { fetchShipped, forgetAll, remember, shipWith } =
    await import('@/lib/skeleton/memory');

const press = (path: string) =>
    act(async () => {
        listeners.get('before')?.({
            detail: {
                visit: {
                    id: path,
                    url: new URL(path, window.location.origin),
                    method: 'get',
                    prefetch: false,
                    async: false,
                    only: [],
                },
            },
        });
        await vi.advanceTimersByTimeAsync(110);
    });

beforeEach(async () => {
    vi.useFakeTimers();
    forgetAll();
    shipWith({
        partner: async () => ({
            default: {
                routes: ['/invoices', '/referrals'],
                heads: ['shipped'],
                screens: { '/invoices': { table: [[0]] } },
            },
        }),
    });
    await fetchShipped('partner');
});

afterEach(() => vi.useRealTimers());

it('never waits for busy storage: the skeleton is the one at hand', async () => {
    const { result } = renderHook(() => useOpeningScreen({ current: null }));

    await press('/invoices');
    expect(result.current?.trace.heads).toEqual(['shipped']);

    // Seen here before: that one, as ever, before the shipped one.
    remember('/invoices', { heads: ['seen'], pieces: [[0]] });
    await press('/invoices');
    expect(result.current?.trace.heads).toEqual(['seen']);

    // Nothing known of it: nothing drawn, rather than a guess.
    await press('/referrals');
    expect(result.current).toBeNull();
});
