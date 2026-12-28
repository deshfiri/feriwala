import type { ReactNode } from 'react';

/**
 * What each late section of the page on the screen last showed, for as long as
 * that page is on the screen.
 *
 * A refresh, another period or a press of the page's own menu entry sends for the
 * sections' figures again, and until they come there are none in the page. What is
 * on the screen stays then ({@see LateSection}), rather than turning back to bars.
 *
 * `page` says whose page and which: another one starts empty, so nothing of it is
 * ever shown on the next, nor to the next person signed in.
 */
let shown: { page: string; sections: Map<string, ReactNode> } | null = null;

export function keepShown(
    page: string,
    section: string,
    look: ReactNode,
): void {
    if (shown?.page !== page) {
        shown = { page, sections: new Map() };
    }

    shown.sections.set(section, look);
}

export function lastShown(page: string, section: string): ReactNode {
    return shown?.page === page ? (shown.sections.get(section) ?? null) : null;
}
