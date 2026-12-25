// @vitest-environment jsdom

import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { WebsiteCouponRow } from '@/types/website';

const patch = vi.fn();
const post = vi.fn();
const put = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement, useState } = await import('react');

    return {
        Head: () => null,
        setLayoutProps: vi.fn(),
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        router: {
            patch: (...args: unknown[]) => patch(...args),
            get: vi.fn(),
            delete: vi.fn(),
            on: vi.fn(() => () => {}),
        },
        usePage: () => ({ props: { translations: {} } }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);

            return {
                data,
                errors: {},
                processing: false,
                isDirty: JSON.stringify(data) !== JSON.stringify(initial),
                setData: (key: string, value: unknown) =>
                    set((now) => ({ ...now, [key]: value })),
                post: (url: string) => post(url, data),
                put: (url: string) => put(url, data),
            };
        },
    };
});

const { default: WebsiteCoupons } = await import('./coupons');

const website = { id: '01WEBSITE', name: 'Nasrin Fashion' } as never;
const listProps = {
    filters: { search: null, state: null },
    states: [{ value: 'on', label: 'On' }],
};
const choices = {
    categories: [{ id: 'CAT', name: 'Kitchen' }],
    brands: [{ id: 'BRAND', name: 'Walton' }],
};
const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const coupon: WebsiteCouponRow = {
    id: '01COUPON',
    code: 'EID10',
    description: 'Eid campaign',
    type: 'percent',
    amount_off: null,
    percent_off: '10',
    min_order_amount: money('1000.00'),
    max_discount_amount: null,
    applies_to: 'brands',
    include_subcategories: true,
    eligible_quantity: null,
    usage_limit: 5,
    usage_limit_per_customer: null,
    is_active: true,
    starts_at: null,
    expires_at: null,
    state: 'on',
    uses: 2,
    discount_given: money('200.00'),
    products: [],
    categories: [],
    brands: [{ id: 'BRAND', name: 'Walton' }],
};

beforeEach(() => vi.clearAllMocks());

describe('website coupons', () => {
    it('says so when there are none', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={choices}
                {...listProps}
            />,
        );

        expect(screen.getByText('website.coupons.empty')).toBeInTheDocument();
    });

    it('keeps the search and state filter on screen, and says when nothing matches', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={choices}
                filters={{ search: 'zzz', state: 'on' }}
                states={listProps.states}
            />,
        );

        expect(
            screen.getByPlaceholderText('website.coupons.search'),
        ).toBeInTheDocument();
        expect(
            document.querySelector('[data-test="coupon-state-filter"]'),
        ).not.toBeNull();
        expect(
            screen.getByText('website.coupons.no_match'),
        ).toBeInTheDocument();
    });

    it('switches and saves through the admin routes on the staff side', () => {
        render(
            <WebsiteCoupons
                scope="admin"
                website={website}
                coupons={[coupon]}
                choices={choices}
                {...listProps}
            />,
        );

        fireEvent.click(screen.getAllByRole('switch')[0]);
        expect(patch.mock.calls[0][0]).toBe(
            '/admin/websites/01WEBSITE/coupons/01COUPON',
        );

        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'common.coupon_form.create' }),
        );

        expect(post.mock.calls[0][0]).toBe('/admin/websites/01WEBSITE/coupons');
    });

    it('lists a coupon and switches it off', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[coupon]}
                choices={choices}
                {...listProps}
            />,
        );

        // The table, and the same coupon as a card for a phone.
        expect(screen.getAllByText('EID10')[0]).toBeInTheDocument();
        expect(screen.getAllByText('৳200.00')[0]).toBeInTheDocument();
        expect(screen.getByText(/Walton/)).toBeInTheDocument();

        fireEvent.click(screen.getAllByRole('switch')[0]);

        expect(patch.mock.calls[0][1]).toEqual({ is_active: false });
    });

    it('makes a new coupon for chosen categories', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={choices}
                {...listProps}
            />,
        );

        // The page's own button; the empty list offers the same one.
        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        fireEvent.change(screen.getByLabelText(/website.coupons.field.code/), {
            target: { value: 'new5' },
        });
        fireEvent.change(
            screen.getByLabelText(/website.coupons.field.value_percent/),
            { target: { value: '5' } },
        );
        fireEvent.change(
            screen.getByLabelText('website.coupons.field.applies_to'),
            { target: { value: 'categories' } },
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'website.coupons.choose.categories',
            }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Kitchen' }));
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.picker.done' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'common.coupon_form.create' }),
        );

        expect(post.mock.calls[0][1]).toMatchObject({
            code: 'NEW5',
            type: 'percent',
            value: '5',
            applies_to: 'categories',
            categories: ['CAT'],
        });
    });

    it('lists the products in a panel, and stays open to pick several', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({
                    data: [
                        { id: 'RICE', name: 'Rice cooker', sku: 'FW-1' },
                        { id: 'PAN', name: 'Frying pan', sku: 'FW-2' },
                    ],
                    has_more: false,
                }),
            }),
        );
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={choices}
                {...listProps}
            />,
        );
        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        fireEvent.change(
            screen.getByLabelText('website.coupons.field.applies_to'),
            { target: { value: 'products' } },
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'website.coupons.choose.products',
            }),
        );

        fireEvent.click(
            await screen.findByRole('button', { name: /Rice cooker/ }),
        );
        fireEvent.click(screen.getByRole('button', { name: /Frying pan/ }));
        // A second click takes one off again.
        fireEvent.click(screen.getByRole('button', { name: /Rice cooker/ }));
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.picker.done' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'common.coupon_form.create' }),
        );

        expect(post.mock.calls[0][1]).toMatchObject({
            applies_to: 'products',
            products: ['PAN'],
        });
        vi.unstubAllGlobals();
    });

    it('narrows brands as one types, and selects all that are shown', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={{
                    ...choices,
                    brands: [
                        { id: 'WALTON', name: 'Walton' },
                        { id: 'RFL', name: 'RFL Home' },
                        { id: 'RFL2', name: 'RFL Kitchen' },
                    ],
                }}
                {...listProps}
            />,
        );
        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        fireEvent.change(
            screen.getByLabelText('website.coupons.field.applies_to'),
            { target: { value: 'brands' } },
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'website.coupons.choose.brands',
            }),
        );
        fireEvent.change(
            screen.getByLabelText('website.coupons.search_in.brands'),
            { target: { value: 'rfl' } },
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'content_library.picker.select_all',
            }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.picker.done' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'common.coupon_form.create' }),
        );

        expect(post.mock.calls[0][1]).toMatchObject({
            applies_to: 'brands',
            brands: ['RFL', 'RFL2'],
        });
    });

    it('keeps a long choice short until asked for all of it', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[
                    {
                        ...coupon,
                        brands: Array.from({ length: 14 }, (_, index) => ({
                            id: `B${index}`,
                            name: `Brand ${index}`,
                        })),
                    },
                ]}
                choices={choices}
                {...listProps}
            />,
        );
        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.edit' })[0],
        );

        expect(screen.queryByText('Brand 13')).toBeNull();
        fireEvent.click(screen.getByText('website.coupons.more_picked'));
        expect(screen.getByText('Brand 13')).toBeInTheDocument();
    });

    it('changes a coupon, starting from what it is now', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[coupon]}
                choices={choices}
                {...listProps}
            />,
        );

        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.edit' })[0],
        );
        // What it is limited to now, as a row that can be taken off.
        expect(
            screen.getByRole('button', { name: 'website.coupons.remove_item' }),
        ).toBeInTheDocument();
        expect(
            within(screen.getByRole('dialog')).getByText('Walton'),
        ).toBeInTheDocument();
        fireEvent.click(
            screen.getByRole('button', { name: 'common.coupon_form.save' }),
        );

        expect(put.mock.calls[0][1]).toMatchObject({
            code: 'EID10',
            value: '10',
            min_order_amount: '1000.00',
            usage_limit: '5',
            brands: ['BRAND'],
        });
    });

    it('opens the form in a side panel over the list, not in its place', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[coupon]}
                choices={choices}
                {...listProps}
            />,
        );

        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );

        const panel = screen.getByRole('dialog');
        expect(panel).toHaveAttribute('data-test', 'coupon-drawer');
        expect(
            within(panel).getByText('common.coupon_form.create_title'),
        ).toBeInTheDocument();
        // Whose shop it is for, under the title.
        expect(within(panel).getByText('Nasrin Fashion')).toBeInTheDocument();
        // The list stays behind it.
        expect(
            screen.getByPlaceholderText('website.coupons.search'),
        ).toBeInTheDocument();
    });

    it('closes untouched at once, and asks before throwing changes away', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        render(
            <WebsiteCoupons
                website={website}
                coupons={[]}
                choices={choices}
                {...listProps}
            />,
        );
        const cancel = () =>
            fireEvent.click(
                within(screen.getByRole('dialog')).getByRole('button', {
                    name: 'common.coupon_form.cancel',
                }),
            );

        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        cancel();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(ask).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        fireEvent.change(screen.getByLabelText(/website.coupons.field.code/), {
            target: { value: 'half' },
        });
        cancel();
        await waitFor(() => expect(ask).toHaveBeenCalledTimes(1));
        // Kept: the changes stay on screen.
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(screen.getByLabelText(/website.coupons.field.code/)).toHaveValue(
            'HALF',
        );

        ask.mockReturnValue(true);
        cancel();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        // A new coupon starts afresh.
        fireEvent.click(
            screen.getAllByRole('button', { name: 'website.coupons.add' })[0],
        );
        expect(screen.getByLabelText(/website.coupons.field.code/)).toHaveValue(
            '',
        );
        ask.mockRestore();
    });
});
