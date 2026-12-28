// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PartnerPayableDetail } from './types';

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const submitPreview = vi.fn();
const post = vi.fn();

vi.mock('@/routes/admin/partner-payables', () => ({
    adjust: { url: (id: string) => `/admin/partner-payables/${id}/adjust` },
    cancel: { url: (id: string) => `/admin/partner-payables/${id}/cancel` },
    preview: (id: string) => ({
        url: `/admin/partner-payables/${id}/adjustment-preview`,
        method: 'post',
    }),
}));

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        usePage: () => ({ props: { translations: {} } }),
        useHttp: () => ({ transform: () => {}, submit: submitPreview }),
        useForm: <T extends Record<string, string>>(initial: T) => {
            const [data, setState] = useState(initial);

            return {
                data,
                errors: {},
                processing: false,
                setData: (key: keyof T, value: string) =>
                    setState((current) => ({ ...current, [key]: value })),
                post: (url: string) => post(url, data),
            };
        },
    };
});

const { default: AdjustPayable } = await import('./adjust-payable');

const byTest = (name: string) => {
    const found = document.querySelector(`[data-test="${name}"]`);

    if (!found) {
        throw new Error(`No [data-test="${name}"]`);
    }

    return found;
};

const payable = {
    id: 'pb1',
    reference: 'PBL-1',
    amount: money('1000.00'),
    recovered: money('700.00'),
    remaining: money('300.00'),
} as PartnerPayableDetail;

beforeEach(() => {
    vi.useFakeTimers();
    submitPreview.mockReset();
    post.mockReset();
});

describe('adjusting a payable', () => {
    it('shows the server breakdown and waits for a reason before it can be sent', async () => {
        submitPreview.mockResolvedValue({
            valid: true,
            preview: {
                amount_before: money('1000.00'),
                amount_after: money('400.00'),
                paid_before: money('700.00'),
                outstanding_before: money('300.00'),
                increase: money('0.00'),
                let_go: money('300.00'),
                refund: money('300.00'),
                paid_after: money('400.00'),
                outstanding_after: money('0.00'),
                status_after: 'paid',
                status_after_label: 'Paid',
                status_after_tone: 'success',
            },
        });

        render(<AdjustPayable payable={payable} />);
        fireEvent.click(screen.getByText('payables.adjust.button'));

        fireEvent.change(screen.getByLabelText(/payables.adjust.new_amount/), {
            target: { value: '400.00' },
        });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        const breakdown = byTest('adjust-breakdown');
        expect(breakdown.textContent).toContain('payables.adjust.refund');
        expect(breakdown.textContent).toContain('৳300.00');
        expect(breakdown.textContent).not.toContain(
            'payables.adjust.to_collect',
        );
        expect(breakdown.textContent).toContain('Paid');

        const send = byTest('adjust-payable-submit');
        expect(send.hasAttribute('disabled')).toBe(true);
        expect(submitPreview).toHaveBeenCalled();
    });

    it('shows where the figures will stand while they are worked out', async () => {
        submitPreview.mockReturnValue(new Promise(() => {}));
        render(<AdjustPayable payable={payable} />);
        fireEvent.click(screen.getByText('payables.adjust.button'));
        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        expect(
            screen.getByText('payables.adjust.breakdown_wait'),
        ).toHaveAttribute('role', 'status');
        expect(
            screen.getByText('payables.adjust.outstanding_after'),
        ).toBeTruthy();
        expect(byTest('adjust-payable-submit').hasAttribute('disabled')).toBe(
            true,
        );
    });

    it('says why the server will not do it', async () => {
        submitPreview.mockResolvedValue({
            valid: false,
            message: 'It already stands at ৳1000.00.',
        });

        render(<AdjustPayable payable={payable} />);
        fireEvent.click(screen.getByText('payables.adjust.button'));
        await act(async () => {
            await vi.advanceTimersByTimeAsync(500);
        });

        expect(screen.getByText('It already stands at ৳1000.00.')).toBeTruthy();
        expect(byTest('adjust-payable-submit').hasAttribute('disabled')).toBe(
            true,
        );
    });
});
