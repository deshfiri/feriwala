// @vitest-environment jsdom

import { configure, render, screen, within } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import type { Money } from '@/lib/money';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children }: { children?: ReactNode }) => <a>{children}</a>,
    Form: ({
        children,
    }: {
        children: (state: { processing: boolean }) => ReactNode;
    }) => <form>{children({ processing: false })}</form>,
    usePage: () => ({
        props: {
            translations: { package: { offer: { off: ':percent% OFF' } } },
        },
    }),
}));

configure({ testIdAttribute: 'data-test' });

const { default: Packages } = await import('./packages');
type Option = ComponentProps<typeof Packages>['packages'][number];

const money = (amount: string): Money => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const option = (slug: string, more: Partial<Option>): Option =>
    ({
        slug,
        name: slug,
        fee: money('50,000.00'),
        activation_total: money('50,000.00'),
        card: {
            badge: null,
            short_description: null,
            builds_on: null,
            lines: [],
            is_lifetime: true,
            validity_days: null,
        },
        ...more,
    }) as Option;

describe('choosing a package', () => {
    it('shows an offer on its own package only, and what is paid as the price', () => {
        render(
            <Packages
                packages={[
                    option('pro', {
                        activation_total: money('25,000.00'),
                        offer: {
                            regular_total: money('50,000.00'),
                            percent_off: 50,
                            ends_label: '9 Jan 2027',
                        },
                    }),
                    option('max', { activation_total: money('99,500.00') }),
                ]}
                comparison={[]}
                selected_slug={null}
            />,
        );

        const pro = screen.getByTestId('package-pro');
        const max = screen.getByTestId('package-max');

        expect(within(pro).getByText('৳25,000.00')).toBeTruthy();
        expect(pro.querySelector('s')?.textContent).toBe('৳50,000.00');
        expect(within(pro).getByText('50% OFF')).toBeTruthy();

        expect(within(max).getByText('৳99,500.00')).toBeTruthy();
        expect(max.querySelector('s')).toBeNull();
        expect(within(max).queryByText(/OFF/)).toBeNull();
    });
});
