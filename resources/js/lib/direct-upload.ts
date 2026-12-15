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

/** Files sent at the same time. */
const AT_ONCE = 3;

/** How long R2 may show no sign of life before the form goes the other way. */
const SILENCE_MS = 20_000;

/** The same once a file is on its way: a slow connection is let finish. */
const STALL_MS = 60_000;

/**
 * When R2 last turned this browser away. For a few minutes after it a form is
 * not made to wait for the same refusal; then R2 is asked again, because a page
 * may stay open all day and a bad moment on a phone is soon over.
 */
let turnedAwayAt = -Infinity;
const TURNED_AWAY_MS = 5 * 60 * 1000;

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

    if (files.length === 0 || Date.now() - turnedAwayAt < TURNED_AWAY_MS) {
        return form;
    }

    const names = namesOf(files);
    const carrying = names.map((name) => (reuse ? receiptOf(name) : null));
    const waiting = [...files.keys()].filter(
        (index) => carrying[index] === null,
    );

    if (waiting.length > 0) {
        const sending = waiting.map((index) => files[index]);
        const addresses = await addressesFor(sending, to, signal);

        stopIfLeft(signal);

        if (addresses === null) {
            return form;
        }

        if (!(await sendAll(sending, addresses, onProgress, signal))) {
            stopIfLeft(signal);
            turnedAwayAt = Date.now();

            return form;
        }

        waiting.forEach((index, place) => {
            const { receipt } = addresses[place];
            carrying[index] = receipt;

            if (reuse) {
                receipts.set(names[index], { receipt, at: Date.now() });
            }
        });
    }

    const carried = new FormData();
    let next = 0;

    for (const [name, value] of fields) {
        carried.append(name, isFile(value) ? carrying[next++]! : value);
    }

    return carried;
}

/** An address for each file, or null when this form's files go another way. */
async function addressesFor(
    files: File[],
    to: Destination,
    signal: AbortSignal | undefined,
): Promise<Address[] | null> {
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
        };

        return answer.direct && answer.uploads?.length === files.length
            ? answer.uploads
            : null;
    } catch {
        return null;
    }
}

/**
 * Every file to its address, a few at a time. False as soon as one could not be
 * sent: the rest are stopped, because the whole form then goes another way.
 */
async function sendAll(
    files: File[],
    addresses: Address[],
    onProgress: Options['onProgress'],
    signal: AbortSignal | undefined,
): Promise<boolean> {
    const stop = new AbortController();
    const leave = () => stop.abort();
    const sent = files.map(() => 0);
    const total = files.reduce((sum, file) => sum + file.size, 0);
    let next = 0;

    const worker = async () => {
        while (next < files.length && !stop.signal.aborted) {
            const index = next++;
            const send = () =>
                put(addresses[index], files[index], stop.signal, (bytes) => {
                    if (!stop.signal.aborted) {
                        sent[index] = bytes;
                        onProgress?.(
                            sent.reduce((sum, value) => sum + value, 0),
                            total,
                        );
                    }
                });

            await send().catch((failure) => {
                // Some of it was on its way, so R2 can be reached and the
                // connection dropped: sent once more. Otherwise R2 is closed
                // to this browser, and asking again would not open it.
                if (sent[index] === 0 || stop.signal.aborted) {
                    throw failure;
                }

                return send();
            });
        }
    };

    signal?.addEventListener('abort', leave, { once: true });

    try {
        await Promise.all(
            Array.from({ length: Math.min(AT_ONCE, files.length) }, worker),
        );

        return !stop.signal.aborted;
    } catch {
        stop.abort();

        return false;
    } finally {
        signal?.removeEventListener('abort', leave);
    }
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
        request.onerror = finish(() =>
            reject(new Error('R2 could not be reached')),
        );
        request.onabort = finish(() => reject(new Error('Stopped')));
        signal.addEventListener('abort', stop, { once: true });
        request.send(file);
    });
}
