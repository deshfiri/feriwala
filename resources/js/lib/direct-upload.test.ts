// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Put = { url: string; headers: Record<string, string>; name: string };

/** What becomes of one file on its way to R2. */
type Outcome =
    | number
    /** The browser is not allowed to send it, or cannot reach R2. */
    | 'blocked'
    /** Half of it goes, and then the connection is gone. */
    | 'dropped'
    /** Not one answer, nor a byte taken. */
    | 'silent'
    /** Half of it goes, and then nothing happens any more. */
    | 'stalled';

const to = { url: '/support', method: 'post' };

const picture = (name = 'error.png', size = 8) =>
    new File([new Uint8Array(size)], name, {
        type: 'image/png',
        lastModified: 1700000000000,
    });

const formWith = (...files: File[]): FormData => {
    const form = new FormData();
    files.forEach((file) => form.append('attachments[]', file));

    return form;
};

let puts: Put[];
let requests: FakeRequest[];
let stopped: string[];
let asked: Record<string, unknown>[];
let answer: 'all' | 'no' | 'unwanted' | 'refused' | 'down';
let isOnline: boolean;
let r2: (attempt: number, name: string) => Outcome;

/** R2 as the browser meets it: an address that takes one file, or will not. */
class FakeRequest {
    status = 0;
    upload: { onprogress?: (event: { loaded: number }) => void } = {};
    onload?: () => void;
    onerror?: () => void;
    onabort?: () => void;
    private url = '';
    private name = '';
    private headers: Record<string, string> = {};
    private over = false;

    open(_method: string, url: string) {
        this.url = url;
    }

    setRequestHeader(name: string, value: string) {
        this.headers[name] = value;
    }

    send(body: File) {
        this.name = body.name;
        requests.push(this);
        puts.push({ url: this.url, headers: this.headers, name: body.name });
        const outcome = r2(puts.length, body.name);

        queueMicrotask(() => {
            if (this.over || outcome === 'silent') {
                return;
            }

            if (outcome === 'blocked') {
                this.over = true;
                this.onerror?.();

                return;
            }

            this.upload.onprogress?.({ loaded: body.size / 2 });

            if (outcome === 'stalled') {
                return;
            }

            this.over = true;

            if (outcome === 'dropped') {
                this.onerror?.();

                return;
            }

            this.status = outcome;
            this.onload?.();
        });
    }

    answer(status: number) {
        this.over = true;
        this.status = status;
        this.onload?.();
    }

    abort() {
        if (!this.over) {
            this.over = true;
            stopped.push(this.name);
            this.onabort?.();
        }
    }
}

/** A fresh copy of the module: what it learnt about R2 lasts as long as a page. */
async function load() {
    vi.resetModules();

    return import('./direct-upload');
}

describe('files sent straight to R2', () => {
    beforeEach(() => {
        puts = [];
        requests = [];
        stopped = [];
        asked = [];
        answer = 'all';
        isOnline = true;
        r2 = () => 200;
        vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => isOnline);
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
        vi.stubGlobal('XMLHttpRequest', FakeRequest);
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_url: string, init: { body: string }) => {
                const body = JSON.parse(init.body) as {
                    files: { type: string }[];
                };
                asked.push(body);

                if (answer === 'down') {
                    throw new TypeError('offline');
                }

                return {
                    ok: answer !== 'refused',
                    json: async () =>
                        answer === 'no'
                            ? { direct: false }
                            : answer === 'unwanted'
                              ? {
                                    direct: false,
                                    refused: body.files.map(
                                        (_file, index) =>
                                            `r2-upload:why-${index}`,
                                    ),
                                }
                              : {
                                    direct: true,
                                    uploads: body.files.map((file, index) => ({
                                        url: `https://r2.test/${asked.length}-${index}`,
                                        headers: {
                                            'Content-Type': file.type,
                                            'Content-Disposition': 'attachment',
                                        },
                                        receipt: `r2-upload:${asked.length}-${index}`,
                                    })),
                                },
                };
            }),
        );
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('puts each file in R2 and a receipt in the form, all else as it was', async () => {
        const { sendFilesStraight } = await load();
        const form = formWith(picture('one.png'), picture('two.png', 20));
        form.append('subject', 'Cannot pay');
        form.append('empty', new File([], ''));
        form.append('website', '');
        const progress = vi.fn();

        const sent = await sendFilesStraight(form, to, {
            onProgress: progress,
        });

        expect(asked).toEqual([
            {
                for: '/support',
                method: 'POST',
                files: [
                    { name: 'one.png', type: 'image/png', size: 8 },
                    { name: 'two.png', type: 'image/png', size: 20 },
                ],
            },
        ]);
        // With the very headers its address was signed for, or R2 says no.
        expect(puts).toEqual(
            ['one.png', 'two.png'].map((name, index) => ({
                url: `https://r2.test/1-${index}`,
                headers: {
                    'Content-Type': 'image/png',
                    'Content-Disposition': 'attachment',
                },
                name,
            })),
        );
        expect(sent.getAll('attachments[]')).toEqual([
            'r2-upload:1-0',
            'r2-upload:1-1',
        ]);
        expect([...sent.keys()]).toEqual([...form.keys()]);
        expect(sent.get('subject')).toBe('Cannot pay');
        expect(progress).toHaveBeenLastCalledWith(28, 28);
        // The form the page holds still has its files.
        expect(form.getAll('attachments[]')[0]).toBeInstanceOf(File);
    });

    it('gives one photo picked twice two places of its own', async () => {
        const { sendFilesStraight } = await load();
        const twice = () => formWith(picture('a.png'), picture('a.png'));

        const sent = await sendFilesStraight(twice(), to, { reuse: true });
        const again = await sendFilesStraight(twice(), to, { reuse: true });

        expect(sent.getAll('attachments[]')).toEqual([
            'r2-upload:1-0',
            'r2-upload:1-1',
        ]);
        expect(again.getAll('attachments[]')).toEqual(
            sent.getAll('attachments[]'),
        );
        expect(puts).toHaveLength(2);
    });

    it('asks nothing for a form without files', async () => {
        const { sendFilesStraight } = await load();
        const form = new FormData();
        form.append('subject', 'Hello');

        expect(await sendFilesStraight(form, to)).toBe(form);
        expect(asked).toHaveLength(0);
    });

    it.each(['no', 'refused', 'down'] as const)(
        'leaves the form alone when there is no address for it (%s)',
        async (state) => {
            const { sendFilesStraight } = await load();
            const form = formWith(picture());
            answer = state;

            expect(await sendFilesStraight(form, to)).toBe(form);
            expect(puts).toHaveLength(0);

            // Another form may well be given one.
            answer = 'all';
            expect(await sendFilesStraight(form, to)).not.toBe(form);
        },
    );

    it('sends a file the form would refuse nowhere, and lets the form say why', async () => {
        const { sendFilesStraight } = await load();
        const form = () => formWith(picture('a.png'), picture('clip.mp4', 900));
        answer = 'unwanted';

        const sent = await sendFilesStraight(form(), to, { reuse: true });

        expect(sent.getAll('attachments[]')).toEqual([
            'r2-upload:why-0',
            'r2-upload:why-1',
        ]);
        expect(puts).toHaveLength(0);

        // That was about this form only: what was said is not used again.
        answer = 'all';
        const next = await sendFilesStraight(form(), to, { reuse: true });
        expect(next.getAll('attachments[]')).toEqual([
            'r2-upload:2-0',
            'r2-upload:2-1',
        ]);
    });

    it.each(['blocked', 403] as const)(
        'sends the whole form the old way when R2 turns a file away (%s)',
        async (outcome) => {
            const { sendFilesStraight } = await load();
            const form = formWith(picture('one.png'), picture('two.png'));
            r2 = (_attempt, name) => (name === 'two.png' ? outcome : 200);

            // Never half one way and half the other.
            expect(await sendFilesStraight(form, to)).toBe(form);

            // The next form does not wait for the same refusal …
            r2 = () => 200;
            asked = [];
            expect(await sendFilesStraight(form, to)).toBe(form);
            expect(asked).toHaveLength(0);

            // … but a page left open is not shut out for good.
            vi.advanceTimersByTime(5 * 60 * 1000);
            expect(await sendFilesStraight(form, to)).not.toBe(form);
        },
    );

    it('sends nothing more once one file was turned away', async () => {
        const { sendFilesStraight } = await load();
        const form = formWith(
            ...['1', '2', '3', '4', '5'].map((name) => picture(name)),
        );
        // The second is refused while the first and the third are on their way.
        r2 = (_attempt, name) => (name === '2' ? 'blocked' : 'stalled');

        expect(await sendFilesStraight(form, to)).toBe(form);
        expect(puts.map((put) => put.name)).toEqual(['1', '2', '3']);
        expect(stopped.sort()).toEqual(['1', '3']);
    });

    it('sends a file once more when its connection dropped on the way', async () => {
        const { sendFilesStraight } = await load();
        const form = formWith(picture());
        r2 = (attempt) => (attempt === 1 ? 'dropped' : 200);

        const sent = await sendFilesStraight(form, to);

        expect(sent.get('attachments[]')).toBe('r2-upload:1-0');
        expect(puts).toHaveLength(2);

        // Once more, not for ever.
        r2 = () => 'dropped';
        expect(await sendFilesStraight(form, to)).toBe(form);
        expect(puts).toHaveLength(4);

        // A lost connection is not R2's doing: the next form goes straight again.
        r2 = () => 200;
        expect(await sendFilesStraight(form, to)).not.toBe(form);
    });

    it('waits a moment for a phone to have a network again', async () => {
        const { sendFilesStraight } = await load();
        r2 = (attempt) => {
            isOnline = attempt !== 1;

            return attempt === 1 ? 'blocked' : 200;
        };

        const sending = sendFilesStraight(formWith(picture()), to);
        await vi.advanceTimersByTimeAsync(8_000);
        expect(puts).toHaveLength(1);

        window.dispatchEvent(new Event('online'));
        expect((await sending).get('attachments[]')).toBe('r2-upload:1-0');
        expect(puts).toHaveLength(2);
    });

    it('keeps what did arrive when another file did not', async () => {
        const { sendFilesStraight } = await load();
        const form = () => formWith(picture('a.png'), picture('clip.mp4', 900));
        r2 = (_attempt, name) => (name === 'a.png' ? 200 : 'silent');

        const sending = sendFilesStraight(form(), to, { reuse: true });
        await vi.advanceTimersByTimeAsync(21_000);
        expect((await sending).getAll('attachments[]')[0]).toBeInstanceOf(File);

        // R2 turned this browser away, but a file it has needs no sending.
        const only = await sendFilesStraight(formWith(picture('a.png')), to, {
            reuse: true,
        });
        expect(only.get('attachments[]')).toBe('r2-upload:1-0');
        expect(puts).toHaveLength(2);
    });

    it('sends three at a time, however many uploaders there are', async () => {
        const { sendFilesStraight } = await load();
        r2 = () => 'silent';

        const sending = ['1', '2', '3', '4', '5', '6', '7'].map((name) =>
            sendFilesStraight(formWith(picture(name)), to),
        );

        await vi.advanceTimersByTimeAsync(1_000);
        expect(puts).toHaveLength(3);

        // One ends every five seconds, and the next in line begins.
        for (let turn = 0; turn < 7; turn++) {
            await vi.advanceTimersByTimeAsync(5_000);
            expect(puts).toHaveLength(Math.min(7, 3 + turn));
            requests[turn].answer(200);
        }

        // The last took longer than an answer is waited for, most of it in line.
        for (const sent of await Promise.all(sending)) {
            expect(sent.get('attachments[]')).toBeTypeOf('string');
        }

        expect(stopped).toHaveLength(0);
    });

    it('does not wait for ever on a network that answers nothing', async () => {
        const { sendFilesStraight } = await load();
        const form = formWith(picture());
        r2 = () => 'silent';

        const sending = sendFilesStraight(form, to);
        await vi.advanceTimersByTimeAsync(19_000);
        expect(stopped).toHaveLength(0);
        await vi.advanceTimersByTimeAsync(2_000);

        expect(await sending).toBe(form);
        expect(stopped).toEqual(['error.png']);
    });

    it('lets a slow connection finish, but not one that has stopped', async () => {
        const { sendFilesStraight } = await load();
        const form = formWith(picture());
        r2 = () => 'stalled';

        const sending = sendFilesStraight(form, to);
        await vi.advanceTimersByTimeAsync(59_000);
        expect(stopped).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(2_000);
        expect(await sending).toBe(form);
        expect(stopped).toEqual(['error.png']);
    });

    it('sends a file once when its form is sent again after a refusal', async () => {
        const { forgetSentFiles, sendFilesStraight } = await load();
        const form = () => formWith(picture('clip.mp4', 500));

        const first = await sendFilesStraight(form(), to, { reuse: true });
        const again = await sendFilesStraight(form(), to, { reuse: true });

        expect(puts).toHaveLength(1);
        expect([...again.values()]).toEqual([...first.values()]);

        // One file added to it: only that one goes up.
        const more = formWith(picture('clip.mp4', 500), picture('new.png'));
        await sendFilesStraight(more, to, { reuse: true });
        expect(puts.map((put) => put.name)).toEqual(['clip.mp4', 'new.png']);

        // Longer than the server would take the receipt: sent afresh.
        vi.advanceTimersByTime(5 * 60 * 60 * 1000);
        await sendFilesStraight(form(), to, { reuse: true });
        expect(puts).toHaveLength(3);

        // Taken, or no longer there: the next form starts afresh.
        forgetSentFiles();
        await sendFilesStraight(form(), to, { reuse: true });
        expect(puts).toHaveLength(4);

        // An upload that asks on its own never borrows another's receipt.
        await sendFilesStraight(form(), to);
        expect(puts).toHaveLength(5);
    });

    it('stops with the page when the person leaves it', async () => {
        const { sendFilesStraight } = await load();
        const leaving = new AbortController();
        const form = formWith(
            ...['1', '2', '3', '4'].map((name) => picture(name)),
        );
        r2 = () => 'stalled';

        const sending = sendFilesStraight(form, to, {
            signal: leaving.signal,
        });
        const outcome = expect(sending).rejects.toThrow();
        await vi.advanceTimersByTimeAsync(1_000);
        leaving.abort();
        await outcome;

        expect(puts).toHaveLength(3);
        expect(stopped).toHaveLength(3);

        // Leaving was the person's doing: R2 is not held to have refused.
        r2 = () => 200;
        expect(await sendFilesStraight(formWith(picture()), to)).not.toBe(form);
        expect(puts).toHaveLength(4);
    });
});
