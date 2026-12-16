// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { WebsiteOrderDetail } from '@/types/website-order';

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({
            href,
            children,
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url },
                children as never,
            ),
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: WebsiteOrder } = await import('./order');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const order: WebsiteOrderDetail = {
    id: '01ORDER',
    reference: 'ORD-260920-K7M3QX9P',
    storefront_reference: 'SF-2026-000481',
    customer: 'Ayesha Rahman',
    status: 'payment_pending',
    status_label: 'Payment pending',
    status_tone: 'warning',
    stage_label: 'Pending',
    stage_tone: 'warning',
    payment_state: 'awaiting',
    payment_method: 'online',
    total: money('5260.00'),
    placed_at: '2026-09-20T10:00:00+06:00',
    customer_details: {
        name: 'Ayesha Rahman',
        mobile: '+8801712345678',
        email: 'ayesha@example.test',
        is_guest: true,
    },
    shipping_address: {
        line1: 'House 12, Road 5',
        city: 'Dhaka',
        district: 'Dhaka',
        postcode: '1216',
        country: 'BD',
    },
    billing_address: {
        line1: 'House 12, Road 5',
        city: 'Dhaka',
        country: 'BD',
    },
    customer_note: 'Please call before delivery.',
    paid_at: null,
    cancelled_at: null,
    totals: {
        subtotal: money('5200.00'),
        discount: money('0.00'),
        delivery: money('60.00'),
        delivery_free: false,
        delivery_area: 'Outside Dhaka',
        tax: money('0.00'),
        total: money('5260.00'),
    },
    lines: [
        {
            id: '01LINE',
            name: 'Cotton panjabi',
            sku: 'FW-1043-NVY-M',
            variant: 'Navy / M',
            quantity: 2,
            unit_price: money('2600.00'),
            total: money('5200.00'),
            reservation: {
                status: 'active',
                status_label: 'Held',
                expires_at: '2026-09-20T10:15:00+06:00',
            },
        },
    ],
    payment: {
        state: 'awaiting',
        method: 'online',
        expires_at: '2026-09-20T10:14:00+06:00',
        completed_at: null,
    },
    confirmation: null,
    timeline: [
        {
            status: 'payment_pending',
            status_label: 'Payment pending',
            at: '2026-09-20T10:00:00+06:00',
            note: 'Order placed on the website. Waiting for the customer’s payment.',
        },
    ],
};

const website = { id: '01WEBSITE', name: 'Ayesha Fashion' };

// The stage, and an editor that is closed (no Edit button), unless a test says otherwise.
const headerProps = {
    stage: { label: 'Pending', tone: 'warning' as const },
    // The same Progress steps Banij staff see.
    progress: {
        steps: [
            {
                key: 'pending',
                label: 'Pending',
                state: 'current' as const,
                at: '2026-09-20T10:00:00+06:00',
                by: 'System',
            },
            {
                key: 'confirmed',
                label: 'Confirmed',
                state: 'upcoming' as const,
                at: null,
                by: null,
            },
        ],
        next_action: null,
        exception: null,
        cancelled: false,
        payment: null,
    },
    // The shared customer card's reading of the order.
    customer_card: {
        name: 'Ayesha Rahman',
        phone: '+8801712345678',
        email: null,
        business_name: null,
        is_guest: true,
        address: ['House 12, Road 5', 'Dhaka 1216'],
    },
    editor: {
        url: '/store-orders/01ORDER/details',
        number: 0,
        can_edit: false,
        closed_message: null,
        form: {
            customer: null,
            shipping_address: null,
            billing_address: null,
            customer_note: null,
        },
        places: { shipping_address: null, billing_address: null },
        dialling_codes: [],
    },
};

// Nothing returnable and nothing returned, unless a test says otherwise.
const returnProps = {
    returnable: {
        eligible: false,
        refusal: 'order_not_returnable',
        window_closes_at: null,
        lines: [],
    },
    returns: [],
    reasons: ['damaged', 'wrong_item'],
};

describe('one website order', function () {
    it('shows what was bought, where it goes and what happened', () => {
        render(
            <WebsiteOrder
                website={website}
                order={order}
                {...headerProps}
                {...returnProps}
                can={{ cancel: false, request_return: false }}
            />,
        );

        expect(
            screen.getByText('FW-1043-NVY-M · Navy / M'),
        ).toBeInTheDocument();
        expect(screen.getByText('Ayesha Rahman')).toBeInTheDocument();
        // Where it goes, on the same customer card as every other order page.
        expect(screen.getByText('House 12, Road 5')).toBeInTheDocument();
        expect(screen.getAllByText(/৳5,?260\.00/).length).toBeGreaterThan(0);
        // The same Progress steps Banij staff see, with who moved it.
        expect(
            screen.getByRole('list', { name: 'store_orders.timeline' }),
        ).toHaveTextContent('Confirmed');
        expect(screen.getByText(/System/)).toBeInTheDocument();
        expect(
            screen.getByText('website.orders.stock:', { exact: false }),
        ).toBeInTheDocument();
        // Statuses read in the reader's language, not the server's English.
        expect(
            screen.getAllByText(/orders\.statuses\.payment_pending/).length,
        ).toBeGreaterThan(0);
    });

    it('shows where a cash-on-delivery confirmation stands, and never a code', () => {
        const { container } = render(
            <WebsiteOrder
                website={website}
                {...headerProps}
                order={{
                    ...order,
                    status: 'customer_verification_pending',
                    payment_method: 'cod',
                    payment: { ...order.payment!, method: 'cod' },
                    confirmation: {
                        state: 'pending',
                        expires_at: '2026-09-21T10:00:00+06:00',
                        code_outstanding: true,
                        resend_available_in: 42,
                    },
                }}
                {...returnProps}
                can={{ cancel: true, request_return: false }}
            />,
        );

        expect(
            screen.getByText('website.orders.confirmation.title'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.orders.confirmation.code_sent'),
        ).toBeInTheDocument();
        expect(
            screen.getAllByText('website.orders.payment_methods.cod').length,
        ).toBeGreaterThan(0);

        // Nothing that could be a code reaches the page. Six digits standing
        // on their own: the order reference carries a six-digit date.
        expect(container.textContent).not.toMatch(/(?<![\d-])\d{6}(?![\d-])/);
    });

    it('offers cancellation only when it is allowed, and asks first', async () => {
        const { unmount } = render(
            <WebsiteOrder
                website={website}
                order={order}
                {...headerProps}
                {...returnProps}
                can={{ cancel: false, request_return: false }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'website.orders.cancel' }),
        ).not.toBeInTheDocument();

        unmount();
        render(
            <WebsiteOrder
                website={website}
                order={order}
                {...headerProps}
                {...returnProps}
                can={{ cancel: true, request_return: false }}
            />,
        );

        const ask = screen.getByRole('button', {
            name: 'website.orders.cancel',
        });

        // Nothing is submitted until it is confirmed.
        expect(
            screen.queryByRole('button', {
                name: 'website.orders.cancel_confirm',
            }),
        ).not.toBeInTheDocument();

        ask.click();

        expect(
            await screen.findByRole('button', {
                name: 'website.orders.cancel_confirm',
            }),
        ).toBeInTheDocument();
    });

    it('shows each return, its refund, and offers a return only when the server allows it', async () => {
        const { unmount } = render(
            <WebsiteOrder
                website={website}
                order={order}
                {...headerProps}
                returnable={{
                    eligible: true,
                    refusal: null,
                    window_closes_at: '2026-09-27T10:00:00+06:00',
                    lines: [
                        {
                            id: '01LINE',
                            sku: 'FW-1043-NVY-M',
                            name: 'Cotton panjabi',
                            variant: 'Navy / M',
                            sold: 2,
                            returned: 1,
                            returnable: 1,
                        },
                    ],
                }}
                returns={[
                    {
                        id: '01RETURN',
                        reference: 'RET-260920-ABCD1234',
                        status: 'received',
                        reason: 'damaged',
                        customer_note: null,
                        requested_at: '2026-09-20T12:00:00+06:00',
                        decision_note: 'The stitching is undone.',
                        lines: [
                            {
                                id: '01RLINE',
                                sku: 'FW-1043-NVY-M',
                                name: 'Cotton panjabi',
                                quantity: 1,
                                approved_quantity: 1,
                                received_quantity: 1,
                            },
                        ],
                        refund: {
                            state: 'manual_review',
                            amount: money('2600.00'),
                            refunded_at: null,
                        },
                        timeline: [
                            {
                                status: 'requested',
                                at: '2026-09-20T12:00:00+06:00',
                                note: 'Return requested.',
                            },
                        ],
                        can_cancel: false,
                    },
                ]}
                reasons={['damaged', 'wrong_item']}
                can={{ cancel: false, request_return: true }}
            />,
        );

        expect(screen.getByText('RET-260920-ABCD1234')).toBeInTheDocument();
        expect(
            screen.getByText('returns.refund_states.manual_review'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The stitching is undone.'),
        ).toBeInTheDocument();

        // Asking is its own page (D35): the estimate and the evidence belong there,
        // and the quantities offered are the server's figures, never more.
        expect(
            screen.getByRole('link', { name: 'cases.partner.request' }),
        ).toHaveAttribute('href', expect.stringMatching(/^\/cases\/request\//));

        unmount();
        render(
            <WebsiteOrder
                website={website}
                order={order}
                {...headerProps}
                {...returnProps}
                can={{ cancel: false, request_return: false }}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'cases.partner.request' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByText(
                'website.orders.returns.refusals.order_not_returnable',
            ),
        ).toBeInTheDocument();
    });
});
