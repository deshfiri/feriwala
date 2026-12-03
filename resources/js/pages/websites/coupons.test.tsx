// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { WebsiteCouponRow } from '@/types/website';

const patch = vi.fn();
const post = vi.fn();
const put = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement, useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        router: { patch: (...args: unknown[]) => patch(...args) },
        usePage: () => ({ props: { translations: {} } }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);

            return {
                data,
                errors: {},
                processing: false,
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
            <WebsiteCoupons website={website} coupons={[]} choices={choices} />,
        );

        expect(screen.getByText('website.coupons.empty')).toBeInTheDocument();
    });

    it('lists a coupon and switches it off', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[coupon]}
                choices={choices}
            />,
        );

        expect(screen.getByText('EID10')).toBeInTheDocument();
        expect(screen.getByText('৳200.00')).toBeInTheDocument();
        expect(screen.getByText(/Walton/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('switch'));

        expect(patch.mock.calls[0][1]).toEqual({ is_active: false });
    });

    it('makes a new coupon for chosen categories', () => {
        render(
            <WebsiteCoupons website={website} coupons={[]} choices={choices} />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'website.coupons.add' }),
        );
        fireEvent.change(screen.getByLabelText(/website.coupons.field.code/), {
            target: { value: 'new5' },
        });
        fireEvent.change(
            screen.getByLabelText(/website.coupons.field.value_percent/),
            { target: { value: '5' } },
        );
        fireEvent.click(
            screen.getByRole('radio', {
                name: /website.coupons.scope.categories/,
            }),
        );
        fireEvent.click(screen.getByLabelText('Kitchen'));
        fireEvent.click(
            screen.getByRole('button', { name: 'website.coupons.create' }),
        );

        expect(post.mock.calls[0][1]).toMatchObject({
            code: 'NEW5',
            type: 'percent',
            value: '5',
            applies_to: 'categories',
            categories: ['CAT'],
        });
    });

    it('changes a coupon, starting from what it is now', () => {
        render(
            <WebsiteCoupons
                website={website}
                coupons={[coupon]}
                choices={choices}
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'website.coupons.edit' }),
        );
        expect(screen.getByLabelText('Walton')).toBeChecked();
        fireEvent.click(
            screen.getByRole('button', { name: 'website.coupons.save' }),
        );

        expect(put.mock.calls[0][1]).toMatchObject({
            code: 'EID10',
            value: '10',
            min_order_amount: '1000.00',
            usage_limit: '5',
            brands: ['BRAND'],
        });
    });
});
