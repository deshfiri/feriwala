// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({ children }: { children: (props: unknown) => unknown }) =>
            createElement(
                'form',
                null,
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({
            props: {
                translations: {
                    messaging: {
                        website: {
                            sms: 'SMS (:price per SMS)',
                            owed: 'SMS charges owed: :count SMS, :amount.',
                        },
                    },
                },
            },
        }),
    };
});

const { default: WebsiteNotificationsCard } =
    await import('./website-notifications-card');

const money = (formatted: string) => ({ formatted }) as never;

function show(owed: number) {
    render(
        <WebsiteNotificationsCard
            notifications={{
                email: { enabled: true, events: [] },
                sms: { enabled: false, events: [] },
                events: ['order_confirmed'],
                sms_price: money('৳0.50'),
                owed: { count: owed, amount: money('৳1.50') },
                this_month: { count: 0, amount: money('৳0.00') },
            }}
            form={{ action: '/x', method: 'put' }}
        />,
    );
}

describe('website notifications card', () => {
    it('shows the price per SMS where SMS is switched on, and what is owed', () => {
        show(3);

        expect(screen.getByText('SMS (৳0.50 per SMS)')).toBeTruthy();
        expect(
            screen.getByText('SMS charges owed: 3 SMS, ৳1.50.'),
        ).toBeTruthy();
    });
});
