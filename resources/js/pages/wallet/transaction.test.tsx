// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { WalletMovementDetail, WalletSummary } from '@/types/wallet';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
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

const { default: PartnerWalletEntry } = await import('./transaction');
const { default: StaffWalletEntry } =
    await import('../admin/wallets/transaction');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const entry = (platformFee: string | null) =>
    ({
        id: 'T1',
        reference: 'WTX-00000001',
        type_label: 'Order payment',
        direction: 'debit',
        description: 'Order payment',
        source: 'Order payment',
        amount: money('5250.00'),
        status_label: 'Completed',
        status_tone: 'success',
        reason: null,
        at: null,
        payment_reference: 'PAY-1',
        platform_fee: platformFee === null ? null : money(platformFee),
        currency: 'BDT',
        entries: [],
    }) as unknown as WalletMovementDetail;

describe.each([
    [
        'the business',
        (transaction: WalletMovementDetail) => (
            <PartnerWalletEntry transaction={transaction} />
        ),
    ],
    [
        'staff',
        (transaction: WalletMovementDetail) => (
            <StaffWalletEntry
                transaction={transaction}
                wallet={{ id: 'W1', account: 'SR ORIGIN' } as WalletSummary}
                can={{ reverse: false, view_sensitive: false }}
            />
        ),
    ],
])('a wallet entry, as %s reads it (D140)', (_, page) => {
    it('says how much of it is the Platform fee', () => {
        render(page(entry('150.00')));

        expect(
            screen.getByText('Includes Platform fee').parentElement,
        ).toHaveTextContent('৳150.00');
    });

    it('says nothing of it when none of it is', () => {
        render(page(entry(null)));

        expect(screen.queryByText('Includes Platform fee')).toBeNull();
    });
});
