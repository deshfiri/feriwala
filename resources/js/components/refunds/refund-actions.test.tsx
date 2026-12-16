// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { RefundDetail } from './types';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            children,
        }: {
            action?: string;
            children: (state: {
                processing: boolean;
                errors: Record<string, string>;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action },
                children({ processing: false, errors: {} }) as never,
            ),
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

const { DecideRefundCard, GiveBackCard, ReopenRefundCard } =
    await import('./refund-actions');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const refund = (over: Partial<RefundDetail> = {}): RefundDetail => ({
    id: 'R1',
    reference: 'RFD-00000001',
    status: 'approved',
    status_label: 'Approved',
    status_tone: 'info',
    kind: 'partial_delivery',
    kind_label: 'Partial delivery',
    amount: money('1300.00'),
    business: { name: 'SR ORIGIN', url: '/b' },
    order: { reference: 'ORD-1', url: null },
    case: null,
    method: 'EPS',
    requested_by: null,
    requested_at: null,
    reason: 'One was not kept.',
    component: 'Website goods',
    customer: { name: 'Ayesha Rahman', phone: null },
    payment: {
        reference: 'PAY-1',
        url: '/p',
        method: 'EPS',
        gateway_reference: null,
        paid: money('2720.00'),
        refunded: money('0.00'),
        remaining: money('2720.00'),
    },
    decision_note: null,
    failure_reason: null,
    hand_note: null,
    refund_reference: null,
    sends_itself: false,
    to_wallet: false,
    in_flight: false,
    unanswered: false,
    steps: [],
    ...over,
});

const none = { approve: false, reject: false, send: false, record: false };
const ready = { password_confirmed: true, two_factor: true };
const button = (name: string) => screen.queryByRole('button', { name });

describe('deciding a refund (D75)', () => {
    it('asks why only when it is rejected, in a dialog', () => {
        render(
            <DecideRefundCard
                refund={refund({ status: 'requested' })}
                can={{ ...none, approve: true, reject: true }}
            />,
        );

        expect(screen.queryByRole('textbox')).toBeNull();
        fireEvent.click(button('refunds.decide.reject')!);
        expect(screen.getByRole('textbox')).toBeRequired();
    });

    it('offers only what the person may do', () => {
        render(
            <DecideRefundCard
                refund={refund({ status: 'requested' })}
                can={{ ...none, reject: true }}
            />,
        );

        expect(button('refunds.decide.approve')).toBeNull();
        expect(button('refunds.decide.reject')).not.toBeNull();
    });
});

describe('a cancelled order whose refund was refused (D75)', () => {
    it('says what the customer was told, and offers a new request', () => {
        render(<ReopenRefundCard refund={refund({ status: 'rejected' })} />);

        expect(screen.getByText('refunds.reopen.help')).toBeInTheDocument();
        expect(button('refunds.reopen.button')).toBeEnabled();
    });
});

describe('giving the money back (D75)', () => {
    it('offers recording where the gateway cannot send it', () => {
        render(
            <GiveBackCard
                refund={refund()}
                can={{ ...none, record: true }}
                security={ready}
            />,
        );

        expect(button('refunds.send.button')).toBeNull();
        fireEvent.click(button('refunds.record.button')!);
        expect(screen.getAllByRole('textbox')).toHaveLength(2);
    });

    it('offers both once the gateway turned it down, and says why it did', () => {
        render(
            <GiveBackCard
                refund={refund({
                    status: 'failed',
                    failure_reason: 'Insufficient balance',
                })}
                can={{ ...none, send: true, record: true }}
                security={ready}
            />,
        );

        expect(screen.getByText('refunds.send.failed')).toBeInTheDocument();
        expect(button('refunds.send.button')).not.toBeNull();
        expect(button('refunds.record.button')).not.toBeNull();
    });

    it('asks for two-factor, then the password, before anything is typed', () => {
        const { rerender } = render(
            <GiveBackCard
                refund={refund()}
                can={{ ...none, record: true }}
                security={{ password_confirmed: false, two_factor: false }}
            />,
        );
        expect(
            screen.getByText('refunds.security.two_factor'),
        ).toBeInTheDocument();
        expect(button('refunds.record.button')).toBeNull();

        rerender(
            <GiveBackCard
                refund={refund()}
                can={{ ...none, record: true }}
                security={{ password_confirmed: false, two_factor: true }}
            />,
        );
        expect(
            screen.getByText('refunds.security.password'),
        ).toBeInTheDocument();
        expect(button('refunds.record.button')).toBeNull();
    });

    it('offers nothing while the gateway has it, or to somebody who may not', () => {
        const { container, rerender } = render(
            <GiveBackCard
                refund={refund({ in_flight: true })}
                can={none}
                security={ready}
            />,
        );
        expect(screen.getByText('refunds.send.in_flight')).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();

        rerender(
            <GiveBackCard refund={refund()} can={none} security={ready} />,
        );
        expect(container).toBeEmptyDOMElement();
    });
});
