import { Link } from '@inertiajs/react';
import { useRef } from 'react';
import { NavLock } from '@/components/nav-main';
import { useKeepInView } from '@/components/section-tabs';
import type { Tab } from '@/components/tab-bar';
import { TAB_ROW, tabLook } from '@/components/tab-look';
import { useSlidingLine } from '@/hooks/use-sliding-line';
import { titleCase } from '@/lib/title-case';
import { cn, toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

const pathOf = (item: NavItem) =>
    new URL(toUrl(item.href), 'http://localhost').pathname;

const pagesOf = (items: NavItem[]): NavItem[] =>
    items.flatMap((item) =>
        item.items?.length ? pagesOf(item.items) : [item],
    );

/**
 * A place's pages as its tabs. The lists its page already has tabs between
 * (`ownTabs`) are one of them, under the place's own name: "Orders" for All,
 * Storefront and Wholesale.
 */
function tabsOf(place: Tab): { page: NavItem; paths: string[] }[] {
    const pages = pagesOf(place.section?.items ?? []);
    const lists = new Set(
        [place.href, ...(place.ownTabs ?? [])].map((href) =>
            pathOf({ title: '', href }),
        ),
    );
    const listed = pages.filter((page) => lists.has(pathOf(page)));

    return pages.flatMap((page) => {
        if (listed.length < 2 || !listed.includes(page)) {
            return [{ page, paths: [pathOf(page)] }];
        }

        return page === listed[0]
            ? [
                  {
                      page: { title: place.title, href: place.href },
                      paths: listed.map(pathOf),
                  },
              ]
            : [];
    });
}

/**
 * On a phone, the other pages of a section the bottom bar opens (All orders,
 * Wholesale orders, Returns), as tabs at the head of each of them. Such a
 * section is not under More (the owner, 2027-01-01: what the bottom bar has is
 * not in the menu), so this is the way between its pages.
 *
 * Only on those pages themselves: one order has its own way back. From `sm` the
 * menu at the side has them all.
 */
export default function SectionPages({
    tabs,
    path,
}: {
    tabs: Tab[];
    /** The page open now, or the one just pressed. */
    path: string;
}) {
    const place = tabs.find(
        (tab) =>
            tab.section &&
            tabsOf(tab).some(({ paths }) => paths.includes(path)),
    );
    const pages = place ? tabsOf(place) : [];

    return place?.section && pages.length > 1 ? (
        <Row
            key={place.section.title}
            name={place.section.title}
            pages={pages}
            path={path}
        />
    ) : null;
}

function Row({
    name,
    pages,
    path,
}: {
    name: string;
    pages: ReturnType<typeof tabsOf>;
    path: string;
}) {
    const row = useRef<HTMLDivElement>(null);
    const open = pages.find(({ paths }) => paths.includes(path))?.paths[0];

    useKeepInView(row, `[data-tab-key="${open}"]`);
    useSlidingLine(row, pages.map(({ paths }) => paths[0]).join(), open);

    return (
        <nav aria-label={name} className="sm:hidden print:hidden">
            <div
                ref={row}
                className={cn(
                    TAB_ROW,
                    'snap-x scroll-px-1 scrollbar-none overflow-x-auto px-1',
                )}
            >
                {pages.map(({ page, paths }) => {
                    const isOpen = paths[0] === open;

                    return (
                        <Link
                            key={paths[0]}
                            href={page.href}
                            prefetch
                            data-tab-key={paths[0]}
                            aria-current={isOpen ? 'page' : undefined}
                            className={cn(
                                'focus-visible:ring-ring flex shrink-0 snap-start items-center gap-1.5 px-3 text-sm after:inset-x-3 focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset',
                                tabLook(isOpen),
                            )}
                        >
                            {titleCase(page.title)}
                            {page.locked && <NavLock />}
                        </Link>
                    );
                })}
            </div>
        </nav>
    );
}
