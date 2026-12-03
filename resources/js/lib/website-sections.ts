import { usePage } from '@inertiajs/react';

/** The parts of the settings page, one shown at a time (`?section=`). */
export const SETTINGS_SECTIONS = [
    'design',
    'home',
    'details',
    'social',
    'notifications',
    'checkout',
] as const;

/** The parts of a website's own page, one shown at a time (`?section=`). */
export const OVERVIEW_SECTIONS = ['overview', 'billing', 'status'] as const;

export type SettingsSection = (typeof SETTINGS_SECTIONS)[number];
export type OverviewSection = (typeof OVERVIEW_SECTIONS)[number];

/** The part named in the address, or the first one. */
export function useSection<T extends string>(sections: readonly T[]): T {
    const { url } = usePage();
    const named = new URLSearchParams((url ?? '').split('?')[1] ?? '').get(
        'section',
    );

    return sections.find((section) => section === named) ?? sections[0];
}
