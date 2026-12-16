import { xsrfToken } from '@/lib/xsrf';
import { store as askForAddresses } from '@/routes/uploads';

/**
 * Files go from the browser straight to Cloudflare R2, never through the server
 * (D71). Banij signs an address in the bucket for each file; the browser sends
 * the file there; and the form carries a receipt in the file's place.
 *
 * Whenever that is not possible (R2 is not set up for it, a network in between
 * blocks it, or the form's files must come to Banij first, as identity documents
 * do), the form goes up as it always did and the server keeps the file on R2.
 */

/** The form being sent: where to, and how. */
export type Destination = { url: string; method: string };

type Address = {
    url: string;
    /** What the file has to be sent with: the address is signed for these. */
    headers: Record<string, string>;
    receipt: string;
};

type Options = {
    /** Told how many bytes are in R2 so far, of how many. */
    onProgress?: (sent: number, total: number) => void;
    /** Stopped when the person leaves: nothing more is sent, and it rejects. */
    signal?: AbortSignal;
    /**
     * Use the receipt of a file sent before, for a form sent again after it was
     * refused ("Enter a subject"): a 20 MB video goes up once.
     */
    reuse?: boolean;
};

/** Files sent at the same time, by every form and uploader of the page together. */
const AT_ONCE = 3;

/** How long R2 may show no sign of life before the form goes the other way. */
const SILENCE_MS = 20_000;

/** The same once a file is on its way: a slow connection is let finish. */
const STALL_MS = 60_000;

/** How long a lost connection is waited for before a file is sent once more. */
const BACK_ONLINE_MS = 15_000;

/**
 * When R2 last turned this browser away. For a few minutes after it a form is
 * not made to wait for the same refusal; then R2 is asked again, because a page
 * may stay open all day. A connection that drops is no refusal.
 */
let turnedAwayAt = -Infinity;
const TURNED_AWAY_MS = 5 * 60 * 1000;

/** The file never got there because the connection went, not because R2 would not. */
class ConnectionLost extends Error {}

/** Receipts of files already in R2, for as long as the server takes one. */
const receipts = new Map<string, { receipt: string; at: number }>();
const RECEIPT_MS = 5 * 60 * 60 * 1000;

/** A form was taken, or could not find its files: start afresh. */
export function forgetSentFiles(): void {
    receipts.clear();
}

/**
 * A name for each of a form's files that stays the same when the form is sent
 * again. One file picked twice counts as two: each has its own place in R2.
 */
function namesOf(files: File[]): string[] {
    const met = new Map<string, number>();

    return files.map((file) => {
        const name = [file.name, file.size, file.type, file.lastModified].join(
            '|',
        );
        const time = (met.get(name) ?? 0) + 1;
        met.set(name, time);

        return `${name}|${time}`;
    });
}

const receiptOf = (name: string): string | null => {
    const known = receipts.get(name);

    return known && Date.now() - known.at < RECEIPT_MS ? known.receipt : null;
};

/** The person has gone to another page: nothing more is done for this one. */
export function stopIfLeft(signal: AbortSignal | undefined): void {
    if (signal?.aborted) {
        throw new Error('Stopped');
    }
}

const isFile = (value: FormDataEntryValue): value is File =>
    value instanceof File && value.size > 0;

/**
 * The form with each of its files sent to R2 and a receipt in its place, or the
 * very same form when they could not be. All or none: a form never carries half
 * its files one way and half the other.
 */
export async function sendFilesStraight(
    form: FormData,
    to: Destination,
    { onProgress, signal, reuse = false }: Options = {},
): Promise<FormData> {
    const fields = [...form.entries()];
    const files = fields.map(([, value]) => value).filter(isFile);

    if (files.length === 0) {
        return form;
    }

    const names = namesOf(files);
    const carrying = names.map((name) => (reuse ? receiptOf(name) : null));
    const waiting = [...files.keys()].filter(
        (index) => carrying[index] === null,
    );

    if (waiting.length > 0) {
        if (Date.now() - turnedAwayAt < TURNED_AWAY_MS) {
            return form;
        }

        const sending = waiting.map((index) => files[index]);
        const answer = await addressesFor(sending, to, signal);

        stopIfLeft(signal);

        if (answer === null) {
            return form;
        }

        // The form would refuse one of them, so none is sent anywhere: it carries
        // the reason in their place and says it on the field.
        if ('refused' in answer) {
            waiting.forEach((index, place) => {
                carrying[index] = answer.refused[place];
            });
        } else {
            const arrived = await sendAll(
                sending,
                answer.uploads,
                onProgress,
                signal,
            );

            waiting.forEach((index, place) => {
                const { receipt } = answer.uploads[place];

                if (arrived.files.has(place)) {
                    carrying[index] = receipt;

                    // Kept even when another did not arrive: it is in R2, and the
                    // form is likely to be sent again.
                    if (reuse) {
                        receipts.set(names[index], { receipt, at: Date.now() });
                    }
                }
            });

            if (arrived.files.size < sending.length) {
                stopIfLeft(signal);

                if (!(arrived.failure instanceof ConnectionLost)) {
                    turnedAwayAt = Date.now();
                }

                return form;
            }
        }
    }

    const carried = new FormData();
    let next = 0;

    for (const [name, value] of fields) {
        carried.append(name, isFile(value) ? carrying[next++]! : value);
    }

    return carried;
}

type Answer =
    | { uploads: Address[] }
    /** In the place of each file, why the form would not take them. */
    | { refused: string[] };

/**
 * An address for each file, or why the form would refuse them; null when this
 * form's files go another way.
 */
async function addressesFor(
    files: File[],
    to: Destination,
    signal: AbortSignal | undefined,
): Promise<Answer | null> {
    try {
        const response = await fetch(askForAddresses.url(), {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({
                for: to.url,
                method: to.method.toUpperCase(),
                files: files.map((file) => ({
                    name: file.name || 'file',
                    type: file.type,
                    size: file.size,
                })),
            }),
        });

        if (!response.ok) {
            return null;
        }

        const answer = (await response.json()) as {
            direct: boolean;
            uploads?: Address[];
            refused?: string[];
        };

        if (answer.direct && answer.uploads?.length === files.length) {
            return { uploads: answer.uploads };
        }

        return answer.refused?.length === files.length
            ? { refused: answer.refused }
            : null;
    } catch {
        return null;
    }
}

/**
 * Every file to its address. Says which arrived, and what stopped the others:
 * as soon as one cannot be sent the rest are stopped, because the whole form then
 * goes another way.
 */
async function sendAll(
    files: File[],
    addresses: Address[],
    onProgress: Options['onProgress'],
    signal: AbortSignal | undefined,
): Promise<{ files: Set<number>; failure: unknown }> {
    const stop = new AbortController();
    const leave = () => stop.abort();
    const arrived = new Set<number>();
    const sent = files.map(() => 0);
    const total = files.reduce((sum, file) => sum + file.size, 0);
    let failure: unknown = null;

    const once = (index: number) =>
        put(addresses[index], files[index], stop.signal, (bytes) => {
            if (!stop.signal.aborted) {
                sent[index] = bytes;
                onProgress?.(
                    sent.reduce((sum, value) => sum + value, 0),
                    total,
                );
            }
        });

    const send = async (index: number) => {
        try {
            await once(index).catch(async (dropped: unknown) => {
                if (
                    !(dropped instanceof ConnectionLost) ||
                    stop.signal.aborted
                ) {
                    throw dropped;
                }

                // Once more, when there is a connection to send it over.
                await online(stop.signal);

                return once(index);
            });

            arrived.add(index);
        } catch (reason) {
            failure ??= reason;
            stop.abort();
        }
    };

    signal?.addEventListener('abort', leave, { once: true });

    // One that was stopped while still in line has nothing to say of its own.
    await Promise.allSettled(
        files.map((_file, index) => inTurn(stop.signal, () => send(index))),
    );

    signal?.removeEventListener('abort', leave);

    return { files: arrived, failure };
}

/** How many files are on their way, and who is waiting for one to finish. */
let underway = 0;
const queue: (() => void)[] = [];

/**
 * Does it when fewer than {@link AT_ONCE} are being done. A browser opens only a
 * few connections to one place, so a file started before it can have one would
 * look as if nobody answered.
 */
async function inTurn(
    signal: AbortSignal,
    work: () => Promise<void>,
): Promise<void> {
    if (signal.aborted) {
        throw new Error('Stopped');
    }

    if (underway >= AT_ONCE) {
        // Handed the place of one that finished, or stopped while still in line.
        await new Promise<void>((go, leave) => {
            const turn = () => {
                signal.removeEventListener('abort', stopped);
                go();
            };
            const stopped = () => {
                queue.splice(queue.indexOf(turn), 1);
                leave(new Error('Stopped'));
            };

            queue.push(turn);
            signal.addEventListener('abort', stopped, { once: true });
        });
    } else {
        underway++;
    }

    try {
        await work();
    } finally {
        const next = queue.shift();

        if (next) {
            next();
        } else {
            underway--;
        }
    }
}

/** Waits a moment for a lost connection to come back; a phone changes networks in seconds. */
function online(signal: AbortSignal): Promise<void> {
    if (navigator.onLine) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        const go = () => {
            clearTimeout(wait);
            window.removeEventListener('online', go);
            signal.removeEventListener('abort', go);
            resolve();
        };
        const wait = setTimeout(go, BACK_ONLINE_MS);

        window.addEventListener('online', go);
        signal.addEventListener('abort', go, { once: true });
    });
}

/** One file to its address. XHR, because `fetch` cannot say how far it is. */
function put(
    address: Address,
    file: File,
    signal: AbortSignal,
    onProgress: (bytes: number) => void,
): Promise<void> {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        const stop = () => request.abort();

        // A network that drops what is sent to R2 answers nothing at all.
        let silence = setTimeout(stop, SILENCE_MS);
        let sent = 0;

        const finish = (settle: () => void) => () => {
            clearTimeout(silence);
            signal.removeEventListener('abort', stop);
            settle();
        };

        request.open('PUT', address.url);
        Object.entries(address.headers).forEach(([name, value]) =>
            request.setRequestHeader(name, value),
        );
        request.upload.onprogress = (event) => {
            clearTimeout(silence);
            silence = setTimeout(stop, STALL_MS);
            sent = event.loaded;
            onProgress(event.loaded);
        };
        request.onload = finish(() => {
            if (request.status >= 200 && request.status < 300) {
                onProgress(file.size);
                resolve();
            } else {
                reject(new Error(`R2 answered ${request.status}`));
            }
        });
        // Gone with part of the file on its way, or with no network at all: the
        // connection. Before a byte, or once all of it was sent: R2 said no, in a
        // way the browser may not read.
        request.onerror = finish(() =>
            reject(
                !navigator.onLine || (sent > 0 && sent < file.size)
                    ? new ConnectionLost()
                    : new Error('R2 could not be reached'),
            ),
        );
        request.onabort = finish(() => reject(new Error('Stopped')));
        signal.addEventListener('abort', stop, { once: true });
        request.send(file);
    });
}
