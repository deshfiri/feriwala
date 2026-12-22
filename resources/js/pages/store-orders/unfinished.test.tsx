// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Paginator } from '@/types';
import type { UnfinishedRow } from './unfinished';

const router = vi.hoisted(() => ({
    on: () => () => {},
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/react')>(
            '@inertiajs/react',
        );

    return {
        ...actual,
        Head: () => null,
        Link: ({
            href,
            ...props
        }: Omit<ComponentProps<'a'>, 'href'> & {
            href: string | { url: string };
        }) => (
            <a {...props} href={typeof href === 'string' ? href : href.url} />
        ),
        router,
        usePage: () => ({
            props: { translations: {} },
            url: '/store-orders/unfinished',
        }),
    };
});

const { default: Unfinished } = await import('./unfinished');

const money = (amount: string) => ({
    currency: 'BDT',
    amount,
    formatted: `৳${amount}`,
});

const row = (more: Partial<UnfinishedRow> = {}): UnfinishedRow => ({
    id: '01LEFT',
    name: 'Karim',
    mobile: '+8801712345678',
    email: null,
    address: 'House 12',
    website: { id: '01SHOP', name: 'My Shop' },
    items: [
        { sku: 'A', label: 'Cotton panjabi', quantity: 2, image: null },
        { sku: 'B', label: 'Belt', quantity: 1, image: null },
    ],
    goods_total: money('5200.00'),
    status: 'waiting',
    status_label: 'Waiting',
    status_tone: 'warning',
    last_seen_at: '2027-03-01T08:00:00Z',
    sms: { count: 0, sent_at: null, by_itself: false, possible: true },
    whatsapp_url: 'https://wa.me/8801712345678?text=Hello',
    order: null,
    can_create_order: true,
    ...more,
});

const show = (rows: UnfinishedRow[], price = '0.65', on = true) =>
    render(
        <Unfinished
            orders={
                {
                    data: rows,
                    current_page: 1,
                    last_page: 1,
                    per_page: 25,
                    total: rows.length,
                    from: 1,
                    to: rows.length,
                    links: [],
                } as unknown as Paginator<UnfinishedRow>
            }
            figures={{
                waiting: 1,
                contacted: 0,
                ordered: 0,
                ordered_total: money('0.00'),
            }}
            filters={{ show: 'open', storefront: null }}
            kept_days={30}
            sms={{ price: money(price), on }}
            storefronts={[
                {
                    value: '01SHOP',
                    label: 'My Shop',
                    keeps: true,
                    reminds: false,
                },
            ]}
        />,
    );

describe('Unfinished orders', () => {
    beforeEach(() => vi.clearAllMocks());

    it('gives every way to reach them, and to take the order', () => {
        show([row()]);

        expect(
            screen.getAllByRole('link', {
                name: 'unfinished_orders.actions.call',
            })[0],
        ).toHaveAttribute('href', 'tel:+8801712345678');
        expect(
            screen.getAllByRole('link', {
                name: 'unfinished_orders.actions.whatsapp',
            })[0],
        ).toHaveAttribute('href', 'https://wa.me/8801712345678?text=Hello');
        expect(
            screen.getAllByRole('link', {
                name: 'unfinished_orders.actions.create',
            })[0],
        ).toHaveAttribute('href', '/store-orders/create?unfinished=01LEFT');
    });

    it('sends an SMS only once agreed, for it costs money', async () => {
        const agree = vi.spyOn(window, 'confirm').mockReturnValue(false);
        show([row()]);
        const button = screen.getAllByRole('button', {
            name: 'unfinished_orders.actions.sms',
        })[0];

        fireEvent.click(button);
        await waitFor(() => expect(agree).toHaveBeenCalled());
        expect(agree.mock.calls[0][0]).toContain(
            'unfinished_orders.confirm_sms.body',
        );
        expect(router.post).not.toHaveBeenCalled();

        agree.mockReturnValue(true);
        fireEvent.click(button);
        await waitFor(() =>
            expect(router.post).toHaveBeenCalledWith(
                '/store-orders/unfinished/01LEFT/reminder',
                {},
                expect.anything(),
            ),
        );
    });

    it('offers no SMS where one cannot go, and nothing for one who ordered', () => {
        const { unmount } = show([row()], '0.65', false);
        expect(
            screen.queryByRole('button', {
                name: 'unfinished_orders.actions.sms',
            }),
        ).toBeNull();
        unmount();

        show([
            row({
                status: 'ordered',
                order: { id: '01ORDER', reference: 'SF-1' },
                can_create_order: false,
            }),
        ]);
        expect(
            screen.getAllByRole('link', { name: 'SF-1' })[0],
        ).toHaveAttribute('href', '/orders/storefront/01ORDER');
        expect(
            screen.queryByRole('link', {
                name: 'unfinished_orders.actions.call',
            }),
        ).toBeNull();
    });

    it('cannot send by itself where nothing is kept', () => {
        show([row()]);
        fireEvent.click(
            screen.getByRole('button', {
                name: 'unfinished_orders.actions.settings',
            }),
        );

        const reminds = screen.getByRole('checkbox', {
            name: 'unfinished_orders.settings.reminds',
        });
        expect(reminds).toBeEnabled();
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'unfinished_orders.settings.keeps',
            }),
        );
        expect(reminds).toBeDisabled();
    });
});
