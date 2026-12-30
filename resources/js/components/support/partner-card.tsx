import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    Building2,
    ClipboardList,
    LayoutGrid,
    Mail,
    MonitorSmartphone,
    Package,
    Phone,
    User,
    Wallet,
    type LucideIcon,
} from '@/components/icons';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { PersonAvatar, useAgo } from '@/components/support/support-ui';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { show } from '@/routes/admin/support';
import type { StatusTone } from '@/lib/status';
import { websiteStatusTone } from '@/lib/website';

export type SupportPartner = {
    /** A partner business, or a vendor (D137). */
    kind?: 'partner' | 'vendor';
    id: string;
    name: string;
    partner_number: string | null;
    status_label: string;
    status_tone: StatusTone;
    account_type: string;
    package: {
        name: string | null;
        status_label: string | null;
        status_tone: StatusTone;
        expires_at: string | null;
    } | null;
    owner: { name: string; email: string | null; mobile: string | null } | null;
    websites: {
        id: string;
        name: string;
        address: string | null;
        status: string;
        status_label: string;
        url: string | null;
    }[];
    counts: { orders: number; open_tickets: number };
    links: {
        account: string | null;
        orders: string | null;
        wallet: string | null;
        dashboard: string | null;
    };
    related_url: string | null;
    recent_tickets: {
        id: string;
        reference: string;
        subject: string;
        status_label: string;
        status_tone: StatusTone;
        at: string;
    }[];
};

/**
 * The partner behind a ticket, beside the conversation: who they are, how to
 * reach them, and one click into their account, orders, wallet, websites or
 * their own dashboard, so a problem is looked into without hunting for it.
 */
export default function PartnerCard({ partner }: { partner: SupportPartner }) {
    const { t, locale } = useTranslation();

    const actions: {
        key: string;
        href: string | null;
        icon: LucideIcon;
        label: string;
        external?: boolean;
    }[] = [
        {
            key: 'account',
            href: partner.links.account,
            icon: Building2,
            label: t('support.partner_panel.account'),
        },
        {
            key: 'orders',
            href: partner.links.orders,
            icon: ClipboardList,
            label: t('support.partner_panel.orders', {
                count: String(partner.counts.orders),
            }),
        },
        {
            key: 'wallet',
            href: partner.links.wallet,
            icon: Wallet,
            label: t('support.partner_panel.wallet'),
        },
        {
            key: 'dashboard',
            href: partner.links.dashboard,
            icon: LayoutGrid,
            label: t('support.partner_panel.dashboard'),
            external: true,
        },
    ];
    const shown = actions.filter((action) => action.href !== null);

    return (
        <SectionCard
            title={
                partner.kind === 'vendor'
                    ? t('support.partner_panel.vendor')
                    : t('support.partner_panel.title')
            }
        >
            <div className="grid gap-4">
                <div className="flex items-start gap-3">
                    <PersonAvatar name={partner.name} size="lg" />
                    <div className="grid min-w-0 flex-1 gap-1">
                        {partner.links.account ? (
                            <Link
                                href={partner.links.account}
                                className="truncate font-semibold underline-offset-4 hover:underline max-sm:wrap-break-word max-sm:whitespace-normal"
                            >
                                {partner.name}
                            </Link>
                        ) : (
                            <span className="truncate font-semibold max-sm:wrap-break-word max-sm:whitespace-normal">
                                {partner.name}
                            </span>
                        )}
                        <span className="text-muted-foreground text-xs">
                            {[partner.partner_number, partner.account_type]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                        <div className="flex flex-wrap gap-1">
                            <StatusPill
                                tone={partner.status_tone}
                                label={partner.status_label}
                            />
                        </div>
                    </div>
                </div>

                {partner.owner && (
                    <ul className="grid gap-2 text-sm">
                        <Row icon={User}>{partner.owner.name}</Row>
                        {partner.owner.mobile && (
                            <Row icon={Phone}>
                                <a
                                    href={`tel:${partner.owner.mobile}`}
                                    className="underline-offset-4 hover:underline"
                                >
                                    {partner.owner.mobile}
                                </a>
                            </Row>
                        )}
                        {partner.owner.email && (
                            <Row icon={Mail}>
                                <a
                                    href={`mailto:${partner.owner.email}`}
                                    className="truncate underline-offset-4 hover:underline"
                                >
                                    {partner.owner.email}
                                </a>
                            </Row>
                        )}
                        {partner.package?.name && (
                            <Row icon={Package}>
                                <span className="inline-flex flex-wrap items-center gap-1.5">
                                    {partner.package.name}
                                    {partner.package.status_label &&
                                        partner.package.status_tone !==
                                            'success' && (
                                            <StatusPill
                                                tone={
                                                    partner.package.status_tone
                                                }
                                                label={
                                                    partner.package.status_label
                                                }
                                            />
                                        )}
                                    {partner.package.expires_at && (
                                        <span className="text-muted-foreground text-xs">
                                            {t('support.partner_panel.until', {
                                                date: new Date(
                                                    partner.package.expires_at,
                                                ).toLocaleDateString(locale, {
                                                    dateStyle: 'medium',
                                                }),
                                            })}
                                        </span>
                                    )}
                                </span>
                            </Row>
                        )}
                    </ul>
                )}

                {shown.length > 0 && (
                    <div className="grid grid-cols-2 gap-2">
                        {shown.map((action) => {
                            const Icon = action.icon;
                            const content = (
                                <>
                                    <Icon aria-hidden />
                                    <span className="truncate">
                                        {action.label}
                                    </span>
                                </>
                            );

                            return (
                                <Button
                                    key={action.key}
                                    variant="outline"
                                    size="sm"
                                    // On a phone, half a card is too narrow for
                                    // an icon and a label side by side: the
                                    // icon goes above its label, as on a
                                    // phone's own quick actions. (`h-auto!`:
                                    // app.css holds a button's height outside
                                    // the layers.)
                                    className="justify-start max-sm:h-auto! max-sm:flex-col max-sm:justify-center max-sm:gap-1 max-sm:py-2.5"
                                    asChild
                                >
                                    {action.external ? (
                                        // A signed link opened as a full page, like the account screen's.
                                        <a
                                            href={action.href ?? undefined}
                                            target="_blank"
                                            rel="noopener"
                                            title={t(
                                                'account.dashboard_access.open_hint',
                                            )}
                                        >
                                            {content}
                                        </a>
                                    ) : (
                                        <Link href={action.href ?? ''}>
                                            {content}
                                        </Link>
                                    )}
                                </Button>
                            );
                        })}
                    </div>
                )}

                {partner.websites.length > 0 && (
                    <div className="grid gap-2">
                        <h3 className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                            {t('support.partner_panel.websites')}
                        </h3>
                        <ul className="divide-y rounded-lg border">
                            {partner.websites.map((website) => (
                                <li
                                    key={website.id}
                                    className="flex items-center gap-2 px-3 py-2 text-sm"
                                >
                                    <MonitorSmartphone
                                        className="text-muted-foreground size-4 shrink-0"
                                        aria-hidden
                                    />
                                    <div className="grid min-w-0 flex-1">
                                        {website.url ? (
                                            <Link
                                                href={website.url}
                                                className="truncate font-medium underline-offset-4 hover:underline"
                                            >
                                                {website.name}
                                            </Link>
                                        ) : (
                                            <span className="truncate font-medium">
                                                {website.name}
                                            </span>
                                        )}
                                        {website.address && (
                                            <span className="text-muted-foreground truncate text-xs">
                                                {website.address}
                                            </span>
                                        )}
                                    </div>
                                    <StatusPill
                                        tone={websiteStatusTone(website.status)}
                                        label={website.status_label}
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}

/** The partner's other tickets this agent may see, newest activity first. */
export function PartnerTickets({ partner }: { partner: SupportPartner }) {
    const { t } = useTranslation();
    const ago = useAgo();

    return (
        <SectionCard
            title={t('support.partner_panel.other_tickets')}
            description={t('support.partner_panel.open_count', {
                count: String(partner.counts.open_tickets),
            })}
            contentClassName="p-0"
        >
            {partner.recent_tickets.length === 0 ? (
                <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                    {t('support.partner_panel.no_other_tickets')}
                </p>
            ) : (
                <ul className="divide-y">
                    {partner.recent_tickets.map((ticket) => (
                        <li key={ticket.id}>
                            <Link
                                href={show(ticket.id)}
                                className="hover:bg-accent/50 flex items-start gap-3 px-4 py-3 transition-colors sm:px-5"
                            >
                                <div className="grid min-w-0 flex-1 gap-0.5">
                                    <span className="truncate text-sm font-medium">
                                        {ticket.subject}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        <span className="font-mono">
                                            {ticket.reference}
                                        </span>{' '}
                                        · {ago(ticket.at)}
                                    </span>
                                </div>
                                <StatusPill
                                    tone={ticket.status_tone}
                                    label={ticket.status_label}
                                />
                                <ArrowUpRight
                                    className="text-muted-foreground mt-0.5 size-4 shrink-0"
                                    aria-hidden
                                />
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

function Row({
    icon: Icon,
    children,
}: {
    icon: LucideIcon;
    children: React.ReactNode;
}) {
    return (
        <li className="flex min-w-0 items-center gap-2.5">
            <Icon
                className="text-muted-foreground size-4 shrink-0"
                aria-hidden
            />
            <span className="min-w-0 truncate">{children}</span>
        </li>
    );
}
