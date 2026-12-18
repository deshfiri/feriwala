// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { RotateCw } from 'lucide-react';
import { describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    router: { post },
    usePage: () => ({
        props: { translations: {} },
        url: '/admin/store-updates',
    }),
}));

const { default: CodeButton } = await import('./code-button');

describe('a button that changes live stores', () => {
    it('is a round icon button with its words for a screen reader, and asks for the code in six boxes', () => {
        render(
            <TooltipProvider>
                <CodeButton
                    icon={RotateCw}
                    label="Try again"
                    url="/admin/store-updates/stores/1"
                    body={{ action: 'try_again' }}
                    what="This changes ANAMCART now."
                />
            </TooltipProvider>,
        );

        const button = screen.getByRole('button', { name: 'Try again' });
        expect(button.className).toContain('rounded-full');

        fireEvent.click(button);

        expect(screen.getByText('This changes ANAMCART now.')).toBeTruthy();
        // The sign-in boxes: one field, six slots, and nothing sent yet.
        expect(
            document.querySelector('input[autocomplete="one-time-code"]'),
        ).not.toBeNull();
        expect(
            document.querySelector<HTMLInputElement>(
                'input[autocomplete="one-time-code"]',
            )?.maxLength,
        ).toBe(6);
        expect(
            screen
                .getAllByRole('button', { name: 'Try again' })
                .some((one) => (one as HTMLButtonElement).disabled),
        ).toBe(true);
        expect(post).not.toHaveBeenCalled();
    });
});
