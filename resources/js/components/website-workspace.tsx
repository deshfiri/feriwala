import { Link, router, usePage } from '@inertiajs/react';
import {
    Bell,
    Check,
    ChevronDown,
    ChevronsUpDown,
    CreditCard,
    ExternalLink,
    GalleryHorizontalEnd,
    History,
    Info,
    KeyRound,
    LayoutDashboard,
    Mail,
    Megaphone,
    PackageSearch,
    Plus,
    Palette,
    Plug,
    CircleFadingArrowUp,
    Receipt,
    Settings,
    Share2,
    ShoppingBag,
    TicketPercent,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { useTranslation } from '@/hooks/use-translation';
import { websiteStatusTone } from '@/lib/website';
import { titleCase } from '@/lib/title-case';
import { cn } from '@/lib/utils';
import { index as adminCoupons } from '@/routes/admin/websites/coupons';
import { show as adminIntegration } from '@/routes/admin/websites/integration';
import { index as adminMarketing } from '@/routes/admin/websites/marketing';
import { index as adminMessages } from '@/routes/admin/websites/messages';
import { index as adminProducts } from '@/routes/admin/websites/products';
import { create as createWebsite, show } from '@/routes/websites';
import { index as coupons } from '@/routes/websites/coupons';
import { show as integration } from '@/routes/websites/integration';
import { index as marketing } from '@/routes/websites/marketing';
import { index as messages } from '@/routes/websites/messages';
import { index as orders } from '@/routes/websites/orders';
import { index as products } from '@/routes/websites/products';
import {
    adminUrl,
    overviewUrl,
    settingsUrl,
    type AdminSection,
    type OverviewSection,
    type SettingsSection,
} from '@/lib/website-sections';

/** Every place the menu leads to. */
export type WebsitePlace =
    | OverviewSection
    | AdminSection
    | SettingsSection
    | 'products'
    | 'orders'
    | 'coupons'
    | 'messages'
    | 'marketing'
    | 'integration';

type Item = { place: WebsitePlace; icon: LucideIcon; href: string };

/**
 * A Partner's day-to-day pages, kept out of Manage website (D68): they open
 * from the main menu, one website at a time, and Manage website holds only the
 * website's own settings. Orders open on the main Orders page.
 */
const DAY_TO_DAY: WebsitePlace[] = [
    'products',
    'orders',
    'coupons',
    'messages',
];

const placeUrl: Partial<Record<WebsitePlace, (id: string) => string>> = {
    products: (id) => products.url(id),
    coupons: (id) => coupons.url(id),
    messages: (id) => messages.url(id),
};

type Props = {
    website: {
        id: string;
        name: string;
        host?: string;
        logo_url?: string | null;
        status?: string;
        status_label?: string;
        unread_messages?: number;
    };
    current: WebsitePlace;
    scope?: 'partner' | 'admin';
    /** Someone who may look but not change sees only what they can open. */
    canManage?: boolean;
    children: ReactNode;
};

/**
 * The frame every page of one website sits in: the shop's name and state on
 * top, and one menu — grouped by what a shopkeeper wants to do — beside the
 * page. On a phone the menu folds into one button.
 *
 * Platform staff get the same menu with the parts they have a page for.
 */
export default function WebsiteWorkspace({
    website,
    current,
    scope = 'partner',
    canManage = true,
    children,
}: Props) {
    const { t } = useTranslation();
    // The account's other websites, for switching on a day-to-day page.
    const switcher =
        (
            usePage().props as {
                website_switcher?: SwitchWebsite[];
                website_can_add?: boolean;
            }
        ).website_switcher ?? [];
    const canAdd =
        (usePage().props as { website_can_add?: boolean }).website_can_add ??
        false;
    const standalone = scope === 'partner' && DAY_TO_DAY.includes(current);
    const groups = menu(website.id, scope === 'admin', canManage);
    const here = groups
        .flatMap((group) => group.items)
        .find((item) => item.place === current);
    const Here = here?.icon ?? LayoutDashboard;
    // The same place on another of the account's websites.
    const samePlace = (id: string) =>
        menu(id, scope === 'admin', canManage)
            .flatMap((group) => group.items)
            .find((item) => item.place === current)?.href ??
        placeUrl[current]?.(id) ??
        show.url(id);

    // The entry that was pressed is lit at once, not when its page has arrived.
    const opening = useOpeningPath();
    const lit =
        groups
            .flatMap((group) => group.items)
            .find((item) => item.href === opening)?.place ?? current;

    const nav = groups.map((group) => (
        <div key={group.key}>
            <p className="text-muted-foreground mb-1 px-2.5 text-xs font-semibold">
                {titleCase(t(`website.menu.group.${group.key}`))}
            </p>
            <ul className="space-y-0.5">
                {group.items.map(({ place, icon: Icon, href }) => (
                    <li key={place}>
                        <Link
                            href={href}
                            aria-current={place === lit ? 'page' : undefined}
                            // Drawn as the main sidebar draws its lines: the
                            // page open now in the solid brand fill.
                            className={cn(
                                'hover:bg-muted [&>svg]:text-muted-foreground flex min-h-10 items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors lg:min-h-9',
                                place === lit &&
                                    'bg-nav-active text-nav-active-foreground hover:bg-nav-active hover:text-nav-active-foreground [&>svg]:text-nav-active-foreground font-semibold',
                            )}
                        >
                            <Icon
                                aria-hidden="true"
                                className="size-4 shrink-0"
                            />
                            <span className="min-w-0 flex-1">
                                {titleCase(t(`website.menu.${place}`))}
                            </span>
                            {place === 'messages' &&
                                (website.unread_messages ?? 0) > 0 && (
                                    <span className="bg-primary text-primary-foreground rounded-full px-1.5 text-xs">
                                        {website.unread_messages}
                                    </span>
                                )}
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    ));

    return (
        <PageContainer>
            {!standalone && (
                <div
                    data-stays="website-heading"
                    data-stays-for={website.id}
                    className="bg-card flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border p-4"
                >
                    {website.logo_url ? (
                        <span className="grid h-11 max-w-28 shrink-0 place-items-center overflow-hidden rounded-lg border bg-white p-1.5">
                            <img
                                src={website.logo_url}
                                alt=""
                                className="max-h-8 max-w-full object-contain"
                            />
                        </span>
                    ) : (
                        <span
                            aria-hidden="true"
                            className="bg-primary/10 text-primary grid size-11 shrink-0 place-items-center rounded-xl text-lg font-bold"
                        >
                            {website.name.slice(0, 1).toUpperCase()}
                        </span>
                    )}
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                            {scope === 'partner' ? (
                                <WebsiteSwitcher
                                    current={website}
                                    websites={switcher}
                                    canAdd={canAdd}
                                    hrefFor={samePlace}
                                />
                            ) : (
                                <p className="truncate font-semibold">
                                    {website.name}
                                </p>
                            )}
                            {website.status && website.status_label && (
                                <StatusPill
                                    tone={websiteStatusTone(website.status)}
                                    label={website.status_label}
                                />
                            )}
                        </div>
                        {website.host && (
                            <p className="text-muted-foreground truncate text-xs">
                                {website.host}
                            </p>
                        )}
                    </div>
                    {website.host && (
                        <a
                            href={`//${website.host}`}
                            target="_blank"
                            rel="noreferrer"
                            className="hover:bg-muted inline-flex min-h-9 w-full items-center justify-center gap-2 rounded-lg border px-3 text-sm font-medium sm:w-auto"
                        >
                            <ExternalLink
                                aria-hidden="true"
                                className="size-4"
                            />
                            {t(
                                scope === 'admin'
                                    ? 'website.menu.visit_admin'
                                    : 'website.menu.visit',
                            )}
                        </a>
                    )}
                </div>
            )}

            {standalone ? (
                <div className="space-y-5">
                    {/* One slim bar for the website these pages belong to:
                        which one, its state, switching, and the way to its
                        settings and its shop. The page's own title follows. */}
                    <div
                        className="bg-card flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border px-4 py-2.5"
                        data-test="website-bar"
                        data-stays="website-bar"
                        data-stays-for={website.id}
                    >
                        {website.logo_url ? (
                            <span className="grid h-9 max-w-24 shrink-0 place-items-center overflow-hidden rounded-md border bg-white px-1.5">
                                <img
                                    src={website.logo_url}
                                    alt=""
                                    className="max-h-6 max-w-full object-contain"
                                />
                            </span>
                        ) : (
                            <span
                                aria-hidden="true"
                                className="bg-brand-subtle text-brand grid size-9 shrink-0 place-items-center rounded-md text-sm font-bold"
                            >
                                {website.name.slice(0, 1).toUpperCase()}
                            </span>
                        )}
                        <div className="flex min-w-0 items-center gap-2">
                            <WebsiteSwitcher
                                current={website}
                                websites={switcher}
                                canAdd={canAdd}
                                hrefFor={samePlace}
                                compact
                            />
                            {website.status && website.status_label && (
                                <StatusPill
                                    tone={websiteStatusTone(website.status)}
                                    label={website.status_label}
                                />
                            )}
                        </div>
                        {/* On a phone the two share a row of their own. */}
                        <div className="ms-auto flex flex-wrap items-center gap-2 max-sm:w-full max-sm:*:flex-1">
                            <Button asChild variant="outline" size="sm">
                                <Link href={show.url(website.id)}>
                                    <Settings aria-hidden="true" />
                                    {t('website.menu.manage')}
                                </Link>
                            </Button>
                            {website.host && (
                                <Button asChild variant="outline" size="sm">
                                    <a
                                        href={`//${website.host}`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <ExternalLink aria-hidden="true" />
                                        {t('website.menu.visit')}
                                    </a>
                                </Button>
                            )}
                        </div>
                    </div>
                    <div className="[&_input[type=checkbox]]:accent-primary [&_input[type=radio]]:accent-primary min-w-0 space-y-5">
                        {children}
                    </div>
                </div>
            ) : (
                <div className="grid items-start gap-5 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-7">
                    {/* Phone: one button that opens the same menu. Opening a page
                    draws this again, so it folds by itself. */}
                    <details
                        key={current}
                        className="bg-card group rounded-xl border lg:hidden"
                    >
                        <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2.5 px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                            <Here aria-hidden="true" className="size-4" />
                            <span className="flex-1">
                                {titleCase(t(`website.menu.${current}`))}
                            </span>
                            <span className="text-muted-foreground text-xs font-normal">
                                {t('website.menu.open')}
                            </span>
                            <ChevronDown
                                aria-hidden="true"
                                className="size-4 transition-transform group-open:rotate-180"
                            />
                        </summary>
                        <nav
                            aria-label={t('website.menu.label')}
                            className="grid gap-4 border-t p-3 sm:grid-cols-2"
                        >
                            {nav}
                        </nav>
                    </details>

                    <nav
                        data-stays="website-menu"
                        data-stays-for={website.id}
                        aria-label={t('website.menu.label')}
                        className="bg-card sticky top-20 hidden max-h-[calc(100vh-6rem)] space-y-4 overflow-y-auto rounded-xl border p-3 lg:block"
                    >
                        {nav}
                    </nav>

                    <div className="[&_input[type=checkbox]]:accent-primary [&_input[type=radio]]:accent-primary min-w-0 space-y-5">
                        {children}
                    </div>
                </div>
            )}
        </PageContainer>
    );
}

function menu(
    id: string,
    admin: boolean,
    canManage: boolean,
): { key: string; items: Item[] }[] {
    // Each part at its own address (D68).
    const section = (place: SettingsSection, icon: LucideIcon): Item => ({
        place,
        icon,
        href: settingsUrl(id, place, admin),
    });
    const part = (place: OverviewSection, icon: LucideIcon): Item => ({
        place,
        icon,
        href: overviewUrl(id, place),
    });
    const staff = (place: AdminSection, icon: LucideIcon): Item => ({
        place,
        icon,
        href: adminUrl(id, place),
    });

    // Staff: the shop, its dates, its store and its history in one group.
    // Those who may only look see only what they can open.
    if (admin && !canManage) {
        return [
            {
                key: 'shop_admin',
                items: [
                    staff('overview', LayoutDashboard),
                    staff('billing', Receipt),
                    staff('history', History),
                ],
            },
        ];
    }

    if (admin) {
        return [
            {
                key: 'shop_admin',
                items: [
                    staff('overview', LayoutDashboard),
                    staff('billing', Receipt),
                    staff('setup', KeyRound),
                    {
                        place: 'integration',
                        icon: Plug,
                        href: adminIntegration.url(id),
                    },
                    staff('history', History),
                ],
            },
            {
                key: 'sell',
                items: [
                    {
                        place: 'products',
                        icon: PackageSearch,
                        href: adminProducts.url(id),
                    },
                    {
                        place: 'coupons',
                        icon: TicketPercent,
                        href: adminCoupons.url(id),
                    },
                ],
            },
            {
                key: 'look',
                items: [
                    section('design', Palette),
                    section('home', GalleryHorizontalEnd),
                    section('details', Info),
                    section('social', Share2),
                ],
            },
            {
                key: 'customers',
                items: [
                    {
                        place: 'messages',
                        icon: Mail,
                        href: adminMessages.url(id),
                    },
                    section('notifications', Bell),
                    section('checkout', CreditCard),
                    {
                        place: 'marketing',
                        icon: Megaphone,
                        href: adminMarketing.url(id),
                    },
                ],
            },
        ];
    }

    const account: Item[] = [
        part('billing', Receipt),
        part('status', CircleFadingArrowUp),
    ];

    if (!canManage) {
        return [
            { key: 'shop', items: [part('overview', LayoutDashboard)] },
            { key: 'account', items: account },
        ];
    }

    const groups: { key: string; items: Item[] }[] = [
        { key: 'shop', items: [part('overview', LayoutDashboard)] },
        {
            key: 'sell',
            items: [
                {
                    place: 'products',
                    icon: PackageSearch,
                    href: products.url(id),
                },
                { place: 'orders', icon: ShoppingBag, href: orders.url(id) },
                {
                    place: 'coupons',
                    icon: TicketPercent,
                    href: coupons.url(id),
                },
            ],
        },
        {
            key: 'look',
            items: [
                section('design', Palette),
                section('home', GalleryHorizontalEnd),
                section('details', Info),
                section('social', Share2),
            ],
        },
        {
            key: 'customers',
            items: [
                { place: 'messages', icon: Mail, href: messages.url(id) },
                section('notifications', Bell),
                section('checkout', CreditCard),
                {
                    place: 'marketing',
                    icon: Megaphone,
                    href: marketing.url(id),
                },
            ],
        },
        {
            key: 'account',
            items: [
                ...account,
                { place: 'integration', icon: Plug, href: integration.url(id) },
            ],
        },
    ];

    return groups
        .map((group) => ({
            ...group,
            // A Partner's Manage website is the website's settings only.
            items: group.items.filter(
                (item) => !DAY_TO_DAY.includes(item.place),
            ),
        }))
        .filter((group) => group.items.length > 0);
}

/** One of the account's websites, as the switcher lists it. */
type SwitchWebsite = { id: string; name: string; favicon_url?: string | null };

/** A website's favicon, or its first letter while it has none. */
function WebsiteMark({ website }: { website: SwitchWebsite }) {
    return website.favicon_url ? (
        <img
            src={website.favicon_url}
            alt=""
            className="size-6 shrink-0 rounded-md border bg-white object-contain p-0.5"
        />
    ) : (
        <span
            aria-hidden="true"
            className="bg-brand-subtle text-brand grid size-6 shrink-0 place-items-center rounded-md text-xs font-bold"
        >
            {website.name.slice(0, 1).toUpperCase()}
        </span>
    );
}

/**
 * The website's name, and the way to another of the account's websites: the
 * same page opens on the one chosen. With room in the package, a new website
 * is one step away.
 */
function WebsiteSwitcher({
    current,
    websites,
    canAdd,
    hrefFor,
    compact = false,
}: {
    current: { id: string; name: string };
    websites: SwitchWebsite[];
    canAdd: boolean;
    hrefFor: (id: string) => string;
    compact?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    aria-label={t('website.menu.switch')}
                    className={cn(
                        'hover:bg-muted focus-visible:ring-ring -mx-2 flex min-w-0 items-center gap-1.5 rounded-lg px-2 py-1 font-semibold transition-colors focus-visible:ring-2 focus-visible:outline-none',
                        compact ? 'text-sm' : 'text-base',
                    )}
                    data-test="website-switcher"
                >
                    <span className="truncate">{current.name}</span>
                    <ChevronsUpDown
                        aria-hidden="true"
                        className="text-muted-foreground size-4 shrink-0"
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" sideOffset={6} className="w-64">
                <DropdownMenuLabel className="text-muted-foreground text-xs font-medium">
                    {t('website.menu.switch')}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {websites.map((one) => (
                    <DropdownMenuItem
                        key={one.id}
                        onSelect={() =>
                            one.id !== current.id &&
                            router.visit(hrefFor(one.id))
                        }
                        className={cn(
                            'gap-2.5',
                            one.id === current.id && 'font-semibold',
                        )}
                        data-test={`website-switch-${one.id}`}
                    >
                        <WebsiteMark website={one} />
                        <span className="min-w-0 flex-1 truncate">
                            {one.name}
                        </span>
                        {one.id === current.id && (
                            <Check
                                aria-hidden="true"
                                className="text-brand size-4"
                            />
                        )}
                    </DropdownMenuItem>
                ))}
                {canAdd && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            asChild
                            className="gap-2.5"
                            data-test="website-add"
                        >
                            <Link href={createWebsite.url()}>
                                <span
                                    aria-hidden="true"
                                    className="grid size-6 shrink-0 place-items-center rounded-md border border-dashed"
                                >
                                    <Plus className="size-3.5" />
                                </span>
                                {t('website.menu.add')}
                            </Link>
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
