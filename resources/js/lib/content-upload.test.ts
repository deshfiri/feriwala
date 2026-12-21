// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/*
 * A large file goes to R2 in parts: each tried again by itself, and one cut off
 * goes on from what arrived.
 */

const straight = vi.hoisted(() => vi.fn((form: FormData) => form));
vi.mock('@/lib/direct-upload', () => ({ sendFilesStraight: straight }));

import { uploadContentFile } from './content-upload';

const kept = {
    id: 'k',
    mime: 'video/mp4',
    size: 25,
    url: null,
    thumbnail_id: null,
    same_as: null,
};

/** What was sent by XHR, and what each address answers in turn. */
let sent: { method: string; url: string; size: number }[];
let refusals: Record<string, number>;

class FakeRequest {
    status = 0;
    responseText = '';
    upload: Record<string, ((event?: unknown) => void) | null> = {};
    onload: (() => void) | null = null;
    onerror: (() => void) | null = null;
    onabort: (() => void) | null = null;
    private method = '';
    private url = '';

    open(method: string, url: string) {
        this.method = method;
        this.url = url;
    }

    setRequestHeader() {}

    abort() {
        this.onabort?.();
    }

    send(body: Blob | FormData) {
        sent.push({
            method: this.method,
            url: this.url,
            size: body instanceof Blob ? body.size : 0,
        });
        queueMicrotask(() => {
            if ((refusals[this.url] ?? 0) > 0) {
                refusals[this.url]--;
                this.onerror?.();

                return;
            }

            this.status = this.method === 'PUT' ? 200 : 201;
            this.responseText = JSON.stringify(kept);
            this.onload?.();
        });
    }
}

const file = new File(['x'.repeat(25)], 'clip.mp4', {
    type: 'video/mp4',
    lastModified: 1,
});

const upload = (onProgress = vi.fn()) =>
    uploadContentFile(file, {
        product: null,
        thumbnail: null,
        partsFrom: 20,
        onProgress,
        signal: new AbortController().signal,
    });

const begun: Record<string, unknown>[] = [];
let begin: (body: Record<string, unknown>) => [unknown, number];

beforeEach(() => {
    vi.useFakeTimers();
    sent = [];
    refusals = {};
    begun.length = 0;
    begin = () => [{ ticket: 'T', part_bytes: 10, parts: 3, there: [] }, 200];
    window.localStorage.clear();
    vi.stubGlobal('XMLHttpRequest', FakeRequest);
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, options: RequestInit) => {
            const body = JSON.parse(options.body as string) as Record<
                string,
                unknown
            >;

            if (url.endsWith('/large/parts')) {
                const [number] = body.numbers as number[];

                return new Response(
                    JSON.stringify({
                        addresses: { [number]: `https://r2/${number}` },
                    }),
                );
            }

            begun.push(body);
            const [answer, status] = begin(body);

            return new Response(JSON.stringify(answer), { status });
        }),
    );
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

/** What it came to, with every wait between tries passed over. */
async function settled(work: Promise<unknown>): Promise<unknown> {
    const outcome = work.catch((failure: unknown) => failure);
    await vi.advanceTimersByTimeAsync(60_000);

    return outcome;
}

const puts = () => sent.filter((one) => one.method === 'PUT');

describe('a large file', () => {
    it('is sent in parts of the length each should have, and then made whole', async () => {
        const progress = vi.fn();

        expect(await upload(progress)).toEqual(kept);
        expect(puts().map((one) => [one.url, one.size])).toEqual([
            ['https://r2/1', 10],
            ['https://r2/2', 10],
            ['https://r2/3', 5],
        ]);
        expect(sent.at(-1)?.url).toContain('/uploads/large/finish');
        expect(progress).toHaveBeenLastCalledWith(25);
        // Done with: the same file chosen again is a new sending.
        expect(window.localStorage.length).toBe(0);
    });

    it('sends only the part that failed again', async () => {
        refusals['https://r2/2'] = 2;

        await settled(upload());

        expect(puts().filter((one) => one.url === 'https://r2/2')).toHaveLength(
            3,
        );
        expect(puts().filter((one) => one.url === 'https://r2/1')).toHaveLength(
            1,
        );
    });

    it('goes on from the parts that arrived when it was cut off before', async () => {
        refusals['https://r2/3'] = 99;
        expect(await settled(upload())).toBeInstanceOf(Error);
        sent = [];
        refusals = {};
        begin = () => [
            { ticket: 'T', part_bytes: 10, parts: 3, there: [1, 2] },
            200,
        ];

        await upload();

        expect(begun.at(-1)).toMatchObject({ ticket: 'T' });
        expect(puts().map((one) => one.url)).toEqual(['https://r2/3']);
    });

    it('starts afresh when what it began is no longer known', async () => {
        refusals['https://r2/3'] = 99;
        expect(await settled(upload())).toBeInstanceOf(Error);
        refusals = {};
        begin = (body) =>
            'ticket' in body
                ? [{ message: 'Gone' }, 422]
                : [{ ticket: 'U', part_bytes: 10, parts: 3, there: [] }, 200];

        expect(await upload()).toEqual(kept);
    });

    it('goes the ordinary way where parts cannot be sent', async () => {
        begin = () => [{ parts: false }, 200];

        expect(await upload()).toEqual(kept);
        expect(puts()).toHaveLength(0);
        expect(straight).toHaveBeenCalled();
    });

    it('says the server’s own reason when it is refused', async () => {
        begin = () => [{ message: 'x', errors: { file: ['Too large.'] } }, 422];

        await expect(upload()).rejects.toThrow('Too large.');
    });
});
