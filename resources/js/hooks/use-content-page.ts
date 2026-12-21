import { useCallback, useEffect, useRef, useState } from 'react';
import { askServer } from '@/lib/content-library';
import type { ContentPage, ContentRow } from '@/types/content-library';

/** What was shown last, so stepping back to a list finds its rows as tall as they were. */
const seen = new Map<string, ContentPage<ContentRow>>();

/** Something changed on the server: what is remembered is no longer so. */
export function forgetContentPages(): void {
    seen.clear();
}

/**
 * One product's content, a page at a time. Asked for when its row is opened, and
 * not before; `total` is what the row says there is, so what is remembered is
 * only used while it is still all there is.
 */
export function useContentPage<TRow extends ContentRow>({
    url,
    initial,
    total,
}: {
    /** The address of a page, for a group and a page number. */
    url: (query: Record<string, string | number>) => string;
    initial?: ContentPage<TRow>;
    total: number;
}) {
    const [group, setGroup] = useState('');
    const key = url({ group });
    const [page, setPage] = useState<ContentPage<TRow> | null>(() => {
        const known = seen.get(key) as ContentPage<TRow> | undefined;

        return known !== undefined && known.total === total
            ? known
            : (initial ?? null);
    });
    const [failed, setFailed] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const address = useRef(url);
    const wanted = useRef(0);

    useEffect(() => {
        address.current = url;
    });

    useEffect(() => {
        if (page !== null) {
            seen.set(key, page as ContentPage<ContentRow>);
        }
        // `key` belongs to the page shown, not the one being asked for.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [page]);

    const load = useCallback(async (of: string) => {
        const turn = ++wanted.current;
        setFailed(false);

        try {
            const answer = await askServer<ContentPage<TRow>>(
                address.current({ group: of }),
            );

            if (turn === wanted.current) {
                setPage(answer);
            }
        } catch {
            if (turn === wanted.current) {
                setFailed(true);
            }
        }
    }, []);

    useEffect(() => {
        if (page === null) {
            void load('');
        }
        // Once, when the row opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const choose = (next: string) => {
        setGroup(next);
        void load(next);
    };

    const more = async () => {
        if (page?.next == null || loadingMore) {
            return;
        }

        const turn = wanted.current;
        setLoadingMore(true);
        setFailed(false);

        try {
            const answer = await askServer<ContentPage<TRow>>(
                url({ group, page: page.next }),
            );

            if (turn === wanted.current) {
                const have = new Set(page.data.map((row) => row.id));
                setPage({
                    ...answer,
                    data: [
                        ...page.data,
                        ...answer.data.filter((row) => !have.has(row.id)),
                    ],
                });
            }
        } catch {
            setFailed(true);
        } finally {
            setLoadingMore(false);
        }
    };

    const change = useCallback(
        (id: string, values: Partial<TRow>) =>
            setPage(
                (now) =>
                    now && {
                        ...now,
                        data: now.data.map((row) =>
                            row.id === id ? { ...row, ...values } : row,
                        ),
                    },
            ),
        [],
    );

    return {
        page,
        group,
        failed,
        loadingMore,
        choose,
        more,
        change,
        reload: () => load(group),
    };
}
