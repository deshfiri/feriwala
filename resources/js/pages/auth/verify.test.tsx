// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { StrictMode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Options = {
    onSuccess?: () => void;
    onFinish?: () => void;
    onNetworkError?: () => void;
};

const asked = vi.fn();
const poll = { start: vi.fn(), stop: vi.fn() };
const reload = vi.fn();
const offline = { now: false };

vi.mock('@inertiajs/react', async () => {
    const { createElement, useRef } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', {}, children as never),
        router: { reload: () => reload(), cancelAll: () => undefined },
        usePage: () => ({ props: { translations: {} } }),
        usePoll: () => poll,
        useForm: () => {
            const shape = useRef<() => unknown>(() => ({}));

            return {
                errors: {},
                processing: false,
                clearErrors: () => undefined,
                transform: (given: () => unknown) => {
                    shape.current = given;
                },
                post: (url: string, options: Options) => {
                    asked(url);

                    if (offline.now) {
                        options.onNetworkError?.();
                    }
                },
                submit: ({ url }: { url: string }, options: Options) => {
                    asked(url, shape.current());
                    options.onSuccess?.();
                    options.onFinish?.();
                },
            };
        },
    };
});

const warmPage = vi.hoisted(() => vi.fn());
vi.mock('@/lib/warm-next-page', () => ({ warmPage }));

const { default: Verify } = await import('./verify');

const codeStep = {
    step: 'email' as const,
    steps: ['email' as const, 'mobile' as const],
    contact: 'ra•••@example.com',
    code_length: 6,
    code_pending: true,
    resend_in: 60,
    undelivered: false,
    send_now: false,
    way_out: 'start_over' as const,
};

const boxes = () =>
    document.querySelector<HTMLInputElement>('[autocomplete="one-time-code"]')!;

const type = (value: string) =>
    act(async () => {
        fireEvent.change(boxes(), { target: { value } });
    });

const enterCode = () =>
    act(async () => {
        fireEvent.submit(document.querySelector('form')!);
    });

beforeEach(() => {
    vi.clearAllMocks();
    document.elementFromPoint = () => null;
});

afterEach(cleanup);

describe('verifying an email address and then a mobile (D152)', () => {
    it('leads with the link, and opens the boxes for the code when asked', async () => {
        await act(async () => void render(<Verify {...codeStep} />));

        expect(screen.getByText(/auth.verify.link_sent/)).toBeTruthy();
        expect(boxes()).toBeNull();

        await enterCode();

        expect(boxes()).toBeTruthy();
        expect(screen.getByText(/auth.verify.code_sent/)).toBeTruthy();
        expect(screen.queryByText('auth.verify.enter_code')).toBeNull();
        // Opening it asks the server nothing.
        expect(asked).not.toHaveBeenCalled();
    });

    it('does not claim that something is on its way when it could not be sent', async () => {
        await act(
            async () =>
                void render(
                    <Verify {...codeStep} code_pending={false} undelivered />,
                ),
        );

        expect(screen.getByText(/auth.verify.not_sent/)).toBeTruthy();
        expect(screen.queryByText(/auth.verify.link_sent/)).toBeNull();
    });

    it('takes the code from the email as soon as the last digit is typed', async () => {
        await act(async () => void render(<Verify {...codeStep} />));
        await enterCode();

        expect(document.activeElement).toBe(boxes());
        expect(asked).not.toHaveBeenCalled();

        await type('12345');
        expect(asked).not.toHaveBeenCalled();

        await type('123456');
        expect(asked).toHaveBeenCalledExactlyOnceWith('/verify/email', {
            code: '123456',
        });
    });

    it('looks for the link being opened elsewhere, and at once on coming back', async () => {
        const { unmount } = render(<Verify {...codeStep} />);
        expect(poll.start).toHaveBeenCalled();

        await act(async () => {
            document.dispatchEvent(new Event('visibilitychange'));
        });
        expect(reload).toHaveBeenCalledTimes(1);

        unmount();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('goes on to the mobile in place, asks for its code once, and stops looking', async () => {
        const { rerender } = render(<Verify {...codeStep} />);
        poll.start.mockClear();
        expect(warmPage).not.toHaveBeenCalled();

        const mobile = {
            ...codeStep,
            step: 'mobile' as const,
            contact: '+88017•••••678',
            code_pending: false,
            resend_in: 0,
            send_now: true,
            way_out: 'change_number' as const,
            dialling_codes: [],
        };
        await act(async () => rerender(<Verify {...mobile} />));
        await act(async () => rerender(<Verify {...mobile} />));

        expect(asked).toHaveBeenCalledExactlyOnceWith(
            '/verification/mobile/code',
            {},
        );
        expect(poll.start).not.toHaveBeenCalled();
        // Choosing a package is next, and its code is already on its way.
        expect(warmPage).toHaveBeenCalledExactlyOnceWith('onboarding/packages');

        await type('654321');
        expect(asked).toHaveBeenLastCalledWith('/verification/mobile', {
            code: '654321',
        });
    });

    it('waits before another code can be asked for', async () => {
        const { rerender } = render(<Verify {...codeStep} />);
        expect(screen.queryByText('onboarding.contact.send_again')).toBeNull();

        await act(async () => rerender(<Verify {...codeStep} resend_in={0} />));
        await act(async () => {
            fireEvent.click(screen.getByText('onboarding.contact.send_again'));
        });
        expect(asked).toHaveBeenCalledExactlyOnceWith('/verify/email/code', {});
    });

    it('verifies a link opened on another device by itself, with nothing to press', async () => {
        await act(
            async () =>
                void render(
                    <StrictMode>
                        <Verify
                            step="confirm"
                            confirm_url="/verify/email/01J?signature=abc"
                        />
                    </StrictMode>,
                ),
        );

        expect(asked).toHaveBeenCalledExactlyOnceWith(
            '/verify/email/01J?signature=abc',
        );
        expect(screen.getByText('auth.verify.verifying')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
        expect(poll.start).not.toHaveBeenCalled();
    });

    it('offers to try a link again when there was no connection', async () => {
        offline.now = true;
        await act(
            async () =>
                void render(
                    <Verify step="confirm" confirm_url="/verify/email/01J" />,
                ),
        );
        offline.now = false;

        await act(async () => {
            fireEvent.click(screen.getByRole('button'));
        });

        expect(asked).toHaveBeenCalledTimes(2);
        expect(screen.getByText('auth.verify.verifying')).toBeTruthy();
    });
});
