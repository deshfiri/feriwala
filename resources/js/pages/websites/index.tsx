import { Head, Link } from '@inertiajs/react';
import {
    Clock,
    Globe,
    Lock,
    PackageSearch,
    Palette,
    Server,
    Settings2,
    ShoppingBag,
    Store,
    TicketPercent,
    Wrench,
} from 'lucide-react';
import DetailList, { DetailItem } from '@/components/detail-list';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import WebsiteDaysLeft, {
    useDaysLeftWords,
} from '@/components/website-days-left';
import WebsiteStatCards from '@/components/website-stat-cards';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { websiteHealthTone, websiteStatusTone } from '@/lib/website';
import { settingsUrl } from '@/lib/website-sections';
import { index, show } from '@/routes/websites';
import { index as coupons } from '@/routes/websites/coupons';
import { storefront as storefrontOrders } from '@/routes/orders';
import { index as products } from '@/routes/websites/products';
import type {
    WebsiteAllocationCard,
    WebsiteEntitlement,
    WebsiteOwnerSummary,
    WebsiteTimeLeft,
} from '@/types/website';

type Props = {
    allocations: WebsiteAllocationCard[];
    websites: WebsiteOwnerSummary[];
    entitlement: WebsiteEntitlement;
};

/**
 * The account's own storefronts (§16, P5-8).
 *
 * Websites a package purchase entitles the account to lead the page, one card
 * each, with the domain and hosting period counted from the confirmed purchase
 * (§16.2). Every figure is the server's — including the days remaining — so
 * this page formats dates and nothing more.
 *
 * A partner never sets a website up: Banij does, from its admin panel (D125).
 * Until it has, this page says the setup is pending, in the same four cards a
 * website's own Store status opens with; it never offers a way to ask.
 */
export default function Websites({
    allocations,
    websites,
    entitlement,
}: Props) {
    const { t, locale } = useTranslation();

    const atLimit =
        entitlement.remaining !== null && entitlement.remaining <= 0;
    // The package includes a website and Banij has not set one up yet.
    const pending =
        entitlement.allowed &&
        !entitlement.expired &&
        websites.length === 0 &&
        allocations.every((card) => card.status === 'pending_setup');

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
    // The package has no website and there is none to manage: all locked.
    const locked = !entitlement.allowed && websites.length === 0;
    // While setup is pending the cards at the top say it all.
    const shownAllocations = pending ? [] : allocations;

    return (
        <>
            <Head title={t('website.title')} />

            <PageContainer>
                <PageHeader
                    title={t('website.title')}
                    description={t('website.subtitle')}
                />

                {pending && (
                    <SetupPending
                        timeLeft={allocations[0]?.time_left ?? null}
                    />
                )}

                {locked && (
                    <EmptyState
                        icon={Lock}
                        title={t('website.index.locked_title')}
                        description={t('website.index.locked_body')}
                        className="bg-card rounded-xl border shadow-sm"
                    />
                )}

                {!entitlement.allowed && !locked && (
                    <Notice tone="warning" role="status">
                        {t('website.index.not_entitled')}
                    </Notice>
                )}

                {entitlement.allowed && entitlement.expired && (
                    <Notice tone="warning" role="status">
                        {t('website.index.entitlement_expired')}
                    </Notice>
                )}

                {entitlement.allowed &&
                    !entitlement.expired &&
                    !pending &&
                    atLimit && (
                        <Notice tone="warning" role="status">
                            {t('website.index.limit_reached', {
                                limit: count(entitlement.limit ?? 0),
                            })}
                        </Notice>
                    )}

                {!hasAnything && !pending && !locked && (
                    <EmptyState
                        icon={Globe}
                        title={t('website.index.empty_title')}
                        description={t('website.index.empty_body')}
                    />
                )}

                {shownAllocations.length > 0 && (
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
                            {shownAllocations.map((card) => (
                                <AllocationCard key={card.id} card={card} />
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
function AllocationCard({ card }: { card: WebsiteAllocationCard }) {
    const { t } = useTranslation();

    return (
        <article
            data-test={`allocation-${card.id}`}
            className="bg-card text-card-foreground flex flex-col gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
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
                    {card.website?.url ? (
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

            {/* Not set up yet: Banij sets it up (D125), nothing to press. */}
            {card.website && (
                <footer className="mt-auto flex flex-wrap gap-2 max-sm:grid max-sm:grid-cols-2">
                    <Button
                        asChild
                        className="w-full max-sm:col-span-2 sm:w-auto"
                    >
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
                                className="flex-1 max-sm:gap-1.5 max-sm:px-2 sm:flex-none"
                            >
                                <Link href={href}>
                                    <Icon aria-hidden="true" />
                                    {t(`website.menu.${place}`)}
                                </Link>
                            </Button>
                        ),
                    )}
                </footer>
            )}
        </article>
    );
}

/**
 * The page before Banij has set the website up: the four cards a website's
 * Store status opens with, saying setup is pending and who does it, and how
 * long the package's domain and hosting run.
 */
function SetupPending({ timeLeft }: { timeLeft: WebsiteTimeLeft | null }) {
    const { t } = useTranslation();
    const words = useDaysLeftWords();

    const term = (kind: 'domain' | 'hosting') => {
        const left = timeLeft?.[kind] ?? null;

        return left === null
            ? t('website.allocation.not_set_up')
            : words(left.days_remaining);
    };

    return (
        <section data-test="website-setup-pending" className="space-y-4">
            <WebsiteStatCards>
                <StatCard
                    size="compact"
                    label={t('website.partner_status.store')}
                    value={t('website.statuses.setup_pending')}
                    icon={Store}
                    tone="warning"
                />
                <StatCard
                    size="compact"
                    label={t('website.index.set_up_by')}
                    value={t('website.index.banij')}
                    icon={Wrench}
                    tone="brand"
                />
                <StatCard
                    size="compact"
                    label={t('website.allocation.domain')}
                    value={term('domain')}
                    icon={Globe}
                    tone="info"
                />
                <StatCard
                    size="compact"
                    label={t('website.allocation.hosting')}
                    value={term('hosting')}
                    icon={Server}
                    tone="info"
                />
            </WebsiteStatCards>

            <EmptyState
                icon={Clock}
                title={t('website.index.setup_pending_title')}
                description={t('website.index.setup_pending_body')}
                className="bg-card rounded-xl border shadow-sm"
            />
        </section>
    );
}

/** The pages a shopkeeper opens most, straight from the card. */
function shortcuts(id: string) {
    return [
        {
            place: 'orders',
            icon: ShoppingBag,
            // On the main Orders page, filtered to this website (D68).
            href: storefrontOrders.url({
                query: { store: `website:${id}` },
            }),
        },
        { place: 'products', icon: PackageSearch, href: products.url(id) },
        { place: 'coupons', icon: TicketPercent, href: coupons.url(id) },
        {
            place: 'design',
            icon: Palette,
            href: settingsUrl(id, 'design'),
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
