// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Put = { url: string; type: string; body: File };

const to = { url: '/support', method: 'post' };
const picture = (name = 'error.png', size = 8) =>
    new File([new Uint8Array(size)], name, {
        type: 'image/png',
        lastModified: 1700000000000,
    });

let puts: Put[];
let asked: Record<string, unknown>[];
let answer: 'all' | 'no' | 'down';
let r2: (attempt: number) => number | 'blocked';

/** R2 as the browser meets it: an address that takes one file, or will not. */
class FakeRequest {
    status = 0;
    upload: { onprogress?: (event: { loaded: number }) => void } = {};
    onload?: () => void;
    onerror?: () => void;
    onabort?: () => void;
    private url = '';
    private type = '';

    open(_method: string, url: string) {
        this.url = url;
    }

    setRequestHeader(name: string, value: string) {
        if (name === 'Content-Type') {
            this.type = value;
        }
    }

    send(body: File) {
        puts.push({ url: this.url, type: this.type, body });
        const outcome = r2(puts.length);

        queueMicrotask(() => {
            if (outcome === 'blocked') {
                this.onerror?.();

                return;
            }

            this.upload.onprogress?.({ loaded: body.size / 2 });
            this.status = outcome;
            this.onload?.();
        });
    }

    abort() {
        this.onabort?.();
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
        asked = [];
        answer = 'all';
        r2 = () => 200;
        vi.stubGlobal('XMLHttpRequest', FakeRequest);
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_url: string, init: { body: string }) => {
                const body = JSON.parse(init.body) as { files: unknown[] };
                asked.push(body);

                if (answer === 'down') {
                    throw new TypeError('offline');
                }

                return {
                    ok: true,
                    json: async () =>
                        answer === 'no'
                            ? { direct: false }
                            : {
                                  direct: true,
                                  uploads: body.files.map((_file, index) => ({
                                      url: `https://r2.test/${asked.length}-${index}`,
                                      receipt: `r2-upload:${asked.length}-${index}`,
                                  })),
                              },
                };
            }),
        );
    });

    afterEach(() => vi.unstubAllGlobals());

    it('puts each file in R2 and a receipt in the form, all else as it was', async () => {
        const { sendFilesStraight } = await load();
        const form = new FormData();
        form.append('subject', 'Cannot pay');
        form.append('attachments[]', picture('one.png'));
        form.append('attachments[]', picture('two.png', 20));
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
        expect(puts.map((put) => [put.url, put.type, put.body.name])).toEqual([
            ['https://r2.test/1-0', 'image/png', 'one.png'],
            ['https://r2.test/1-1', 'image/png', 'two.png'],
        ]);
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

    it('asks nothing for a form without files', async () => {
        const { sendFilesStraight } = await load();
        const form = new FormData();
        form.append('subject', 'Hello');

        expect(await sendFilesStraight(form, to)).toBe(form);
        expect(asked).toHaveLength(0);
    });

    it('asks for the form as it is meant, when it says PATCH in a field', async () => {
        const { sendFilesStraight } = await load();
        const form = new FormData();
        form.append('_method', 'patch');
        form.append('logo', picture());

        await sendFilesStraight(form, to);

        expect(asked[0]).toMatchObject({ method: 'PATCH' });
    });

    it.each(['no', 'down'] as const)(
        'leaves the form alone when there is no address for it (%s)',
        async (state) => {
            const { sendFilesStraight } = await load();
            answer = state;
            const form = new FormData();
            form.append('file', picture());

            expect(await sendFilesStraight(form, to)).toBe(form);
            expect(puts).toHaveLength(0);

            // Another form may well be given one.
            answer = 'all';
            expect(await sendFilesStraight(form, to)).not.toBe(form);
        },
    );

    it.each(['blocked', 403] as const)(
        'sends the whole form the old way when R2 turns a file away (%s), and does not try again',
        async (outcome) => {
            const { sendFilesStraight } = await load();
            r2 = (attempt) => (attempt === 2 ? outcome : 200);
            const form = new FormData();
            form.append('files[]', picture('one.png'));
            form.append('files[]', picture('two.png'));

            // Never half one way and half the other.
            expect(await sendFilesStraight(form, to)).toBe(form);

            asked = [];
            expect(await sendFilesStraight(form, to)).toBe(form);
            expect(asked).toHaveLength(0);
        },
    );

    it('sends a file once when its form is sent again after a refusal', async () => {
        const { forgetSentFiles, sendFilesStraight } = await load();
        const form = () => {
            const data = new FormData();
            data.append('file', picture('clip.mp4', 500));

            return data;
        };

        const first = await sendFilesStraight(form(), to, { reuse: true });
        const again = await sendFilesStraight(form(), to, { reuse: true });

        expect(puts).toHaveLength(1);
        expect(again.get('file')).toBe(first.get('file'));

        // Taken, or no longer there: the next form starts afresh.
        forgetSentFiles();
        await sendFilesStraight(form(), to, { reuse: true });
        expect(puts).toHaveLength(2);

        // An upload that asks on its own never borrows another's receipt.
        await sendFilesStraight(form(), to);
        expect(puts).toHaveLength(3);
    });

    it('stops with the page when the person leaves it', async () => {
        const { sendFilesStraight } = await load();
        const leaving = new AbortController();
        r2 = () => {
            leaving.abort();

            return 'blocked';
        };
        const form = new FormData();
        form.append('file', picture());

        await expect(
            sendFilesStraight(form, to, { signal: leaving.signal }),
        ).rejects.toThrow();
    });
});
