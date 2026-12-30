/**
 * How every row of tabs looks, on every panel (owner, 2026-12-31: "make it
 * line 1 for all"): plain words on a thin line, and a thicker line in the brand
 * colour under the open one. Shared by a list's sections, a page's tabs, the
 * settings menu on a narrow screen and the vendor pages' links.
 *
 * The thin line is a shadow inside the row rather than a border, so the open
 * tab's line lies on it even where the row scrolls sideways. The open tab's line
 * slides to the next one chosen: every row uses `useSlidingLine`.
 */
export const TAB_ROW = 'flex h-11.5 shadow-[inset_0_-1px_0_var(--border)]';

/** One tab. Where its line starts and ends (`after:inset-x-…`) goes with its padding. */
export const tabLook = (open: boolean) =>
    `relative font-medium whitespace-nowrap transition-colors after:absolute after:bottom-0 after:h-[3px] after:origin-left after:rounded-t-full ${
        open
            ? 'text-foreground after:bg-brand'
            : // Its own line fades in under the pointer only: fading out, the
              // orange one would stay behind as it slides away.
              'text-muted-foreground hover:text-foreground active:text-foreground hover:after:bg-border hover:after:transition-colors'
    }`;

/**
 * A tab of a row that starts at the edge of the page or of a card's content:
 * the first word and its line stand right on that edge, under the title.
 */
export const EDGE_TAB =
    'px-3 after:inset-x-3 first:pl-0 first:after:left-0 last:pr-0 last:after:right-0';
