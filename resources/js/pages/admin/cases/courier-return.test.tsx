// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement, useRef, useState } = await import('react');

    return {
        Head: () => null,
        Link: ({
            href: _href,
            children,
            ...rest
        }: {
            href?: unknown;
            children?: unknown;
        }) => createElement('a', { ...rest, href: '#' }, children as never),
        router: { get: vi.fn(), post: vi.fn(), on: vi.fn(() => () => {}) },
        usePage: () => ({ props: { translations: {} } }),
        // Holds what is typed, and sends it through the page's own transform.
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = useState(initial);
            const transformer = useRef((value: T) => value as unknown);

            return {
                data,
                errors: {},
                processing: false,
                setData: (key: keyof T, value: unknown) =>
                    setState((current) => ({ ...current, [key]: value })),
                transform: (fn: (value: T) => unknown) => {
                    transformer.current = fn;
                },
                post: (url: string) => post(url, transformer.current(data)),
            };
        },
    };
});

const { default: CourierReturnPage } = await import('./courier-return');

type Props = ComponentProps<typeof CourierReturnPage>;
type Return = Props['courier_return'];

const line = (overrides: Partial<Return['lines'][number]> = {}) => ({
    id: '01LINE1',
    product: 'Basic Crew-neck T-Shirt',
    variant: null,
    sku: 'DEMO-TSHIRT',
    image: null,
    source: 'warehouse' as const,
    quantity_sent: 2,
    restocked: 0,
    damaged: 0,
    damage_responsibility: null,
    ...overrides,
});

const parcel = (overrides: Partial<Return> = {}): Return => ({
    id: '01RTO',
    reference: 'RTO-ORD-261204-2CZHDGG9',
    status: 'waiting_for_parcel',
    status_label: 'Waiting to receive',
    status_tone: 'warning',
    reason: 'cancelled',
    reason_label: 'Cancelled',
    opened_at: '2026-12-23T11:41:55+06:00',
    received_at: null,
    received_by: null,
    received_note: null,
    cancelled_at: null,
    cancel_reason: null,
    order: { reference: 'ORD-261204-2CZHDGG9', url: '/admin/orders/01ORD' },
    partner: 'Desh Sera Mart',
    store: 'Desh Sera Mart',
    lines: [
        line(),
        line({ id: '01LINE2', product: 'Pique Polo Shirt', quantity_sent: 1 }),
    ],
    ...overrides,
});

/** The figure under a card's label across the top. */
const figure = (label: string) =>
    screen
        .getAllByText(label)
        .find((found) => found.closest('dt'))
        ?.closest('dt')?.nextElementSibling?.textContent;

/** One of a line's two steppers: 0 is Back in stock, 1 is Damaged. */
const stepper = (row: number, which: 0 | 1) =>
    within(
        document
            .querySelectorAll('tbody tr')
            [row].querySelectorAll<HTMLElement>(
                '[data-test="quantity-stepper"]',
            )[which],
    );

const byTest = (name: string) =>
    document.querySelector(`[data-test="${name}"]`);

beforeEach(() => post.mockReset());

describe('Back from courier', () => {
    it('follows the counts in the figures, and asks for a note when items are missing', () => {
        render(
            <CourierReturnPage
                courier_return={parcel()}
                can={{ receive: true }}
            />,
        );

        expect(figure('cases.courier_return.lines.sent')).toBe('3');
        expect(figure('cases.courier_return.lines.missing')).toBe('0');
        expect(byTest('courier-return-missing')).toBeNull();
        expect(
            screen.getByRole('textbox', {
                name: /cases\.courier_return\.note/,
            }),
        ).not.toBeRequired();

        // The polo did not come back.
        fireEvent.click(
            stepper(1, 0).getByRole('button', { name: 'common.decrease' }),
        );

        expect(figure('cases.courier_return.lines.restock')).toBe('2');
        expect(figure('cases.courier_return.lines.missing')).toBe('1');
        expect(byTest('courier-return-missing')).not.toBeNull();
        expect(
            screen.getByRole('textbox', {
                name: /cases\.courier_return\.note/,
            }),
        ).toBeRequired();
    });

    it('asks who answers for damaged items, and sends the counts as numbers', () => {
        render(
            <CourierReturnPage
                courier_return={parcel()}
                can={{ receive: true }}
            />,
        );

        expect(
            screen.getByText('cases.courier_return.receive.money'),
        ).toBeInTheDocument();
        expect(byTest('courier-return-damage')).toBeNull();

        // One T-shirt came back damaged.
        fireEvent.click(
            stepper(0, 0).getByRole('button', { name: 'common.decrease' }),
        );
        fireEvent.click(
            stepper(0, 1).getByRole('button', { name: 'common.increase' }),
        );

        expect(figure('cases.courier_return.lines.damaged')).toBe('1');
        // Money does move now, so the page no longer says it does not.
        expect(
            screen.queryByText('cases.courier_return.receive.money'),
        ).toBeNull();

        fireEvent.click(
            within(byTest('courier-return-damage') as HTMLElement).getByRole(
                'radio',
                {
                    name: /cases\.courier_return\.receive\.damage_parties\.banij/,
                },
            ),
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'cases.courier_return.receive.submit',
            }),
        );

        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('01RTO'),
            expect.objectContaining({
                lines: [
                    { id: '01LINE1', restock: 1, damaged: 1 },
                    { id: '01LINE2', restock: 1, damaged: 0 },
                ],
                damage_responsibility: 'banij',
                return_charge_responsibility: null,
            }),
        );
    });

    it('asks who pays the return charge when nobody was chosen', () => {
        render(
            <CourierReturnPage
                courier_return={parcel()}
                can={{ receive: true }}
                return_charge_needs_party
            />,
        );

        expect(byTest('courier-return-charge-party')).not.toBeNull();
        expect(
            screen.queryByText('cases.courier_return.receive.money'),
        ).toBeNull();
    });

    it('shows what was counted once the parcel is received, and who answers for the damage', () => {
        render(
            <CourierReturnPage
                courier_return={parcel({
                    status: 'received',
                    status_label: 'Received',
                    status_tone: 'success',
                    received_at: '2026-12-25T08:41:56+06:00',
                    received_by: 'Platform Administrator',
                    received_note: 'The bottle came back dented.',
                    lines: [
                        line({
                            quantity_sent: 1,
                            damaged: 1,
                            damage_responsibility: 'partner',
                        }),
                        line({ id: '01LINE2', quantity_sent: 1, restocked: 1 }),
                    ],
                })}
                can={{ receive: false }}
            />,
        );

        expect(figure('cases.courier_return.lines.restock')).toBe('1');
        expect(figure('cases.courier_return.lines.damaged')).toBe('1');
        expect(figure('cases.courier_return.lines.missing')).toBe('0');
        expect(
            document.querySelector('[data-test="quantity-stepper"]'),
        ).toBeNull();
        expect(byTest('courier-return-receive')).toBeNull();
        expect(
            screen.getByText(
                'cases.courier_return.lines.responsible: cases.courier_return.receive.damage_parties.partner',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The bottle came back dented.'),
        ).toBeInTheDocument();
    });

    it('shows the photo of a product that has one, and its first letter otherwise', () => {
        render(
            <CourierReturnPage
                courier_return={parcel({
                    lines: [
                        line({
                            image: { url: '/storage/t-shirt.png', alt: null },
                        }),
                        line({ id: '01LINE2', product: 'Pique Polo Shirt' }),
                    ],
                })}
                can={{ receive: true }}
            />,
        );

        const [withPhoto, without] = document.querySelectorAll('tbody tr');

        expect(withPhoto.querySelector('img')).toHaveAttribute(
            'src',
            '/storage/t-shirt.png',
        );
        expect(without.querySelector('img')).toBeNull();
        expect(within(without as HTMLElement).getByText('P')).toBeVisible();
    });

    it('says why nothing is coming back, without counting figures', () => {
        render(
            <CourierReturnPage
                courier_return={parcel({
                    status: 'cancelled',
                    status_label: 'Not coming back',
                    status_tone: 'neutral',
                    cancelled_at: '2026-12-25T10:41:56+06:00',
                    cancel_reason: 'sent_again',
                })}
                can={{ receive: true }}
            />,
        );

        expect(byTest('courier-return-cancelled')).toHaveTextContent(
            'cases.courier_return.cancel_reasons.sent_again',
        );
        expect(
            screen.queryByText('cases.courier_return.lines.missing'),
        ).toBeNull();
        expect(byTest('courier-return-receive')).toBeNull();
    });
});
