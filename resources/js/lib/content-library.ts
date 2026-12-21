import { xsrfToken } from '@/lib/xsrf';
import type {
    ContentCounts,
    ContentGroup,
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

export const dateLabel = (date: Date | string, locale: string): string =>
    new Date(date).toLocaleDateString(locale, { dateStyle: 'medium' });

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
