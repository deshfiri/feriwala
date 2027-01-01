import { Link, type InertiaLinkProps } from '@inertiajs/react';
import { Menu } from '@/components/icons';
import { useSidebar } from '@/components/ui/sidebar';
import type { IsCurrentUrlFn } from '@/hooks/use-current-url';
import { useTranslation } from '@/hooks/use-translation';
import { cn, toUrl } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

type Href = NonNullable<InertiaLinkProps['href']>;

/** One place a panel gives its phone bar, in the panel's own order. */
export type PhoneTab = {
    title: string;
    icon: NonNullable<NavItem['icon']>;
    /**
     * The page it opens. More than one where an account may have one and not
     * the other: the first its menu holds is the one opened.
     */
    pages: Href[];
    /**
     * Stands for this one page only (the Partner's Wallet, in Finance): the
     * rest of its section stays under More. Any other place stands for its
     * whole section, whose pages are tabs on the page ({@see SectionPages}).
     */
    pageOnly?: boolean;
    /**
     * The pages of its section that the page it opens already leads to by tabs
     * of its own (an order list: Storefront and Wholesale). Among the section's
     * tabs they are one, under the place's own name, so nothing is said twice.
     */
    ownTabs?: Href[];
};

/** A place this account has: the page it opens, and whether you are in it. */
export type Tab = Omit<PhoneTab, 'pages' | 'pageOnly'> & {
    href: Href;
    isActive: boolean;
    /** The menu's section it stands for, where it is more than one page. */
    section?: NavItem;
};

/** Whether this menu entry, or a page inside it, is the one being read. */
function holdsPage(item: NavItem, isCurrentUrl: IsCurrentUrlFn): boolean {
    return (
        (item.isActive ?? isCurrentUrl(item.href)) ||
        (item.items ?? []).some((child) => holdsPage(child, isCurrentUrl))
    );
}

/**
 * The bar's places, looked up in the panel's own menu, so an account is only
 * ever offered what its package and permissions already show it. A place whose
 * page the menu does not hold is left out; the rest keep their order.
 */
export function tabsFrom(
    groups: NavGroup[],
    wanted: PhoneTab[],
    isCurrentUrl: IsCurrentUrlFn,
): Tab[] {
    const entries = groups.flatMap((group) => group.items);

    return wanted.flatMap(({ pages, pageOnly, ...look }) => {
        for (const href of pages) {
            const url = toUrl(href);
            const entry = entries.find((item) =>
                [item, ...(item.items ?? [])].some(
                    (page) => toUrl(page.href) === url,
                ),
            );

            if (entry) {
                return [
                    {
                        ...look,
                        href,
                        isActive: holdsPage(entry, isCurrentUrl),
                        ...(entry.items?.length && !pageOnly
                            ? { section: entry }
                            : {}),
                    },
                ];
            }
        }

        return [];
    });
}

/**
 * What More holds: the panel's menu without what the bar already opens (the
 * owner, 2027-01-01). A section a place stands for goes whole; where a place is
 * one page of a section, only that page does. A section left with one page is
 * that page's own link, and one left with none goes.
 */
export function withoutTabs(groups: NavGroup[], tabs: Tab[]): NavGroup[] {
    const inBar = new Set(tabs.map((tab) => toUrl(tab.href)));
    const sections = new Set(tabs.map((tab) => tab.section));

    const rest = (entry: NavItem): NavItem[] => {
        if (sections.has(entry)) {
            return [];
        }

        if (!entry.items || entry.items.length === 0) {
            return inBar.has(toUrl(entry.href)) ? [] : [entry];
        }

        const items = entry.items.flatMap(rest);

        if (items.length === entry.items.length) {
            return [entry];
        }

        if (items.length <= 1) {
            return items.map((item) => ({
                ...item,
                icon: item.icon ?? entry.icon,
            }));
        }

        return [{ ...entry, href: items[0].href, items }];
    };

    return groups
        .map((group) => ({ ...group, items: group.items.flatMap(rest) }))
        .filter((group) => group.items.length > 0);
}

/**
 * The bar along the foot of a phone's screen (the owner, 2026-12-27): the
 * panel's main pages in the owner's order, and More, which brings up the rest
 * of the menu (`PhoneMenu`). More is a phone's only menu button; the top bar's shows from
 * `sm`, where this bar is not there.
 *
 * While it shows, app.css counts its height into the page's `--safe-bottom`
 * and lifts the pop-up messages, so it never covers the end of a page.
 */
export default function TabBar({ tabs }: { tabs: Tab[] }) {
    const { t } = useTranslation();
    const { openMobile, setOpenMobile } = useSidebar();
    // On a page none of the places holds, you are somewhere under More.
    const inMore = !tabs.some((tab) => tab.isActive);

    const place = (lit: boolean) =>
        cn(
            'text-2xs focus-visible:ring-ring/50 active:bg-muted flex h-full min-w-0 flex-1 flex-col items-center justify-center gap-1 rounded-lg px-0.5 transition-colors focus-visible:ring-2 focus-visible:outline-hidden max-[22rem]:text-[0.625rem]',
            lit
                ? 'text-brand font-semibold'
                : 'text-muted-foreground font-medium',
        );

    return (
        <nav
            data-slot="tab-bar"
            aria-label={t('nav.tab_bar.label')}
            className="bg-card fixed inset-x-0 bottom-0 z-30 border-t pb-(--safe-bottom) sm:hidden print:hidden"
        >
            <div className="flex h-14 items-stretch px-1">
                {tabs.map(({ title, icon: Icon, href, isActive }) => (
                    <Link
                        key={toUrl(href)}
                        href={href}
                        prefetch
                        aria-current={isActive ? 'page' : undefined}
                        className={place(isActive)}
                    >
                        <Icon
                            aria-hidden="true"
                            className="size-5.5 shrink-0"
                        />
                        <span className="max-w-full truncate">{title}</span>
                    </Link>
                ))}
                <button
                    type="button"
                    aria-haspopup="dialog"
                    aria-expanded={openMobile}
                    onClick={() => setOpenMobile(true)}
                    className={place(inMore)}
                >
                    <Menu aria-hidden="true" className="size-5.5 shrink-0" />
                    <span className="max-w-full truncate">
                        {t('nav.tab_bar.more')}
                    </span>
                </button>
            </div>
        </nav>
    );
}
