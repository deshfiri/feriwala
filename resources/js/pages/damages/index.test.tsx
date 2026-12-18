// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * A phone: the list draws a card per item. The table reads
 * `window.matchMedia` once, so the stand-in is set before it is imported.
 */
window.matchMedia = vi.fn().mockImplementation(() => ({
    matches: true,
    addEventListener: () => {},
    removeEventListener: () => {},
}));

const { router } = vi.hoisted(() => ({
    router: { get: vi.fn(), on: vi.fn(() => () => {}) },
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router,
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: MyDamages } = await import('./index');

type Props = ComponentProps<typeof MyDamages>;
type Damage = Props['damages']['data'][number];

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const damage = (overrides: Partial<Damage> = {}): Damage => ({
    id: '01DMG',
    reference: 'DMG-261021-BBBB2222',
    order_number: 'ORD-261015-TEST0001',
    product: {
        sku: 'FW-1043-NVY-M',
        name: 'Cotton panjabi',
        variation: 'Navy / M',
    },
    image: null,
    quantity: 2,
    cause: 'partner_handling',
    cause_label: 'Handling by the Partner',
    approved_loss: money('5000.00'),
    responsibility: 'partner',
    responsibility_label: 'Partner',
    storage_state: 'held_by_banij',
    delivery_state: 'available',
    status: 'finalized',
    status_label: 'Finalized',
    updated_at: '2026-10-22T09:00:00+06:00',
    ...overrides,
});

const page = (data: Damage[]): Props['damages'] => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 20,
    from: data.length ? 1 : null,
    to: data.length || null,
    total: data.length,
});

function renderMyDamages(
    data: Damage[],
    filters: Partial<Props['filters']> = {},
) {
    return render(
        <MyDamages
            damages={page(data)}
            filters={{ search: '', status: null, cause: null, ...filters }}
            statuses={[{ value: 'finalized', label: 'Finalized' }]}
            causes={[
                { value: 'partner_handling', label: 'Handling by the Partner' },
            ]}
        />,
    );
}

describe('My Damages', () => {
    beforeEach(() => router.get.mockClear());

    it('shows each item as a card: what it is, its order, what it cost, where it is, where delivery stands', () => {
        renderMyDamages([damage()]);

        const card = screen.getByRole('article', {
            name: 'DMG-261021-BBBB2222',
        });

        expect(card).toHaveTextContent('DMG-261021-BBBB2222');
        expect(card).toHaveTextContent('Cotton panjabi');
        expect(card).toHaveTextContent('Navy / M');
        expect(card).toHaveTextContent('ORD-261015-TEST0001');
        expect(card).toHaveTextContent('Handling by the Partner');
        expect(card).toHaveTextContent('৳5000.00');
        expect(card).toHaveTextContent('damages.storage_states.held_by_banij');
        expect(card).toHaveTextContent('damages.delivery_states.available');
        expect(
            within(card).getByRole('link', { name: 'DMG-261021-BBBB2222' }),
        ).toHaveAttribute('href', '/my-damages/01DMG');
    });

    it('describes an item that has been sent as sent, never as back on sale', () => {
        renderMyDamages([
            damage({
                storage_state: 'in_transit',
                delivery_state: 'dispatched',
                status: 'dispatched',
            }),
            damage({
                id: '01DMG2',
                reference: 'DMG-2',
                storage_state: 'delivered',
                delivery_state: 'received',
            }),
        ]);

        const text = screen
            .getAllByRole('article')
            .map((card) => card.textContent)
            .join(' ');

        expect(text).toContain('damages.storage_states.in_transit');
        expect(text).toContain('damages.storage_states.delivered');
        expect(text).not.toMatch(/sellable|restock|on sale/i);
    });

    it('says plainly when there is nothing, and does not claim a loss it has not decided', () => {
        const { unmount } = renderMyDamages([]);

        expect(screen.getByText('damages.empty')).toBeVisible();
        expect(screen.queryByRole('article')).toBeNull();

        unmount();
        renderMyDamages([damage({ approved_loss: null })]);

        expect(screen.getByText('—', { selector: 'dd' })).toBeDefined();
    });

    it('narrows the list by status and cause, and says so when nothing matches', () => {
        const { unmount } = renderMyDamages([damage()]);

        // On a phone the filters wait behind the list's Filter button.
        fireEvent.click(
            screen.getByRole('button', { name: /common\.actions\.filter/ }),
        );
        fireEvent.change(screen.getByLabelText('damages.status'), {
            target: { value: 'finalized' },
        });

        expect(router.get).toHaveBeenCalledWith(
            expect.any(String),
            expect.objectContaining({ status: 'finalized' }),
            expect.objectContaining({ only: ['damages', 'filters'] }),
        );

        unmount();
        renderMyDamages([], { cause: 'partner_handling' });

        expect(screen.getByText('damages.no_matches')).toBeVisible();
        expect(screen.queryByText('damages.empty')).toBeNull();
    });
});
