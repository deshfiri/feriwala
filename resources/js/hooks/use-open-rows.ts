import { router } from '@inertiajs/react';
import { useCallback, useState } from 'react';

/** As many as the server brings back at once for an address. */
const MOST = 5;

/**
 * Which rows of a list are open, kept in the address as `?open=a,b`, so Back or a
 * reload finds them as they were left. Opening one asks the server for nothing
 * but its content; the address changes in place, with no step added to history.
 */
export function useOpenRows(): [Set<string>, (key: string) => void] {
    const [open, setOpen] = useState(
        () =>
            new Set(
                (typeof window === 'undefined'
                    ? ''
                    : (new URLSearchParams(window.location.search).get(
                          'open',
                      ) ?? '')
                )
                    .split(',')
                    .filter(Boolean),
            ),
    );

    const toggle = useCallback(
        (key: string) => {
            const next = new Set(open);

            if (!next.delete(key)) {
                next.add(key);
            }

            setOpen(next);

            const url = new URL(window.location.href);
            // The release a notification pointed at has been seen to.
            url.searchParams.delete('release');

            if (next.size === 0) {
                url.searchParams.delete('open');
            } else {
                url.searchParams.set('open', [...next].slice(-MOST).join(','));
            }

            router.replace({
                url: `${url.pathname}${url.search}`,
                preserveState: true,
                preserveScroll: true,
            });
        },
        [open],
    );

    return [open, toggle];
}
