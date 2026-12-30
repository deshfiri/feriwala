// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: ReactNode }) =>
            createElement('a', { href: '#' }, children),
        Form: ({
            children,
        }: {
            children: (state: Record<string, unknown>) => ReactNode;
        }) =>
            createElement(
                'form',
                {},
                children({ errors: {}, processing: false }),
            ),
        router: { visit: vi.fn() },
        usePage: () => ({ props: { translations: {} }, url: '/login' }),
    };
});

vi.mock('@laravel/passkeys/react', () => ({
    usePasskeyVerify: () => ({
        verify: vi.fn(),
        isLoading: false,
        errorInstance: null,
        isSupported: true,
    }),
}));

const { default: Login } = await import('./login');

const follows = (first: HTMLElement, second: HTMLElement) =>
    Boolean(
        first.compareDocumentPosition(second) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    );

describe('the sign-in page', () => {
    // The owner's pick, 2026-12-30: the passkey used to come before the form.
    it('asks for the email first, and offers the passkey under the form', () => {
        render(<Login canResetPassword />);

        const order = [
            screen.getByLabelText(/^auth\.login\.email/),
            screen.getByLabelText(/^auth\.login\.password/),
            screen.getByText('auth.login.forgot'),
            screen.getByText('auth.login.submit'),
            screen.getByText('auth.login.passkey'),
            screen.getByText('auth.login.create_account'),
        ];

        order
            .slice(1)
            .forEach((next, index) =>
                expect(follows(order[index], next)).toBe(true),
            );
    });

    it.each([
        ['admin', 'auth.login.admin_access'],
        ['supplier', 'auth.login.supplier_access'],
    ] as const)('offers no sign-up on the %s page', (portal, words) => {
        render(<Login canResetPassword portal={portal} />);

        expect(screen.getByText(words)).toBeInTheDocument();
        expect(screen.queryByText('auth.login.create_account')).toBeNull();
    });
});
