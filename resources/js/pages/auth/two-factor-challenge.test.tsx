// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const setLayoutProps = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    setLayoutProps,
    Form: ({
        children,
    }: {
        children: (state: Record<string, unknown>) => unknown;
    }) => children({ errors: {}, processing: false, clearErrors: vi.fn() }),
    usePage: () => ({ props: { translations: {} }, url: '/' }),
}));

const { default: TwoFactorChallenge } = await import('./two-factor-challenge');

describe('the two-factor page', () => {
    it('names itself by what it asks for, and takes its name down when it closes', () => {
        const page = render(<TwoFactorChallenge />);

        expect(setLayoutProps).toHaveBeenLastCalledWith({
            title: 'auth.two_factor.code_title',
            description: 'auth.two_factor.code_description',
        });

        fireEvent.click(screen.getByText('auth.two_factor.code_toggle'));

        expect(setLayoutProps).toHaveBeenLastCalledWith({
            title: 'auth.two_factor.recovery_title',
            description: 'auth.two_factor.recovery_description',
        });

        // Signing out from the first page after it keeps what it has set: the
        // sign-in form once opened under "Authentication code".
        page.unmount();

        expect(setLayoutProps).toHaveBeenLastCalledWith({
            title: undefined,
            description: undefined,
        });
    });
});
