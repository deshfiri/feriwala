// @vitest-environment jsdom

import { fireEvent, render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { OrderStatusTab } from './order-status-bar';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                orders: {
                    admin: {
                        tabs: {
                            label: 'Order status',
                            all: 'All orders',
                            pending: 'Pending',
                            delivered: 'Delivered',
                            on_hold: 'On hold',
                            delivery_failed: 'Delivery failed',
                        },
                    },
                },
            },
        },
    }),
}));

const { default: OrderStatusBar } = await import('./order-status-bar');

const tabs: OrderStatusTab[] = [
    { value: 'all', kind: 'all' },
    { value: 'pending', kind: 'step' },
    { value: 'delivered', kind: 'step' },
    { value: 'on_hold', kind: 'exception' },
    { value: 'delivery_failed', kind: 'exception' },
];
const counts = {
    all: 9,
    pending: 1,
    delivered: 5,
    on_hold: 0,
    delivery_failed: 2,
};

const tab = (value: string) =>
    document.querySelector(`[data-test="order-tab-${value}"]`) as HTMLElement;

/**
 * The order list's status tabs in two rows (owner, 2026-12-26): every tab, in
 * order, with its count; the steps underlined, the exceptions as chips.
 */
describe('the order status bar', () => {
    it('keeps every tab in order: all and the steps first, then the exceptions apart', () => {
        render(
            <OrderStatusBar
                tabs={tabs}
                counts={counts}
                active="all"
                onChoose={vi.fn()}
            />,
        );

        const bar = document.querySelector('[data-test="order-status-bar"]')!;
        const [steps, exceptions] = Array.from(bar.children);
        const keys = (row: Element) =>
            Array.from(row.querySelectorAll('[role="tab"]')).map((element) =>
                element.getAttribute('data-tab-key'),
            );

        expect(keys(steps)).toEqual(['all', 'pending', 'delivered']);
        expect(keys(exceptions)).toEqual(['on_hold', 'delivery_failed']);
        expect(tab('delivery_failed').textContent).toBe('Delivery failed2');
        expect(tab('all').getAttribute('aria-selected')).toBe('true');
    });

    it('marks a chosen exception and hands a click on to the list', () => {
        const onChoose = vi.fn();

        render(
            <OrderStatusBar
                tabs={tabs}
                counts={counts}
                active="delivery_failed"
                onChoose={onChoose}
            />,
        );

        expect(tab('delivery_failed').getAttribute('aria-selected')).toBe(
            'true',
        );
        expect(tab('all').getAttribute('aria-selected')).toBe('false');

        fireEvent.click(tab('pending'));

        expect(onChoose).toHaveBeenCalledWith('pending');
    });

    it('offers the same choice as one list where the steps do not fit', () => {
        render(
            <OrderStatusBar
                tabs={tabs}
                counts={counts}
                active="delivered"
                onChoose={vi.fn()}
            />,
        );

        const list = document.querySelector(
            '[data-test="order-status-select"]',
        ) as HTMLElement;

        expect(list.getAttribute('aria-label')).toBe('Order status');
        expect(list.textContent).toContain('Delivered');
        expect(list.textContent).toContain('5');
    });
});
