import { useEffect, useRef, useState } from 'react';

/**
 * The list a picker panel fetches: page by page, narrowed by what is typed.
 *
 * The endpoint takes `q` and `page` and answers `{ data, has_more }`. Pass null
 * when there is nothing to fetch. `extra` is read as each request leaves, for
 * what the panel has done since it opened.
 */
export function usePickerList<T>(
    url: string | null,
    extra?: () => [string, string][],
) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [items, setItems] = useState<T[] | null>(null);
    const [hasMore, setHasMore] = useState(false);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const latestExtra = useRef(extra);

    useEffect(() => {
        latestExtra.current = extra;
    });

    useEffect(() => {
        if (url === null) {
            return;
        }

        const controller = new AbortController();
        // Typing waits a moment; the first list and "Load more" do not.
        const timer = window.setTimeout(
            async () => {
                setFailed(false);
                setLoading(true);

                const params = new URLSearchParams([
                    ['q', query.trim()],
                    ['page', String(page)],
                    ...(latestExtra.current?.() ?? []),
                ]);

                try {
                    const response = await fetch(
                        `${url}?${params.toString()}`,
                        {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                            signal: controller.signal,
                        },
                    );

                    if (!response.ok) {
                        throw new Error('listing failed');
                    }

                    const body = (await response.json()) as {
                        data: T[];
                        has_more: boolean;
                    };

                    setItems((current) =>
                        page === 1
                            ? body.data
                            : [...(current ?? []), ...body.data],
                    );
                    setHasMore(body.has_more);
                    setLoading(false);
                } catch (error) {
                    if ((error as Error).name !== 'AbortError') {
                        setFailed(true);
                        setLoading(false);
                    }
                }
            },
            query === '' || page > 1 ? 0 : 300,
        );

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [query, page, url]);

    return {
        query,
        search: (next: string) => {
            setQuery(next);
            setPage(1);
        },
        items,
        setItems,
        hasMore,
        loading,
        failed,
        loadMore: () => setPage((current) => current + 1),
    };
}
