// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: () => null,
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: AdminPayment } = await import('./show');

type Payment = Parameters<typeof AdminPayment>[0]['payment'];

const page = (payment: Partial<Payment>) =>
    render(
        <AdminPayment
            payment={
                {
                    id: '01PAYMENT',
                    reference: 'PAY-261229-TEST0001',
                    account: 'Karim Traders',
                    gateway: 'sslcommerz',
                    amount: {
                        amount: '5250.00',
                        currency: 'BDT',
                        formatted: '৳5,250.00',
                    },
                    status: 'paid',
                    status_label: 'Paid',
                    status_tone: 'success',
                    needs_reconciliation: false,
                    failure_reason: null,
                    settled_amount: null,
                    reconciliation_reason: null,
                    reconciliation_required_at: null,
                    reconciliation_note: null,
                    ...payment,
                } as unknown as Payment
            }
            manual={{ available: false, can_override: false }}
            logs={[]}
        />,
    );

describe('a payment on the staff side', () => {
    it('says what has to be done while money that came too late still waits', () => {
        page({
            needs_reconciliation: true,
            reconciliation_required_at: '2026-12-29T02:00:00+06:00',
            reconciliation_reason: 'The checkout was cancelled.',
            reconciliation_note: 'Mark it as paid below.',
        });

        expect(
            screen.getByText('payments.reconciliation.title'),
        ).toBeInTheDocument();
        expect(screen.getByText('Mark it as paid below.')).toBeInTheDocument();
        expect(
            screen.getByText('The checkout was cancelled.'),
        ).toBeInTheDocument();
    });

    it('says where the money went once nobody has to do anything', () => {
        page({
            reconciliation_required_at: '2026-12-29T02:00:00+06:00',
            reconciliation_reason: 'The checkout was cancelled.',
            reconciliation_note: 'The money is in the wallet.',
        });

        expect(
            screen.getByText('payments.reconciliation.late_title'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The money is in the wallet.'),
        ).toBeInTheDocument();
        expect(screen.queryByText('payments.reconciliation.title')).toBeNull();
    });

    it('says nothing of it on a payment that came in time', () => {
        page({});

        expect(screen.queryByText('payments.reconciliation.title')).toBeNull();
        expect(
            screen.queryByText('payments.reconciliation.late_title'),
        ).toBeNull();
    });
});
