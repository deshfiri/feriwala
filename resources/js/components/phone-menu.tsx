import { Link } from '@inertiajs/react';
import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import AppearanceToggleTab from '@/components/appearance-tabs';
import LanguageSwitcher from '@/components/language-switcher';
import {
    branchItemClasses,
    holdsPage,
    NavBadgePill,
    NavChevron,
    NavLock,
} from '@/components/nav-main';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { useSidebar } from '@/components/ui/sidebar';
import { useMenuUrl } from '@/hooks/use-pressed-entry';
import { usePullToClose } from '@/hooks/use-pull-to-close';
import { useTranslation } from '@/hooks/use-translation';
import { titleCase } from '@/lib/title-case';
import { cn } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

/**
 * A phone's menu, opened by More in its bottom bar ({@link TabBar}): a sheet
 * rising from the foot of the screen, the way a phone's own apps do it (the
 * owner, 2027-01-01, picked from four designs). Its rows and the pages under a
 * section are the sidebar's ("banij consistent UI", the owner, the same day). A
 * section opens in place and shuts the one before it. Language and appearance
 * stay at its foot. It does not name the account, as the owner asked.
 *
 * It closes on a page being chosen, a pull down, the handle, or the page
 * behind it. From `sm` a tablet keeps the menu at the side (`AppSidebar`).
 */
export default function PhoneMenu({
    groups,
    footer = [],
}: {
    groups: NavGroup[];
    footer?: NavItem[];
}) {
    const { t } = useTranslation();
    const { openMobile, setOpenMobile } = useSidebar();

    return (
        <Sheet open={openMobile} onOpenChange={setOpenMobile}>
            <SheetContent
                side="bottom"
                data-sheet="menu"
                aria-describedby={undefined}
                tabIndex={-1}
                // The sheet, not its first button, which a key would then press.
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    (event.currentTarget as HTMLElement).focus();
                }}
                // The handle closes it, so the sheet's own cross is not shown.
                className="gap-0 outline-hidden [&>button]:hidden"
            >
                <SheetTitle className="sr-only">
                    {t('nav.tab_bar.more')}
                </SheetTitle>
                <MenuBody groups={groups} footer={footer} />
            </SheetContent>
        </Sheet>
    );
}

/** Drawn afresh each time the menu opens, at the section you are in. */
function MenuBody({
    groups,
    footer,
}: {
    groups: NavGroup[];
    footer: NavItem[];
}) {
    const { t } = useTranslation();
    const { setOpenMobile } = useSidebar();
    const { isCurrentUrl } = useMenuUrl();
    const body = useRef<HTMLDivElement>(null);
    const close = useCallback(() => setOpenMobile(false), [setOpenMobile]);

    usePullToClose(body, close);

    // A long menu opens with the page you are on in view.
    useLayoutEffect(() => {
        const list = body.current?.querySelector('[data-scrolls]');
        const current = list?.querySelector('[aria-current="page"]');

        if (list && current) {
            const below =
                current.getBoundingClientRect().bottom -
                list.getBoundingClientRect().bottom;

            list.scrollTop = Math.max(0, below + list.clientHeight / 3);
        }
    }, []);

    const filled = groups.filter((group) => group.items.length > 0);
    // One group needs no name; the pinned entries are a list of their own.
    const lists: NavGroup[] = [
        ...(filled.length === 1 ? [{ ...filled[0], label: '' }] : filled),
        ...(footer.length > 0 ? [{ label: '', items: footer }] : []),
    ];

    const [open, setOpen] = useState<string | null>(() => {
        for (const group of lists) {
            const holding = group.items.find(
                (item) => item.items?.length && holdsPage(item, isCurrentUrl),
            );

            if (holding) {
                return holding.title;
            }
        }

        return null;
    });

    return (
        <div ref={body} className="flex min-h-0 flex-col">
            <button
                type="button"
                aria-label={t('nav.tab_bar.close')}
                onClick={close}
                className="group flex h-7 w-full shrink-0 items-center justify-center outline-hidden"
            >
                <span className="bg-muted-foreground/40 group-focus-visible:ring-ring h-1 w-10 rounded-full group-focus-visible:ring-2" />
            </button>

            <nav
                data-scrolls
                aria-label={t('nav.tab_bar.more')}
                className="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain px-4 pb-4"
            >
                {lists.map((group, index) => (
                    <section key={group.label || index}>
                        {group.label !== '' && (
                            <h2 className="text-muted-foreground flex h-7 items-center px-3.5 text-xs font-semibold">
                                {titleCase(group.label)}
                            </h2>
                        )}
                        <ul className="bg-card rounded-xl border">
                            {group.items.map((item) =>
                                item.items?.length ? (
                                    <MenuSection
                                        key={item.title}
                                        item={item}
                                        open={open === item.title}
                                        onOpenChange={(next) =>
                                            setOpen(next ? item.title : null)
                                        }
                                    />
                                ) : (
                                    <MenuPage key={item.title} item={item} />
                                ),
                            )}
                        </ul>
                    </section>
                ))}
            </nav>

            <div className="flex shrink-0 items-center gap-2 border-t px-4 py-3">
                <LanguageSwitcher variant="menu" className="min-w-0 flex-1" />
                <AppearanceToggleTab
                    iconOnly
                    className="shrink-0 [&>button]:p-2"
                />
            </div>
        </div>
    );
}

/**
 * A row is the sidebar's row at a thumb's height: 14px medium words, an 18px
 * icon a step quieter, 8px corners round whatever fills it. The page you are on
 * is the sidebar's solid block.
 */
const rowClasses =
    'text-foreground active:bg-muted focus-visible:ring-ring flex w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-sm font-medium outline-hidden transition-colors focus-visible:ring-2 focus-visible:ring-inset [&>svg]:text-muted-foreground [&>svg]:shrink-0';

const currentClasses =
    'bg-nav-active active:bg-nav-active text-nav-active-foreground [&>svg]:text-nav-active-foreground font-semibold';

/** A list's own row: a hairline above it, from where the words start. */
const listItemClasses =
    'relative px-1 py-0.5 not-first:before:border-border not-first:before:pointer-events-none not-first:before:absolute not-first:before:top-0 not-first:before:right-0 not-first:before:left-[2.625rem] not-first:before:border-t';

/** A page in a section hangs from it by the sidebar's curved line. */
const hangingClasses = cn(branchItemClasses, 'before:h-[1.375rem]');

function MenuPage({
    item,
    nested = false,
}: {
    item: NavItem;
    nested?: boolean;
}) {
    const { isCurrentUrl } = useMenuUrl();
    const { setOpenMobile } = useSidebar();
    const active = item.isActive ?? isCurrentUrl(item.href);

    return (
        <li className={nested ? hangingClasses : listItemClasses}>
            <Link
                href={item.href}
                prefetch
                aria-current={active ? 'page' : undefined}
                onClick={() => setOpenMobile(false)}
                className={cn(
                    rowClasses,
                    nested ? 'min-h-10' : 'min-h-11',
                    active && currentClasses,
                )}
            >
                {!nested && item.icon && (
                    <item.icon aria-hidden="true" className="size-4.5" />
                )}
                <span className="min-w-0 py-1.5">{titleCase(item.title)}</span>
                {item.badge && <NavBadgePill badge={item.badge} />}
                {item.locked && <NavLock />}
            </Link>
        </li>
    );
}

/** A section: its pages open under it, and come into view if they were below. */
function MenuSection({
    item,
    nested = false,
    open,
    onOpenChange,
}: {
    item: NavItem;
    nested?: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { isCurrentUrl } = useMenuUrl();
    const holding = holdsPage(item, isCurrentUrl);
    const row = useRef<HTMLLIElement>(null);

    return (
        <Collapsible asChild open={open} onOpenChange={onOpenChange}>
            <li ref={row} className={nested ? hangingClasses : listItemClasses}>
                <CollapsibleTrigger
                    className={cn(
                        rowClasses,
                        nested ? 'min-h-10' : 'min-h-11',
                        (holding || open) && 'font-semibold',
                        holding && '[&>svg:first-child]:text-brand',
                    )}
                >
                    {!nested && item.icon && (
                        <item.icon aria-hidden="true" className="size-4.5" />
                    )}
                    <span className="min-w-0 py-1.5">
                        {titleCase(item.title)}
                    </span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
                    {item.locked && <NavLock />}
                    <NavChevron
                        open={open}
                        className={cn((item.badge || item.locked) && 'ml-0')}
                    />
                </CollapsibleTrigger>
                <CollapsibleContent
                    className="data-[state=closed]:animate-collapsible-up data-[state=open]:animate-collapsible-down overflow-hidden"
                    onAnimationEnd={(event) => {
                        if (open && event.target === event.currentTarget) {
                            row.current?.scrollIntoView({
                                block: 'nearest',
                                behavior: 'smooth',
                            });
                        }
                    }}
                >
                    {/* The line starts under the middle of the section's icon. */}
                    <ul
                        className={cn(
                            'pb-1.5',
                            nested ? 'ml-4' : 'ml-[1.1875rem]',
                        )}
                    >
                        {(item.items ?? []).map((child) =>
                            child.items?.length ? (
                                <MenuSubSection
                                    key={child.title}
                                    item={child}
                                />
                            ) : (
                                <MenuPage
                                    key={child.title}
                                    item={child}
                                    nested
                                />
                            ),
                        )}
                    </ul>
                </CollapsibleContent>
            </li>
        </Collapsible>
    );
}

/** A section inside a section, open from the start when you are in it. */
function MenuSubSection({ item }: { item: NavItem }) {
    const { isCurrentUrl } = useMenuUrl();
    const [open, setOpen] = useState(() => holdsPage(item, isCurrentUrl));

    return (
        <MenuSection item={item} nested open={open} onOpenChange={setOpen} />
    );
}
