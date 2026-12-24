import { router } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    CornerDownLeft,
    Search,
    SearchX,
} from 'lucide-react';
import {
    type ReactNode,
    useEffect,
    useLayoutEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';
import { matchesSearch } from '@/lib/search';
import { titleCase } from '@/lib/title-case';
import { cn } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

/** The matches in one section of the navigation, each with its place in the whole list. */
type SearchSection = {
    label: string;
    items: { item: NavItem; index: number }[];
};

/**
 * Whether this machine reports a Mac, which decides ⌘ against Ctrl in the hint.
 *
 * Read once at module scope rather than per render, and guarded for SSR where
 * there is no navigator at all.
 */
const isAppleDevice =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad/.test(navigator.platform);

/**
 * Jump to any page this person can reach, from the keyboard (§33.2).
 *
 * Deliberately a navigator, not a content search. There is no search index
 * behind the ERP yet, and a box that accepts an order number and silently
 * returns nothing is worse than no box — it teaches people the feature is
 * broken. This searches what it can actually deliver: the destinations the
 * panel hands it (`groups`), which are the same pages its rail links to —
 * Banij's own from `useNavigation`, the vendor's from its own portal.
 *
 * The matches sit under the headings of the sections they belong to, written
 * as the rail writes them, so a page is found where it is kept (polish,
 * 2026-12-15). The arrow keys still walk one list, top to bottom.
 */
export default function GlobalSearch({ groups }: { groups: NavGroup[] }) {
    const { t } = useTranslation();
    const id = useId();
    const listRef = useRef<HTMLDivElement>(null);
    // Set by the arrow keys, so the row they reach is scrolled into view; a
    // row the pointer reaches is already in view.
    const movedByKey = useRef(false);

    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [highlighted, setHighlighted] = useState(0);

    const { sections, results } = useMemo(() => {
        const found: SearchSection[] = [];
        const flat: NavItem[] = [];

        groups.forEach((group) => {
            const sectionMatches = matchesSearch(query, group.label);
            const matches = group.items
                // Children are destinations in their own right; someone
                // searching "document types" should not have to know it sits
                // under a parent entry.
                .flatMap((item) => [item, ...(item.items ?? [])])
                .filter(
                    (item) =>
                        sectionMatches || matchesSearch(query, item.title),
                );

            // A section with nothing in it shows no heading either.
            if (matches.length > 0) {
                found.push({
                    label: group.label,
                    items: matches.map((item) => ({
                        item,
                        index: flat.push(item) - 1,
                    })),
                });
            }
        });

        return { sections: found, results: flat };
    }, [groups, query]);

    // ⌘K / Ctrl+K from anywhere, the shortcut people already expect.
    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            ) {
                event.preventDefault();
                setIsOpen((open) => !open);
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, []);

    // A stale highlight after the list shrinks would send Enter somewhere the
    // user cannot see; the new list starts at its top.
    useEffect(() => {
        setHighlighted(0);

        if (listRef.current) {
            listRef.current.scrollTop = 0;
        }
    }, [query]);

    useEffect(() => {
        if (!movedByKey.current) {
            return;
        }

        movedByKey.current = false;
        listRef.current
            ?.querySelector(`[data-index="${highlighted}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [highlighted]);

    /*
     * The highlight is one block that slides from row to row under the words,
     * rather than each row fading its own fill: two rows half lit at once read
     * as lag and flicker (owner, 2026-12-24: "mouse overing and arrow working
     * not smooth laggy and glich"). It jumps without sliding when the list is
     * new: opened, or narrowed by typing.
     */
    const [mark, setMark] = useState<{
        top: number;
        height: number;
        slide: boolean;
    } | null>(null);
    const markedFor = useRef<string | null>(null);

    useLayoutEffect(() => {
        const row = isOpen
            ? listRef.current?.querySelector<HTMLElement>(
                  `[data-index="${highlighted}"]`,
              )
            : null;

        if (!row) {
            markedFor.current = null;
            setMark(null);

            return;
        }

        const slide = markedFor.current === query;
        markedFor.current = query;
        setMark({ top: row.offsetTop, height: row.offsetHeight, slide });
    }, [highlighted, query, isOpen, results.length]);

    const visit = (item: NavItem) => {
        setIsOpen(false);
        setQuery('');
        router.visit(item.href);
    };

    const onListKeyDown = (event: React.KeyboardEvent) => {
        if (results.length === 0) {
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            movedByKey.current = true;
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
            visit(results[highlighted]);
        }
    };

    const optionId = (index: number) => `${id}-option-${index}`;

    return (
        <>
            {/*
             * On a phone, one of the app bar's round icon controls. From `sm`,
             * a field, so it reads as search at a glance: white, a fine border
             * and a faint shadow, as it was before the top bar's redesign
             * (brought back 2026-12-15: "add a border like previous"). On a
             * tablet it is as tall as the bar's other controls and wide enough
             * for its whole placeholder; from `lg`, 40px, a little taller and
             * longer than the bar's other controls, inside the bar's same 56px
             * (2026-12-24). The shortcut's key shows from `lg`, where there is
             * a keyboard.
             */}
            <button
                type="button"
                onClick={() => setIsOpen(true)}
                aria-label={t('nav.search.open')}
                className={cn(
                    'text-foreground/80 hover:bg-muted hover:text-foreground max-sm:active:bg-muted flex size-10 items-center justify-center gap-2 rounded-full transition-[color,background-color,border-color,box-shadow]',
                    // A soft fill on the brand's bar, outlined on hover (2026-12-24).
                    'sm:text-muted-foreground sm:bg-muted sm:hover:border-input sm:hover:bg-muted sm:w-56 sm:justify-start sm:rounded-lg sm:border sm:border-transparent sm:px-3',
                    'focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-hidden',
                    // Longer as the screen allows, never into the wallet pill:
                    // at 1280px the Partner's bar has room for 20rem only.
                    'md:w-72 lg:h-10 lg:pr-2 xl:w-80 min-[90rem]:w-[25rem] 2xl:w-[28rem]',
                )}
            >
                <Search
                    aria-hidden="true"
                    className="size-5 shrink-0 sm:size-4"
                />
                <span className="hidden flex-1 truncate text-left text-sm sm:inline">
                    {t('nav.search.placeholder')}
                </span>
                <kbd
                    aria-hidden="true"
                    className="bg-muted text-muted-foreground text-2xs hidden h-5 shrink-0 items-center rounded-md border px-1.5 font-sans leading-none font-medium lg:inline-flex"
                >
                    {isAppleDevice ? '⌘K' : 'Ctrl K'}
                </kbd>
            </button>

            <Dialog open={isOpen} onOpenChange={setIsOpen}>
                {/*
                 * On a phone, a sheet from the top edge across the whole
                 * screen (`data-sheet="top"`, shaped in app.css): the field
                 * stays above the keyboard, the results run down under it,
                 * and Cancel closes it as in any phone app. From `sm`, the
                 * box near the top of the screen.
                 */}
                <DialogContent
                    data-sheet="top"
                    className="top-[15%] max-w-2xl translate-y-0 gap-0 overflow-hidden p-0 shadow-2xl sm:rounded-2xl [&>button:last-child]:hidden"
                    onKeyDown={onListKeyDown}
                >
                    <DialogTitle className="sr-only">
                        {t('nav.search.title')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t('nav.search.description')}
                    </DialogDescription>

                    <div className="border-border flex items-center gap-3 border-b px-5 max-sm:px-4 max-sm:pr-2">
                        <Search
                            aria-hidden="true"
                            className="text-brand size-5 shrink-0"
                        />
                        {/*
                         * 16px on a phone, so focusing it does not zoom the
                         * page. The field keeps the focus while the arrow
                         * keys move through the list, so it names the row
                         * they reach.
                         */}
                        <input
                            autoFocus
                            type="text"
                            role="combobox"
                            aria-expanded="true"
                            aria-autocomplete="list"
                            aria-controls={`${id}-list`}
                            aria-activedescendant={
                                results.length > 0
                                    ? optionId(highlighted)
                                    : undefined
                            }
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('nav.search.placeholder')}
                            aria-label={t('nav.search.title')}
                            className="placeholder:text-muted-foreground h-14 min-w-0 flex-1 bg-transparent text-base outline-hidden sm:h-15"
                        />
                        {/* The way out, as the bar's field shows its way in. */}
                        <kbd
                            aria-hidden="true"
                            className="bg-muted text-muted-foreground text-2xs hidden h-6 shrink-0 items-center rounded-md border px-2 font-sans leading-none font-medium sm:inline-flex"
                        >
                            Esc
                        </kbd>
                        <DialogClose asChild>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="text-brand hover:text-brand shrink-0 sm:hidden"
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

                    {/*
                     * As tall as the room allows: on a phone, the sheet's
                     * height less its field; from `sm`, up to 26rem.
                     */}
                    <div
                        ref={listRef}
                        className="max-h-[calc(85dvh-3.5rem-var(--safe-top))] scrollbar-thin overflow-y-auto overscroll-contain px-3 pb-3 sm:max-h-[min(28rem,60dvh)]"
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
                                    {t('nav.search.no_results', { query })}
                                </p>
                            </div>
                        ) : (
                            <div
                                id={`${id}-list`}
                                role="listbox"
                                aria-label={t('nav.search.title')}
                                className="relative"
                            >
                                {mark && (
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'bg-brand pointer-events-none absolute inset-x-0 top-0 rounded-xl ease-out motion-reduce:transition-none',
                                            mark.slide &&
                                                'transition-[transform,height] duration-150',
                                        )}
                                        style={{
                                            transform: `translateY(${mark.top}px)`,
                                            height: mark.height,
                                        }}
                                    />
                                )}
                                {sections.map((section, sectionIndex) => {
                                    const headingId = `${id}-section-${sectionIndex}`;

                                    return (
                                        <div
                                            key={`${sectionIndex}-${section.label}`}
                                            role="group"
                                            aria-labelledby={headingId}
                                            className="space-y-0.5"
                                        >
                                            {/*
                                             * The section's name, as the
                                             * rail heads it. It names the
                                             * group for a screen reader, so
                                             * it is not read again as a row.
                                             */}
                                            <div
                                                id={headingId}
                                                aria-hidden="true"
                                                className="text-muted-foreground relative truncate px-3 pt-4 pb-1.5 text-xs font-semibold"
                                            >
                                                {titleCase(section.label)}
                                            </div>

                                            {section.items.map(
                                                ({ item, index }) => (
                                                    <SearchOption
                                                        key={`${index}-${item.title}`}
                                                        id={optionId(index)}
                                                        index={index}
                                                        item={item}
                                                        highlighted={
                                                            index ===
                                                            highlighted
                                                        }
                                                        onPick={() =>
                                                            visit(item)
                                                        }
                                                        onReach={() =>
                                                            setHighlighted(
                                                                index,
                                                            )
                                                        }
                                                    />
                                                ),
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    {/*
                     * Arrow keys, Enter and Esc are for a keyboard; a phone
                     * has none. Each key as a key, its word beside it, rather
                     * than a sentence to read (2026-12-24).
                     */}
                    <div className="text-muted-foreground bg-surface-subtle border-border hidden items-center gap-5 border-t px-5 py-3 text-xs sm:flex">
                        <span className="flex items-center gap-1.5">
                            <Key>
                                <ArrowUp className="size-3" />
                            </Key>
                            <Key>
                                <ArrowDown className="size-3" />
                            </Key>
                            {t('nav.search.keys.move')}
                        </span>
                        <span className="flex items-center gap-1.5">
                            <Key>
                                <CornerDownLeft className="size-3" />
                            </Key>
                            {t('nav.search.keys.open')}
                        </span>
                        <span className="flex items-center gap-1.5">
                            <Key>Esc</Key>
                            {t('nav.search.keys.close')}
                        </span>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** A key on the keyboard, as the search window's foot names it. */
function Key({ children }: { children: ReactNode }) {
    return (
        <kbd
            aria-hidden="true"
            className="bg-card text-foreground inline-flex h-5 min-w-5 items-center justify-center rounded-md border px-1 font-sans text-2xs leading-none font-semibold shadow-xs"
        >
            {children}
        </kbd>
    );
}

/**
 * One page in the results, as the rail writes it: its icon on a small tile,
 * its name in title case. The row the arrow keys or the pointer are on is
 * filled with the brand, as the rail fills the page you are on (2026-12-24,
 * one look for "this one" everywhere), by the block that slides beneath the
 * rows, with Enter's mark at its end.
 */
function SearchOption({
    id,
    index,
    item,
    highlighted,
    onPick,
    onReach,
}: {
    id: string;
    index: number;
    item: NavItem;
    highlighted: boolean;
    onPick: () => void;
    onReach: () => void;
}) {
    return (
        <button
            id={id}
            type="button"
            role="option"
            aria-selected={highlighted}
            data-index={index}
            onClick={onPick}
            onMouseEnter={onReach}
            onFocus={onReach}
            className={cn(
                // A row the arrow keys reach keeps a little room around it;
                // the first row of a section brings its heading into view.
                // Above the sliding highlight, its words turning white as the
                // highlight arrives, at its pace.
                'text-foreground relative flex h-11 w-full scroll-my-2 items-center gap-3 rounded-xl px-2.5 text-left text-sm outline-hidden transition-colors duration-150 ease-out first-of-type:scroll-mt-9 motion-reduce:transition-none',
                'focus-visible:ring-ring/50 focus-visible:ring-2',
                highlighted && 'text-brand-foreground',
            )}
        >
            {item.icon && (
                <span
                    aria-hidden="true"
                    className={cn(
                        'flex size-8 shrink-0 items-center justify-center rounded-lg border transition-colors duration-150 ease-out motion-reduce:transition-none',
                        highlighted
                            ? 'text-brand-foreground border-transparent bg-white/20'
                            : 'bg-card text-muted-foreground',
                    )}
                >
                    <item.icon className="size-4" />
                </span>
            )}
            <span className="min-w-0 flex-1 truncate font-medium">
                {titleCase(item.title)}
            </span>
            {highlighted && (
                <CornerDownLeft
                    aria-hidden="true"
                    className="text-brand-foreground size-4 shrink-0"
                />
            )}
        </button>
    );
}
