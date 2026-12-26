import { usePage } from '@inertiajs/react';
import { useWorkingAccount } from '@/hooks/use-working-account';
import type { NavItem } from '@/types';

/**
 * Features staff have restricted for the account being worked in (D137), as
 * every page receives them: the feature and when it ends, never the reason.
 * The server refuses a restricted feature whatever the screen shows; these
 * only let the screen say so before anyone tries.
 */
export type Restriction = { feature: string; ends_at: string | null };

/** What a restricted page is handed instead of its own data. */
export type RestrictedPageProp = Restriction | null | undefined;

export function useRestrictions(): Restriction[] {
    const account = useWorkingAccount();
    const { supplierAccount } = usePage<{
        supplierAccount?: { restrictions?: Restriction[] } | null;
    }>().props;

    return account?.restrictions ?? supplierAccount?.restrictions ?? [];
}

/** The restriction on this feature, or null when it is open. */
export function useRestriction(feature: string): Restriction | null {
    return useRestrictions().find((row) => row.feature === feature) ?? null;
}

/** The first of these features that is restricted, or null. */
export function useAnyRestriction(features: string[]): Restriction | null {
    const restrictions = useRestrictions();

    return restrictions.find((row) => features.includes(row.feature)) ?? null;
}

function urlOf(href: NavItem['href']): string {
    return typeof href === 'string' ? href : href.url;
}

/**
 * Draws the lock beside every menu entry whose page is restricted (D137). The
 * entry stays, and still opens its page, which says what is restricted.
 *
 * @param rules each address and the features that lock it
 */
export function lockRestrictedEntries(
    items: NavItem[],
    restricted: Restriction[],
    rules: Array<[string, string[]]>,
): NavItem[] {
    if (restricted.length === 0) {
        return items;
    }

    const features = new Set(restricted.map((row) => row.feature));

    const visit = (item: NavItem): NavItem => {
        // A menu holding pages is never locked itself: only the page inside
        // it that is restricted carries the lock.
        if (item.items && item.items.length > 0) {
            return { ...item, items: item.items.map(visit) };
        }

        const path = new URL(urlOf(item.href), 'http://localhost').pathname;
        const locked = rules.some(
            ([prefix, those]) =>
                (path === prefix || path.startsWith(`${prefix}/`)) &&
                those.some((feature) => features.has(feature)),
        );

        return locked ? { ...item, locked: true } : item;
    };

    return items.map(visit);
}

/**
 * When a restriction ends, as people read it: "2 Jan 2027, 3:00 PM", in
 * Banij's own time zone whatever the device is set to.
 */
export function formatRestrictionEnd(instant: string, locale: string): string {
    const text = new Date(instant).toLocaleString(
        locale === 'bn' ? 'bn-BD' : 'en-GB',
        {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            hour12: true,
            timeZone: 'Asia/Dhaka',
        },
    );

    // "5:09 PM", as Banij writes a time everywhere else.
    return text.replace(/\b(am|pm)\b/, (half) => half.toUpperCase());
}
