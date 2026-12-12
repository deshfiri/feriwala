// @vitest-environment jsdom

import { act, cleanup, fireEvent, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import OrderPaymentCard from './order-payment-card';
import type { OrderPaymentPanel } from './order-payment-card';

const { http, reload, copy, toast } = vi.hoisted(() => ({
    http: {
        post: vi.fn(),
        transform: vi.fn(),
        errors: {} as Record<string, string>,
        processing: false,
    },
    reload: vi.fn(),
    copy: vi.fn(),
    toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('@inertiajs/react', () => ({
    useHttp: () => http,
    router: { reload },
}));

vi.mock('@/hooks/use-clipboard', () => ({
    useClipboard: () => [null, copy],
}));

vi.mock('sonner', () => ({ toast }));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const byTest = (id: string) =>
    document.querySelector<HTMLElement>(`[data-test="${id}"]`);

const online = (
    over: Partial<Extract<OrderPaymentPanel, { method: 'online' }>> = {},
): OrderPaymentPanel => ({
    method: 'online',
    status: 'initiated',
    amount: { amount: '2650.00', currency: 'BDT', formatted: '৳2,650.00' },
    expires_at: new Date(Date.now() + 90 * 60000).toISOString(),
    awaiting: true,
    can_share: true,
    has_email: true,
    sends_left: 5,
    ...over,
});

beforeEach(() => {
    http.post.mockReset();
    http.transform.mockReset();
    http.errors = {};
    reload.mockReset();
    copy.mockReset();
    toast.success.mockReset();
    toast.error.mockReset();
});

afterEach(() => cleanup());

describe('the order payment card', () => {
    it('shows nothing for a cash on delivery order', () => {
        render(<OrderPaymentCard payment={{ method: 'cod' }} linkUrl="/x" />);

        expect(byTest('order-payment-card')).toBeNull();
    });

    it('shows how long the customer has left while the payment waits', () => {
        render(<OrderPaymentCard payment={online()} linkUrl="/x" />);

        expect(document.body.textContent).toContain(
            'store_orders.paying.awaiting',
        );
        expect(document.body.textContent).toContain(
            'store_orders.paying.time_left {"time":"1 h 30 min"}',
        );
        expect(byTest('copy-payment-link')).not.toBeNull();
    });

    it('offers no link once the order is paid', () => {
        render(
            <OrderPaymentCard
                payment={online({
                    status: 'paid',
                    awaiting: false,
                    can_share: false,
                })}
                linkUrl="/x"
            />,
        );

        expect(document.body.textContent).toContain('store_orders.paying.paid');
        expect(byTest('copy-payment-link')).toBeNull();
        expect(byTest('send-payment-link')).toBeNull();
    });

    it('copies a fresh link without sending anything', async () => {
        http.post.mockResolvedValue({
            data: { url: 'https://pay.example/pay/abc', message: 'ok' },
        });
        copy.mockResolvedValue(true);
        render(<OrderPaymentCard payment={online()} linkUrl="/link" />);

        await act(async () => {
            fireEvent.click(byTest('copy-payment-link')!);
        });

        expect(http.transform.mock.calls[0][0]()).toEqual({
            sms: false,
            email: false,
        });
        expect(http.post).toHaveBeenCalledWith('/link');
        expect(copy).toHaveBeenCalledWith('https://pay.example/pay/abc');
        expect((byTest('payment-link') as HTMLInputElement | null)?.value).toBe(
            'https://pay.example/pay/abc',
        );
        expect(reload).not.toHaveBeenCalled();
    });

    it('sends the link again by SMS, and by email only when there is an address', async () => {
        http.post.mockResolvedValue({
            data: { url: 'https://pay.example/pay/def', message: 'Sent' },
        });
        render(
            <OrderPaymentCard
                payment={online({ has_email: false })}
                linkUrl="/link"
            />,
        );

        await act(async () => {
            fireEvent.click(byTest('send-payment-link')!);
        });

        expect(http.transform.mock.calls[0][0]()).toEqual({
            sms: true,
            email: false,
        });
        expect(toast.success).toHaveBeenCalledWith('Sent');
        expect(reload).toHaveBeenCalledWith({ only: ['payment'] });
    });

    it('stops sending once no sends are left', () => {
        render(
            <OrderPaymentCard
                payment={online({ sends_left: 0 })}
                linkUrl="/x"
            />,
        );

        expect(
            (byTest('send-payment-link') as HTMLButtonElement).disabled,
        ).toBe(true);
    });
});
