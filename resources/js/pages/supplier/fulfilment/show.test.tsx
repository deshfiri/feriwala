// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const translations = {
    supplier: {
        fulfilment: {
            cancelled_reason: 'Declined: :reason',
            withdrawn_reason: 'Cancelled: :reason',
        },
    },
};

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        useForm: (data: Record<string, unknown>) => ({
            data,
            errors: {},
            processing: false,
        }),
        usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
    };
});

vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));

const { default: SupplierFulfilmentShow } = await import('./show');

type Commitment = Parameters<typeof SupplierFulfilmentShow>[0]['commitment'];

const page = (commitment: Partial<Commitment>) =>
    render(
        <SupplierFulfilmentShow
            commitment={
                {
                    id: '01COMMITMENT',
                    reference: 'VFO-261229-TEST0001',
                    status: 'cancelled',
                    status_label: 'Cancelled',
                    status_tone: 'neutral',
                    is_terminal: true,
                    product_name: 'Silk Scarf',
                    sku: 'SCARF-1',
                    variant: null,
                    quantity: 4,
                    order_reference: 'ORD-261229-TEST0001',
                    is_stock_order: false,
                    rate: null,
                    total: null,
                    platform_fee: null,
                    receipt: null,
                    failed_reason: null,
                    cancelled_reason: null,
                    was_declined: false,
                    available_actions: [],
                    history: null,
                    ...commitment,
                } as unknown as Commitment
            }
        />,
    );

describe("a vendor's order that ended", () => {
    it('says that Banij cancelled it, and does not call it declined', () => {
        page({ cancelled_reason: 'Banij no longer needs these goods.' });

        expect(
            screen.getByText('Cancelled: Banij no longer needs these goods.'),
        ).toBeTruthy();
        expect(screen.queryByText(/^Declined:/)).toBeNull();
        expect(screen.queryAllByRole('button')).toHaveLength(0);
    });

    it('says that the vendor declined it when the vendor did', () => {
        page({ cancelled_reason: 'Sold out.', was_declined: true });

        expect(screen.getByText('Declined: Sold out.')).toBeTruthy();
        expect(screen.queryByText(/^Cancelled:/)).toBeNull();
    });
});
