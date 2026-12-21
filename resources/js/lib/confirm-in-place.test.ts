// @vitest-environment jsdom

import {
    HttpCancelledError,
    HttpResponseError,
    XhrHttpClient,
} from '@inertiajs/core';
import type { HttpRequestConfig, HttpResponse } from '@inertiajs/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ConfirmingHttpClient,
    confirmThrough,
    startConfirmingInPlace,
    type Whose,
} from './confirm-in-place';

const done: HttpResponse = { status: 200, data: 'done', headers: {} };

const locked = (whose = 'user') =>
    new HttpResponseError(
        'Request failed with status 423',
        { status: 423, data: '{}', headers: { 'x-confirm-in-place': whose } },
        '/pay',
    );

const pay = (more: Partial<HttpRequestConfig> = {}): HttpRequestConfig => ({
    method: 'post',
    url: '/pay',
    data: { amount: '100.50' },
    headers: { 'X-Inertia': true },
    ...more,
});

/** Whatever the server would say, in order. */
const server = (...answers: (HttpResponse | Error)[]) => {
    const sent = vi.spyOn(
        XhrHttpClient.prototype as unknown as {
            doRequest: (config: HttpRequestConfig) => Promise<HttpResponse>;
        },
        'doRequest',
    );

    answers.forEach((answer) =>
        answer instanceof Error
            ? sent.mockRejectedValueOnce(answer)
            : sent.mockResolvedValueOnce(answer),
    );

    return sent;
};

describe('confirming over the page', () => {
    let asked: Whose[];
    let answer: (yes: boolean) => void;
    let close: ReturnType<typeof vi.fn<() => void>>;
    let off: () => void;

    beforeEach(() => {
        asked = [];
        close = vi.fn<() => void>(() => answer(false));
        off = confirmThrough((whose) => {
            asked.push(whose);

            return {
                answer: new Promise((resolve) => (answer = resolve)),
                close,
            };
        });
    });

    afterEach(() => {
        off();
        vi.restoreAllMocks();
    });

    const settled = () => new Promise((resolve) => setTimeout(resolve));

    it('sends the very same request again once confirmed', async () => {
        const sent = server(locked(), done);
        const request = new ConfirmingHttpClient().request(pay());

        await settled();
        expect(asked).toEqual(['user']);
        expect(sent).toHaveBeenCalledTimes(1);

        answer(true);

        expect(await request).toBe(done);
        expect(sent).toHaveBeenCalledTimes(2);
        expect(sent.mock.calls[1]).toEqual(sent.mock.calls[0]);
        expect(sent.mock.calls[0][0]).toMatchObject({
            method: 'post',
            url: '/pay',
            data: { amount: '100.50' },
            headers: { 'X-Inertia': true, 'X-Confirm-In-Place': '1' },
        });
    });

    it('asks a Vendor for theirs', async () => {
        server(locked('supplier'), done);
        const request = new ConfirmingHttpClient().request(pay());

        await settled();
        answer(true);
        await request;

        expect(asked).toEqual(['supplier']);
    });

    it('is a cancelled request when turned down, and sends nothing more', async () => {
        const sent = server(locked());
        const request = new ConfirmingHttpClient().request(pay());

        await settled();
        answer(false);

        await expect(request).rejects.toBeInstanceOf(HttpCancelledError);
        expect(sent).toHaveBeenCalledTimes(1);
    });

    it('asks once for two requests, and carries both on', async () => {
        server(locked(), locked(), done, done);
        const client = new ConfirmingHttpClient();
        const both = [client.request(pay()), client.request(pay())];

        await settled();
        expect(asked).toHaveLength(1);
        answer(true);

        expect(await Promise.all(both)).toEqual([done, done]);
    });

    it('takes the question back when the page is left', async () => {
        const sent = server(locked());
        const leaving = new AbortController();
        const request = new ConfirmingHttpClient().request(
            pay({ signal: leaving.signal }),
        );

        await settled();
        leaving.abort();

        await expect(request).rejects.toBeInstanceOf(HttpCancelledError);
        expect(close).toHaveBeenCalledTimes(1);
        expect(sent).toHaveBeenCalledTimes(1);
    });

    const tell = (event: string, visit: object) => {
        const said = new CustomEvent(`inertia:${event}`, {
            cancelable: true,
            detail: { visit },
        });

        document.dispatchEvent(said);

        return said;
    };

    it('never asks for what is only fetched ahead, and does for the click that follows', async () => {
        startConfirmingInPlace(['/settings/security']);
        const client = new ConfirmingHttpClient();
        const visit = { id: 'near', url: new URL('https://banij.test/a#top') };
        // Inertia leaves the header of the one on the other.
        const open = {
            method: 'get' as const,
            url: 'https://banij.test/a',
            headers: { Purpose: 'prefetch' },
        };
        const sent = server(done, done);

        tell('prefetching', visit);
        await client.request(open);
        tell('finish', visit);
        await client.request(open);

        expect(
            sent.mock.calls.map(([{ headers }]) =>
                Boolean(headers?.['X-Confirm-In-Place']),
            ),
        ).toEqual([false, true]);
    });

    it('fetches no page ahead that needs confirming to open', () => {
        startConfirmingInPlace(['/settings/security']);
        const near = (path: string, prefetch: boolean) =>
            tell('before', {
                prefetch,
                url: new URL(path, 'https://banij.test'),
            }).defaultPrevented;

        expect(near('/settings/security', true)).toBe(true);
        expect(near('/settings/security', false)).toBe(false);
        expect(near('/settings/profile', true)).toBe(false);
    });

    it('leaves every other refusal alone', async () => {
        const refused = new HttpResponseError(
            'Request failed with status 422',
            { status: 422, data: '{}', headers: {} },
            '/pay',
        );
        server(refused);

        await expect(new ConfirmingHttpClient().request(pay())).rejects.toBe(
            refused,
        );
        expect(asked).toEqual([]);
    });
});
