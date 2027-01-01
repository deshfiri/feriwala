// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { PartnerOrderEditorData } from './partner-edit-order-dialog';

const submit = vi.fn();
const previewSubmit = vi.fn();
let transformed: Record<string, unknown> = {};
let previewBody: Record<string, unknown> = {};
let deliveryBefore = '60.00';

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = useState<T>(initial);

            return {
                data,
                setData: (key: keyof T | T, value?: unknown) =>
                    typeof key === 'object'
                        ? setState(key)
                        : setState((previous) => ({
                              ...previous,
                              [key]: value,
                          })),
                transform: (callback: (data: T) => Record<string, unknown>) => {
                    transformed = callback(data);
                },
                submit,
                clearErrors: vi.fn(),
                processing: false,
                errors: {},
            };
        },
        useHttp: () => ({
            transform: (callback: () => Record<string, unknown>) => {
                previewBody = callback();
            },
            submit: (...args: unknown[]) => {
                previewSubmit(...args);

                // The business's endpoint wraps its answer in `data`.
                return Promise.resolve({
                    data: {
                        ok: true,
                        totals: {
                            subtotal: money('1580.00'),
                            discount: money('0.00'),
                            delivery: money('60.00'),
                            delivery_before: money(deliveryBefore),
                            tax: money('0.00'),
                            total: money('1640.00'),
                            total_before: money('850.00'),
                            difference: money('790.00'),
                        },
                        payment_consequence_label: 'Amount to collect updated',
                        stock: [{ sku: 'FW-1', before: 1, after: 2 }],
                        profit: {
                            net_selling: money('1640.00'),
                            product_base_price: money('900.00'),
                            delivery_charge: money('60.00'),
                            partner_profit: money('664.00'),
                            banij_receivable: money('976.00'),
                            unproven: false,
                            negative: false,
                        },
                    },
                });
            },
        }),
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

function money(amount: string) {
    return { amount, currency: 'BDT', formatted: `৳${amount}` };
}

const { default: PartnerEditOrderDialog } =
    await import('./partner-edit-order-dialog');

function writeReason(text: string) {
    const list = screen.queryByDisplayValue('reasons.choose');

    if (list) {
        fireEvent.change(list, { target: { value: '__other' } });
    }

    fireEvent.change(screen.getByPlaceholderText('reasons.write'), {
        target: { value: text },
    });
}

function editor(withProducts = true): PartnerOrderEditorData {
    return {
        url: '/store-orders/ORD/details',
        number: 2,
        can_edit: true,
        closed_message: null,
        form: {
            customer: { name: 'Khalid Walid', mobile: '+8801812201201' },
            shipping_address: { line1: 'Mirpur 10' },
            billing_address: null,
            customer_note: null,
        },
        places: { shipping_address: null, billing_address: null },
        dialling_codes: [],
        amend: withProducts
            ? {
                  reference: 'ORD-1',
                  lines_editable: true,
                  lines: [
                      {
                          id: 'LINE1',
                          sku: 'FW-1',
                          name: 'Lint remover',
                          variant: null,
                          quantity: 1,
                          unit_price: '790.00',
                          line_total: money('790.00'),
                          image: 'https://cdn.test/lint.jpg',
                      },
                  ],
                  discount: '0.00',
                  delivery: '60.00',
                  totals: {
                      subtotal: money('790.00'),
                      discount: money('0.00'),
                      delivery: money('60.00'),
                      tax: money('0.00'),
                      total: money('850.00'),
                  },
                  can: {
                      revise_items: true,
                      revise_prices: true,
                      edit_delivery: false,
                  },
                  urls: {
                      preview: '/store-orders/ORD/lines/preview',
                      save: '/store-orders/ORD/lines',
                      products: '/store-orders/products?storefront=WEB1',
                  },
              }
            : null,
    };
}

describe("the business's Edit order", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        submit.mockClear();
        previewSubmit.mockClear();
        transformed = {};
        previewBody = {};
        deliveryBefore = '60.00';
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('starts again from the order as it was saved, not from what it was opened on', () => {
        const before = editor();
        const { rerender } = render(
            <PartnerEditOrderDialog editor={before} reference="ORD-1" />,
        );

        // Saved with five units: the page has the new version of the order.
        const after = editor();
        after.number = 3;
        after.form.customer = { name: 'Rahim Uddin', mobile: '+8801812201201' };

        if (after.amend) {
            after.amend.lines[0] = {
                ...after.amend.lines[0],
                id: 'LINE2',
                quantity: 5,
            };
        }

        rerender(<PartnerEditOrderDialog editor={after} reference="ORD-1" />);
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );

        expect(screen.getByDisplayValue('Rahim Uddin')).toBeInTheDocument();
        expect(screen.queryByDisplayValue('Khalid Walid')).toBeNull();
    });

    it('never saves over what somebody else changed while it was open', async () => {
        const { rerender } = render(
            <PartnerEditOrderDialog editor={editor()} reference="ORD-1" />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.change(screen.getByDisplayValue('Khalid Walid'), {
            target: { value: 'Karim Receiver' },
        });
        writeReason('The customer gave another name.');

        // Meanwhile: another address, another discount and another product.
        const newer = editor();
        newer.number = 3;
        newer.form.shipping_address = { line1: 'Uttara 7' };

        if (newer.amend) {
            newer.amend.discount = '50.00';
            newer.amend.lines.push({
                ...newer.amend.lines[0],
                id: 'LINE2',
                sku: 'FW-2',
            });
        }

        rerender(<PartnerEditOrderDialog editor={newer} reference="ORD-1" />);

        // Still open with what was typed, and saved against the order it was typed on:
        // the server refuses that, the second time as the first.
        expect(screen.getByDisplayValue('Karim Receiver')).toBeInTheDocument();
        await act(async () => {
            await vi.advanceTimersByTimeAsync(1000);
        });
        await act(async () => {
            fireEvent.click(screen.getByText('orders.amend.save'));
        });

        expect(transformed).toMatchObject({
            base_revision: 2,
            customer: { name: 'Karim Receiver' },
        });
        expect(transformed).not.toHaveProperty('shipping_address');
        expect(transformed).not.toHaveProperty('discount');
        expect(transformed).not.toHaveProperty('lines');
    });

    it("is Banij staff's editor without the staff-only parts", () => {
        render(<PartnerEditOrderDialog editor={editor()} reference="ORD-1" />);
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );

        expect(
            screen.getAllByRole('tab').map((tab) => tab.textContent),
        ).toEqual([
            'orders.amend.tabs.customer',
            'orders.amend.tabs.address',
            'orders.amend.tabs.products',
            'orders.amend.tabs.pricing',
        ]);
        expect(screen.queryByLabelText('orders.amend.password')).toBeNull();
        expect(
            screen.queryByLabelText('orders.amend.internal_note'),
        ).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: 'orders.partner_view.change_products',
            }),
        ).toBeNull();
    });

    it('shows each product with its photo, and keeps the delivery charge as Banij set it', () => {
        render(<PartnerEditOrderDialog editor={editor()} reference="ORD-1" />);
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.click(
            screen.getByRole('tab', { name: 'orders.amend.tabs.products' }),
        );

        const photo = document.querySelector(
            '[data-test="editor-lines"] img',
        ) as HTMLImageElement;
        expect(photo.src).toBe('https://cdn.test/lint.jpg');
        expect(
            screen.getByRole('combobox', {
                name: 'orders.amend.add_product',
            }),
        ).toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('tab', { name: 'orders.amend.tabs.pricing' }),
        );
        expect(
            (
                screen.getByLabelText(
                    'orders.amend.fields.delivery',
                ) as HTMLInputElement
            ).disabled,
        ).toBe(true);
        expect(
            (
                screen.getByLabelText(
                    'orders.amend.fields.discount',
                ) as HTMLInputElement
            ).disabled,
        ).toBe(false);
    });

    it('sends a changed price and quantity to its own endpoint, and shows the profit the server worked out', async () => {
        render(<PartnerEditOrderDialog editor={editor()} reference="ORD-1" />);
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.click(
            screen.getByRole('tab', { name: 'orders.amend.tabs.products' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'common.increase' }),
        );
        fireEvent.change(
            screen.getByLabelText('orders.amend.fields.unit_price'),
            { target: { value: '820.00' } },
        );

        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        expect(previewSubmit).toHaveBeenCalledWith({
            url: '/store-orders/ORD/lines/preview',
            method: 'post',
        });
        expect(previewBody).toMatchObject({
            lines: [{ id: 'LINE1', quantity: 2, unit_price: '820.00' }],
        });
        expect(screen.getByText('৳664.00')).toBeInTheDocument();
        expect(
            screen.queryByText('orders.amend.profit.banij_receivable'),
        ).toBeNull();

        writeReason('Customer asked for two.');
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.save' }),
        );

        expect(submit).toHaveBeenCalledWith(
            { url: '/store-orders/ORD/lines', method: 'post' },
            expect.anything(),
        );
        expect(transformed).toMatchObject({
            reason: 'Customer asked for two.',
            base_revision: 2,
            lines: [{ id: 'LINE1', quantity: 2, unit_price: '820.00' }],
        });
        expect(transformed).not.toHaveProperty('delivery');
    });

    it('never saves with the name or mobile number left empty', () => {
        render(<PartnerEditOrderDialog editor={editor()} reference="ORD-1" />);
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.change(screen.getByLabelText('orders.revision.fields.name'), {
            target: { value: '  ' },
        });
        writeReason('Customer wants the name removed.');

        expect(
            screen.getByText('orders.amend.required_missing'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('orders.revision.refused.name_required'),
        ).toBeInTheDocument();
        expect(
            (
                screen.getByRole('button', {
                    name: 'orders.amend.save',
                }) as HTMLButtonElement
            ).disabled,
        ).toBe(true);

        fireEvent.change(screen.getByLabelText('orders.revision.fields.name'), {
            target: { value: 'Khalid W.' },
        });

        expect(screen.queryByText('orders.amend.required_missing')).toBeNull();
    });

    it('saves only who and where on an order whose products stay as they are', () => {
        render(
            <PartnerEditOrderDialog editor={editor(false)} reference="ORD-1" />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );

        expect(
            screen.getAllByRole('tab').map((tab) => tab.textContent),
        ).toEqual(['orders.amend.tabs.customer', 'orders.amend.tabs.address']);

        fireEvent.change(screen.getByLabelText('orders.revision.fields.name'), {
            target: { value: 'Khalid W.' },
        });
        writeReason('Customer spelled it differently.');
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.save' }),
        );

        expect(previewSubmit).not.toHaveBeenCalled();
        expect(submit).toHaveBeenCalledWith(
            { url: '/store-orders/ORD/details', method: 'post' },
            expect.anything(),
        );
        expect(transformed).toMatchObject({
            customer: { name: 'Khalid W.' },
        });
        expect(transformed).not.toHaveProperty('lines');
    });

    it('shows what another address does to the delivery charge, where products stay as they are (D161)', async () => {
        deliveryBefore = '45.00';
        render(
            <PartnerEditOrderDialog
                editor={{
                    ...editor(false),
                    preview_url: '/store-orders/ORD/lines/preview',
                }}
                reference="ORD-1"
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.click(
            screen.getByRole('tab', { name: 'orders.amend.tabs.address' }),
        );
        fireEvent.change(screen.getByDisplayValue('Mirpur 10'), {
            target: { value: 'Savar' },
        });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        expect(previewBody).toMatchObject({
            shipping_address: { line1: 'Savar' },
        });
        expect(
            screen.getByText('orders.amend.fields.delivery').nextElementSibling,
        ).toHaveTextContent('৳45.00 → ৳60.00');
    });

    it('says nothing of a delivery charge that stays', async () => {
        render(
            <PartnerEditOrderDialog
                editor={{
                    ...editor(false),
                    preview_url: '/store-orders/ORD/lines/preview',
                }}
                reference="ORD-1"
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'orders.amend.open' }),
        );
        fireEvent.change(screen.getByLabelText('orders.revision.fields.name'), {
            target: { value: 'Khalid W.' },
        });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        expect(previewSubmit).toHaveBeenCalled();
        expect(screen.queryByText('orders.amend.fields.delivery')).toBeNull();
    });
});
