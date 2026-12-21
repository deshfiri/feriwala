import { xsrfToken } from '@/lib/xsrf';
import type {
    ContentCounts,
    ContentGroup,
    ContentKind,
    ContentPreview,
} from '@/types/content-library';

/** The order groups are named in, everywhere. */
export const CONTENT_GROUPS: ContentGroup[] = [
    'videos',
    'posters',
    'images',
    'ad_copies',
    'descriptions',
    'documents',
    'links',
    'other',
];

type Translate = (
    key: string,
    replacements?: Record<string, string | number>,
) => string;

/** "42 MB", "820 KB": as people say it, one decimal only while it says something. */
export function formatBytes(bytes: number): string {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let size = bytes;
    let unit = 0;

    while (size >= 1000 && unit < units.length - 1) {
        size /= 1024;
        unit++;
    }

    const shown =
        unit > 0 && size < 100 ? Math.round(size * 10) / 10 : Math.round(size);

    return `${shown} ${units[unit]}`;
}

/** "5 videos · 8 posters". */
export function countsLine(counts: ContentCounts, t: Translate): string {
    return CONTENT_GROUPS.filter((group) => (counts[group] ?? 0) > 0)
        .map((group) =>
            t(`content_library.counted.${group}`, {
                count: counts[group] ?? 0,
            }),
        )
        .join(' · ');
}

export const totalOf = (counts: ContentCounts): number =>
    Object.values(counts).reduce((sum, count) => sum + (count ?? 0), 0);

/** 1 is 01, and 100 is 100. */
export const serialOf = (serial: number): string =>
    String(serial).padStart(2, '0');

/**
 * What each item will be called when it is published: its type, and the number
 * after the last one the product has of that type. Only a preview: the server
 * gives the numbers, when the items are really published.
 */
export function namesFor(
    types: string[],
    last: Record<string, number>,
    t: Translate,
): string[] {
    const reached: Record<string, number> = { ...last };

    return types.map((type) => {
        reached[type] = (reached[type] ?? 0) + 1;

        return `${t(`content_library.types.${type}`)} ${serialOf(reached[type])}`;
    });
}

/** Today, Yesterday, else the date. */
export function whenLabel(iso: string, locale: string, t: Translate): string {
    const date = new Date(iso);
    const midnight = new Date();
    midnight.setHours(0, 0, 0, 0);
    const days = Math.floor(
        (midnight.getTime() - new Date(iso).setHours(0, 0, 0, 0)) / 86_400_000,
    );

    if (days === 0) {
        return t('content_library.today');
    }

    return days === 1
        ? t('content_library.yesterday')
        : dateLabel(date, locale);
}

/** A date with its time, for when a release went out. */
export const momentLabel = (iso: string, locale: string): string =>
    new Date(iso).toLocaleString(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

export const dateLabel = (date: Date | string, locale: string): string =>
    new Date(date).toLocaleDateString(locale, { dateStyle: 'medium' });

export function kindOf(mime: string): ContentKind {
    if (mime.startsWith('video/')) {
        return 'video';
    }

    return mime.startsWith('image/') ? 'image' : 'document';
}

/** A request the server refused, in the words it gave. */
export class Refused extends Error {
    constructor(
        message: string,
        readonly status: number,
    ) {
        super(message);
    }
}

/** What an answer that is no success says is wrong: a field's reason before the general one. */
export function reasonIn(body: unknown): string | null {
    const said = body as {
        message?: string;
        errors?: Record<string, string[]>;
    } | null;

    return (
        Object.values(said?.errors ?? {})[0]?.[0] ??
        (said?.message !== undefined && said.message !== ''
            ? said.message
            : null)
    );
}

/** Asks the server for data, or tells it to do something, without leaving the page. */
export async function askServer<T>(
    url: string,
    {
        method = 'GET',
        body,
        signal,
    }: {
        method?: string;
        body?: Record<string, unknown> | FormData;
        signal?: AbortSignal;
    } = {},
): Promise<T> {
    const isForm = body instanceof FormData;

    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(method === 'GET' ? {} : { 'X-XSRF-TOKEN': xsrfToken() }),
            ...(body === undefined || isForm
                ? {}
                : { 'Content-Type': 'application/json' }),
        },
        body:
            body === undefined
                ? undefined
                : isForm
                  ? body
                  : JSON.stringify(body),
    });

    const answer: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        throw new Refused(
            response.status < 500 ? (reasonIn(answer) ?? '') : '',
            response.status,
        );
    }

    return answer as T;
}

/** Saves what is at an address. The server answers with a download, so the page stays. */
export function startDownload(url: string): void {
    const link = document.createElement('a');
    link.href = url;
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();
}

/** Where a preview comes from: the server, or a file still on this computer. */
export type LoadPreview = (id: string) => Promise<ContentPreview>;

let changed = false;

/** Something was used or changed on a product's page: the list is behind. */
export function libraryChanged(): void {
    changed = true;
}

/** Whether the list is behind, asked once: it is about to catch up. */
export function takeLibraryChanged(): boolean {
    const was = changed;
    changed = false;

    return was;
}
