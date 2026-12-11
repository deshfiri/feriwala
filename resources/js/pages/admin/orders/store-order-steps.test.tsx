// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { StaffShippingLabel } from '@/components/shipping-label';
import type { StaffCourierData } from '@/components/store-order-courier';
import type { StoreOrderSteps } from './store-order-steps';

const { advanced, booked } = vi.hoisted(() => ({
    advanced: vi.fn(),
    booked: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        useForm: () => ({
            processing: false,
            errors: {},
            post: (url: string) => advanced(url),
        }),
        router: {
            post: (
                url: string,
                _data: unknown,
                options: { onSuccess?: () => void },
            ) => {
                booked(url);
                options.onSuccess?.();
            },
        },
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({
            props: {
                translations: {
                    store_orders: {
                        move_to: 'Move to :step',
                        book_and_move_to: 'Move to :step',
                    },
                },
            },
        }),
    };
});

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

const { default: StoreOrderStepsPanel } = await import('./store-order-steps');

const shipment: NonNullable<StaffCourierData['shipment']> = {
    id: 'SHP1',
    courier_code: 'pathao',
    courier_name: 'Pathao Courier',
    courier_logo: null,
    consignment_id: 'DL121224',
    tracking_number: 'DL121224',
    raw_status: null,
    raw_status_label: null,
    status: 'assigned',
    status_label: 'Assigned',
    status_tone: 'info',
    charge: null,
    last_checked_at: null,
    sync_error: null,
    needs_review: false,
    can_sync: false,
    sync_url: '/sync',
};

function courier(overrides: Partial<StaffCourierData> = {}): StaffCourierData {
    return {
        courier: { code: 'pathao', name: 'Pathao Courier', logo: null },
        enabled: true,
        switched_on: true,
        warehouse_problem: null,
        booking: null,
        shipment: null,
        can: { book: true, reconcile: false, mark_not_booked: false },
        urls: { book: '/book', reconcile: null, not_booked: null },
        ...overrides,
    };
}

function steps(
    next: string,
    upcoming: string,
    data: StaffCourierData | null = courier(),
    booking = { may_book: true, has_label: false },
): StoreOrderSteps {
    return {
        timeline: {
            steps: [
                {
                    key: 'confirmed',
                    label: 'Confirmed',
                    state: 'current',
                    at: null,
                    by: null,
                },
                {
                    key: upcoming,
                    label: upcoming,
                    state: 'upcoming',
                    at: null,
                    by: null,
                },
            ],
            next_action: { key: next, label: `action:${next}` },
            exception: null,
            cancelled: false,
            payment: null,
            booking,
        },
        courier: data,
        urls: { advance: '/advance/__action__', cancel: '/cancel' },
        can: { advance: true, cancel: false },
    };
}

const readyLabel = {
    shipment: 'SHP1',
    reference: 'SHP-1',
    status: 'ready',
    status_label: 'Ready',
    status_tone: 'success',
    message: null,
    version: 1,
    issued_at: null,
    print_url: '/labels/SHP1',
    issue_url: '/issue',
    reissue_url: '/reissue',
    can: { print: true, issue: false, reissue: false },
    versions: [],
} as StaffShippingLabel;

const nextButton = () =>
    document.querySelector('[data-test="next-action"]') as HTMLButtonElement;

describe('the next step, named after where the order goes', () => {
    it('names the step after the current one, not an earlier one never recorded', () => {
        const data = steps('start_processing', 'Processing');
        data.timeline.steps = [
            {
                key: 'pending',
                label: 'Pending',
                state: 'upcoming',
                at: null,
                by: null,
            },
            {
                key: 'confirmed',
                label: 'Confirmed',
                state: 'current',
                at: null,
                by: null,
            },
            {
                key: 'processing',
                label: 'Processing',
                state: 'upcoming',
                at: null,
                by: null,
            },
        ];

        render(<StoreOrderStepsPanel steps={data} />);

        expect(nextButton().textContent).toContain('Move to Processing');
        expect(nextButton().textContent).not.toContain('Pending');
    });

    beforeEach(() => {
        advanced.mockReset();
        booked.mockReset();
    });

    it('books the courier, then moves a confirmed order to Processing', async () => {
        render(
            <StoreOrderStepsPanel
                steps={steps('start_processing', 'Processing')}
            />,
        );

        // Says it books the courier as well as moving the order.
        expect(nextButton().textContent).toContain('Move to Processing');

        await act(async () => {
            fireEvent.click(nextButton());
        });

        expect(booked).toHaveBeenCalledWith('/book');
        expect(advanced).toHaveBeenCalledWith('/advance/start_processing');
    });

    it('only moves on when the parcel is already booked', async () => {
        render(
            <StoreOrderStepsPanel
                steps={steps(
                    'start_processing',
                    'Processing',
                    courier({ shipment }),
                )}
            />,
        );

        // Already booked: it only moves the order.
        expect(nextButton().textContent).toContain('Move to Processing');

        await act(async () => {
            fireEvent.click(nextButton());
        });

        expect(booked).not.toHaveBeenCalled();
        expect(advanced).toHaveBeenCalledWith('/advance/start_processing');
    });

    it('cannot move on without a courier set up, and says where to set one up', () => {
        render(
            <StoreOrderStepsPanel
                steps={steps(
                    'start_processing',
                    'Processing',
                    courier({
                        enabled: false,
                        can: {
                            book: false,
                            reconcile: false,
                            mark_not_booked: false,
                        },
                    }),
                )}
            />,
        );

        expect(nextButton().disabled).toBe(true);
        expect(screen.getByText('store_orders.courier_settings')).toBeTruthy();
    });

    it('in Processing, prints the label and the invoice, and moves to Packed once labelled', () => {
        render(
            <StoreOrderStepsPanel
                steps={steps('mark_packed', 'Packed', courier({ shipment }), {
                    may_book: true,
                    has_label: true,
                })}
                label={readyLabel}
                orderId="01ORDER"
            />,
        );

        expect(
            document
                .querySelector('[data-test="processing-print-label"]')
                ?.getAttribute('href'),
        ).toContain('/labels/SHP1');
        expect(
            decodeURIComponent(
                document
                    .querySelector('[data-test="processing-print-invoice"]')
                    ?.getAttribute('href') ?? '',
            ),
        ).toContain('orders[]=01ORDER');
        expect(nextButton().disabled).toBe(false);
    });

    it('leaves the invoice to the page when given no order, as the quick view does', () => {
        // The quick view prints the invoice from its own actions at the top.
        render(
            <StoreOrderStepsPanel
                steps={steps('mark_packed', 'Packed', courier({ shipment }), {
                    may_book: true,
                    has_label: true,
                })}
                label={readyLabel}
            />,
        );

        expect(
            document.querySelector('[data-test="processing-print-invoice"]'),
        ).toBeNull();
        expect(
            document.querySelector('[data-test="processing-print-label"]'),
        ).not.toBeNull();
    });

    it('keeps the label and the invoice to print once the order is Packed', () => {
        render(
            <StoreOrderStepsPanel
                steps={steps('dispatch', 'Shipped', courier({ shipment }), {
                    may_book: true,
                    has_label: true,
                })}
                label={readyLabel}
                orderId="01ORDER"
            />,
        );

        expect(
            document.querySelector('[data-test="processing-print-label"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="processing-print-invoice"]'),
        ).not.toBeNull();
    });

    it('keeps Packed locked until the label exists', () => {
        render(
            <StoreOrderStepsPanel
                steps={steps('mark_packed', 'Packed', courier({ shipment }))}
            />,
        );

        expect(nextButton().disabled).toBe(true);
    });

    it('books an order left in Processing unbooked, without moving it', async () => {
        render(<StoreOrderStepsPanel steps={steps('mark_packed', 'Packed')} />);

        // No "Move to Packed" to press: booking comes first.
        expect(document.querySelector('[data-test="next-action"]')).toBeNull();
        const book = document.querySelector<HTMLButtonElement>(
            '[data-test="book-now"]',
        );
        expect(book?.disabled).toBe(false);

        await act(async () => {
            fireEvent.click(book as HTMLButtonElement);
        });

        expect(booked).toHaveBeenCalledWith('/book');
        expect(advanced).not.toHaveBeenCalled();
    });

    it('offers the same booking to a Packed order with no parcel', () => {
        render(<StoreOrderStepsPanel steps={steps('dispatch', 'Shipped')} />);

        expect(document.querySelector('[data-test="book-now"]')).not.toBeNull();
    });

    it('cannot book an unbooked order while no courier is set up', () => {
        render(
            <StoreOrderStepsPanel
                steps={steps(
                    'mark_packed',
                    'Packed',
                    courier({ enabled: false }),
                )}
            />,
        );

        expect(
            document.querySelector<HTMLButtonElement>('[data-test="book-now"]')
                ?.disabled,
        ).toBe(true);
    });

    it('moves an order with no courier booking (wholesale) by its step alone', async () => {
        render(
            <StoreOrderStepsPanel
                steps={steps('start_processing', 'Processing', null)}
            />,
        );

        await act(async () => {
            fireEvent.click(nextButton());
        });

        expect(booked).not.toHaveBeenCalled();
        expect(advanced).toHaveBeenCalledWith('/advance/start_processing');
    });
});
