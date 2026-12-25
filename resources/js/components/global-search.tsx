import { router, usePage } from '@inertiajs/react';
import {
    CornerDownRight,
    Search,
    SearchX,
    type LucideIcon,
} from 'lucide-react';
import {
    useCallback,
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { createPortal } from 'react-dom';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';
import { linesOf } from '@/lib/interface-lines';
import { matchesSearch } from '@/lib/search';
import { titleCase } from '@/lib/title-case';
import { cn, toUrl } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

/** One page found: the page, the menu it sits in, and its line of words. */
type Hit = {
    item: NavItem;
    /** The menu it sits in: its parent entry, else its section. */
    module: { title: string; icon?: LucideIcon | null };
    /**
     * A page inside a menu (All Orders under Orders), named in the regular
     * weight, or a menu's own entry (Content Library), in the medium weight.
     * The rows took the sidebar's former look as the sidebar took theirs
     * (owner, 2026-12-26).
     */
    subPage: boolean;
    description?: string;
};

const isAppleDevice =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad/.test(navigator.platform);

/**
 * The dashboard is one press away on the logo and at the top of the rail, so
 * Search leaves it out (owner, 2026-12-24: "do not show dashboard on the
 * search"), in every panel.
 */
const isDashboard = (item: NavItem) =>
    /\/dashboard\/?$/.test(
        new URL(toUrl(item.href), 'http://localhost').pathname,
    );

/**
 * Whether every word typed starts a word of a page's line: "ord" finds
 * "orders" but not "password" (2026-12-25), so a line widens the search
 * without filling it with near misses. Words are split at spaces and
 * punctuation only, so a Bangla word keeps its vowel signs.
 */
const startsWordsOf = (query: string, text: string) => {
    const typed = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const words = text.toLowerCase().split(/[\s,.&·/()-]+/);

    return (
        typed.length > 0 &&
        typed.every((part) => words.some((word) => word.startsWith(part)))
    );
};

/** How long the panel takes to go: a menu's leaving in motion.css, and a frame more. */
const PANEL_LEAVE_MS = 160;

/** Where the bar's field takes over from the phone's search icon. */
const FIELD_FROM = '(min-width: 40rem)';

/**
 * Search pages (redesigned 2026-12-24 to the owner's reference): from `sm`,
 * the bar's field is the search itself. A press or ⌘K / Ctrl K puts the caret
 * in it, and the pages it finds open in a panel just beneath it, each row the
 * page's name with one line saying what it is for and, at its end, the menu
 * it sits in. On a phone, the search icon opens the same list on a sheet from
 * the top edge, as before.
 *
 * The lines are `page_descriptions`, keyed as each page's title is keyed; the
 * search finds them by the title the menus give, so no menu has to carry
 * them. Words in a line are searched too.
 */
export default function GlobalSearch({ groups }: { groups: NavGroup[] }) {
    const { t, locale } = useTranslation();
    const page = usePage();
    const id = useId();
    const fieldRef = useRef<HTMLDivElement>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const listRef = useRef<HTMLDivElement>(null);
    const movedByKey = useRef(false);

    // The panel beneath the bar's field, and the phone's sheet.
    const [isOpen, setIsOpen] = useState(false);
    const [sheetOpen, setSheetOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [highlighted, setHighlighted] = useState(0);
    // The panel stays a moment after closing, so it can fade away rather
    // than vanish (owner, 2026-12-25: "make the search popup animation
    // smooth"); `null` once it has gone.
    const [panel, setPanel] = useState<'open' | 'closed' | null>(null);
    // The panel is built once the page has settled and then only shown and
    // hidden: built on the press, its rows took the first frame of the
    // opening, which then jumped rather than eased in.
    const [ready, setReady] = useState(false);
    const [place, setPlace] = useState<{
        top: number;
        left: number;
        width: number;
    } | null>(null);

    // Each page's line, by the title the menus give it in this language.
    const descriptions = useMemo(() => {
        const byTitle = new Map<string, string>();
        const tree = linesOf(
            page.props as Record<string, unknown>,
        ).page_descriptions;

        const walk = (node: unknown, path: string) => {
            if (typeof node === 'string') {
                const title = t(path);

                if (title !== path) {
                    byTitle.set(title, node);
                }

                return;
            }

            if (node && typeof node === 'object') {
                Object.entries(node).forEach(([key, child]) =>
                    walk(child, path === '' ? key : `${path}.${key}`),
                );
            }
        };

        walk(tree, '');

        return byTitle;
        // The lines change with the language only.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [locale]);

    const results = useMemo(() => {
        const hits: Hit[] = [];

        groups.forEach((group) => {
            const sectionMatches = matchesSearch(query, group.label);

            group.items.forEach((entry) => {
                const rows: Hit[] = [
                    {
                        item: entry,
                        module: entry.menu ?? { title: group.label },
                        subPage: Boolean(entry.menu),
                    },
                    ...(entry.items ?? []).map((child) => ({
                        item: child,
                        module: { title: entry.title, icon: entry.icon },
                        subPage: true,
                    })),
                ];

                rows.forEach((row) => {
                    if (isDashboard(row.item)) {
                        return;
                    }

                    const description = descriptions.get(row.item.title);

                    if (
                        sectionMatches ||
                        matchesSearch(query, row.item.title) ||
                        matchesSearch(query, row.module.title) ||
                        (description !== undefined &&
                            startsWordsOf(query, description))
                    ) {
                        hits.push({ ...row, description });
                    }
                });
            });
        });

        return hits;
    }, [groups, query, descriptions]);

    // Every opening starts afresh: no words of before, the list from its top.
    const startFresh = useCallback(() => {
        setQuery('');
        setHighlighted(0);

        if (listRef.current) {
            listRef.current.scrollTop = 0;
        }
    }, []);

    const open = useCallback(() => {
        startFresh();

        if (window.matchMedia(FIELD_FROM).matches) {
            setIsOpen(true);
            inputRef.current?.focus();
        } else {
            setSheetOpen(true);
        }
    }, [startFresh]);

    const close = useCallback(() => {
        setIsOpen(false);
        setSheetOpen(false);
    }, []);

    // ⌘K / Ctrl K: into the field, or out of it again.
    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            ) {
                event.preventDefault();

                if (isOpen || sheetOpen) {
                    close();
                    inputRef.current?.blur();
                } else {
                    open();
                }
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [isOpen, sheetOpen, open, close]);

    useEffect(() => {
        if (isOpen) {
            setPanel('open');

            return;
        }

        setPanel((state) => (state === 'open' ? 'closed' : state));

        // As long as motion.css gives a window to go; once it has gone, the
        // field in the bar is emptied too, out of sight of the fade.
        const gone = window.setTimeout(() => {
            setPanel((state) => (state === 'closed' ? null : state));
            startFresh();
        }, PANEL_LEAVE_MS);

        return () => window.clearTimeout(gone);
    }, [isOpen, startFresh]);

    // A press anywhere but the field and its panel closes the panel.
    useEffect(() => {
        if (!isOpen) {
            return;
        }

        const onPointer = (event: PointerEvent) => {
            const target = event.target as Node;

            if (
                !fieldRef.current?.contains(target) &&
                !panelRef.current?.contains(target)
            ) {
                setIsOpen(false);
            }
        };

        document.addEventListener('pointerdown', onPointer);

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [isOpen]);

    // The panel hangs beneath the field: as wide as it, and never narrower
    // than its rows need, nor past the screen's edges.
    useEffect(() => {
        const settle = () => setReady(true);

        if (typeof window.requestIdleCallback === 'function') {
            const idle = window.requestIdleCallback(settle, { timeout: 2000 });

            return () => window.cancelIdleCallback(idle);
        }

        const later = window.setTimeout(settle, 500);

        return () => window.clearTimeout(later);
    }, []);

    useLayoutEffect(() => {
        if (!ready && !isOpen) {
            return;
        }

        const measure = () => {
            const box = fieldRef.current?.getBoundingClientRect();

            // No field to hang from on a phone, where the sheet is used.
            if (!box || !window.matchMedia(FIELD_FROM).matches) {
                return;
            }

            const width = Math.min(
                Math.max(box.width, 448),
                window.innerWidth - 16,
            );
            const left = Math.min(
                Math.max(box.left + box.width / 2 - width / 2, 8),
                window.innerWidth - width - 8,
            );

            setPlace({ top: box.bottom + 8, left, width });
        };

        measure();
        window.addEventListener('resize', measure);

        return () => window.removeEventListener('resize', measure);
    }, [ready, isOpen]);

    // A stale highlight after the list shrinks would send Enter somewhere the
    // user cannot see; the new list starts at its top.
    useEffect(() => {
        setHighlighted(0);

        if (listRef.current) {
            listRef.current.scrollTop = 0;
        }
    }, [query]);

    // Only a move by the keyboard brings the row into view, so a row the
    // pointer rests on never scrolls out from under it.
    useEffect(() => {
        if (!movedByKey.current) {
            return;
        }

        movedByKey.current = false;
        listRef.current
            ?.querySelector(`[data-index="${highlighted}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [highlighted]);

    const visit = (item: NavItem) => {
        close();
        setQuery('');
        inputRef.current?.blur();
        router.visit(item.href);
    };

    const onKeyDown = (event: React.KeyboardEvent) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            close();
            inputRef.current?.blur();

            return;
        }

        if (results.length === 0) {
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            movedByKey.current = true;
            setIsOpen(true);
            setHighlighted((index) => (index + 1) % results.length);
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            movedByKey.current = true;
            setHighlighted(
                (index) => (index - 1 + results.length) % results.length,
            );
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            visit(results[highlighted].item);
        }
    };

    const optionId = (index: number) => `${id}-option-${index}`;
    const listId = `${id}-list`;

    const list = (
        <SearchResults
            listRef={listRef}
            listId={listId}
            label={t('nav.search.title')}
            results={results}
            highlighted={highlighted}
            optionId={optionId}
            empty={t('nav.search.no_results', { query })}
            onPick={(hit) => visit(hit.item)}
            onReach={setHighlighted}
        />
    );

    return (
        <>
            {/* On a phone, one of the app bar's round icon controls. */}
            <button
                type="button"
                onClick={open}
                aria-label={t('nav.search.open')}
                className="text-foreground/80 hover:bg-muted hover:text-foreground active:bg-muted focus-visible:ring-ring/50 flex size-10 items-center justify-center rounded-full transition-colors focus-visible:ring-2 focus-visible:outline-hidden sm:hidden"
            >
                <Search aria-hidden="true" className="size-5 shrink-0" />
            </button>

            {/*
             * From `sm`, the field itself: a soft fill on the brand's bar,
             * outlined on hover and while it is in use. As tall as the bar's
             * other controls on a tablet; from `lg`, 40px, a little taller and
             * longer than they are, inside the bar's same 56px. Longer as the
             * screen allows, never into the wallet pill: at 1280px the
             * Partner's bar has room for 20rem only.
             */}
            <div
                ref={fieldRef}
                className="relative hidden sm:block sm:w-56 md:w-72 xl:w-80 min-[90rem]:w-[25rem] 2xl:w-[28rem]"
            >
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-3 z-10 size-4 -translate-y-1/2 text-(--brand-base)"
                />
                <input
                    ref={inputRef}
                    type="text"
                    role="combobox"
                    aria-label={t('nav.search.title')}
                    aria-expanded={isOpen}
                    aria-autocomplete="list"
                    aria-controls={listId}
                    aria-activedescendant={
                        isOpen && results.length > 0
                            ? optionId(highlighted)
                            : undefined
                    }
                    value={query}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setIsOpen(true);
                    }}
                    onFocus={() => {
                        if (!isOpen) {
                            startFresh();
                        }

                        setIsOpen(true);
                    }}
                    onKeyDown={onKeyDown}
                    placeholder={t('nav.search.placeholder')}
                    data-slot="search-field"
                    className={cn(
                        // Solid, in the page's own colours, on the brand's
                        // bar (the owner's pick, 2026-12-25): a soft lift
                        // under the pointer, a white ring while in use.
                        'h-10 w-full rounded-lg border border-transparent bg-(--background) pr-3 pl-9 text-sm text-(--foreground) shadow-sm transition-[box-shadow] outline-none placeholder:text-(--muted-foreground) hover:shadow-md lg:pr-16',
                        isOpen && 'shadow-md ring-2 ring-white/70',
                    )}
                />
                <kbd
                    aria-hidden="true"
                    className="text-2xs pointer-events-none absolute top-1/2 right-2 hidden h-5 -translate-y-1/2 items-center rounded-md border border-(--border) bg-(--muted) px-1.5 font-sans leading-none font-medium text-(--muted-foreground) lg:inline-flex"
                >
                    {isAppleDevice ? '⌘K' : 'Ctrl K'}
                </kbd>
            </div>

            {/*
             * The panel, outside the bar so it keeps the page's own colours,
             * opening at the pace of the bar's menus.
             */}
            {(ready || panel) &&
                place &&
                createPortal(
                    <div
                        ref={panelRef}
                        data-slot="search-results"
                        data-state={panel ?? undefined}
                        hidden={panel === null}
                        className={cn(
                            // It grows down from beneath the field, its top
                            // edge first, and lifts away as it goes; nothing
                            // moves for someone who asks for less motion.
                            'bg-popover text-popover-foreground fixed z-50 origin-top overflow-hidden rounded-xl border shadow-xl motion-reduce:animate-none',
                            'data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-98 data-[state=open]:slide-in-from-top-1',
                            'data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-98 data-[state=closed]:slide-out-to-top-1 data-[state=closed]:fill-mode-forwards data-[state=closed]:pointer-events-none',
                        )}
                        style={{
                            top: place.top,
                            left: place.left,
                            width: place.width,
                        }}
                    >
                        {list}
                    </div>,
                    document.body,
                )}

            <Dialog open={sheetOpen} onOpenChange={setSheetOpen}>
                {/*
                 * On a phone, a sheet from the top edge across the whole
                 * screen (`data-sheet="top"`, shaped in app.css): the field
                 * stays above the keyboard, the results run down under it,
                 * and Cancel closes it as in any phone app.
                 */}
                <DialogContent
                    data-sheet="top"
                    className="top-[15%] max-w-xl translate-y-0 gap-0 overflow-hidden p-0 [&>button:last-child]:hidden"
                    onKeyDown={onKeyDown}
                >
                    <DialogTitle className="sr-only">
                        {t('nav.search.title')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t('nav.search.description')}
                    </DialogDescription>

                    <div className="border-border flex items-center gap-3 border-b px-4 pr-2">
                        <Search
                            aria-hidden="true"
                            className="text-muted-foreground size-4 shrink-0"
                        />
                        {/* 16px, so focusing it does not zoom the page. */}
                        <input
                            autoFocus
                            type="text"
                            role="combobox"
                            aria-expanded="true"
                            aria-autocomplete="list"
                            aria-controls={listId}
                            aria-activedescendant={
                                results.length > 0
                                    ? optionId(highlighted)
                                    : undefined
                            }
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('nav.search.placeholder')}
                            aria-label={t('nav.search.title')}
                            className="placeholder:text-muted-foreground h-13 min-w-0 flex-1 bg-transparent text-base outline-hidden"
                        />
                        <DialogClose asChild>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="text-brand hover:text-brand shrink-0"
                                // Enter here cancels; it must not reach the list's "open the highlighted page".
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.stopPropagation();
                                    }
                                }}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                        </DialogClose>
                    </div>

                    {list}
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * The pages found, one row each, as the owner's reference draws them: the
 * mark of a page reached from a menu, its name, its line beneath, and the
 * menu it sits in at the end, in thin rows. The row the arrow keys or the
 * pointer are on is
 * filled as the rail fills the page you are on, at once, as the rail's is.
 */
function SearchResults({
    listRef,
    listId,
    label,
    results,
    highlighted,
    optionId,
    empty,
    onPick,
    onReach,
}: {
    listRef: React.RefObject<HTMLDivElement | null>;
    listId: string;
    label: string;
    results: Hit[];
    highlighted: number;
    optionId: (index: number) => string;
    empty: string;
    onPick: (hit: Hit) => void;
    onReach: (index: number) => void;
}) {
    return (
        <div
            ref={listRef}
            className="max-h-[calc(85dvh-3.25rem-var(--safe-top))] scrollbar-thin overflow-y-auto overscroll-contain p-1.5 sm:max-h-[min(28rem,60dvh)]"
        >
            {results.length === 0 ? (
                <div className="flex flex-col items-center gap-3 px-6 py-10 text-center">
                    <span
                        aria-hidden="true"
                        className="bg-surface-subtle text-muted-foreground flex size-10 items-center justify-center rounded-xl border"
                    >
                        <SearchX className="size-4" />
                    </span>
                    <p className="text-muted-foreground text-sm text-balance">
                        {empty}
                    </p>
                </div>
            ) : (
                <div
                    id={listId}
                    role="listbox"
                    aria-label={label}
                    className="space-y-0.5"
                >
                    {results.map((hit, index) => (
                        <SearchRow
                            key={`${index}-${hit.item.title}`}
                            id={optionId(index)}
                            index={index}
                            hit={hit}
                            highlighted={index === highlighted}
                            onPick={() => onPick(hit)}
                            onReach={() => onReach(index)}
                        />
                    ))}
                </div>
            )}
        </div>
    );
}

function SearchRow({
    id,
    index,
    hit,
    highlighted,
    onPick,
    onReach,
}: {
    id: string;
    index: number;
    hit: Hit;
    highlighted: boolean;
    onPick: () => void;
    onReach: () => void;
}) {
    const ModuleIcon = hit.module.icon;

    return (
        <button
            id={id}
            type="button"
            role="option"
            aria-selected={highlighted}
            // Named by the page alone; its line and its menu are read after.
            aria-label={titleCase(hit.item.title)}
            aria-describedby={hit.description ? `${id}-about` : undefined}
            data-index={index}
            // The field keeps the focus; a press on a row must not take it.
            onMouseDown={(event) => event.preventDefault()}
            onClick={onPick}
            onMouseEnter={onReach}
            className={cn(
                // A thin row, name and line close together, a breath between
                // rows (owner, 2026-12-25).
                'text-sidebar-foreground flex h-12 w-full scroll-my-1.5 items-center gap-3 rounded-lg px-3 text-left outline-hidden',
                highlighted && 'bg-nav-active text-nav-active-foreground',
            )}
        >
            <CornerDownRight
                aria-hidden="true"
                className={cn(
                    'size-3.5 shrink-0',
                    highlighted
                        ? 'text-nav-active-foreground/80'
                        : 'text-muted-foreground/60',
                )}
            />
            <span className="min-w-0 flex-1">
                {/* The sidebar's former look: its colour, the weight of a
                    page inside a menu or of a menu's own entry, and bold
                    while highlighted. */}
                <span
                    className={cn(
                        'block truncate text-sm leading-5',
                        highlighted
                            ? 'font-semibold'
                            : hit.subPage
                              ? 'font-normal'
                              : 'font-medium',
                    )}
                >
                    {titleCase(hit.item.title)}
                </span>
                {hit.description && (
                    <span
                        id={`${id}-about`}
                        className={cn(
                            'block truncate text-xs leading-4',
                            highlighted
                                ? 'text-nav-active-foreground/85'
                                : 'text-muted-foreground',
                        )}
                    >
                        {hit.description}
                    </span>
                )}
            </span>
            <span
                data-menu=""
                className={cn(
                    // A soft fill rather than a box, so the column of menu
                    // names stays quiet.
                    'inline-flex h-6 max-w-48 shrink-0 items-center gap-1.5 rounded-md px-2 text-xs',
                    highlighted
                        ? 'bg-white text-(--nav-base)'
                        : 'bg-muted text-muted-foreground',
                )}
            >
                {ModuleIcon && (
                    <ModuleIcon aria-hidden="true" className="size-3" />
                )}
                <span className="truncate">{titleCase(hit.module.title)}</span>
            </span>
        </button>
    );
}
