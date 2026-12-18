import { Link } from '@inertiajs/react';
import type { ComponentProps, MouseEvent } from 'react';
import { followBack } from '@/lib/back-navigation';
import { toUrl } from '@/lib/utils';

/** A press the page may take over: the main button, no key held, this tab. */
function isPlainPress(event: MouseEvent): boolean {
    const target = (event.currentTarget as HTMLAnchorElement).target;

    return (
        event.button === 0 &&
        !event.metaKey &&
        !event.ctrlKey &&
        !event.shiftKey &&
        !event.altKey &&
        (!target || target === '_self')
    );
}

/**
 * The way back to the page a screen was opened from: a list, a wallet, a cart.
 *
 * It is a real link, so opening it in a new tab still opens the page it names.
 * A plain press goes back to that page as it was left — its page, filters,
 * search, tab and scroll ({@see followBack}) — rather than to its top, page
 * one, unfiltered. Takes every prop a `Link` does, and fits inside
 * `<Button asChild>` the same way.
 */
export default function BackLink({
    href,
    onClick,
    ...props
}: ComponentProps<typeof Link>) {
    return (
        <Link
            {...props}
            href={href}
            onClick={(event) => {
                onClick?.(event);

                if (
                    href !== undefined &&
                    !event.defaultPrevented &&
                    isPlainPress(event) &&
                    followBack(toUrl(href))
                ) {
                    event.preventDefault();
                }
            }}
        />
    );
}
