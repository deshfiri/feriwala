// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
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

    it('asks about the parcel before an order is cancelled, and sends the answers', () => {
        const parcel = {
            live: true,
            unsure: false,
            courier: 'Steadfast Courier',
            tracking: 'SFR1',
            status: 'Assigned',
            asks: true,
            goods: true,
        };
        render(
            <OrderActions
                urls={{ ...none, hold: '/hold', cancel: '/cancel' }}
                parcel={parcel}
            />,
        );

        // Only cancelling is about the parcel.
        fireEvent.click(screen.getByText('orders.admin.order_actions.hold'));
        expect(screen.queryByTestId('cancel-parcel')).toBeNull();
        fireEvent.click(screen.getByText('orders.admin.order_actions.back'));

        fireEvent.click(screen.getByText('orders.admin.order_actions.cancel'));
        expect(
            screen.getByText('orders.admin.cancel_parcel.title'),
        ).toBeTruthy();
        fireEvent.click(
            screen.getByLabelText('orders.admin.cancel_parcel.confirm'),
        );
        fireEvent.click(screen.getByText('orders.admin.order_actions.confirm'));

        expect(post).toHaveBeenLastCalledWith(
            '/cancel',
            { reason: null, parcel_cancelled: true, goods_with_courier: false },
            expect.anything(),
        );

        // The server's refusal is said beside the question.
        act(() => {
            post.mock.lastCall?.[2].onError({
                parcel_cancelled: 'Steadfast still has it.',
            });
        });
        expect(screen.getByText('Steadfast still has it.')).toBeTruthy();
    });

    it('asks nothing of an order no courier was booked for', () => {
        render(
            <OrderActions
                urls={{ ...none, cancel: '/cancel' }}
                parcel={null}
            />,
        );
        fireEvent.click(screen.getByText('orders.admin.order_actions.cancel'));
        expect(
            screen.queryByText('orders.admin.cancel_parcel.title'),
        ).toBeNull();
        fireEvent.click(screen.getByText('orders.admin.order_actions.confirm'));

        expect(post).toHaveBeenLastCalledWith(
            '/cancel',
            { reason: null },
            expect.anything(),
        );
    });
});
