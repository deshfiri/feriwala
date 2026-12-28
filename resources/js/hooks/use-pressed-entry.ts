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
 * Entries that go by the address alone. One that says for itself whether it is
 * open (Wallet, with its top-ups and payables) says so of the page still on the
 * screen, and stayed lit beside the one pressed.
 */
const byAddress = (items: NavItem[]): NavItem[] =>
    items.map((item) => ({
        ...item,
        isActive: undefined,
        ...(item.items ? { items: byAddress(item.items) } : {}),
    }));

/**
 * The panel's menu, lit by the entry whose page is being opened, from the press
 * until it is there. `pressed` is its address: null when none is, or when it is
 * a page no menu names. The entry lights at once, as a website's own menu and
 * the one in Settings do ({@see useOpeningPath}), rather than when its page has
 * arrived.
 */
export function usePressedEntry(
    groups: NavGroup[],
    footer: NavItem[],
): { pressed: string | null; groups: NavGroup[]; footer: NavItem[] } {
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

    const pressed = opening !== null && entries.has(opening) ? opening : null;

    return useMemo(
        () =>
            pressed === null
                ? { pressed, groups, footer }
                : {
                      pressed,
                      groups: groups.map((group) => ({
                          ...group,
                          items: byAddress(group.items),
                      })),
                      footer: byAddress(footer),
                  },
        [pressed, groups, footer],
    );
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
