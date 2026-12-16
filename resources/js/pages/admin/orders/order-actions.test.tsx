// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import OrderActions from './order-actions';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({ router: { post } }));
vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

const none = { hold: null, release: null, cancel: null, reinstate: null };

describe('what staff may do to an order', () => {
    beforeEach(() => post.mockReset());
    afterEach(cleanup);

    it('offers only what the server says is open', () => {
        render(<OrderActions urls={{ ...none, release: '/release' }} />);

        expect(screen.getAllByRole('button')).toHaveLength(1);
        expect(
            screen.queryByText('orders.admin.order_actions.keep'),
        ).toBeNull();
    });

    it('ends an old purchase as Warehoused, once it is confirmed', () => {
        render(
            <OrderActions
                urls={{ ...none, release: '/release', keep: '/warehoused' }}
            />,
        );

        fireEvent.click(screen.getByText('orders.admin.order_actions.keep'));
        expect(post).not.toHaveBeenCalled();
        // What it does is said before it is done.
        expect(
            screen.getByText('orders.admin.order_actions.keep_description'),
        ).toBeTruthy();

        fireEvent.click(screen.getByText('orders.admin.order_actions.confirm'));
        expect(post).toHaveBeenCalledWith(
            '/warehoused',
            { reason: null },
            expect.anything(),
        );
    });
});
