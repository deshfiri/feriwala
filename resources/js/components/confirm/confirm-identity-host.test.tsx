// @vitest-environment jsdom

import {
    HttpCancelledError,
    HttpResponseError,
    XhrHttpClient,
} from '@inertiajs/core';
import type { HttpRequestConfig, HttpResponse } from '@inertiajs/core';
import { http } from '@inertiajs/react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ConfirmingHttpClient,
    startConfirmingInPlace,
} from '@/lib/confirm-in-place';
import ConfirmIdentityHost from './confirm-identity-host';

const passkey = vi.hoisted(() => ({
    succeed: undefined as undefined | ((answer: object) => void),
    options: undefined as undefined | { options: string; submit: string },
}));

vi.mock('@laravel/passkeys/react', () => ({
    usePasskeyVerify: (props: {
        routes: { options: string; submit: string };
        onSuccess: (answer: object) => void;
    }) => {
        passkey.succeed = props.onSuccess;
        passkey.options = props.routes;

        return {
            verify: () => props.onSuccess({ redirect: '/somewhere-else' }),
            isLoading: false,
            errorInstance: null,
            isSupported: true,
        };
    },
}));

const refuse = (status: number, body: object = {}, headers = {}) =>
    new HttpResponseError(
        `Request failed with status ${status}`,
        { status, data: JSON.stringify(body), headers },
        '/',
    );

/** A server that wants a confirmation first; the right password is "right". */
function banij(whose: 'user' | 'supplier') {
    const state = { confirmed: false, paid: 0, tries: [] as string[] };

    vi.spyOn(
        XhrHttpClient.prototype as unknown as {
            doRequest: (config: HttpRequestConfig) => Promise<HttpResponse>;
        },
        'doRequest',
    ).mockImplementation(async (config) => {
        if (config.url.includes('confirm-password')) {
            state.tries.push(config.url);

            if ((config.data as { password: string }).password !== 'right') {
                throw refuse(422, { errors: { password: ['Wrong one.'] } });
            }

            state.confirmed = true;

            return { status: 201, data: '', headers: {} };
        }

        if (!state.confirmed) {
            throw refuse(423, {}, { 'x-confirm-in-place': whose });
        }

        state.paid += 1;

        return { status: 200, data: 'paid', headers: {} };
    });

    return state;
}

const before = http.getClient();

// As in app.tsx: ahead of everybody who listens for Back.
startConfirmingInPlace([]);

const pay = () =>
    http.getClient().request({ method: 'post', url: '/admin/pay' });
const type = (password: string) => {
    fireEvent.change(screen.getByLabelText(/^auth\.confirm\.password/), {
        target: { value: password },
    });
    fireEvent.click(
        screen.getByRole('button', { name: 'auth.confirm.submit' }),
    );
};

describe('the confirmation page, over the one somebody was on', () => {
    beforeEach(() => http.setClient(new ConfirmingHttpClient()));
    afterEach(() => {
        http.setClient(before);
        vi.restoreAllMocks();
    });

    it('finishes the action after the right password, and says why a wrong one was not', async () => {
        const server = banij('user');
        render(<ConfirmIdentityHost />);
        const paying = pay();

        expect(
            await screen.findByText('auth.confirm.title'),
        ).toBeInTheDocument();

        type('wrong');
        expect(await screen.findByText('Wrong one.')).toBeInTheDocument();
        expect(server.paid).toBe(0);

        type('right');

        expect((await paying).data).toBe('paid');
        expect(server.paid).toBe(1);
        await waitFor(() =>
            expect(
                screen.queryByText('auth.confirm.title'),
            ).not.toBeInTheDocument(),
        );
    });

    it('finishes it after a passkey, and goes nowhere else', async () => {
        const server = banij('user');
        render(<ConfirmIdentityHost />);
        const paying = pay();
        const button = await screen.findByRole('button', {
            name: 'auth.confirm.passkey',
        });

        server.confirmed = true;
        fireEvent.click(button);

        expect((await paying).data).toBe('paid');
        expect(server.paid).toBe(1);
    });

    it("asks at the Vendor panel's own address", async () => {
        const server = banij('supplier');
        render(<ConfirmIdentityHost />);
        const paying = pay();

        await screen.findByText('auth.confirm.title');
        type('right');
        await paying;

        expect(server.tries).toEqual(['/vendor/confirm-password']);
        expect(passkey.options?.submit).toContain('/vendor/');
    });

    it('sends nothing when they go back', async () => {
        const server = banij('user');
        render(<ConfirmIdentityHost />);
        const paying = pay();
        const refused =
            expect(paying).rejects.toBeInstanceOf(HttpCancelledError);

        fireEvent.click(
            await screen.findByRole('button', {
                name: 'auth.confirm.go_back',
            }),
        );

        await refused;
        expect(server.paid).toBe(0);
    });

    it("takes the browser's Back as going back to what they were doing", async () => {
        const server = banij('user');
        const inertia = vi.fn();
        window.addEventListener('popstate', inertia);
        // Whatever was ahead of here is dropped, so the count is only of what follows.
        window.history.pushState({}, '', '/admin/pay');
        const steps = window.history.length;
        render(<ConfirmIdentityHost />);
        const refused =
            expect(pay()).rejects.toBeInstanceOf(HttpCancelledError);

        await screen.findByText('auth.confirm.title');
        expect(window.history.length).toBe(steps + 1);
        window.history.back();

        await refused;
        await waitFor(() =>
            expect(
                screen.queryByText('auth.confirm.title'),
            ).not.toBeInTheDocument(),
        );
        // The page underneath is not opened afresh: it never went away.
        expect(inertia).not.toHaveBeenCalled();
        expect(server.paid).toBe(0);
        window.removeEventListener('popstate', inertia);
    });
});
