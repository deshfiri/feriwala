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

    // The page has moved on: what was pressed is done with, or coming back to
    // the first choice (the browser's Back) would light it again.
    if (pressed && pressed.over !== active) {
        setPressed(null);
    }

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
        // Pressing the one already open waits for nothing.
        (choice) =>
            setPressed(choice === active ? null : { choice, over: active }),
    ];
}
