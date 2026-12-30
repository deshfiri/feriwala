import {
    useEffect,
    useLayoutEffect,
    useRef,
    type ReactNode,
    type RefObject,
} from 'react';
import { AlertCircle, type LucideIcon } from '@/components/icons';
import { EDGE_TAB, TAB_ROW, tabLook } from '@/components/tab-look';
import { useLitChoice } from '@/hooks/use-lit-choice';
import { arrive } from '@/hooks/use-page-arrival';
import { useSlidingLine } from '@/hooks/use-sliding-line';
import { cn } from '@/lib/utils';

/**
 * The tab just chosen, until its panel is there: at once, or when the server has
 * answered. That panel rises into place as a page does (owner, 2026-12-25:
 * "make the tabs switching smooth like this"); one already showing when the
 * page opens does not.
 */
let chosen: { key: string; at: number } | null = null;

/** An answer later than this is no longer what the press was for. */
const ANSWER_WINDOW_MS = 10_000;

export type SectionTabItem = {
    key: string;
    label: string;
    icon?: LucideIcon;
    /** Shows a small marker without relying on colour alone (§33.9). */
    hasError?: boolean;
};

/**
 * A horizontal tab strip for organizing a long form or detail screen into
 * named sections, built from plain buttons rather than a new dependency —
 * this application vendors shadcn's Radix-based primitives but does not
 * carry `@radix-ui/react-tabs`, and a single extra package for one widget
 * is not worth the dependency-approval round trip. Keyboard behavior
 * (roving tabindex, arrow-key navigation) follows the WAI-ARIA tabs pattern
 * by hand instead.
 *
 * Pair with {@see SectionTabPanel} for the matching `tabpanel` role.
 *
 * On a phone the strip runs the width of the page; with more tabs than fit it
 * scrolls sideways, snapping to a tab, with no scrollbar under it, and the
 * chosen tab is kept in view (mobile redesign, 2026-12-15).
 */
export default function SectionTabs({
    items,
    active,
    onChange,
    className,
}: {
    items: SectionTabItem[];
    active: string;
    onChange: (key: string) => void;
    className?: string;
}) {
    const listRef = useRef<HTMLDivElement>(null);
    // Lit from the press on, also where the server has to answer first.
    const [lit, press] = useLitChoice(active);

    useKeepInView(listRef, `[data-tab-key="${lit}"]`);
    useSlidingLine(listRef, items.map(({ key }) => key).join(), lit);

    const choose = (key: string) => {
        if (key !== active) {
            chosen = { key, at: performance.now() };
        }

        press(key);
        onChange(key);
    };

    const focusTab = (key: string) => {
        requestAnimationFrame(() => {
            listRef.current
                ?.querySelector<HTMLButtonElement>(`[data-tab-key="${key}"]`)
                ?.focus();
        });
    };

    const move = (delta: 1 | -1) => {
        const index = items.findIndex((item) => item.key === lit);
        const next =
            items[(index + delta + items.length) % items.length] ?? items[0];

        choose(next.key);
        focusTab(next.key);
    };

    return (
        <div
            ref={listRef}
            role="tablist"
            aria-orientation="horizontal"
            className={cn(
                TAB_ROW,
                'max-w-full snap-x scrollbar-none gap-1 overflow-x-auto',
                className,
            )}
        >
            {items.map((item) => {
                const isActive = item.key === lit;
                const Icon = item.icon;

                return (
                    <button
                        key={item.key}
                        type="button"
                        role="tab"
                        id={`tab-${item.key}`}
                        data-tab-key={item.key}
                        aria-selected={isActive}
                        aria-controls={`panel-${item.key}`}
                        tabIndex={isActive ? 0 : -1}
                        onClick={() => choose(item.key)}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowRight') {
                                event.preventDefault();
                                move(1);
                            } else if (event.key === 'ArrowLeft') {
                                event.preventDefault();
                                move(-1);
                            } else if (event.key === 'Home') {
                                event.preventDefault();
                                choose(items[0].key);
                                focusTab(items[0].key);
                            } else if (event.key === 'End') {
                                event.preventDefault();
                                choose(items[items.length - 1].key);
                                focusTab(items[items.length - 1].key);
                            }
                        }}
                        className={cn(
                            'focus-visible:ring-ring flex shrink-0 grow snap-start items-center justify-center gap-1.5 text-sm focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:grow-0',
                            EDGE_TAB,
                            tabLook(isActive),
                        )}
                    >
                        {Icon && <Icon className="size-4" aria-hidden="true" />}
                        {item.label}
                        {item.hasError && (
                            <AlertCircle
                                className="text-danger size-3.5"
                                aria-hidden="true"
                            />
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * One tab's content. A page whose tabs are answered by the server, or that draws
 * its tabs' content in one place, has one panel for all: `tab` and `active` are
 * then both the tab shown, and it rises each time that changes.
 *
 * `keepMounted` is for a panel whose fields belong to a form shared with
 * other tabs — hiding it with the `hidden` attribute keeps every field in
 * the DOM (and so in the submission) while only one tab's fields are shown
 * at a time. Omit it for a panel with its own independent form or state,
 * where unmounting on tab-away is cheaper and has no side effect.
 *
 * `alone` is for a page that shows no tabs to somebody with one part only: the
 * same place on the page, but no tab's panel to a screen reader.
 */
export function SectionTabPanel({
    tab,
    active,
    keepMounted = false,
    alone = false,
    className,
    children,
}: {
    tab: string;
    active: string;
    keepMounted?: boolean;
    alone?: boolean;
    className?: string;
    children: ReactNode;
}) {
    const isActive = tab === active;
    const panel = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        const press = chosen;

        if (!isActive || press?.key !== tab) {
            return;
        }

        if (performance.now() - press.at < ANSWER_WINDOW_MS) {
            arrive([panel.current]);
        }

        // Once each press, but for every panel the tab has (a form's two columns).
        queueMicrotask(() => {
            if (chosen === press) {
                chosen = null;
            }
        });
    }, [isActive, tab]);

    if (!keepMounted && !isActive) {
        return null;
    }

    return (
        <div
            ref={panel}
            {...(!alone && {
                role: 'tabpanel',
                id: `panel-${tab}`,
                'aria-labelledby': `tab-${tab}`,
            })}
            hidden={!isActive}
            className={cn('space-y-6 max-sm:space-y-4', className)}
        >
            {children}
        </div>
    );
}

/**
 * Keeps the chosen item of a row that scrolls sideways in view.
 *
 * On a phone a tab strip or a row of chips is wider than the screen, and the
 * chosen one — a tab opened from a link, a default at the far end of the row —
 * can start past the edge, where nothing shows that it is chosen. The row, and
 * only the row (never the page), scrolls just far enough to bring it in: at
 * once when the screen opens, smoothly when the choice changes. A row that
 * already shows it does not move.
 *
 * The row snaps to the start of an item, so it comes to rest on one: the
 * first whose start shows the chosen item whole, or the row's own end. It
 * looks again once the web fonts have arrived, since they change how wide
 * every item is.
 *
 * `selector` finds the chosen item inside the row; it changes with the choice.
 */
export function useKeepInView(
    rowRef: RefObject<HTMLElement | null>,
    selector: string,
) {
    const settled = useRef(false);

    useEffect(() => {
        let current = true;

        const reveal = (smoothly: boolean) => {
            const row = rowRef.current;
            const item = row?.querySelector<HTMLElement>(selector);

            if (!current || !row || !item) {
                return;
            }

            // Clear of the row's own padding, so the item does not end up
            // hard against the edge of the screen.
            const inset =
                Number.parseFloat(getComputedStyle(row).paddingLeft) || 0;
            const rowLeft = row.getBoundingClientRect().left;
            // The scroll position that would put an element first in view.
            const restingOn = (element: Element) =>
                element.getBoundingClientRect().left -
                rowLeft +
                row.scrollLeft -
                inset;

            const end = row.scrollWidth - row.clientWidth;
            const band = row.clientWidth - 2 * inset;
            const itemStart = restingOn(item);
            const itemEnd = itemStart + item.getBoundingClientRect().width;
            let target = row.scrollLeft;

            if (itemStart < row.scrollLeft - 0.5) {
                target = itemStart;
            } else if (itemEnd > row.scrollLeft + band + 0.5) {
                const least = itemEnd - band;

                target =
                    Array.from(item.parentElement?.children ?? [])
                        .map(restingOn)
                        .find((position) => position >= least - 0.5) ?? end;
            }

            target = Math.max(0, Math.min(target, end));

            if (Math.abs(target - row.scrollLeft) > 0.5) {
                row.scrollTo({
                    left: target,
                    behavior: smoothly ? 'smooth' : 'auto',
                });
            }
        };

        const opening = !settled.current;
        const reducedMotion =
            typeof window.matchMedia === 'function' &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        reveal(!opening && !reducedMotion);
        settled.current = true;

        // Not every engine has `document.fonts` (jsdom has none).
        if (
            opening &&
            'fonts' in document &&
            document.fonts.status !== 'loaded'
        ) {
            void document.fonts.ready.then(() => reveal(false));
        }

        return () => {
            current = false;
        };
    }, [rowRef, selector]);
}
