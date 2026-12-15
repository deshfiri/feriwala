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

type Address = { url: string; receipt: string };

type Options = {
    /** Told how many bytes are in R2 so far, of how many. */
    onProgress?: (sent: number, total: number) => void;
    signal?: AbortSignal;
    /**
     * Use the receipt of a file sent before, for a form sent again after it was
     * refused ("Enter a subject"): a 20 MB video goes up once.
     */
    reuse?: boolean;
};

/** Files sent at the same time. */
const AT_ONCE = 3;

/**
 * Set once R2 has turned this browser away, for as long as the page is open: the
 * next form is not made to wait for the same refusal.
 */
let turnedAway = false;

/** Receipts of files already in R2. The server takes one for twelve hours. */
const receipts = new Map<string, { receipt: string; at: number }>();
const RECEIPT_MS = 6 * 60 * 60 * 1000;

/** A form was taken, or could not find its files: start afresh. */
export function forgetSentFiles(): void {
    receipts.clear();
}

/** The same file picked once, whichever form data it is read from. */
const identity = (file: File): string =>
    [file.name, file.size, file.type, file.lastModified].join('|');

const receiptOf = (file: File): string | null => {
    const known = receipts.get(identity(file));

    return known && Date.now() - known.at < RECEIPT_MS ? known.receipt : null;
};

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
    // Read once: each reading may hand out the same file as another object.
    const fields = [...form.entries()];
    const files = fields.map(([, value]) => value).filter(isFile);

    if (files.length === 0 || turnedAway) {
        return form;
    }

    const carrying = new Map<File, string>();

    for (const file of files) {
        const known = reuse ? receiptOf(file) : null;

        if (known !== null) {
            carrying.set(file, known);
        }
    }

    const waiting = files.filter((file) => !carrying.has(file));

    if (waiting.length > 0) {
        // A form that cannot use PATCH says in `_method` what it means.
        const method = form.get('_method');
        const addresses = await addressesFor(waiting, {
            url: to.url,
            method: typeof method === 'string' ? method : to.method,
        });

        if (addresses === null) {
            return form;
        }

        const sent = waiting.map(() => 0);
        const total = waiting.reduce((sum, file) => sum + file.size, 0);

        try {
            await eachOf(waiting, async (file, index) => {
                await put(addresses[index], file, signal, (bytes) => {
                    sent[index] = bytes;
                    onProgress?.(
                        sent.reduce((sum, value) => sum + value, 0),
                        total,
                    );
                });
                carrying.set(file, addresses[index].receipt);
            });
        } catch (failure) {
            if (signal?.aborted) {
                throw failure;
            }

            turnedAway = true;

            return form;
        }
    }

    const carried = new FormData();

    for (const [name, value] of fields) {
        const receipt = isFile(value) ? carrying.get(value) : undefined;

        carried.append(name, receipt ?? value);

        if (receipt && reuse && isFile(value)) {
            receipts.set(identity(value), { receipt, at: Date.now() });
        }
    }

    return carried;
}

/** An address for each file, or null when this form's files go another way. */
async function addressesFor(
    files: File[],
    to: Destination,
): Promise<Address[] | null> {
    try {
        const response = await fetch(askForAddresses.url(), {
            method: 'POST',
            credentials: 'same-origin',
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
                    type: typeOf(file),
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

const typeOf = (file: File): string =>
    /^[\w.+-]+\/[\w.+-]+$/.test(file.type)
        ? file.type
        : 'application/octet-stream';

/** One file to its address. XHR, because `fetch` cannot say how far it is. */
function put(
    address: Address,
    file: File,
    signal: AbortSignal | undefined,
    onProgress: (bytes: number) => void,
): Promise<void> {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        const stop = () => request.abort();

        request.open('PUT', address.url);
        request.setRequestHeader('Content-Type', typeOf(file));
        request.upload.onprogress = (event) => onProgress(event.loaded);
        request.onload = () => {
            signal?.removeEventListener('abort', stop);

            if (request.status >= 200 && request.status < 300) {
                onProgress(file.size);
                resolve();
            } else {
                reject(new Error(`R2 answered ${request.status}`));
            }
        };
        request.onerror = () => reject(new Error('R2 could not be reached'));
        request.onabort = () => reject(new Error('Stopped'));
        signal?.addEventListener('abort', stop, { once: true });
        request.send(file);
    });
}

/** Does the work for each, a few at a time; stops at the first failure. */
async function eachOf<T>(
    items: T[],
    work: (item: T, index: number) => Promise<void>,
): Promise<void> {
    let next = 0;

    const worker = async () => {
        while (next < items.length) {
            const index = next++;
            await work(items[index], index);
        }
    };

    await Promise.all(
        Array.from({ length: Math.min(AT_ONCE, items.length) }, worker),
    );
}
