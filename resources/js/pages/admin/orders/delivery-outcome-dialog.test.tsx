// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { DeliveryPanel } from './delivery-outcome-dialog';

/** What the server was last asked to preview, and what was saved. */
const sent = {
    preview: null as Record<string, unknown> | null,
    saved: null as Record<string, unknown> | null,
};

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);
            let shape = (): unknown => data;

            return {
                data,
                setData: (key: string, value: unknown) =>
                    set((now) => ({ ...now, [key]: value })),
                transform: (callback: () => unknown) => {
                    shape = callback;
                },
                submit: () => {
                    sent.saved = shape() as Record<string, unknown>;
                },
                reset: () => set(initial),
                clearErrors: vi.fn(),
                processing: false,
                errors: {},
            };
        },
        useHttp: () => {
            let shape = (): unknown => null;

            return {
                transform: (callback: () => unknown) => {
                    shape = callback;
                },
                submit: () => {
                    sent.preview = shape() as Record<string, unknown>;

                    return Promise.resolve({
                        valid: true,
                        message: null,
                        charges: [],
                        preview: {},
                    });
                },
            };
        },
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock(
    '@/actions/App/Http/Controllers/Admin/OrderDeliveryOutcomeController',
    () => ({
        default: { preview: () => '/preview', store: () => '/store' },
    }),
);

const { default: DeliveryOutcomeDialog } =
    await import('./delivery-outcome-dialog');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const panel = (over: Partial<DeliveryPanel> = {}): DeliveryPanel => ({
    can_record: true,
    awaits_count: true,
    delivery_status: {
        value: 'partially_delivered',
        label: 'Partially delivered',
    },
    payment_method: 'cod',
    original_cod: money('2720.00'),
    original_delivery: money('120.00'),
    return_percent: '50',
    outcomes: [
        { value: 'delivered', label: 'Delivered' },
        { value: 'partially_delivered', label: 'Partially delivered' },
    ],
    responsibilities: [
        { value: 'partner', label: 'Partner' },
        { value: 'banij', label: 'Banij' },
    ],
    lines: [
        { id: 'L1', product: 'Shirt', variant: null, quantity: 2 },
        { id: 'L2', product: 'Cap', variant: null, quantity: 1 },
    ],
    ...over,
});

/** Let the preview's short wait pass, and its answer arrive. */
const settle = () =>
    act(async () => {
        await vi.advanceTimersByTimeAsync(500);
    });

async function openCount(over: Partial<DeliveryPanel> = {}) {
    render(<DeliveryOutcomeDialog orderId="ORDER" panel={panel(over)} />);
    fireEvent.click(
        screen.getByRole('button', { name: 'delivery_outcome.ui.count_open' }),
    );
    await settle();
}

const save = () =>
    screen.getByRole('button', { name: 'delivery_outcome.ui.count_save' });

beforeEach(() => {
    vi.useFakeTimers();
    sent.preview = null;
    sent.saved = null;
});
afterEach(() => vi.useRealTimers());

describe('recording what the customer kept after the courier reported it (D74)', () => {
    it('asks only that: no status to choose, and every item answered before it saves', async () => {
        await openCount();

        expect(
            screen.queryByLabelText(/delivery_outcome\.ui\.new_status/),
        ).toBeNull();
        expect(document.querySelector('[data-test="partial-kept"]')).not.toBe(
            null,
        );

        fireEvent.click(screen.getByLabelText('Partner'));
        await settle();
        expect(save()).toBeDisabled();

        const [shirt, cap] = screen.getAllByLabelText(
            /delivery_outcome\.ui\.kept_label/,
            { selector: 'input' },
        );
        fireEvent.change(shirt, { target: { value: '1' } });
        fireEvent.change(cap, { target: { value: '0' } });
        await settle();

        expect(save()).toBeEnabled();
        fireEvent.click(save());
        expect(sent.saved).toMatchObject({
            outcome: 'partially_delivered',
            kept: { L1: '1', L2: '0' },
            responsibility: 'partner',
            delivery_charge_collected: '',
        });
    });

    it('records nothing kept with what was paid for the delivery', async () => {
        await openCount();
        fireEvent.click(
            screen.getByLabelText(
                'delivery_outcome.bulk.kept_none_paid_delivery',
            ),
        );
        await settle();

        expect(sent.preview).toMatchObject({
            outcome: 'partially_delivered',
            kept: { L1: '0', L2: '0' },
            collected_cod: '',
            delivery_charge_collected: '120.00',
            return_status: 'pending',
        });
        // Somebody pays for the return, so nothing saves until that is chosen.
        expect(save()).toBeDisabled();
    });

    it('records everything kept without asking who pays for a return', async () => {
        await openCount();
        fireEvent.click(
            screen.getByLabelText('delivery_outcome.ui.count_everything'),
        );
        await settle();

        expect(screen.queryByLabelText('Partner')).toBeNull();
        expect(save()).toBeEnabled();
        fireEvent.click(save());
        expect(sent.saved).toMatchObject({
            outcome: 'partially_delivered',
            kept: { L1: '2', L2: '1' },
            return_status: '',
        });
    });

    it('asks nothing about money at the door on an order paid online', async () => {
        await openCount({ payment_method: 'online' });

        expect(
            screen.queryByLabelText(
                'delivery_outcome.bulk.kept_none_paid_delivery',
            ),
        ).toBeNull();
        fireEvent.click(
            screen.getByLabelText('delivery_outcome.bulk.kept_none'),
        );
        await settle();

        expect(sent.preview).toMatchObject({
            kept: { L1: '0', L2: '0' },
            delivery_charge_collected: '',
        });
        expect(document.querySelector('#delivery_charge_collected')).toBeNull();
    });
});

describe('updating a shipped order', () => {
    it('still records nothing kept as a failed delivery', async () => {
        render(
            <DeliveryOutcomeDialog
                orderId="ORDER"
                panel={panel({ awaits_count: false })}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'delivery_outcome.ui.open' }),
        );
        fireEvent.change(
            screen.getByLabelText(/delivery_outcome\.ui\.new_status/),
            { target: { value: 'partially_delivered' } },
        );
        await settle();

        expect(sent.preview).toMatchObject({
            outcome: 'failed_delivery',
            kept: {},
            delivery_charge_collected: '120.00',
        });
    });
});
