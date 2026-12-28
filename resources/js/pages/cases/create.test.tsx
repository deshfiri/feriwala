// @vitest-environment jsdom

import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ComponentProps } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: { on: vi.fn(() => () => {}) },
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
        Form: ({
            children,
            action,
        }: {
            action?: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, 'aria-label': 'request' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: CreateCase } = await import('./create');

type Props = ComponentProps<typeof CreateCase>;

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const base: Props = {
    order: {
        id: '01ORDER',
        reference: 'ORD-261015-TEST0001',
        url: '/store-orders/01ORDER',
    },
    eligibility: {
        eligible: true,
        refusal: null,
        window_closes_at: null,
        lines: [
            {
                id: '01LINE',
                sku: 'FW-1043-NVY-M',
                name: 'Cotton panjabi',
                variant: 'Navy / M',
                sold: 3,
                returned: 0,
                returnable: 3,
                unit_price: money('2600.00'),
            },
        ],
    },
    reasons: [{ value: 'not_as_described', label: 'Not as described' }],
    replacements: [{ sku: 'FW-2000-WHT-L', label: 'White panjabi' }],
    replacement_search: '/cases/request/01ORDER/products',
    estimate: {
        type: 'return',
        original_delivery: money('80.00'),
        return_charge: money('0.00'),
        exchange_delivery: null,
        estimated_total: money('0.00'),
        exchange: null,
    },
    drafts: [],
    evidence_limits: {
        max_bytes: 8388608,
        max_per_case: 10,
        mime_types: ['image/png'],
    },
    can_request: true,
};

const estimateFor = (type: 'return' | 'exchange') => ({
    ...base.estimate,
    type,
    return_charge: money('40.00'),
    exchange_delivery: type === 'exchange' ? money('80.00') : null,
    estimated_total: type === 'exchange' ? money('120.00') : money('40.00'),
});

/** The JSON the page sent, as text: the request body is always a string here. */
const sentBody = (init: RequestInit): string =>
    typeof init.body === 'string' ? init.body : '';

const quantityBox = () =>
    screen.getByRole('spinbutton', { name: /cases\.create\.quantity/ });

describe('asking for a return or an exchange', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock.mockReset();
        fetchMock.mockImplementation(
            async (_url: string, init: RequestInit) => {
                const body = JSON.parse(sentBody(init)) as {
                    type: 'return' | 'exchange';
                };

                return new Response(JSON.stringify(estimateFor(body.type)), {
                    status: 200,
                });
            },
        );
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('offers only what can still come back, up to the quantity the server allows', () => {
        render(<CreateCase {...base} />);

        const submit = () =>
            screen.getByRole('button', { name: 'cases.create.submit.return' });

        // Nothing chosen yet: nothing to send.
        expect(submit()).toBeDisabled();
        expect(screen.getByText('cases.create.up_to')).toBeVisible();

        // A − / + quantity that never goes past what can still come back.
        const increase = screen.getByRole('button', {
            name: 'common.increase',
        });

        for (let press = 0; press < 5; press++) {
            fireEvent.click(increase);
        }

        expect(quantityBox()).toHaveValue('3');
        expect(submit()).toBeEnabled();
    });

    it('asks for another estimate only once the request is another one', async () => {
        render(<CreateCase {...base} />);
        const settle = () => new Promise((done) => setTimeout(done, 400));

        // The page brought the estimate of a request with nothing in it yet.
        await settle();
        expect(fetchMock).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('button', { name: 'common.increase' }),
        );
        await waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(
            within(
                screen.getByRole('complementary', {
                    name: 'cases.create.estimate',
                }),
            ).queryByRole('status'),
        ).toBeNull();
    });

    it('asks for the reason and an explicit confirmation, and sends one key for a double submit', () => {
        render(<CreateCase {...base} />);

        expect(
            screen.getByRole('combobox', { name: /cases\.create\.reason/ }),
        ).toBeRequired();
        expect(screen.getByRole('checkbox')).toBeRequired();
        expect(
            document
                .querySelector('input[name="idempotency_key"]')
                ?.getAttribute('value'),
        ).toMatch(/\S{8,}/);
    });

    it('never lets the Partner say who is responsible, or send a figure', () => {
        render(<CreateCase {...base} />);

        const names = Array.from(
            document.querySelectorAll('input, select, textarea'),
        ).map((field) => field.getAttribute('name') ?? '');

        expect(names.join(' ')).not.toMatch(
            /responsible|party|charge|amount|total/i,
        );
    });

    it('explains the old item must come back, with the estimated charges, when an exchange is chosen', async () => {
        const user = userEvent.setup();
        render(<CreateCase {...base} />);

        // A return shows no exchange delivery at all.
        expect(
            screen.queryByText('cases.create.replacement_delivery'),
        ).toBeNull();
        expect(
            screen.getByText('cases.create.refund_after_inspection'),
        ).toBeVisible();

        await user.click(
            screen.getByRole('radio', { name: /cases\.kinds\.exchange/ }),
        );

        expect(
            screen.getByText('cases.create.estimate_notes.exchange'),
        ).toBeVisible();
        expect(
            screen.getByText('cases.create.confirm_text.exchange'),
        ).toBeVisible();
        expect(
            screen.getByText('cases.create.replacement_delivery'),
        ).toBeVisible();
        expect(
            screen.getByText('cases.create.choose_items_first'),
        ).toBeVisible();
        expect(
            screen.queryByText('cases.create.refund_after_inspection'),
        ).toBeNull();

        await user.clear(quantityBox());
        await user.type(quantityBox(), '2');
        await user.tab();

        // The server's own figures arrive; the browser adds nothing up.
        const aside = screen.getByRole('complementary', {
            name: 'cases.create.estimate',
        });

        await waitFor(() =>
            expect(within(aside).getByText('৳120.00')).toBeVisible(),
        );
        // The new exchange delivery (৳80); the original delivery is only the return charge's note.
        expect(within(aside).getAllByText('৳80.00')).toHaveLength(1);
        expect(within(aside).getByText('৳40.00')).toBeVisible();

        // The estimate is asked for after a short pause: wait for the one with the item in it.
        await waitFor(() => {
            const [, sent] = fetchMock.mock.calls.at(-1) as [
                string,
                RequestInit,
            ];
            expect(JSON.parse(sentBody(sent))).toMatchObject({
                type: 'exchange',
                lines: { 'FW-1043-NVY-M': '2' },
            });
        });
        const [, init] = fetchMock.mock.calls.at(-1) as [string, RequestInit];
        expect(sentBody(init)).not.toMatch(/charge|amount|total/);
    });

    it('picks another product for an exchange from the storefront, as the order editor does', async () => {
        const user = userEvent.setup();
        const estimate = fetchMock.getMockImplementation()!;
        fetchMock.mockImplementation(async (url: string, init: RequestInit) =>
            String(url).includes('/products')
                ? new Response(
                      JSON.stringify({
                          data: [
                              {
                                  sku: 'FW-2000-WHT-L',
                                  label: 'White panjabi',
                                  price: money('1450.00'),
                                  image: null,
                                  stock: 5,
                              },
                          ],
                      }),
                      { status: 200 },
                  )
                : estimate(url, init),
        );
        const { container } = render(<CreateCase {...base} />);

        await user.click(
            screen.getByRole('radio', { name: /cases\.kinds\.exchange/ }),
        );
        await user.clear(quantityBox());
        await user.type(quantityBox(), '1');
        await user.tab();

        // The same product is shown first, as a product row; Change opens the search.
        expect(
            container.querySelector<HTMLInputElement>(
                'input[name="replacements[FW-1043-NVY-M]"]',
            )?.value,
        ).toBe('');
        await user.click(
            await screen.findByRole('button', {
                name: /^store_orders\.create\.change: /,
            }),
        );

        // Change hands the focus to the search box.
        await waitFor(() =>
            expect(
                screen.getByRole('combobox', {
                    name: /cases\.create\.replacement/,
                }),
            ).toHaveFocus(),
        );

        // Searched from the storefront's own products, with price and stock.
        fireEvent.focus(
            await screen.findByRole('combobox', {
                name: /cases\.create\.replacement/,
            }),
        );
        const option = await screen.findByRole('option', {
            name: /White panjabi/,
        });
        fireEvent.mouseDown(option);

        expect(
            container.querySelector<HTMLInputElement>(
                'input[name="replacements[FW-1043-NVY-M]"]',
            )?.value,
        ).toBe('FW-2000-WHT-L');
    });

    it.each([
        {
            what: 'a dearer replacement, the customer paying the delivery',
            exchange: {
                additional_due: money('800.00'),
                price_refund: money('0.00'),
                refund_due: money('0.00'),
            },
            customerPays: money('880.00'),
            result: 'cases.create.pay.customer_pays',
            amount: '৳880.00',
        },
        {
            what: 'a cheaper replacement, the delivery taken off the refund',
            exchange: {
                additional_due: money('0.00'),
                price_refund: money('840.00'),
                refund_due: money('760.00'),
            },
            customerPays: money('0.00'),
            result: 'cases.create.customer_gets_back',
            amount: '৳760.00',
        },
    ])(
        'shows each amount once, the charges and then what is settled with the customer: $what',
        async ({ exchange, customerPays, result, amount }) => {
            const user = userEvent.setup();
            fetchMock.mockImplementation(
                async () =>
                    new Response(
                        JSON.stringify({
                            ...estimateFor('exchange'),
                            // The customer pays the delivery: not a charge on the case.
                            estimated_total: money('40.00'),
                            delivery_bearer: 'customer',
                            customer_pays: customerPays,
                            exchange: {
                                lines: [],
                                delivery: money('80.00'),
                                ...exchange,
                            },
                        }),
                        { status: 200 },
                    ),
            );
            render(<CreateCase {...base} />);

            await user.click(
                screen.getByRole('radio', { name: /cases\.kinds\.exchange/ }),
            );
            await user.clear(quantityBox());
            await user.type(quantityBox(), '1');
            await user.tab();

            const aside = screen.getByRole('complementary', {
                name: 'cases.create.estimate',
            });

            await waitFor(() =>
                expect(within(aside).getByText(amount)).toBeVisible(),
            );
            expect(within(aside).getByText(result)).toBeVisible();
            expect(
                within(aside).getByText('cases.create.with_customer'),
            ).toBeVisible();
            // The delivery shows once, with the customer; the charges are the return charge alone.
            expect(
                within(aside).getAllByText('cases.create.replacement_delivery'),
            ).toHaveLength(1);
            expect(within(aside).getAllByText('৳40.00')).toHaveLength(2);
            expect(
                within(aside).getByText('cases.create.charges_total'),
            ).toBeVisible();
        },
    );

    it('shows why an estimate could not be worked out, and keeps the last one', async () => {
        const user = userEvent.setup();
        fetchMock.mockImplementation(
            async () =>
                new Response(JSON.stringify({ message: 'Too many units.' }), {
                    status: 422,
                }),
        );
        render(<CreateCase {...base} />);

        await user.clear(quantityBox());
        await user.type(quantityBox(), '2');
        await user.tab();

        expect(await screen.findByText('Too many units.')).toBeVisible();
    });

    it('says why an order cannot be asked about, and offers no form', () => {
        render(
            <CreateCase
                {...base}
                can_request={false}
                eligibility={{
                    ...base.eligibility,
                    eligible: false,
                    refusal: 'not_delivered',
                    lines: [],
                }}
            />,
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'cases.create.cannot_request',
        );
        expect(screen.getByRole('alert')).toHaveTextContent(
            'cases.create.refusals.not_delivered',
        );
        expect(screen.queryByRole('form', { name: 'request' })).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('tells someone who may read but not manage the store, and offers no form', () => {
        render(<CreateCase {...base} can_request={false} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'cases.create.cannot_manage',
        );
        expect(screen.queryByRole('form', { name: 'request' })).toBeNull();
    });
});
