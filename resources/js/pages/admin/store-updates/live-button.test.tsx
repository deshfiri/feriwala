// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { RotateCw } from '@/components/icons';
import { ConfirmProvider } from '@/components/confirm/confirm-provider';
import { TooltipProvider } from '@/components/ui/tooltip';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    router: { post },
    usePage: () => ({
        props: { translations: {} },
        url: '/admin/store-updates',
    }),
}));

const { default: LiveButton } = await import('./live-button');

const draw = () =>
    render(
        <TooltipProvider>
            <ConfirmProvider>
                <LiveButton
                    icon={RotateCw}
                    label="Try again"
                    url="/admin/store-updates/stores/1"
                    body={{ action: 'try_again' }}
                    what="This changes ANAMCART now."
                />
            </ConfirmProvider>
        </TooltipProvider>,
    );

describe('a button that changes live stores', () => {
    beforeEach(() => post.mockReset());

    it('says what will happen, asks for no code, and sends once agreed', async () => {
        draw();

        const button = screen.getByRole('button', { name: 'Try again' });
        expect(button.className).toContain('rounded-full');

        fireEvent.click(button);

        expect(
            await screen.findByText('This changes ANAMCART now.'),
        ).toBeTruthy();
        expect(
            document.querySelector('input[autocomplete="one-time-code"]'),
        ).toBeNull();
        expect(post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

        await waitFor(() =>
            expect(post).toHaveBeenCalledWith(
                '/admin/store-updates/stores/1',
                { action: 'try_again' },
                expect.objectContaining({ preserveScroll: true }),
            ),
        );
    });

    it('sends nothing when turned down', async () => {
        draw();
        fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'common.actions.cancel',
            }),
        );

        await waitFor(() =>
            expect(screen.queryByText('This changes ANAMCART now.')).toBeNull(),
        );
        expect(post).not.toHaveBeenCalled();
    });
});
