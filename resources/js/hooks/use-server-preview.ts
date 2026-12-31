import { useEffect, useRef, useState } from 'react';
import { xsrfToken } from '@/lib/xsrf';

const DEBOUNCE_MS = 250;

/**
 * A figure worked out by the server while somebody types.
 *
 * The browser never does this arithmetic (§36.1): what was typed is posted to
 * the same calculation the save uses, so what is shown is what will be stored.
 * A plain request rather than a form hook, so the values sent are always
 * exactly the ones passed in. While `body` is null the preview is null; a
 * refused or failed request sets `failed` so the screen can say so instead of
 * showing nothing. A late answer to an older request is dropped, so typing
 * quickly cannot leave a stale figure on screen.
 */
export default function useServerPreview<T>(
    url: string,
    body: Record<string, unknown> | null,
): { preview: T | null; calculating: boolean; failed: boolean } {
    const [preview, setPreview] = useState<T | null>(null);
    const [calculating, setCalculating] = useState(false);
    const [failed, setFailed] = useState(false);
    const latest = useRef(0);
    // Compared by what it says, since a new object is passed on every render.
    const typed = body === null ? null : JSON.stringify(body);

    useEffect(() => {
        const request = ++latest.current;

        setFailed(false);

        if (typed === null) {
            setCalculating(false);
            setPreview(null);

            return;
        }

        setCalculating(true);

        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: typed,
                });

                if (request !== latest.current) {
                    return;
                }

                if (!response.ok) {
                    setPreview(null);
                    setFailed(true);

                    return;
                }

                setPreview((await response.json()) as T);
            } catch {
                if (request === latest.current) {
                    setPreview(null);
                    setFailed(true);
                }
            } finally {
                if (request === latest.current) {
                    setCalculating(false);
                }
            }
        }, DEBOUNCE_MS);

        return () => window.clearTimeout(timer);
    }, [url, typed]);

    return { preview, calculating, failed };
}
