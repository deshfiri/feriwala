// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Listener = (event: {
    detail: Record<string, unknown>;
    preventDefault: () => void;
}) => void;

const listeners: Record<string, Listener[]> = {};
const visit = vi.fn();
const reload = vi.fn();

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, listener: Listener) => {
            (listeners[name] ??= []).push(listener);

            return () => {
                listeners[name] = listeners[name].filter((l) => l !== listener);
            };
        },
        visit: (...args: unknown[]) => visit(...args),
        reload: () => reload(),
    },
}));

const { default: ErrorDialogHost } = await import('./error-dialog-host');

function fire(name: string, detail: Record<string, unknown>) {
    const preventDefault = vi.fn();

    act(() => listeners[name]?.forEach((l) => l({ detail, preventDefault })));

    return preventDefault;
}

const labels = {
    close: 'Close',
    solution: 'What you can do',
    reference: 'Error reference',
    copy: 'Copy',
    copied: 'Copied',
    retry: 'Try again',
    reload: 'Refresh page',
};

beforeEach(() => {
    visit.mockReset();
    reload.mockReset();
});

afterEach(() => cleanup());

describe('the error pop-up', () => {
    it('explains a refusal with its reason, what to do and the button that helps', () => {
        render(<ErrorDialogHost />);

        const prevented = fire('httpException', {
            response: {
                status: 403,
                data: {
                    banijError: {
                        kind: 'package_expired',
                        status: 403,
                        tone: 'package',
                        title: 'Your package has expired',
                        reason: 'Your Banij package ran out.',
                        solution: 'Renew your package to keep selling.',
                        action: {
                            key: 'renew_package',
                            label: 'Renew Package',
                            href: '/subscription/renew',
                        },
                        support: null,
                        retry: false,
                        reference: null,
                        labels,
                    },
                },
            },
        });

        expect(prevented).toHaveBeenCalled();
        expect(
            screen.getByText('Your package has expired'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('Renew your package to keep selling.'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('Error reference', { exact: false }),
        ).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Renew Package' }));

        expect(visit).toHaveBeenCalledWith('/subscription/renew', {
            method: 'get',
        });
    });

    it('ends a partner visit by sending the request, not opening an address', () => {
        render(<ErrorDialogHost />);

        fire('httpException', {
            response: {
                status: 403,
                data: {
                    banijError: {
                        kind: 'viewing_as_partner',
                        status: 403,
                        tone: 'lock',
                        title: "You're viewing a partner's dashboard",
                        reason: 'This browser is signed in as Rahim.',
                        solution: 'Return to admin to end the visit.',
                        action: {
                            key: 'return_to_admin',
                            label: 'Return to Admin',
                            href: '/impersonation/stop?to=%2Fadmin%2Forders',
                            method: 'post',
                        },
                        support: null,
                        retry: false,
                        reference: null,
                        labels,
                    },
                },
            },
        });

        fireEvent.click(
            screen.getByRole('button', { name: 'Return to Admin' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/impersonation/stop?to=%2Fadmin%2Forders',
            { method: 'post' },
        );
    });

    it('shows the reference for a fault on our side', () => {
        render(<ErrorDialogHost />);

        fire('httpException', {
            response: {
                status: 500,
                data: JSON.stringify({
                    banijError: {
                        kind: 'server',
                        status: 500,
                        tone: 'server',
                        title: 'Something went wrong',
                        reason: 'We hit an unexpected problem on our side.',
                        solution: 'Please try again.',
                        action: {
                            key: 'retry',
                            label: 'Try Again',
                            href: null,
                        },
                        support: {
                            label: 'Contact Support',
                            href: '/support/create',
                        },
                        retry: true,
                        reference: 'ERR-AB12-CD34',
                        labels,
                    },
                }),
            },
        });

        expect(screen.getByText('ERR-AB12-CD34')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Contact Support' }),
        ).toBeInTheDocument();
    });

    it('tells the person when the connection dropped', () => {
        render(<ErrorDialogHost />);

        const prevented = fire('networkError', {
            error: new Error('Network error'),
        });

        expect(prevented).toHaveBeenCalled();
        expect(screen.getByText('No connection')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Try again' }),
        ).toBeInTheDocument();
    });

    const asking = (href: string) => ({
        visit: {
            id: href,
            url: new URL(href),
            method: 'get',
            async: false,
            prefetch: false,
        },
    });

    it('tries again with the page that was asked for, not the one behind it', () => {
        render(<ErrorDialogHost />);

        fire('before', asking('http://localhost/support'));
        fire('networkError', { error: new Error('Network error') });
        fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

        expect(visit).toHaveBeenCalledWith('http://localhost/support');
        expect(reload).not.toHaveBeenCalled();
    });

    it('does so after a fault on our side too', () => {
        render(<ErrorDialogHost />);

        fire('before', asking('http://localhost/support'));
        fire('httpException', {
            response: {
                status: 500,
                data: {
                    banijError: {
                        kind: 'server',
                        status: 500,
                        tone: 'server',
                        title: 'Something went wrong',
                        reason: 'We hit an unexpected problem on our side.',
                        solution: 'Please try again.',
                        action: {
                            key: 'retry',
                            label: 'Try again',
                            href: null,
                        },
                        support: null,
                        retry: true,
                        reference: null,
                        labels,
                    },
                },
            },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

        expect(visit).toHaveBeenCalledWith('http://localhost/support');
    });

    it('refreshes this page when it was this page that failed', () => {
        render(<ErrorDialogHost />);

        fire('networkError', { error: new Error('Network error') });
        fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

        expect(reload).toHaveBeenCalledOnce();
        expect(visit).not.toHaveBeenCalled();
    });
});
