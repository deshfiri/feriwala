import { router } from '@inertiajs/react';
import { CornerDownLeft, Search } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useNavigation } from '@/hooks/use-navigation';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { NavItem } from '@/types';

type SearchResult = {
    item: NavItem;
    group: string;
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
 * broken. This searches what it can actually deliver: the destinations in
 * `useNavigation`, which is the same list the sidebar renders.
 */
export default function GlobalSearch() {
    const { t } = useTranslation();
    const { searchGroups } = useNavigation();

    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [highlighted, setHighlighted] = useState(0);

    const results = useMemo<SearchResult[]>(() => {
        const destinations = searchGroups.flatMap((group) =>
            group.items.flatMap((item) => [
                { item, group: group.label },
                // Children are destinations in their own right; someone
                // searching "document types" should not have to know it sits
                // under a parent entry.
                ...(item.items ?? []).map((child) => ({
                    item: child,
                    group: group.label,
                })),
            ]),
        );

        const needle = query.trim().toLowerCase();

        if (needle === '') {
            return destinations;
        }

        return destinations.filter(
            ({ item, group }) =>
                item.title.toLowerCase().includes(needle) ||
                group.toLowerCase().includes(needle),
        );
    }, [searchGroups, query]);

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
    // user cannot see.
    useEffect(() => {
        setHighlighted(0);
    }, [query]);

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
            setHighlighted((index) => (index + 1) % results.length);
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHighlighted(
                (index) => (index - 1 + results.length) % results.length,
            );
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            visit(results[highlighted].item);
        }
    };

    return (
        <>
            {/*
             * On a phone, one of the app bar's round icon controls. From `sm`,
             * a field, so it reads as search at a glance: white, a fine border
             * and a faint shadow, as it was before the top bar's redesign
             * (brought back 2026-12-15: "add a border like previous"). On a
             * tablet it is as tall as the bar's other controls and wide enough
             * for its whole placeholder; from `lg`, the computer's 36px. The
             * shortcut's key shows from `lg`, where there is a keyboard.
             */}
            <button
                type="button"
                onClick={() => setIsOpen(true)}
                aria-label={t('nav.search.open')}
                className={cn(
                    'text-foreground/80 hover:bg-muted hover:text-foreground max-sm:active:bg-muted flex size-10 items-center justify-center gap-2 rounded-full transition-colors',
                    'sm:text-muted-foreground sm:bg-card sm:hover:border-input sm:hover:bg-card sm:w-56 sm:justify-start sm:rounded-lg sm:border sm:px-3 sm:shadow-xs',
                    'focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-hidden',
                    'md:w-64 lg:h-9.5 lg:pr-1.5 xl:w-80 2xl:w-96',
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
                    className="bg-surface-subtle text-muted-foreground text-2xs hidden rounded border px-1.5 font-sans font-medium lg:inline"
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
                    className="top-[15%] max-w-xl translate-y-0 gap-0 overflow-hidden p-0 [&>button:last-child]:hidden"
                    onKeyDown={onListKeyDown}
                >
                    <DialogTitle className="sr-only">
                        {t('nav.search.title')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t('nav.search.description')}
                    </DialogDescription>

                    <div className="border-border flex items-center gap-3 border-b px-4 max-sm:pr-2">
                        <Search
                            aria-hidden="true"
                            className="text-muted-foreground size-4 shrink-0"
                        />
                        {/* 16px on a phone, so focusing it does not zoom the page. */}
                        <input
                            autoFocus
                            type="text"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('nav.search.placeholder')}
                            aria-label={t('nav.search.title')}
                            className="placeholder:text-muted-foreground h-13 min-w-0 flex-1 bg-transparent text-base outline-hidden sm:text-sm"
                        />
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

                    <div className="max-h-80 scrollbar-thin overflow-y-auto p-2">
                        {results.length === 0 ? (
                            <p className="text-muted-foreground px-3 py-8 text-center text-sm">
                                {t('nav.search.no_results', { query })}
                            </p>
                        ) : (
                            <ul
                                role="listbox"
                                aria-label={t('nav.search.title')}
                                className="space-y-0.5"
                            >
                                {results.map(({ item, group }, index) => {
                                    const isHighlighted = index === highlighted;

                                    return (
                                        <li key={`${group}-${item.title}`}>
                                            <button
                                                type="button"
                                                role="option"
                                                aria-selected={isHighlighted}
                                                onClick={() => visit(item)}
                                                onMouseEnter={() =>
                                                    setHighlighted(index)
                                                }
                                                className={cn(
                                                    'flex w-full items-center gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition-colors',
                                                    isHighlighted
                                                        ? 'bg-brand-subtle text-brand'
                                                        : 'text-foreground',
                                                )}
                                            >
                                                {item.icon && (
                                                    <span
                                                        aria-hidden="true"
                                                        className={cn(
                                                            'bg-card flex size-7 shrink-0 items-center justify-center rounded-md border',
                                                            isHighlighted
                                                                ? 'border-brand-border text-brand'
                                                                : 'text-muted-foreground',
                                                        )}
                                                    >
                                                        <item.icon className="size-3.5" />
                                                    </span>
                                                )}
                                                <span className="flex-1 truncate font-medium">
                                                    {item.title}
                                                </span>
                                                <span
                                                    className={cn(
                                                        'truncate text-xs',
                                                        isHighlighted
                                                            ? 'text-brand/80'
                                                            : 'text-muted-foreground',
                                                    )}
                                                >
                                                    {group}
                                                </span>
                                                {isHighlighted && (
                                                    <CornerDownLeft
                                                        aria-hidden="true"
                                                        className="size-3.5 shrink-0"
                                                    />
                                                )}
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>

                    {/* Arrow keys and Esc are for a keyboard; a phone has none. */}
                    <p className="text-muted-foreground bg-surface-subtle border-border hidden border-t px-4 py-2.5 text-xs sm:block">
                        {t('nav.search.hint')}
                    </p>
                </DialogContent>
            </Dialog>
        </>
    );
}
