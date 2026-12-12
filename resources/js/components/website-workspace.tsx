import { Link, router, usePage } from '@inertiajs/react';
import {
    Bell,
    ChevronDown,
    CreditCard,
    ExternalLink,
    GalleryHorizontalEnd,
    Info,
    LayoutDashboard,
    Mail,
    Megaphone,
    PackageSearch,
    Palette,
    Plug,
    Power,
    Receipt,
    Share2,
    ShoppingBag,
    TicketPercent,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { websiteStatusTone } from '@/lib/website';
import { cn } from '@/lib/utils';
import { show as adminShow } from '@/routes/admin/websites';
import { index as adminMarketing } from '@/routes/admin/websites/marketing';
import { index as adminMessages } from '@/routes/admin/websites/messages';
import { index as adminProducts } from '@/routes/admin/websites/products';
import { edit as adminSettings } from '@/routes/admin/websites/settings';
import { show } from '@/routes/websites';
import { index as coupons } from '@/routes/websites/coupons';
import { show as integration } from '@/routes/websites/integration';
import { index as marketing } from '@/routes/websites/marketing';
import { index as messages } from '@/routes/websites/messages';
import { index as orders } from '@/routes/websites/orders';
import { index as products } from '@/routes/websites/products';
import { edit as settings } from '@/routes/websites/settings';
import type { OverviewSection, SettingsSection } from '@/lib/website-sections';

/** Every place the menu leads to. */
export type WebsitePlace =
    | OverviewSection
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
                website_switcher?: { id: string; name: string }[];
            }
        ).website_switcher ?? [];
    const standalone = scope === 'partner' && DAY_TO_DAY.includes(current);
    const groups = menu(website.id, scope === 'admin', canManage);
    const here = groups
        .flatMap((group) => group.items)
        .find((item) => item.place === current);
    const Here = here?.icon ?? LayoutDashboard;

    const nav = groups.map((group) => (
        <div key={group.key}>
            <p className="text-muted-foreground text-2xs mb-1 px-2.5 font-semibold tracking-wide uppercase">
                {t(`website.menu.group.${group.key}`)}
            </p>
            <ul className="space-y-0.5">
                {group.items.map(({ place, icon: Icon, href }) => (
                    <li key={place}>
                        <Link
                            href={href}
                            aria-current={
                                place === current ? 'page' : undefined
                            }
                            className={cn(
                                'hover:bg-muted flex min-h-10 items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm transition-colors lg:min-h-9',
                                place === current &&
                                    'bg-primary/10 text-primary hover:bg-primary/10 font-semibold',
                            )}
                        >
                            <Icon
                                aria-hidden="true"
                                className="size-4 shrink-0"
                            />
                            <span className="min-w-0 flex-1">
                                {t(`website.menu.${place}`)}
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
            <div className="bg-card flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border p-4">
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
                        <p className="truncate font-semibold">{website.name}</p>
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
                        <ExternalLink aria-hidden="true" className="size-4" />
                        {t('website.menu.visit')}
                    </a>
                )}
            </div>

            {standalone ? (
                <div className="space-y-5">
                    <div className="flex flex-wrap items-center gap-2">
                        {switcher.length > 1 && placeUrl[current] && (
                            <NativeSelect
                                size="sm"
                                aria-label={t('website.menu.switch')}
                                value={website.id}
                                onChange={(event) =>
                                    router.visit(
                                        placeUrl[current]!(event.target.value),
                                    )
                                }
                                className="w-56"
                                data-test="website-switcher"
                            >
                                {switcher.map((one) => (
                                    <option key={one.id} value={one.id}>
                                        {one.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        )}
                        <Link
                            href={show.url(website.id)}
                            className="hover:bg-muted inline-flex min-h-8 items-center gap-2 rounded-lg border px-3 text-sm font-medium"
                        >
                            {t('website.menu.manage')}
                        </Link>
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
                                {t(`website.menu.${current}`)}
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
    const section = (place: SettingsSection, icon: LucideIcon): Item => ({
        place,
        icon,
        href: (admin ? adminSettings : settings).url(id, {
            query: { section: place },
        }),
    });
    const part = (place: OverviewSection, icon: LucideIcon): Item => ({
        place,
        icon,
        href: admin
            ? adminShow.url(id)
            : show.url(id, {
                  query: place === 'overview' ? {} : { section: place },
              }),
    });

    const account: Item[] = admin
        ? []
        : [part('billing', Receipt), part('status', Power)];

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
                    href: (admin ? adminProducts : products).url(id),
                },
                ...(admin
                    ? []
                    : ([
                          {
                              place: 'orders',
                              icon: ShoppingBag,
                              href: orders.url(id),
                          },
                          {
                              place: 'coupons',
                              icon: TicketPercent,
                              href: coupons.url(id),
                          },
                      ] as Item[])),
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
                    href: (admin ? adminMessages : messages).url(id),
                },
                section('notifications', Bell),
                section('checkout', CreditCard),
                {
                    place: 'marketing',
                    icon: Megaphone,
                    href: (admin ? adminMarketing : marketing).url(id),
                },
            ],
        },
        {
            key: 'account',
            items: [
                ...account,
                ...(admin
                    ? []
                    : ([
                          {
                              place: 'integration',
                              icon: Plug,
                              href: integration.url(id),
                          },
                      ] as Item[])),
            ],
        },
    ];

    return groups
        .map((group) => ({
            ...group,
            // A Partner's Manage website is the website's settings only.
            items: admin
                ? group.items
                : group.items.filter(
                      (item) => !DAY_TO_DAY.includes(item.place),
                  ),
        }))
        .filter((group) => group.items.length > 0);
}
