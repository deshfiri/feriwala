import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * The address of the page being opened, from the press until it is there; null
 * when none is. A menu lights the entry that was pressed by it at once, instead
 * of when the page has arrived.
 */
export function useOpeningPath(): string | null {
    const [opening, setOpening] = useState<string | null>(null);

    useEffect(() => {
        let current: string | null = null;

        const over = () => {
            current = null;
            setOpening(null);
        };

        const offs = [
            router.on('before', (event) => {
                const { visit } = event.detail;

                if (visit.prefetch || visit.async || visit.method !== 'get') {
                    return;
                }

                current = visit.id;
                setOpening(visit.url.pathname);

                // Somebody chose to stay on a page with unsaved changes.
                queueMicrotask(() => {
                    if (event.defaultPrevented && current === visit.id) {
                        over();
                    }
                });
            }),
            router.on('finish', (event) => {
                if (event.detail.visit.id === current) {
                    over();
                }
            }),
            ...(['navigate', 'httpException', 'networkError'] as const).map(
                (name) => router.on(name, over),
            ),
        ];

        return () => offs.forEach((off) => off());
    }, []);

    return opening;
}
