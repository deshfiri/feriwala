import { Link, type InertiaLinkProps } from '@inertiajs/react';
import { House, LayoutGrid } from 'lucide-react';
import { useCurrentUrl, type IsCurrentUrlFn } from '@/hooks/use-current-url';
import { useTranslation } from '@/hooks/use-translation';
import { cn, toUrl } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

type Href = NonNullable<InertiaLinkProps['href']>;

/** One place in the bar: the page it opens, and whether you are in it. */
export type Tab = Pick<NavItem, 'title' | 'href' | 'icon'> & {
    isActive: boolean;
};

/**
 * A page a panel wants in its bar. One that sits inside a wider menu (Support
 * under Business) brings its own name and icon, and is lit only by itself.
 */
export type WantedPage =
    | Href
    | { page: Href; title: string; icon: NonNullable<NavItem['icon']> };

const PLACES = 5;

/** Whether this menu entry, or a page inside it, is the one being read. */
function holdsPage(item: NavItem, isCurrentUrl: IsCurrentUrlFn): boolean {
    return (
        (item.isActive ?? isCurrentUrl(item.href)) ||
        (item.items ?? []).some((child) => holdsPage(child, isCurrentUrl))
    );
}

/**
 * The five places in the bar, taken from the panel's own menu, so an account
 * is only ever offered what its package and permissions already show it. The
 * pages the panel asks for come first; where the menu has not got one, the
 * next entry of the menu takes its place.
 */
export function tabsFrom(
    groups: NavGroup[],
    wanted: WantedPage[],
    isCurrentUrl: IsCurrentUrlFn,
): Tab[] {
    const entries = groups.flatMap((group) => group.items);
    const taken = new Set<NavItem>();
    const tabs: Tab[] = [];

    const take = (
        entry: NavItem,
        page: NavItem,
        own?: Extract<WantedPage, { page: Href }>,
    ) => {
        if (tabs.length === PLACES || taken.has(entry)) {
            return;
        }

        taken.add(entry);
        tabs.push({
            // The shorter of the menu's name and the page's: "Orders" rather
            // than "All orders", "Shipments" than "Shipments & delivery".
            title:
                own?.title ??
                (page.title.length < entry.title.length
                    ? page.title
                    : entry.title),
            href: page.href,
            icon: own?.icon ?? entry.icon ?? page.icon,
            isActive: holdsPage(own ? page : entry, isCurrentUrl),
        });
    };

    for (const place of wanted) {
        const own =
            typeof place === 'object' && 'page' in place ? place : undefined;
        const url = toUrl(own ? own.page : (place as Href));

        for (const entry of entries) {
            const page = [entry, ...(entry.items ?? [])].findLast(
                (item) => toUrl(item.href) === url,
            );

            if (page) {
                take(entry, page, own);
                break;
            }
        }
    }

    for (const entry of entries) {
        if (!entry.locked) {
            take(entry, entry);
        }
    }

    return tabs;
}

/**
 * The bar along the foot of a phone's screen (the owner, 2026-12-27: "make
 * the mobile responsive 100% app like"): the five pages the panel's people need
 * most, under the thumb, as a phone app has them. The whole menu stays behind
 * the top bar's button alone, never in both places (the owner, the same day).
 * From `sm` up the bar is not there.
 *
 * While it shows, app.css counts its height into the page's `--safe-bottom`
 * and lifts the pop-up messages, so it never covers the end of a page.
 */
export default function TabBar({
    groups,
    wanted,
}: {
    groups: NavGroup[];
    wanted: WantedPage[];
}) {
    const { t } = useTranslation();
    const { isCurrentUrl } = useCurrentUrl();
    const tabs = tabsFrom(groups, wanted, isCurrentUrl);

    const place =
        'text-2xs max-[22rem]:text-[0.625rem] focus-visible:ring-ring/50 active:bg-muted flex h-full min-w-0 flex-1 flex-col items-center justify-center gap-1 rounded-lg px-0.5 font-medium transition-colors focus-visible:ring-2 focus-visible:outline-hidden';

    return (
        <nav
            data-slot="tab-bar"
            aria-label={t('nav.tab_bar.label')}
            className="bg-card fixed inset-x-0 bottom-0 z-30 border-t pb-(--safe-bottom) sm:hidden print:hidden"
        >
            <div className="flex h-14 items-stretch px-1">
                {tabs.map((tab) => {
                    // The dashboard comes first, by the name a phone app
                    // gives it, which fits the narrowest screen.
                    const isHome = tab === tabs[0];
                    const Icon = isHome ? House : (tab.icon ?? LayoutGrid);

                    return (
                        <Link
                            key={toUrl(tab.href)}
                            href={tab.href}
                            prefetch
                            aria-current={tab.isActive ? 'page' : undefined}
                            className={cn(
                                place,
                                tab.isActive
                                    ? 'text-brand font-semibold'
                                    : 'text-muted-foreground',
                            )}
                        >
                            <Icon
                                aria-hidden="true"
                                className="size-5.5 shrink-0"
                            />
                            <span className="max-w-full truncate">
                                {isHome ? t('nav.tab_bar.home') : tab.title}
                            </span>
                        </Link>
                    );
                })}
            </div>
        </nav>
    );
}
