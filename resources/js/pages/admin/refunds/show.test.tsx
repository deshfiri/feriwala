// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { RefundDetail } from '@/components/refunds/types';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: () => null,
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        usePage: () => ({
            props: {
                translations: {
                    platform_fee: { included: 'Includes Platform fee' },
                },
            },
        }),
    };
});

const { default: AdminRefund } = await import('./show');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const page = (platformFee: string | null) =>
    render(
        <AdminRefund
            refund={
                {
                    reference: 'RFD-00000001',
                    status: 'processed',
                    status_label: 'Processed',
                    status_tone: 'success',
                    kind_label: 'Partial delivery',
                    amount: money('2060.00'),
                    platform_fee:
                        platformFee === null ? null : money(platformFee),
                    business: { name: 'SR ORIGIN', url: null },
                    order: null,
                    case: null,
                    customer: null,
                    component: 'Products',
                    reason: 'Four were not kept.',
                    payment: {
                        reference: 'PAY-1',
                        url: '/p',
                        method: null,
                        gateway_reference: null,
                        paid: money('5250.00'),
                        refunded: money('2060.00'),
                        remaining: money('3190.00'),
                    },
                    steps: [],
                } as unknown as RefundDetail
            }
            can={{
                approve: false,
                reject: false,
                reopen: false,
                send: false,
                record: false,
            }}
            security={{ two_factor: true }}
        />,
    );

describe('a refund (D75)', () => {
    it('says how much of it is the Platform fee (D140)', () => {
        page('60.00');

        expect(
            screen.getByText('Includes Platform fee').parentElement,
        ).toHaveTextContent('৳60.00');
    });

    it('says nothing of it when none of it is', () => {
        page(null);

        expect(screen.queryByText('Includes Platform fee')).toBeNull();
    });
});
