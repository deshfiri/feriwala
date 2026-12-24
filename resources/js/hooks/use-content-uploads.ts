import { useCallback, useEffect, useRef, useState } from 'react';
import { Refused, kindOf } from '@/lib/content-library';
import { thumbnailOf } from '@/lib/content-thumbnail';
import { dropSending, uploadContentFile } from '@/lib/content-upload';
import type {
    ContentKind,
    ContentTypes,
    UploadLimits,
} from '@/types/content-library';

/** What the toolbar adds. */
export type BlockKind = 'text' | 'image' | 'video' | 'link';

/** One block of the release being put together. */
export type Entry = {
    key: string;
    /** Set once it is in a saved draft. */
    id?: string;
    kind: ContentKind;
    type: string;
    /** The file on this computer, until the page is left. */
    file?: File;
    name: string;
    mime: string;
    size: number;
    file_id?: string;
    thumbnail_id?: string | null;
    /** Something to look at: on this computer, or where it is kept. */
    source?: string;
    picture?: string;
    body?: string;
    link?: string;
    label?: string;
    description?: string;
    alt?: string;
    /** A video or a picture that is a link to one, not a file. */
    linked?: boolean;
    /** `empty` until a picture or video is chosen for it. */
    state: 'empty' | 'waiting' | 'uploading' | 'ready' | 'failed';
    sent: number;
    error?: string;
    /** The name of the item that already holds the same file. */
    same_as?: string | null;
};

/** Files sent at the same time; the parts of a large one are counted within it. */
const AT_ONCE = 3;

/** The endings a browser may not know the type of. */
const BY_ENDING: Record<string, string> = {
    mp4: 'video/mp4',
    m4v: 'video/x-m4v',
    mov: 'video/quicktime',
    webm: 'video/webm',
    ogv: 'video/ogg',
    mkv: 'video/x-matroska',
    avi: 'video/x-msvideo',
    wmv: 'video/x-ms-wmv',
    '3gp': 'video/3gpp',
    '3g2': 'video/3gpp2',
    mpg: 'video/mpeg',
    mpeg: 'video/mpeg',
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
    png: 'image/png',
    webp: 'image/webp',
    gif: 'image/gif',
    avif: 'image/avif',
    heic: 'image/heic',
    heif: 'image/heif',
    bmp: 'image/bmp',
    tif: 'image/tiff',
    tiff: 'image/tiff',
    pdf: 'application/pdf',
    doc: 'application/msword',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xls: 'application/vnd.ms-excel',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
};

const newKey = () => Math.random().toString(36).slice(2, 12);

const KNOWN = new Set(Object.values(BY_ENDING));

/**
 * What a file is, by what the browser says and else by its ending: browsers have
 * names of their own for some kinds (`video/avi`), or none at all.
 */
export function mimeOf(file: File): string {
    return KNOWN.has(file.type)
        ? file.type
        : (BY_ENDING[file.name.split('.').pop()?.toLowerCase() ?? ''] ??
              file.type);
}

/** What the file chooser offers for a kind: endings too, for kinds a computer has no name for. */
export function acceptFor(kind: 'image' | 'video', accepts: string[]): string {
    return [
        ...accepts.filter((mime) => mime.startsWith(`${kind}/`)),
        ...Object.entries(BY_ENDING)
            .filter(
                ([, mime]) =>
                    mime.startsWith(`${kind}/`) && accepts.includes(mime),
            )
            .map(([ending]) => `.${ending}`),
    ].join(',');
}

/**
 * What it is probably for. A picture is a product image unless its own name says
 * poster or banner: the format alone cannot tell them apart.
 */
export function suggestType(
    kind: ContentKind,
    name: string,
    types: ContentTypes,
): string {
    if (kind === 'image' && /poster|banner|flyer|পোস্টার|ব্যানার/i.test(name)) {
        return 'product_poster';
    }

    if (kind === 'video' && /promo|advert|campaign/i.test(name)) {
        return 'promotional_video';
    }

    return types[kind][0];
}

const isSame = (entry: Entry, file: File) =>
    entry.name === file.name &&
    entry.size === file.size &&
    (entry.file === undefined || entry.file.lastModified === file.lastModified);

/**
 * The files, texts and links of a release being put together. A file is sent as
 * soon as it is chosen, a few at a time and each on its own, so one that fails
 * holds nothing back and publishing has nothing left to send.
 */
export function useContentUploads({
    initial,
    product,
    limits,
    types,
    failedMessage,
}: {
    initial: Entry[];
    product: string | null;
    limits: UploadLimits;
    types: ContentTypes;
    failedMessage: string;
}) {
    const [entries, setEntries] = useState<Entry[]>(initial);
    const sending = useRef(new Map<string, AbortController>());
    const addresses = useRef(new Map<string, string[]>());
    const now = useRef({ product, limits, failedMessage });
    const list = useRef(entries);

    useEffect(() => {
        now.current = { product, limits, failedMessage };
        list.current = entries;
    });

    const change = useCallback(
        (key: string, values: Partial<Entry>) =>
            setEntries((all) =>
                all.map((entry) =>
                    entry.key === key ? { ...entry, ...values } : entry,
                ),
            ),
        [],
    );

    const send = useCallback(
        async (entry: Entry) => {
            const file = entry.file;

            if (file === undefined) {
                return;
            }

            const stop = new AbortController();
            sending.current.set(entry.key, stop);

            try {
                const small = await thumbnailOf(file);

                if (small !== null && !stop.signal.aborted) {
                    const picture = URL.createObjectURL(small);
                    addresses.current.get(entry.key)?.push(picture);
                    change(entry.key, { picture });
                }

                const kept = await uploadContentFile(file, {
                    product: now.current.product,
                    thumbnail: small,
                    partsFrom: now.current.limits.parts_from_bytes,
                    onProgress: (sent) =>
                        !stop.signal.aborted && change(entry.key, { sent }),
                    signal: stop.signal,
                });

                if (stop.signal.aborted) {
                    return;
                }

                change(entry.key, {
                    state: 'ready',
                    sent: file.size,
                    size: kept.size,
                    mime: kept.mime,
                    file_id: kept.id,
                    thumbnail_id: kept.thumbnail_id,
                    same_as: kept.same_as,
                    error: undefined,
                });
            } catch (failure) {
                if (!stop.signal.aborted) {
                    change(entry.key, {
                        state: 'failed',
                        error:
                            (failure instanceof Refused && failure.message) ||
                            now.current.failedMessage,
                    });
                }
            } finally {
                // Not when another file was put in its place meanwhile.
                if (sending.current.get(entry.key) === stop) {
                    sending.current.delete(entry.key);
                }
            }
        },
        [change],
    );

    // As one is done the next in line begins.
    useEffect(() => {
        const free = AT_ONCE - sending.current.size;
        const next = entries
            .filter(
                (entry) =>
                    entry.state === 'waiting' &&
                    !sending.current.has(entry.key),
            )
            .slice(0, Math.max(0, free));

        if (next.length === 0) {
            return;
        }

        const keys = new Set(next.map((entry) => entry.key));
        setEntries((all) =>
            all.map((entry) =>
                keys.has(entry.key)
                    ? { ...entry, state: 'uploading', sent: 0 }
                    : entry,
            ),
        );
        next.forEach((entry) => void send(entry));
    }, [entries, send]);

    // Left the page: nothing more is sent. Parts that arrived stay for next time.
    useEffect(() => {
        const underway = sending.current;
        const made = addresses.current;

        return () => {
            underway.forEach((stop) => stop.abort());
            made.forEach((urls) =>
                urls.forEach((url) => URL.revokeObjectURL(url)),
            );
        };
    }, []);

    /** A block with nothing in it yet. */
    const addBlock = useCallback(
        (kind: BlockKind) =>
            setEntries((all) => [
                ...all,
                {
                    key: newKey(),
                    kind,
                    type: types[kind][0],
                    name: '',
                    mime: '',
                    size: 0,
                    // Most videos are a link; a file is one press away.
                    linked: kind === 'video',
                    state:
                        kind === 'image' || kind === 'video'
                            ? 'empty'
                            : 'ready',
                    sent: 0,
                },
            ]),
        [types],
    );

    /**
     * Files chosen in a block: the first that fits is the block's own, and each
     * other gets a block after it. What staff said the block is for holds for all
     * of them. Answers what was left out and why.
     */
    const putFiles = useCallback(
        (
            into: string,
            files: File[],
        ): { twice: number; format: string[]; large: string[] } => {
            const left = {
                twice: 0,
                format: [] as string[],
                large: [] as string[],
            };
            const place = list.current.findIndex((entry) => entry.key === into);
            const block = list.current[place];

            if (block === undefined) {
                return left;
            }

            const all = [...list.current];
            const chosen = block.type !== types[block.kind][0];
            let filled = false;
            let after = place;

            for (const file of files) {
                const mime = mimeOf(file);
                const kind = kindOf(mime);

                if (
                    !limits.accepts.includes(mime) ||
                    file.size === 0 ||
                    kind === 'document'
                ) {
                    left.format.push(file.name);
                } else if (file.size > limits.max_bytes) {
                    left.large.push(file.name);
                } else if (all.some((entry) => isSame(entry, file))) {
                    left.twice++;
                } else {
                    const own = !filled && kind === block.kind;
                    const key = own ? block.key : newKey();
                    const source = URL.createObjectURL(file);

                    if (own) {
                        // Another file in its place: the one on its way is not wanted.
                        sending.current.get(key)?.abort();
                        sending.current.delete(key);
                        addresses.current
                            .get(key)
                            ?.forEach((url) => URL.revokeObjectURL(url));
                    }

                    addresses.current.set(key, [source]);

                    const entry: Entry = {
                        ...(own ? block : {}),
                        key,
                        kind,
                        type:
                            chosen && kind === block.kind
                                ? block.type
                                : suggestType(kind, file.name, types),
                        file,
                        name: file.name,
                        mime,
                        size: file.size,
                        source,
                        picture: undefined,
                        file_id: undefined,
                        thumbnail_id: undefined,
                        same_as: undefined,
                        error: undefined,
                        linked: false,
                        state: 'waiting',
                        sent: 0,
                    };

                    if (own) {
                        filled = true;
                        all[place] = entry;
                    } else {
                        all.splice(++after, 0, entry);
                    }
                }
            }

            list.current = all;
            setEntries(all);

            return left;
        },
        [limits, types],
    );

    const remove = useCallback((keys: string[]) => {
        for (const key of keys) {
            const entry = list.current.find((one) => one.key === key);

            if (sending.current.has(key)) {
                sending.current.get(key)?.abort();
                sending.current.delete(key);
            }

            if (entry?.file !== undefined && entry.state !== 'ready') {
                dropSending(entry.file);
            }

            addresses.current
                .get(key)
                ?.forEach((url) => URL.revokeObjectURL(url));
            addresses.current.delete(key);
        }

        setEntries((all) => all.filter((entry) => !keys.includes(entry.key)));
    }, []);

    const retry = useCallback(
        (keys?: string[]) =>
            setEntries((all) =>
                all.map((entry) =>
                    entry.state === 'failed' &&
                    (keys === undefined || keys.includes(entry.key))
                        ? { ...entry, state: 'waiting', error: undefined }
                        : entry,
                ),
            ),
        [],
    );

    /** Puts one where another stands. */
    const move = useCallback((key: string, to: number) => {
        setEntries((all) => {
            const from = all.findIndex((entry) => entry.key === key);
            const place = Math.min(all.length - 1, Math.max(0, to));

            if (from === -1 || from === place) {
                return all;
            }

            const next = [...all];
            next.splice(place, 0, ...next.splice(from, 1));

            return next;
        });
    }, []);

    return { entries, addBlock, putFiles, change, remove, retry, move };
}

/** What it is released as: a video is a video, a link to one too; so is a picture (D123). */
export const typeOf = (entry: Entry): string =>
    entry.linked && entry.type === 'other'
        ? entry.kind === 'image'
            ? 'product_image'
            : 'product_video'
        : entry.type;

export function isAddress(value: string | undefined): boolean {
    try {
        return ['http:', 'https:'].includes(
            new URL((value ?? '').trim()).protocol,
        );
    } catch {
        return false;
    }
}

/** Whether there is something in it to publish, or on its way. */
export function isFilled(entry: Entry): boolean {
    if (entry.kind === 'text') {
        return (entry.body ?? '').trim() !== '';
    }

    return entry.kind === 'link' || entry.linked
        ? isAddress(entry.link)
        : entry.state !== 'empty';
}
