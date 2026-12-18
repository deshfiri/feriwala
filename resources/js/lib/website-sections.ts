import { usePage } from '@inertiajs/react';
import {
    section as adminSection,
    show as adminShow,
} from '@/routes/admin/websites';
import { section as adminSettingsSection } from '@/routes/admin/websites/settings';
import { section as overviewSection, show } from '@/routes/websites';
import { section as settingsSection } from '@/routes/websites/settings';

/** The parts of the settings page, one shown at a time (`/settings/{part}`). */
export const SETTINGS_SECTIONS = [
    'design',
    'home',
    'details',
    'social',
    'notifications',
    'checkout',
] as const;

/** The parts of a website's own page, one shown at a time. */
export const OVERVIEW_SECTIONS = ['overview', 'billing', 'status'] as const;

export type SettingsSection = (typeof SETTINGS_SECTIONS)[number];
export type OverviewSection = (typeof OVERVIEW_SECTIONS)[number];

/**
 * The word each part of a website's own page has in its address
 * (`/websites/{website}/domain-and-hosting`); the overview is the page itself.
 */
export const OVERVIEW_SLUGS: Record<
    Exclude<OverviewSection, 'overview'>,
    string
> = {
    billing: 'domain-and-hosting',
    status: 'storefront-update',
};

/**
 * The part named in the address — its last word, or the older `?section=` —
 * or the first one.
 */
export function useSection<T extends string>(sections: readonly T[]): T {
    const { url } = usePage();
    const [path, query = ''] = (url ?? '').split('?');
    const last = path.replace(/\/+$/, '').split('/').pop() ?? '';
    const fromSlug = Object.entries(OVERVIEW_SLUGS).find(
        ([, slug]) => slug === last,
    )?.[0];
    const named = [fromSlug, last, new URLSearchParams(query).get('section')];

    return sections.find((section) => named.includes(section)) ?? sections[0];
}

/** The address of a part of a website's own page. */
export function overviewUrl(website: string, part: OverviewSection): string {
    return part === 'overview'
        ? show.url(website)
        : overviewSection.url({ website, section: OVERVIEW_SLUGS[part] });
}

/** The address of a part of a website's settings, on this side's routes. */
export function settingsUrl(
    website: string,
    part: SettingsSection,
    admin = false,
): string {
    return (admin ? adminSettingsSection : settingsSection).url({
        website,
        section: part,
    });
}

/**
 * The parts of a website's page as staff see it, one shown at a time
 * (`/admin/websites/{website}/{part}`), beside the partner's own pages they
 * share. The overview is the page itself.
 */
export const ADMIN_SECTIONS = [
    'overview',
    'billing',
    'setup',
    'history',
] as const;

export type AdminSection = (typeof ADMIN_SECTIONS)[number];

/** The word each part of the staff page has in its address. */
export const ADMIN_SLUGS: Record<Exclude<AdminSection, 'overview'>, string> = {
    billing: 'domain-and-hosting',
    setup: 'store-connection',
    history: 'status-and-history',
};

/** The part of the staff page named in the address, or the overview. */
export function useAdminSection(): AdminSection {
    const { url } = usePage();
    const last =
        (url ?? '').split('?')[0].replace(/\/+$/, '').split('/').pop() ?? '';

    return (
        (Object.entries(ADMIN_SLUGS).find(([, slug]) => slug === last)?.[0] as
            | AdminSection
            | undefined) ?? 'overview'
    );
}

/** The address of a part of the staff page. */
export function adminUrl(website: string, part: AdminSection): string {
    return part === 'overview'
        ? adminShow.url(website)
        : adminSection.url({ website, section: ADMIN_SLUGS[part] });
}
