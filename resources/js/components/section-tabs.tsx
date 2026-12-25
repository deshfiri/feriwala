import { AlertCircle, type LucideIcon } from 'lucide-react';
import {
    useEffect,
    useLayoutEffect,
    useRef,
    type ReactNode,
    type RefObject,
} from 'react';
import { arrive } from '@/hooks/use-page-arrival';
import { cn } from '@/lib/utils';

/**
 * When a tab was last chosen. A panel that comes into view just after rises
 * into place as a page does (owner, 2026-12-25: "make the tabs switching
 * smooth like this"); one already showing when the page opens does not.
 */
let lastSwitch = Number.NEGATIVE_INFINITY;

const SWITCH_WINDOW_MS = 500;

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
 * On a phone the strip is one row that scrolls sideways to the screen's edges,
 * snapping to a tab, with no scrollbar under it; the chosen tab is kept in
 * view (mobile redesign, 2026-12-15).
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

    useKeepInView(listRef, `[data-tab-key="${active}"]`);

    const choose = (key: string) => {
        lastSwitch = performance.now();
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
        const index = items.findIndex((item) => item.key === active);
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
                'max-sm:edge-fade-x -mx-4 flex snap-x scroll-px-4 gap-1 overflow-x-auto border-b px-4 max-lg:scrollbar-none sm:mx-0 sm:scroll-px-0 sm:px-0',
                className,
            )}
        >
            {items.map((item) => {
                const isActive = item.key === active;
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
                            'focus-visible:ring-ring/50 relative flex h-10 shrink-0 snap-start items-center gap-1.5 rounded-t-md border-b-2 px-3 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset',
                            isActive
                                ? 'border-brand text-foreground'
                                : 'text-muted-foreground hover:text-foreground hover:border-border border-transparent',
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
 * One tab's content.
 *
 * `keepMounted` is for a panel whose fields belong to a form shared with
 * other tabs — hiding it with the `hidden` attribute keeps every field in
 * the DOM (and so in the submission) while only one tab's fields are shown
 * at a time. Omit it for a panel with its own independent form or state,
 * where unmounting on tab-away is cheaper and has no side effect.
 */
export function SectionTabPanel({
    tab,
    active,
    keepMounted = false,
    className,
    children,
}: {
    tab: string;
    active: string;
    keepMounted?: boolean;
    className?: string;
    children: ReactNode;
}) {
    const isActive = tab === active;
    const panel = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        if (isActive && performance.now() - lastSwitch < SWITCH_WINDOW_MS) {
            arrive([panel.current]);
        }
    }, [isActive]);

    if (!keepMounted && !isActive) {
        return null;
    }

    return (
        <div
            ref={panel}
            role="tabpanel"
            id={`panel-${tab}`}
            aria-labelledby={`tab-${tab}`}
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
