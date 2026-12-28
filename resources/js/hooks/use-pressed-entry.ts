import { createContext, useContext, useMemo } from 'react';
import {
    useCurrentUrl,
    type UseCurrentUrlReturn,
} from '@/hooks/use-current-url';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { toUrl } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

const pathOf = (item: NavItem) =>
    new URL(toUrl(item.href), 'http://localhost').pathname;

/** The address the panel's menus light, where it is not yet the page's own. */
export const PressedEntry = createContext<string | null>(null);

/**
 * The address of the menu entry whose page is being opened, from the press until
 * it is there; null when none is, or when it is a page no menu names. The entry
 * lights at once, as a website's own menu and the one in Settings do
 * ({@see useOpeningPath}), rather than when its page has arrived.
 */
export function usePressedEntry(
    groups: NavGroup[],
    footer: NavItem[],
): string | null {
    const opening = useOpeningPath();
    const entries = useMemo(() => {
        const leaves = (items: NavItem[]): string[] =>
            items.flatMap((item) =>
                item.items?.length ? leaves(item.items) : [pathOf(item)],
            );

        return new Set([
            ...groups.flatMap((group) => leaves(group.items)),
            ...leaves(footer),
        ]);
    }, [groups, footer]);

    return opening !== null && entries.has(opening) ? opening : null;
}

/** {@see useCurrentUrl} for the panel's menus: the entry just pressed counts. */
export function useMenuUrl(): Pick<
    UseCurrentUrlReturn,
    'isCurrentUrl' | 'isCurrentOrParentUrl'
> {
    const pressed = useContext(PressedEntry) ?? undefined;
    const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

    return {
        isCurrentUrl: (href, currentUrl = pressed, startsWith) =>
            isCurrentUrl(href, currentUrl, startsWith),
        isCurrentOrParentUrl: (href, currentUrl = pressed) =>
            isCurrentOrParentUrl(href, currentUrl),
    };
}
