// @vitest-environment jsdom

import { renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { replace, page } = vi.hoisted(() => ({
    replace: vi.fn(),
    page: { url: '/' },
}));

vi.mock('@inertiajs/react', () => ({
    router: { replace },
    usePage: () => page,
}));

const { useUrlView } = await import('./use-url-view');

const ORDER = '01J0ABCDEFGHJKMNPQRSTVWXYZ';

describe('useUrlView', () => {
    beforeEach(() => {
        replace.mockClear();
    });

    it('opens on the order the address names, as Back left it', () => {
        page.url = `/websites/1/orders?status=new&page=2&view=${ORDER}`;

        const { result } = renderHook(() => useUrlView());

        expect(result.current[0]).toBe(ORDER);
    });

    it('opens nothing on a value that is not an order', () => {
        page.url = '/websites/1/orders?view=../../admin';

        const { result } = renderHook(() => useUrlView());

        expect(result.current[0]).toBeNull();
    });

    it('opens and closes in the address, keeping the list where it is', () => {
        page.url = '/websites/1/orders?status=new&page=2';
        window.history.replaceState({}, '', page.url);

        const { result } = renderHook(() => useUrlView());

        result.current[1](ORDER);
        expect(replace).toHaveBeenLastCalledWith({
            url: `/websites/1/orders?status=new&page=2&view=${ORDER}`,
            preserveState: true,
            preserveScroll: true,
        });

        window.history.replaceState({}, '', `${page.url}&view=${ORDER}`);
        result.current[1](null);
        expect(replace).toHaveBeenLastCalledWith(
            expect.objectContaining({
                url: '/websites/1/orders?status=new&page=2',
            }),
        );
    });

    it('takes the shape a screen names, such as a kind beside the id', () => {
        page.url = `/orders?view=wholesale.${ORDER}`;

        const { result } = renderHook(() =>
            useUrlView(/^(website|wholesale|external)\.[0-9A-Za-z]{26}$/),
        );

        expect(result.current[0]).toBe(`wholesale.${ORDER}`);
    });
});
