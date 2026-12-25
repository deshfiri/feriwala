// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const posted = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        usePage: () => ({ props: { translations: {} } }),
        router: { on: vi.fn(() => () => {}) },
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = React.useState(initial);
            const latest = React.useRef(data);
            latest.current = data;

            return {
                data,
                setData: (key: keyof T, value: unknown) =>
                    setState((current) => ({ ...current, [key]: value })),
                errors: {},
                processing: false,
                isDirty: false,
                post: () => posted(latest.current),
                put: () => posted(latest.current),
            };
        },
    };
});

const { default: CouponForm } = await import('./coupon-form');
type Props = Parameters<typeof CouponForm>[0];

const choices: Props['choices'] = {
    scopes: [{ value: 'wholesale_order', label: 'Products' }],
    packages: [{ value: 'pro', label: 'Banij Pro' }],
    partners: [],
    audiences: [{ value: 'anyone', label: 'Any partner' }],
    over_limits: [{ value: 'reduce', label: 'Reduce' }],
    purchases: [],
    products: [],
    categories: [
        { value: 'cat-kitchen', label: 'Kitchen', note: null },
        { value: 'cat-lights', label: 'Lights', note: null },
    ],
};

function couponForm(coupon: Props['coupon'] = null) {
    render(
        <CouponForm
            module="wholesale"
            coupon={coupon}
            choices={choices}
            open
            onClose={() => {}}
        />,
    );

    return screen.getAllByRole('dialog')[0];
}

/** The element Banij marks with `data-test`, inside `scope`. */
const marked = (scope: HTMLElement, name: string) =>
    scope.querySelector<HTMLElement>(`[data-test="${name}"]`);

const appliesTo = () =>
    screen.getByLabelText('billing.package_coupons.field.limit');

/** Opens a picker, ticks the named rows, and closes it with Done. */
function choose(button: HTMLElement, names: string[]) {
    fireEvent.click(button);
    const panel = screen.getAllByRole('dialog').at(-1)!;

    for (const name of names) {
        fireEvent.click(within(panel).getByRole('button', { name }));
    }

    fireEvent.click(
        within(panel).getByRole('button', {
            name: 'content_library.picker.done',
        }),
    );
}

describe('a wholesale coupon’s products and categories', () => {
    it('applies to the entire cart until a list is chosen beside it', () => {
        const form = couponForm();

        expect(appliesTo()).toHaveValue('all');
        // Only the two "Never these" groups offer a button now.
        expect(
            within(form).getAllByRole('button', {
                name: /website\.coupons\.choose\./,
            }),
        ).toHaveLength(2);

        fireEvent.change(appliesTo(), { target: { value: 'categories' } });

        const buttons = within(form).getAllByRole('button', {
            name: 'website.coupons.choose.categories',
        });
        expect(buttons).toHaveLength(2);

        choose(buttons[0], ['Kitchen']);

        expect(marked(form, 'coupon-picked')).toHaveTextContent('Kitchen');

        fireEvent.click(
            within(form).getByRole('button', {
                name: 'common.coupon_form.create',
            }),
        );
        expect(posted).toHaveBeenLastCalledWith(
            expect.objectContaining({
                included_categories: ['cat-kitchen'],
                included_products: [],
            }),
        );
    });

    it('drops the chosen list when Applies to changes, so no rule hides behind it', () => {
        const form = couponForm();

        fireEvent.change(appliesTo(), { target: { value: 'categories' } });
        choose(
            within(form).getAllByRole('button', {
                name: 'website.coupons.choose.categories',
            })[0],
            ['Kitchen'],
        );
        fireEvent.change(appliesTo(), { target: { value: 'all' } });

        expect(marked(form, 'coupon-picked')).toBeNull();
        fireEvent.click(
            within(form).getByRole('button', {
                name: 'common.coupon_form.create',
            }),
        );
        expect(posted).toHaveBeenLastCalledWith(
            expect.objectContaining({ included_categories: [] }),
        );
    });

    it('never offers in "Never these" what Applies to already holds', () => {
        const form = couponForm();

        fireEvent.change(appliesTo(), { target: { value: 'categories' } });
        choose(
            within(form).getAllByRole('button', {
                name: 'website.coupons.choose.categories',
            })[0],
            ['Kitchen'],
        );

        fireEvent.click(
            within(marked(form, 'coupon-excluded_categories')!).getByRole(
                'button',
                {
                    name: 'website.coupons.choose.categories',
                },
            ),
        );
        const panel = screen.getAllByRole('dialog').at(-1)!;

        expect(
            within(panel).queryByRole('button', { name: 'Kitchen' }),
        ).toBeNull();
        expect(
            within(panel).getByRole('button', { name: 'Lights' }),
        ).toBeInTheDocument();
    });

    it('opens a coupon on its products, each with its BPC', () => {
        const form = couponForm({
            id: 'coupon-1',
            module: 'wholesale',
            code: 'BULK5',
            name: 'BULK5',
            description: null,
            type: 'percent',
            percent_off: '5',
            amount_off: null,
            applies_to: 'wholesale_order',
            included_packages: [],
            excluded_packages: [],
            purchases: [],
            automatic: false,
            priority: 0,
            minimum_quantity: null,
            included_products: [
                {
                    value: 'prod-kettle',
                    label: 'Electric Kettle',
                    sku: 'KETTLE-1',
                    image: null,
                },
            ],
            excluded_products: [],
            included_categories: [],
            excluded_categories: [],
            min_spend: null,
            max_discount: null,
            usage_limit: null,
            per_partner: null,
            audience: 'anyone',
            assigned_only: false,
            included_partners: [],
            excluded_partners: [],
            budget_total: null,
            budget_daily: null,
            budget_per_partner: null,
            budget_used: {
                amount: '0.00',
                currency: 'BDT',
                formatted: '৳0.00',
            },
            budget_left: null,
            over_limit: 'reduce',
            give_back_on_refund: true,
            uses: 0,
            discount_given: {
                amount: '0.00',
                currency: 'BDT',
                formatted: '৳0.00',
            },
            version: 1,
            starts_at: '2026-12-26T00:00:00+06:00',
            expires_at: null,
            is_active: true,
            archived: false,
            state: 'on',
            url: '/admin/coupons/coupon-1',
        } as Props['coupon']);

        expect(appliesTo()).toHaveValue('products');

        const picked = marked(form, 'coupon-picked');
        expect(picked).toHaveTextContent('Electric Kettle');
        expect(picked).toHaveTextContent('KETTLE-1');
    });
});
