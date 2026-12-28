// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { openCards } from '@/test/open-cards';

const { state } = vi.hoisted(() => ({
    state: { errors: {} as Record<string, string> },
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({
                    errors: state.errors,
                    processing: false,
                }) as never,
            ),
        usePage: () => ({
            props: {
                locale: 'en',
                translations: {
                    platform_fee: {
                        settings: {
                            example: ':fee on :products of products',
                        },
                    },
                },
            },
        }),
    };
});

const { default: PlatformFeeCard } = await import('./platform-fee-card');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const fee = {
    rates: [
        {
            category: 'partner_cod',
            label: 'Partner Selling, cash on delivery',
            enabled: true,
            percent: '1',
            example: { products: money('1000.00'), fee: money('10.00') },
        },
        {
            category: 'partner_online',
            label: 'Partner Selling, paid online',
            enabled: false,
            percent: '2.5',
            example: { products: money('1000.00'), fee: money('0.00') },
        },
    ],
    max: '20',
    history: [
        {
            id: 3,
            label: 'Partner Selling, cash on delivery',
            before: { enabled: true, percent: '1.5' },
            after: { enabled: true, percent: '1' },
            by: 'Karim Uddin',
            at: '2026-12-27T10:00:00+06:00',
        },
        {
            id: 1,
            label: 'Partner Selling, paid online',
            before: null,
            after: { enabled: false, percent: '2.5' },
            by: null,
            at: '2026-12-26T10:00:00+06:00',
        },
        {
            id: 0,
            label: 'Partner Selling, cash on delivery',
            before: null,
            after: { enabled: true, percent: '1.5' },
            by: null,
            at: '2026-12-26T10:00:00+06:00',
        },
    ],
};

function showCard(canManage = true) {
    state.errors = {};
    render(
        <PlatformFeeCard
            fee={fee}
            canManage={canManage}
            form={{
                action: '/admin/settings/payments/platform-fee',
                method: 'put',
            }}
        />,
    );
}

/** What one fee's row says, as somebody reading the page sees it. */
function saved(label: string): string {
    return screen.getByText(label).parentElement?.textContent ?? '';
}

describe('the Platform fee card', () => {
    it('reads as text what each fee is, with what it comes to, and Off where it is off', () => {
        showCard();

        expect(saved('Partner Selling, cash on delivery')).toContain(
            '1%৳10.00 on ৳1000.00 of products',
        );
        expect(saved('Partner Selling, paid online')).toContain(
            'platform_fee.settings.off',
        );
        expect(saved('Partner Selling, paid online')).not.toContain('2.5%');
        expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
    });

    it('opens on what is saved, and sends each fee’s switch and rate', () => {
        showCard();
        openCards();

        const form = document.querySelector('form')!;
        expect(form).toHaveAttribute(
            'action',
            '/admin/settings/payments/platform-fee',
        );
        expect(Object.fromEntries(new FormData(form))).toEqual({
            'rates[partner_cod][enabled]': '1',
            'rates[partner_cod][percent]': '1',
            'rates[partner_online][enabled]': '0',
            'rates[partner_online][percent]': '2.5',
        });

        fireEvent.click(screen.getAllByRole('switch')[1]);

        expect(
            Object.fromEntries(new FormData(form))[
                'rates[partner_online][enabled]'
            ],
        ).toBe('1');
    });

    it('keeps the rate of a fee that is off, without letting it be typed over', () => {
        showCard();
        openCards();

        const [cod, online] = screen.getAllByRole('spinbutton');

        expect(cod).not.toHaveAttribute('readonly');
        expect(online).toHaveAttribute('readonly');
        expect(online).toHaveValue(2.5);

        fireEvent.click(screen.getAllByRole('switch')[1]);

        expect(online).not.toHaveAttribute('readonly');
    });

    it('says which rate was refused', () => {
        showCard();
        state.errors = { 'rates.partner_online.percent': 'Enter a rate.' };
        openCards();

        const online = screen.getAllByRole('spinbutton')[1];

        expect(online).toHaveAttribute('aria-invalid', 'true');
        expect(online.parentElement).toHaveTextContent('Enter a rate.');
        expect(screen.getAllByRole('spinbutton')[0]).not.toHaveAttribute(
            'aria-invalid',
        );
    });

    it('shows every change, from what to what, when and by whom', () => {
        showCard();
        fireEvent.click(
            screen.getByRole('button', {
                name: 'platform_fee.settings.history',
            }),
        );

        const rows = within(screen.getByRole('dialog')).getAllByRole(
            'listitem',
        );

        expect(rows).toHaveLength(3);
        expect(rows[0]).toHaveTextContent('1.5% → 1%');
        expect(rows[0]).toHaveTextContent('Karim Uddin');
        expect(rows[1]).toHaveTextContent('platform_fee.settings.started_off');
        expect(rows[2]).toHaveTextContent('platform_fee.settings.started_at');
    });

    it('is read-only for staff who may not price it', () => {
        showCard(false);

        expect(
            screen.queryByRole('button', { name: /common\.actions\.edit/ }),
        ).not.toBeInTheDocument();
        expect(saved('Partner Selling, cash on delivery')).toContain('1%');
        expect(
            screen.getByRole('button', {
                name: 'platform_fee.settings.history',
            }),
        ).toBeInTheDocument();
    });
});
