// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));
vi.mock('@inertiajs/react', () => ({
    Form: ({
        children,
    }: {
        children: (form: {
            processing: boolean;
            errors: Record<string, string>;
        }) => React.ReactNode;
    }) => <form>{children({ processing: false, errors: page.errors })}</form>,
}));

const { default: CheckoutCoupon } = await import('./checkout-coupon');

const form = { action: '/coupon', method: 'post' as const };
const refusedOutcome = {
    accepted: false,
    code: null,
    name: null,
    discount: null,
    reason: 'Please enter a valid coupon.',
};

describe('a coupon code that is not taken', () => {
    beforeEach(() => {
        page.errors = {};
    });

    it('says so when the server refuses the code itself, as wholesale does', () => {
        page.errors = { code: 'Please enter a valid coupon.' };
        render(<CheckoutCoupon form={form} coupon={null} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Please enter a valid coupon.',
        );
        expect(screen.getByLabelText('billing.coupons.title')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        expect(screen.queryByText('billing.coupons.applied')).toBeNull();
    });

    it('says so when the checkout answers with a refused coupon, as packages do', () => {
        render(<CheckoutCoupon form={form} coupon={refusedOutcome} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Please enter a valid coupon.',
        );
        expect(screen.queryByText('billing.coupons.applied')).toBeNull();
    });

    it('says nothing before a code is tried', () => {
        render(<CheckoutCoupon form={form} coupon={null} />);

        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen.getByLabelText('billing.coupons.title'),
        ).not.toHaveAttribute('aria-invalid', 'true');
    });
});
