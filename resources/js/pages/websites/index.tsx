import { Head, Link } from '@inertiajs/react';
import {
    Globe,
    PackageSearch,
    Palette,
    Plus,
    Settings2,
    ShoppingBag,
    TicketPercent,
} from 'lucide-react';
import DetailList, { DetailItem } from '@/components/detail-list';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import WebsiteDaysLeft from '@/components/website-days-left';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { websiteHealthTone, websiteStatusTone } from '@/lib/website';
import { create, index, show } from '@/routes/websites';
import { index as coupons } from '@/routes/websites/coupons';
import { index as businessOrders } from '@/routes/orders';
import { index as products } from '@/routes/websites/products';
import { edit as settings } from '@/routes/websites/settings';
import type {
    WebsiteAllocationCard,
    WebsiteEntitlement,
    WebsiteOwnerSummary,
} from '@/types/website';

type Props = {
    allocations: WebsiteAllocationCard[];
    websites: WebsiteOwnerSummary[];
    entitlement: WebsiteEntitlement;
    can: { create: boolean };
};

/**
 * The account's own storefronts (§16, P5-8).
 *
 * Websites a package purchase entitles the account to lead the page, one card
 * each, with the domain and hosting period counted from the confirmed purchase
 * (§16.2). Every figure is the server's — including the days remaining — so
 * this page formats dates and nothing more.
 *
 * What the package allows is said in words before the button rather than by the
 * button being missing: "your package allows one website and you have one" is
 * an answer somebody can act on; a door that is simply not there is not.
 */
export default function Websites({
    allocations,
    websites,
    entitlement,
    can,
}: Props) {
    const { t, locale } = useTranslation();

    const atLimit =
        entitlement.remaining !== null && entitlement.remaining <= 0;
    const mayRequest =
        can.create && entitlement.allowed && !entitlement.expired && !atLimit;

    // Counts in the reader's own digits, as the dates are.
    const count = (value: number) => value.toLocaleString(locale);

    const allowance =
        entitlement.limit === null
            ? t('website.index.allowance_unlimited', {
                  used: count(entitlement.used),
              })
            : t('website.index.allowance', {
                  used: count(entitlement.used),
                  limit: count(entitlement.limit),
              });

    // Websites already shown on an allocation card are not listed twice.
    const allocated = new Set(
        allocations.flatMap((card) =>
            card.website === null ? [] : [card.website.id],
        ),
    );
    const otherWebsites = websites.filter(
        (website) => !allocated.has(website.id),
    );

    const hasAnything = allocations.length > 0 || websites.length > 0;

    return (
        <>
            <Head title={t('website.title')} />

            <PageContainer>
                <PageHeader
                    title={t('website.title')}
                    description={t('website.subtitle')}
                    actions={
                        mayRequest ? (
                            <Button asChild size="sm">
                                <Link href={create()}>
                                    <Plus aria-hidden="true" />
                                    {t('website.index.request')}
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {!entitlement.allowed && (
                    <div
                        className="border-warning bg-warning-subtle rounded-xl border p-4 text-sm"
                        role="status"
                    >
                        {t('website.index.not_entitled')}
                    </div>
                )}

                {entitlement.allowed && entitlement.expired && (
                    <div
                        className="border-warning bg-warning-subtle rounded-xl border p-4 text-sm"
                        role="status"
                    >
                        {t('website.index.entitlement_expired')}
                    </div>
                )}

                {entitlement.allowed && !entitlement.expired && atLimit && (
                    <div
                        className="border-warning bg-warning-subtle rounded-xl border p-4 text-sm"
                        role="status"
                    >
                        {t('website.index.limit_reached', {
                            limit: count(entitlement.limit ?? 0),
                        })}
                    </div>
                )}

                {!hasAnything && (
                    <EmptyState
                        icon={Globe}
                        title={t('website.index.empty_title')}
                        description={t('website.index.empty_body')}
                        action={
                            mayRequest ? (
                                <Button asChild>
                                    <Link href={create()}>
                                        {t('website.index.request')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                )}

                {allocations.length > 0 && (
                    <section
                        aria-labelledby="package-websites-title"
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <h2
                                id="package-websites-title"
                                className="text-base font-semibold tracking-tight"
                            >
                                {t('website.allocation.section_title')}
                            </h2>
                            <p className="text-muted-foreground max-w-3xl text-sm">
                                {t('website.allocation.section_hint')}
                            </p>
                        </div>

                        <div className="grid gap-4 lg:grid-cols-2">
                            {allocations.map((card) => (
                                <AllocationCard
                                    key={card.id}
                                    card={card}
                                    maySetUp={mayRequest}
                                />
                            ))}
                        </div>
                    </section>
                )}

                {otherWebsites.length > 0 && (
                    <SectionCard
                        title={
                            allocations.length > 0
                                ? t('website.index.other_websites')
                                : t('website.title')
                        }
                        description={
                            allocations.length > 0
                                ? t('website.index.other_websites_hint')
                                : allowance
                        }
                    >
                        <ul className="divide-border divide-y">
                            {otherWebsites.map((website) => (
                                <li
                                    key={website.id}
                                    className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <Link
                                            href={show(website.id)}
                                            className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                                        >
                                            {website.name}
                                        </Link>
                                        <div className="text-muted-foreground truncate font-mono text-xs">
                                            {website.host}
                                        </div>
                                        <div className="pt-1">
                                            <WebsiteDaysLeft
                                                left={website.time_left}
                                            />
                                        </div>
                                        {website.outstanding_charges > 0 && (
                                            <div className="text-warning-foreground text-xs font-medium">
                                                {t(
                                                    'website.index.outstanding',
                                                    {
                                                        count: String(
                                                            website.outstanding_charges,
                                                        ),
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex flex-col items-start gap-1 sm:items-end">
                                        <StatusPill
                                            tone={websiteStatusTone(
                                                website.status,
                                            )}
                                            label={website.status_label}
                                        />
                                        <StatusPill
                                            tone={websiteHealthTone(
                                                website.connection_health,
                                            )}
                                            label={t(
                                                `website.health.${website.connection_health}`,
                                            )}
                                        />
                                        <Button size="sm" asChild>
                                            <Link href={show(website.id)}>
                                                {t('website.allocation.open')}
                                            </Link>
                                        </Button>
                                        <span className="text-muted-foreground text-xs">
                                            {t('website.show.last_synced')}:{' '}
                                            {website.last_synced_at
                                                ? new Date(
                                                      website.last_synced_at,
                                                  ).toLocaleString(locale)
                                                : t(
                                                      'website.show.never_synced',
                                                  )}
                                        </span>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

/**
 * One package-allocated website: who it belongs to, where it lives, and how
 * long its domain and hosting run.
 */
function AllocationCard({
    card,
    maySetUp,
}: {
    card: WebsiteAllocationCard;
    maySetUp: boolean;
}) {
    const { t } = useTranslation();

    return (
        <article
            data-test={`allocation-${card.id}`}
            className="bg-card text-card-foreground flex flex-col gap-4 rounded-xl border p-5 shadow-sm"
        >
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                    <h3 className="truncate text-lg font-semibold tracking-tight">
                        {card.name}
                    </h3>
                    {card.package_name && (
                        <p className="text-muted-foreground text-xs">
                            {t('website.allocation.package')}:{' '}
                            {card.package_name}
                        </p>
                    )}
                </div>
                {/* Label carries the state, never colour alone (§33.9). */}
                <StatusPill tone={card.status_tone} label={card.status_label} />
            </header>

            <DetailList>
                <DetailItem label={t('website.allocation.website_address')}>
                    {card.website ? (
                        <a
                            href={card.website.url}
                            target="_blank"
                            rel="noreferrer"
                            className="font-mono text-xs underline-offset-4 hover:underline"
                        >
                            {card.website.host}
                        </a>
                    ) : (
                        <span className="text-muted-foreground font-normal">
                            {t('website.allocation.not_set_up')}
                        </span>
                    )}
                </DetailItem>
                {card.domain_name !== card.website?.host && (
                    <DetailItem label={t('website.allocation.domain_name')}>
                        {card.domain_name ?? (
                            <span className="text-muted-foreground font-normal">
                                {t('website.allocation.not_registered')}
                            </span>
                        )}
                    </DetailItem>
                )}
            </DetailList>

            <WebsiteDaysLeft left={card.time_left} />

            <footer className="mt-auto flex flex-wrap gap-2">
                {card.website ? (
                    <>
                        <Button asChild className="w-full sm:w-auto">
                            <Link href={show(card.website.id)}>
                                <Settings2 aria-hidden="true" />
                                {t('website.allocation.open')}
                            </Link>
                        </Button>
                        {shortcuts(card.website.id).map(
                            ({ place, icon: Icon, href }) => (
                                <Button
                                    key={place}
                                    asChild
                                    variant="outline"
                                    className="flex-1 sm:flex-none"
                                >
                                    <Link href={href}>
                                        <Icon aria-hidden="true" />
                                        {t(`website.menu.${place}`)}
                                    </Link>
                                </Button>
                            ),
                        )}
                    </>
                ) : (
                    // An expired term is renewed, not set up.
                    maySetUp &&
                    card.status !== 'expired' && (
                        <Button asChild size="sm">
                            <Link href={create()}>
                                {t('website.allocation.set_up')}
                            </Link>
                        </Button>
                    )
                )}
            </footer>
        </article>
    );
}

/** The pages a shopkeeper opens most, straight from the card. */
function shortcuts(id: string) {
    return [
        {
            place: 'orders',
            icon: ShoppingBag,
            // On the main Orders page, filtered to this website (D68).
            href: businessOrders.url({
                query: { section: 'store', store: `website:${id}` },
            }),
        },
        { place: 'products', icon: PackageSearch, href: products.url(id) },
        { place: 'coupons', icon: TicketPercent, href: coupons.url(id) },
        {
            place: 'design',
            icon: Palette,
            href: settings.url(id, { query: { section: 'design' } }),
        },
    ];
}

Websites.layout = {
    breadcrumbs: [
        {
            title: 'nav.websites',
            href: index(),
        },
    ],
};
