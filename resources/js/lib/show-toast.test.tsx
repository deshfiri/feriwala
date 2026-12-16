// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const toast = vi.hoisted(() => ({
    success: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
    error: vi.fn(),
}));

vi.mock('sonner', () => ({ toast }));

const { showToast } = await import('./show-toast');

describe('showToast', () => {
    beforeEach(() => Object.values(toast).forEach((spy) => spy.mockReset()));

    it('says a plain message on its own', () => {
        showToast({ type: 'success', message: '11 orders moved to Packed' });
        showToast({ type: 'success', message: 'Saved', details: [] });

        expect(toast.success.mock.calls).toEqual([
            ['11 orders moved to Packed'],
            ['Saved'],
        ]);
    });

    it('lists its details under the message, and can be closed by hand', () => {
        showToast({
            type: 'warning',
            message: '9 orders moved to Packed, 2 not moved',
            details: ['ORD-1 — No parcel.', 'ORD-2 — No parcel.'],
        });

        const [message, options] = toast.warning.mock.calls[0] as [
            string,
            { description: ReactNode; closeButton: boolean; duration: number },
        ];

        expect(message).toBe('9 orders moved to Packed, 2 not moved');
        expect(options.closeButton).toBe(true);
        // Longer than a one-line message, so there is time to read it.
        expect(options.duration).toBeGreaterThan(8000);

        render(<>{options.description}</>);
        expect(screen.getAllByRole('listitem')).toHaveLength(2);
        expect(screen.getByText('ORD-2 — No parcel.')).toBeInTheDocument();
    });

    it('counts what does not fit, and says the same thing once', () => {
        showToast({
            type: 'error',
            message: 'Not changed',
            details: ['a', 'a', 'b', 'c', 'd', 'e', 'f', 'g'],
        });

        render(<>{toast.error.mock.calls[0][1].description}</>);

        expect(
            screen.getAllByRole('listitem').map((item) => item.textContent),
        ).toEqual(['a', 'b', 'c', 'd', 'e', '+2']);
    });
});
