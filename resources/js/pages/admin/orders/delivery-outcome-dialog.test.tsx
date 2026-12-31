// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { DeliveryPanel } from './delivery-outcome-dialog';

/** What the server was last asked to preview, and what was saved. */
const sent = {
    preview: null as Record<string, unknown> | null,
    saved: null as Record<string, unknown> | null,
    /** Set to have the server refuse the preview before working it out. */
    refusal: null as Record<string, string> | null,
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
                submit: (
                    _route: unknown,
                    options?: {
                        onError?: (errors: Record<string, string>) => void;
                    },
                ) => {
                    sent.preview = shape() as Record<string, unknown>;

                    if (sent.refusal) {
                        options?.onError?.(sent.refusal);

                        return Promise.resolve(undefined);
                    }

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
    sent.refusal = null;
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

    const answer = (shirt: string, cap: string) => {
        const inputs = screen.getAllByLabelText(
            /delivery_outcome\.ui\.kept_label/,
            { selector: 'input' },
        );
        fireEvent.change(inputs[0], { target: { value: shirt } });
        fireEvent.change(inputs[1], { target: { value: cap } });
    };

    it('asks the server for nothing until what was kept is answered', async () => {
        await openCount();

        expect(sent.preview).toBeNull();
        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen.getByText('delivery_outcome.ui.count_preview_empty'),
        ).toBeInTheDocument();
    });

    it('takes every unit entered as everything kept: nobody is asked to pay for a return', async () => {
        await openCount();
        answer('2', '1');
        await settle();

        expect(screen.queryByLabelText('Partner')).toBeNull();
        expect(save()).toBeEnabled();
    });

    it('never saves all zeros as some items: what was paid for the delivery is asked instead', async () => {
        await openCount();
        answer('0', '0');
        fireEvent.click(screen.getByLabelText('Partner'));
        await settle();

        expect(
            screen.getByText('delivery_outcome.ui.count_none_hint'),
        ).toBeInTheDocument();
        expect(sent.preview).toBeNull();
        expect(save()).toBeDisabled();

        // Chosen as the answer it is, it asks for the delivery charge paid.
        fireEvent.click(
            screen.getByLabelText('delivery_outcome.bulk.kept_none_paid_less'),
        );
        await settle();
        expect(
            document.querySelector('#delivery_charge_collected'),
        ).not.toBeNull();
        expect(document.querySelector('#collected_cod')).toBeNull();
    });

    it('says why when the server refuses before working it out', async () => {
        sent.refusal = { outcome: 'Somebody recorded it already.' };
        await openCount();
        fireEvent.click(
            screen.getByLabelText('delivery_outcome.ui.count_everything'),
        );
        await settle();

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Somebody recorded it already.',
        );
        expect(save()).toBeDisabled();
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

    it.each([
        [false, 'delivery_outcome.ui.partial_online_refund'],
        [true, 'delivery_outcome.ui.partial_wallet_refund'],
    ])(
        'says where the price of what was not kept goes (wallet: %s)',
        async (refund_to_wallet, text) => {
            await openCount({ payment_method: 'online', refund_to_wallet });
            fireEvent.click(
                screen.getByLabelText('delivery_outcome.bulk.kept_none'),
            );
            await settle();

            expect(screen.getByText(text)).toBeInTheDocument();
        },
    );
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
