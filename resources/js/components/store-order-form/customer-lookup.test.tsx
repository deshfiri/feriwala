// @vitest-environment jsdom

import { act, cleanup, fireEvent, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import CustomerLookup from './customer-lookup';
import type { EarlierCustomer } from './customer-lookup';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const rahim: EarlierCustomer = {
    id: 'c1',
    name: 'Rahim Uddin',
    mobile: '+8801711000001',
    email: null,
    last_order_at: '2026-11-02T10:00:00Z',
    address: { place: null, line1: 'House 4, Road 2', postcode: '1207' },
};
const karim: EarlierCustomer = { ...rahim, id: 'c2', name: 'Karim Ali' };

const input = () =>
    document.querySelector<HTMLInputElement>('[data-test="customer-lookup"]')!;

const searchUrl = (term: string) => `/store-orders/customers?search=${term}`;

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({ json: async () => ({ data: [rahim, karim] }) })),
    );
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const typeAndWait = async (text: string) => {
    fireEvent.change(input(), { target: { value: text } });
    await act(async () => {
        await vi.advanceTimersByTimeAsync(300);
    });
};

describe('finding an earlier customer', () => {
    it('asks the server only after two characters and a pause', async () => {
        render(
            <CustomerLookup
                searchUrl={searchUrl}
                disabled={false}
                onPick={vi.fn()}
            />,
        );

        await typeAndWait('r');
        expect(fetch).not.toHaveBeenCalled();

        await typeAndWait('ra');
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(vi.mocked(fetch).mock.calls[0][0]).toBe(
            '/store-orders/customers?search=ra',
        );
        expect(document.querySelectorAll('[role="option"]')).toHaveLength(2);
    });

    it('fills the order from the customer picked with the keyboard', async () => {
        const onPick = vi.fn();
        render(
            <CustomerLookup
                searchUrl={searchUrl}
                disabled={false}
                onPick={onPick}
            />,
        );

        await typeAndWait('ali');
        fireEvent.keyDown(input(), { key: 'ArrowDown' });
        fireEvent.keyDown(input(), { key: 'Enter' });

        expect(onPick).toHaveBeenCalledWith(karim);
        expect(input().value).toBe('');
    });

    it('waits in the outline of its rows from the first letters, never saying there is nobody', async () => {
        render(
            <CustomerLookup
                searchUrl={searchUrl}
                disabled={false}
                onPick={vi.fn()}
            />,
        );

        fireEvent.change(input(), { target: { value: 'ra' } });

        expect(document.querySelector('[data-skeleton]')).not.toBeNull();
        expect(document.body.textContent).not.toContain(
            'store_orders.create.customer_search_none',
        );

        await typeAndWait('rah');
        expect(document.querySelector('[data-skeleton]')).toBeNull();
        expect(document.querySelectorAll('[role="option"]')).toHaveLength(2);

        // The next letters keep these matches until their own are here.
        fireEvent.change(input(), { target: { value: 'rahi' } });
        expect(document.querySelectorAll('[role="option"]')).toHaveLength(2);
    });

    it('stays shut until a storefront is chosen', async () => {
        render(
            <CustomerLookup searchUrl={searchUrl} disabled onPick={vi.fn()} />,
        );

        expect(input().disabled).toBe(true);
        await typeAndWait('rahim');
        expect(fetch).not.toHaveBeenCalled();
    });
});
