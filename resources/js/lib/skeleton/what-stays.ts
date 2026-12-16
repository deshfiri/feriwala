import type { Trace } from '@/lib/skeleton/trace';

/**
 * A menu or a heading that is the same on the page being left and on the one
 * being opened, marked `data-stays="settings-menu"` on both. Nothing about it is
 * loading, so it is never turned to bars: it flashed, on every press of the very
 * menu somebody was using (2026-12-17).
 *
 * One that belongs to something -- a website's heading, with its name and logo --
 * says whose it is in `data-stays-for`, part of the address of every page it is the
 * same on. Opening another website's page, it does not stay.
 */
const STAYS = / data-stays="([a-z-]+)"/;

const real = (page: ParentNode, name: string, opening: string) => {
    const found = page.querySelector<HTMLElement>(`[data-stays="${name}"]`);

    return found && opening.includes(found.dataset.staysFor ?? '')
        ? found
        : null;
};

/** Whether the screen being opened keeps something this one shows now. */
export function keepsSomething(
    trace: Trace,
    page: ParentNode,
    opening: string,
): boolean {
    return trace.heads.some((head) => {
        const name = STAYS.exec(head)?.[1];

        return name !== undefined && real(page, name, opening) !== null;
    });
}

/**
 * In a skeleton just drawn, each thing that stays is the real one again, as it
 * looks now, with the entry that was pressed lit.
 */
export function putBackWhatStays(
    skeleton: HTMLElement,
    page: ParentNode,
    opening: string,
): void {
    skeleton.querySelectorAll<HTMLElement>('[data-stays]').forEach((bars) => {
        const shown = real(page, bars.dataset.stays ?? '', opening);

        if (!shown) {
            return;
        }

        const same = shown.cloneNode(true) as HTMLElement;

        // One of each on a page: a label or a script must still find the real one.
        same.removeAttribute('id');
        same.querySelectorAll('[id]').forEach((part) =>
            part.removeAttribute('id'),
        );
        same.setAttribute('data-kept', '');
        light(same, opening);
        bars.replaceWith(same);
        same.scrollLeft = shown.scrollLeft;
        same.scrollTop = shown.scrollTop;
    });
}

/**
 * Entries of one menu differ in nothing but whether they are the current one, so
 * lighting another is giving it the classes of the one lit now, and the reverse.
 */
function light(menu: HTMLElement, opening: string): void {
    const now = menu.querySelector<HTMLAnchorElement>('a[aria-current]');
    const next = Array.from(
        menu.querySelectorAll<HTMLAnchorElement>('a[href]'),
    ).find((link) => link.pathname === opening);

    if (!now || !next || now === next) {
        return;
    }

    [now.className, next.className] = [next.className, now.className];
    next.setAttribute('aria-current', 'page');
    now.removeAttribute('aria-current');
}
