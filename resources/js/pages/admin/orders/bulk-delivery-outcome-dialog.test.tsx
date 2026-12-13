// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn();

vi.mock('@inertiajs/react', () => ({
    router: { post: (...args: unknown[]) => post(...args) },
    usePage: () => ({
        props: { translations: {}, locale: { current: 'en' } },
    }),
}));

vi.mock('@/routes/admin/orders/bulk', () => ({
    delivery: { url: () => '/admin/orders/bulk/delivery' },
}));

const { default: BulkDeliveryOutcomeDialog } =
    await import('./bulk-delivery-outcome-dialog');

const options = {
    outcomes: ['in_transit', 'delivered', 'failed_delivery'],
    responsibilities: ['partner', 'banij'],
    undelivered: ['failed_delivery'],
};

const ids = ['01ARZ3NDEKTSV4RRFFQ69G5FAV', '01ARZ3NDEKTSV4RRFFQ69G5FAW'];

const apply = () =>
    document.querySelector<HTMLButtonElement>(
        '[data-test="bulk-delivery-apply"]',
    )!;

beforeEach(() => post.mockReset());

describe('recording one delivery outcome for many orders', () => {
    it('posts the chosen outcome for every selected order', () => {
        render(
            <BulkDeliveryOutcomeDialog
                ids={ids}
                options={options}
                onClose={vi.fn()}
                onDone={vi.fn()}
            />,
        );

        fireEvent.change(
            screen.getByLabelText('delivery_outcome.ui.new_status'),
            { target: { value: 'delivered' } },
        );
        fireEvent.click(apply());

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/admin/orders/bulk/delivery');
        expect(post.mock.calls[0][1]).toMatchObject({
            orders: ids,
            outcome: 'delivered',
            responsibility: null,
            return_status: null,
        });
    });

    it('asks who bears the charges before a failed delivery can be recorded', () => {
        render(
            <BulkDeliveryOutcomeDialog
                ids={ids}
                options={options}
                onClose={vi.fn()}
                onDone={vi.fn()}
            />,
        );

        fireEvent.change(
            screen.getByLabelText('delivery_outcome.ui.new_status'),
            { target: { value: 'failed_delivery' } },
        );

        expect(apply().disabled).toBe(true);

        // Partner or Banij, as two cards.
        expect(
            screen
                .getAllByRole('radio')
                .map((radio) => (radio as HTMLInputElement).value),
        ).toEqual(['partner', 'banij']);
        fireEvent.click(
            screen.getByRole('radio', { name: 'status.charge_party.partner' }),
        );
        // No "already returned" choice: a failed delivery waits for its parcel.
        expect(
            document.querySelector(
                '[data-test="bulk-delivery-return-confirmed"]',
            ),
        ).toBeNull();
        expect(
            document.querySelector(
                '[data-test="bulk-delivery-return-pending"]',
            ),
        ).not.toBeNull();
        fireEvent.click(apply());

        expect(post.mock.calls[0][1]).toMatchObject({
            outcome: 'failed_delivery',
            responsibility: 'partner',
            return_status: 'pending',
        });
    });
});
