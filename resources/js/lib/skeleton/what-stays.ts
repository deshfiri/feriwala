import type { Trace } from '@/lib/skeleton/trace';

/**
 * A menu or a heading that is the same on the page being left and on the one
 * being opened, marked `data-stays="settings-menu"` on both. Nothing about it is
 * loading, so it is never turned to bars: it flashed, on every press of the very
 * menu somebody was using (2026-12-17).
 */
const STAYS = / data-stays="([a-z-]+)"/;

const named = (root: ParentNode, name: string) =>
    root.querySelector<HTMLElement>(`[data-stays="${name}"]`);

/** Whether the screen being opened keeps something this one shows now. */
export function keepsSomething(trace: Trace, page: ParentNode): boolean {
    return trace.heads.some((head) => {
        const name = STAYS.exec(head)?.[1];

        return name !== undefined && named(page, name) !== null;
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
        const real = named(page, bars.dataset.stays ?? '');

        if (!real) {
            return;
        }

        const same = real.cloneNode(true) as HTMLElement;

        // One of each on a page: a label or a script must still find the real one.
        same.removeAttribute('id');
        same.querySelectorAll('[id]').forEach((part) =>
            part.removeAttribute('id'),
        );
        same.setAttribute('data-kept', '');
        light(same, opening);
        bars.replaceWith(same);
        same.scrollLeft = real.scrollLeft;
        same.scrollTop = real.scrollTop;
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
