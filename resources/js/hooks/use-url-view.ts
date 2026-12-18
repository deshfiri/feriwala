import { router, usePage } from '@inertiajs/react';

/** An order's public id: what a drawer is opened on. */
const PUBLIC_ID = /^[0-9A-Za-z]{26}$/;

/**
 * The order open in a list's "View" drawer, kept in the address as `?view=`,
 * as staff's order list keeps it: Back from the full order, or a reload, finds
 * the drawer open as it was left. Opening and closing it replaces the address
 * rather than adding history: a drawer is not a page.
 *
 * `pattern` is what a valid value looks like; anything else is no drawer.
 */
export function useUrlView(
    pattern: RegExp = PUBLIC_ID,
): [string | null, (value: string | null) => void] {
    const { url } = usePage();
    const asked = new URL(url, 'http://localhost').searchParams.get('view');

    const open = (value: string | null) => {
        const next = new URL(window.location.href);

        if (value === null) {
            next.searchParams.delete('view');
        } else {
            next.searchParams.set('view', value);
        }

        router.replace({
            url: `${next.pathname}${next.search}`,
            preserveState: true,
            preserveScroll: true,
        });
    };

    return [asked !== null && pattern.test(asked) ? asked : null, open];
}
