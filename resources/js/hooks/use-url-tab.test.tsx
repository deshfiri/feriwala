// @vitest-environment jsdom

import { act, renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    router: { on: () => () => {}, visit: vi.fn() },
}));

const { useUrlTab } = await import('./use-url-tab');
const { placeOf } = await import('@/lib/back-navigation');

const TABS = ['overview', 'items', 'timeline'] as const;

describe('useUrlTab', () => {
    beforeEach(() => {
        sessionStorage.clear();
        window.history.replaceState({}, '', '/admin/cases/01J0CASE');
    });

    it('opens on the tab the address names', () => {
        window.history.replaceState({}, '', '/admin/cases/01J0CASE?tab=items');

        const { result } = renderHook(() => useUrlTab(TABS, 'overview'));

        expect(result.current[0]).toBe('items');
    });

    it('keeps the chosen tab in the address, and in the way back to this page', () => {
        const { result } = renderHook(() => useUrlTab(TABS, 'overview'));

        act(() => result.current[1]('timeline'));

        expect(result.current[0]).toBe('timeline');
        expect(window.location.search).toBe('?tab=timeline');
        expect(placeOf('/admin/cases/01J0CASE')?.url).toBe(
            '/admin/cases/01J0CASE?tab=timeline',
        );

        act(() => result.current[1]('overview'));

        expect(window.location.search).toBe('');
    });
});
