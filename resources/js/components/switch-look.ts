/**
 * How every switch between a few parts of a page looks, on every panel
 * (owner, 2026-12-29): a 36px grey bar, and the open part a white pill on it.
 * Shared by a list's sections, a page's tabs and the vendor pages' links.
 */
export const SWITCH_BAR = 'bg-muted flex h-9 rounded-lg p-1';

export const switchPill = (open: boolean) =>
    `rounded-md font-medium whitespace-nowrap transition ${
        open
            ? 'bg-background text-foreground shadow-sm'
            : 'text-muted-foreground hover:text-foreground active:text-foreground'
    }`;
