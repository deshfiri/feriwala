import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Which choice of a list is lit: the one pressed, from the press on, as an app
 * does it, rather than when the server has answered. The page's own choice is
 * lit again once the visit is over, whatever came of it.
 */
export function useLitChoice(
    active: string,
): [lit: string, press: (choice: string) => void] {
    const [pressed, setPressed] = useState<{
        choice: string;
        /** What the page showed then; once that changes, the page is right. */
        over: string;
    } | null>(null);

    useEffect(() => {
        if (!pressed) {
            return;
        }

        return router.on('finish', ({ detail: { visit } }) => {
            // A quicker press took this visit's place; that one is still on.
            if (
                !visit.prefetch &&
                !visit.async &&
                !visit.cancelled &&
                !visit.interrupted
            ) {
                setPressed(null);
            }
        });
    }, [pressed]);

    return [
        pressed?.over === active ? pressed.choice : active,
        (choice) => setPressed({ choice, over: active }),
    ];
}
