import { useCallback, useRef, useState } from 'react';
import { askServer } from '@/lib/content-library';
import type { ContentPage, ContentRow } from '@/types/content-library';

/**
 * One product's content, a page at a time. The first page comes with the screen;
 * another type, or more, is asked for in place.
 */
export function useContentPage<
    TRow extends ContentRow,
    TPage extends ContentPage<TRow, unknown>,
>({
    url,
    initial,
}: {
    /** The address of a page, for a group and a page number. */
    url: (query: Record<string, string | number>) => string;
    initial: TPage;
}) {
    const [group, setGroup] = useState('');
    const [page, setPage] = useState(initial);
    const [failed, setFailed] = useState(false);
    const [loading, setLoading] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    // Only the last one asked for is shown.
    const wanted = useRef(0);

    const load = async (of: string) => {
        const turn = ++wanted.current;
        setFailed(false);
        setLoading(true);

        try {
            const answer = await askServer<TPage>(url({ group: of }));

            if (turn === wanted.current) {
                setPage(answer);
            }
        } catch {
            if (turn === wanted.current) {
                setFailed(true);
            }
        } finally {
            if (turn === wanted.current) {
                setLoading(false);
            }
        }
    };

    const more = async () => {
        if (page.next === null || loadingMore) {
            return;
        }

        const turn = wanted.current;
        setLoadingMore(true);

        try {
            const answer = await askServer<TPage>(
                url({ group, page: page.next }),
            );

            if (turn === wanted.current) {
                const have = new Set(page.data.map((row) => row.id));
                setPage({
                    ...answer,
                    releases: { ...page.releases, ...answer.releases },
                    data: [
                        ...page.data,
                        ...answer.data.filter((row) => !have.has(row.id)),
                    ],
                });
            }
        } catch {
            // The button is there to be pressed again.
        } finally {
            setLoadingMore(false);
        }
    };

    const change = useCallback(
        (id: string, values: Partial<TRow>) =>
            setPage((now) => ({
                ...now,
                data: now.data.map((row) =>
                    row.id === id ? { ...row, ...values } : row,
                ),
            })),
        [],
    );

    return {
        page,
        group,
        failed,
        loading,
        loadingMore,
        choose: (next: string) => {
            setGroup(next);
            void load(next);
        },
        more,
        change,
        reload: () => load(group),
    };
}
