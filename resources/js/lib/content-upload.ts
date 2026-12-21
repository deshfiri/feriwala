import { askServer, reasonIn, Refused } from '@/lib/content-library';
import { sendFilesStraight } from '@/lib/direct-upload';
import { xsrfToken } from '@/lib/xsrf';
import { store } from '@/routes/admin/content-library/uploads';
import {
    abandon,
    begin,
    finish,
    parts as askForParts,
} from '@/routes/admin/content-library/uploads/large';
import type { KeptFile } from '@/types/content-library';

/**
 * One file into the Content Library (D92). It goes from the browser straight to
 * Cloudflare R2: a small one in one piece, a large one in parts, each sent again
 * by itself when it fails. A large file that was cut off, by a lost connection or
 * a closed page, goes on from the parts that arrived when it is chosen again.
 */

type Options = {
    product: string | null;
    thumbnail: Blob | null;
    /** From this size a file goes in parts. */
    partsFrom: number;
    onProgress: (sent: number) => void;
    signal: AbortSignal;
};

type Sending = {
    ticket: string;
    part_bytes: number;
    parts: number;
    there: number[];
};

/** Parts of one file on their way at the same time. */
const PARTS_AT_ONCE = 3;

/** How often one part is tried, waiting longer each time. */
const TRIES = 5;

const STALL_MS = 60_000;

export async function uploadContentFile(
    file: File,
    options: Options,
): Promise<KeptFile> {
    if (file.size >= options.partsFrom) {
        const kept = await inParts(file, options);

        if (kept !== null) {
            return kept;
        }
    }

    return inOnePiece(file, options);
}

function formOf({ product, thumbnail }: Options): FormData {
    const form = new FormData();

    if (product !== null) {
        form.append('product', product);
    }

    if (thumbnail !== null) {
        form.append(
            'thumbnail',
            new File([thumbnail], 'thumbnail.jpg', { type: 'image/jpeg' }),
        );
    }

    return form;
}

async function inOnePiece(file: File, options: Options): Promise<KeptFile> {
    const { onProgress, signal } = options;
    const form = formOf(options);
    form.append('file', file);

    const carried = await sendFilesStraight(
        form,
        { url: store.url(), method: 'POST' },
        {
            // The small picture is counted too; the file is what is shown.
            onProgress: (sent) => onProgress(Math.min(sent, file.size)),
            signal,
            reuse: true,
        },
    );

    return post(store.url(), carried, signal, (sent, total) => {
        if (carried === form && total > 0) {
            onProgress(Math.round((sent / total) * file.size));
        }
    });
}

/** The file sent in parts, or null when it has to go the ordinary way. */
async function inParts(file: File, options: Options): Promise<KeptFile | null> {
    const { onProgress, signal } = options;
    const sending = await beginOrResume(file, signal);

    if (sending === null) {
        return null;
    }

    const { ticket, part_bytes: partBytes, parts } = sending;
    const lengthOf = (number: number) =>
        Math.min(partBytes, file.size - (number - 1) * partBytes);
    const there = new Set(sending.there);
    const sent = new Map<number, number>(
        sending.there.map((number) => [number, lengthOf(number)]),
    );
    const tell = () =>
        onProgress([...sent.values()].reduce((sum, bytes) => sum + bytes, 0));
    const left = Array.from({ length: parts }, (_, index) => index + 1).filter(
        (number) => !there.has(number),
    );

    tell();

    const worker = async () => {
        for (
            let number = left.shift();
            number !== undefined;
            number = left.shift()
        ) {
            await sendPart(ticket, number);
        }
    };

    const sendPart = async (sealed: string, number: number) => {
        const start = (number - 1) * partBytes;

        for (let attempt = 1; ; attempt++) {
            try {
                const { addresses } = await askServer<{
                    addresses: Record<string, string>;
                }>(askForParts.url(), {
                    method: 'POST',
                    body: { ticket: sealed, numbers: [number] },
                    signal,
                });

                await put(
                    addresses[number],
                    file.slice(start, start + lengthOf(number)),
                    signal,
                    (bytes) => {
                        sent.set(number, bytes);
                        tell();
                    },
                );

                return;
            } catch (failure) {
                sent.set(number, 0);

                // Refused, not lost: it would be refused again.
                if (
                    signal.aborted ||
                    attempt === TRIES ||
                    (failure instanceof Refused &&
                        failure.status < 500 &&
                        failure.status !== 429)
                ) {
                    throw failure;
                }

                await pause(1000 * 2 ** (attempt - 1), signal);
            }
        }
    };

    try {
        await Promise.all(
            Array.from(
                { length: Math.min(PARTS_AT_ONCE, left.length) },
                worker,
            ),
        );
    } catch (failure) {
        // The others stop where they are; what arrived is kept for the next try.
        left.length = 0;

        throw failure;
    }

    const form = formOf(options);
    form.append('ticket', ticket);
    form.append('name', file.name);

    const kept = await post(
        finish.url(),
        await sendFilesStraight(
            form,
            { url: finish.url(), method: 'POST' },
            { signal },
        ),
        signal,
    );
    forget(file);

    return kept;
}

async function beginOrResume(
    file: File,
    signal: AbortSignal,
): Promise<Sending | null> {
    const about = {
        name: file.name || 'file',
        type: file.type,
        size: file.size,
    };
    const known = recall(file);

    if (known !== null) {
        try {
            return await askServer<Sending>(begin.url(), {
                method: 'POST',
                body: { ...about, ticket: known },
                signal,
            });
        } catch (failure) {
            if (signal.aborted) {
                throw failure;
            }

            forget(file);
        }
    }

    const answer = await askServer<Sending | { parts: false }>(begin.url(), {
        method: 'POST',
        body: about,
        signal,
    });

    if (answer.parts === false) {
        return null;
    }

    remember(file, answer.ticket);

    return answer;
}

/** Called off by the person: what arrived is dropped, and the file starts afresh. */
export function dropSending(file: File): void {
    const ticket = recall(file);

    if (ticket !== null) {
        forget(file);
        void askServer(abandon.url(), {
            method: 'POST',
            body: { ticket },
        }).catch(() => {});
    }
}

/** Which file it is, as far as a browser says: enough to know it again. */
const nameOf = (file: File) =>
    `content-upload:${file.name}|${file.size}|${file.lastModified}`;

function recall(file: File): string | null {
    try {
        return window.localStorage.getItem(nameOf(file));
    } catch {
        return null;
    }
}

function remember(file: File, ticket: string): void {
    try {
        window.localStorage.setItem(nameOf(file), ticket);
    } catch {
        // A browser that keeps nothing starts afresh; nothing else is lost.
    }
}

function forget(file: File): void {
    try {
        window.localStorage.removeItem(nameOf(file));
    } catch {
        // As above.
    }
}

function pause(ms: number, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        const stopped = () => {
            clearTimeout(timer);
            reject(new Error('Stopped'));
        };
        const timer = setTimeout(() => {
            signal.removeEventListener('abort', stopped);
            resolve();
        }, ms);

        signal.addEventListener('abort', stopped, { once: true });
    });
}

/** XHR, because `fetch` cannot say how far it is. */
function send(
    method: string,
    url: string,
    body: Blob | FormData,
    signal: AbortSignal,
    headers: Record<string, string>,
    onProgress?: (sent: number, total: number) => void,
): Promise<XMLHttpRequest> {
    return new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(new Error('Stopped'));

            return;
        }

        const request = new XMLHttpRequest();
        const stop = () => request.abort();
        let stall: ReturnType<typeof setTimeout> | undefined;
        const alive = () => {
            clearTimeout(stall);
            stall = setTimeout(stop, STALL_MS);
        };
        const settle = (then: () => void) => () => {
            clearTimeout(stall);
            signal.removeEventListener('abort', stop);
            then();
        };

        request.open(method, url);
        Object.entries(headers).forEach(([name, value]) =>
            request.setRequestHeader(name, value),
        );
        request.upload.onprogress = (event) => {
            alive();
            onProgress?.(event.loaded, event.total);
        };
        // All of it is there: checking a large file may take the server a while.
        request.upload.onload = () => clearTimeout(stall);
        request.onload = settle(() => resolve(request));
        request.onerror = settle(() => reject(new Error('No connection')));
        request.onabort = settle(() => reject(new Error('Stopped')));
        signal.addEventListener('abort', stop, { once: true });
        alive();
        request.send(body);
    });
}

async function put(
    address: string,
    part: Blob,
    signal: AbortSignal,
    onProgress: (sent: number) => void,
): Promise<void> {
    const answer = await send('PUT', address, part, signal, {}, onProgress);

    if (answer.status < 200 || answer.status >= 300) {
        throw new Error(`R2 answered ${answer.status}`);
    }

    onProgress(part.size);
}

async function post(
    url: string,
    form: FormData,
    signal: AbortSignal,
    onProgress?: (sent: number, total: number) => void,
): Promise<KeptFile> {
    const answer = await send(
        'POST',
        url,
        form,
        signal,
        {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        onProgress,
    );

    let body: unknown = null;

    try {
        body = JSON.parse(answer.responseText);
    } catch {
        // Said below: no answer that can be read is no success.
    }

    if (answer.status !== 201 || body === null) {
        throw new Refused(
            answer.status < 500 ? (reasonIn(body) ?? '') : '',
            answer.status,
        );
    }

    return body as KeptFile;
}
