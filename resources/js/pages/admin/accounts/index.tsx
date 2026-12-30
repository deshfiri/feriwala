import { Head, Link, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Ban,
    Building2,
    CalendarClock,
    CalendarX,
    CreditCard,
    FileText,
    Lock,
    ShieldQuestion,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import PhoneText from '@/components/phone-text';
import CopyableText from '@/components/copyable-text';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import type { StatCardTone } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { create, index, show } from '@/routes/admin/accounts';
import type { AccountDirectoryRow, Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD_PROPS = ['accounts', 'summary'];
/** The list's filters, counted for the phone's Filter button. */
const FILTER_KEYS = [
    'state',
    'facility',
    'kyc_reverification',
    'package',
    'wallet_restriction',
];

type Summary = {
    total: number;
    kyc_pending: number;
    payment_pending: number;
    approval_pending: number;
    active: number;
    suspended: number;
    expired: number;
    reverification_required: number;
};

/**
 * Every Client/Partner business, as an operations list.
 *
 * The activation queue answers "who is waiting on us". This answers "who are
 * our accounts" — the question that previously had no screen at all, leaving a
 * trading business reachable only by knowing its URL.
 *
 * A directory, not a dossier: no KYC document, payout detail or wallet figure
 * appears here. Those live on the detail page behind their own abilities.
 */
export default function AdminAccountsIndex({
    accounts,
    summary,
    packages,
}: {
    accounts: Paginator<AccountDirectoryRow>;
    summary: Summary;
    packages: { id: string; name: string }[];
}) {
    const { t, locale } = useTranslation();
    const permissions = usePage().props.permissions ?? {};
    const { getFilter, setFilter } = useTableQuery({ only: RELOAD_PROPS });

    const formatDate = (value: string | null) =>
        value === null
            ? '—'
            : new Date(value).toLocaleDateString(locale, {
                  day: 'numeric',
                  month: 'short',
                  year: 'numeric',
              });

    // Each tile is a filter, not an ornament: the number tells a staff member
    // where the work is, and clicking it takes them to exactly those accounts.
    const tiles: {
        key: string;
        label: string;
        count: number;
        icon: LucideIcon;
        tone: StatCardTone;
        state?: string;
    }[] = [
        {
            key: 'kyc_pending',
            label: t('accounts.summary.kyc_pending'),
            count: summary.kyc_pending,
            icon: FileText,
            tone: 'info',
        },
        {
            key: 'payment_pending',
            label: t('accounts.summary.payment_pending'),
            count: summary.payment_pending,
            icon: CreditCard,
            tone: 'warning',
        },
        {
            key: 'approval_pending',
            label: t('accounts.summary.approval_pending'),
            count: summary.approval_pending,
            icon: CalendarClock,
            tone: 'warning',
        },
        {
            key: 'active',
            label: t('accounts.summary.active'),
            count: summary.active,
            icon: BadgeCheck,
            tone: 'success',
            state: 'trading',
        },
        {
            key: 'suspended',
            label: t('accounts.summary.suspended'),
            count: summary.suspended,
            icon: Ban,
            tone: 'danger',
            state: 'halted',
        },
        {
            key: 'expired',
            label: t('accounts.summary.expired'),
            count: summary.expired,
            icon: CalendarX,
            tone: 'danger',
            state: 'expired',
        },
        {
            key: 'reverification_required',
            label: t('accounts.summary.reverification_required'),
            count: summary.reverification_required,
            icon: ShieldQuestion,
            tone: 'info',
        },
    ];

    const columns: Column<AccountDirectoryRow>[] = [
        {
            key: 'partner_number',
            header: t('accounts.columns.partner_number'),
            // Wide enough for a whole business ID: its serial is at the end.
            width: '13rem',
            // On a phone card the business heads it; the number is a line.
            card: 'field',
            cell: (row) =>
                row.partner_number === null ? (
                    '—'
                ) : (
                    <CopyableText
                        value={row.partner_number}
                        label={t('accounts.columns.partner_number')}
                        // Its bleed margin makes the cell measure it 12px
                        // short and cut the ID, at any width; it is never
                        // long, so let it be whole.
                        className="max-w-none"
                    />
                ),
        },
        {
            key: 'name',
            header: t('accounts.columns.business'),
            sortable: true,
            card: 'title',
            cell: (row) => (
                <div className="min-w-0 md:max-w-64 2xl:max-w-none">
                    {/* Whole on a phone card, which it heads; one line in the table. */}
                    <div className="font-medium md:truncate">{row.name}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {[row.owner, row.email].filter(Boolean).join(' · ')}
                    </div>
                </div>
            ),
        },
        {
            key: 'contact',
            header: t('accounts.columns.contact'),
            priority: 'secondary',
            cell: (row) => (
                <div className="min-w-0 text-xs">
                    {/* Verification is stated in words, never by colour or a
                        bare tick (§33.9). */}
                    <div className="break-words md:truncate">
                        {row.email ?? '—'}
                        <span className="whitespace-nowrap">
                            {' · '}
                            {row.email_verified
                                ? t('accounts.verified')
                                : t('accounts.unverified')}
                        </span>
                    </div>
                    <div className="text-muted-foreground truncate">
                        <PhoneText number={row.mobile} />
                        {' · '}
                        {row.mobile_verified
                            ? t('accounts.verified')
                            : t('accounts.unverified')}
                    </div>
                </div>
            ),
        },
        {
            key: 'package',
            header: t('accounts.columns.package'),
            priority: 'secondary',
            card: 'hidden',
            cell: (row) => (
                <div className="min-w-0 text-xs">
                    <div className="truncate">{row.package ?? '—'}</div>
                    <div className="text-muted-foreground truncate">
                        {row.package_status ?? '—'}
                    </div>
                </div>
            ),
        },
        {
            key: 'status',
            header: t('accounts.columns.status'),
            cell: (row) => (
                <span className="inline-flex flex-wrap items-center gap-1.5">
                    <StatusPill
                        tone={row.status_tone}
                        label={row.status_label}
                    />
                    {/* Beside the status, never in its place (D137). */}
                    {(row.restrictions_in_force ?? 0) > 0 && (
                        <StatusPill
                            tone="warning"
                            icon={Lock}
                            label={t('restriction.panel.pill', {
                                count: row.restrictions_in_force ?? 0,
                            })}
                        />
                    )}
                </span>
            ),
        },
        {
            key: 'created_at',
            header: t('accounts.columns.registered'),
            sortable: true,
            priority: 'secondary',
            cell: (row) => formatDate(row.registered_at),
        },
        {
            key: 'activated_at',
            header: t('accounts.columns.activated'),
            sortable: true,
            priority: 'secondary',
            card: 'hidden',
            cell: (row) => formatDate(row.activated_at),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={show(row.id)}>{t('accounts.open')}</Link>
                </Button>
            ),
        },
    ];

    const filterSelect = (
        key: string,
        label: string,
        options: { value: string; label: string }[],
    ) => (
        <Select
            value={getFilter(key) ?? ALL}
            onValueChange={(value) =>
                setFilter(key, value === ALL ? undefined : value)
            }
        >
            <SelectTrigger size="sm" className="w-52" aria-label={label}>
                <SelectValue placeholder={label} />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ALL}>{label}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <>
            <Head title={t('accounts.title')} />

            <PageContainer>
                <PageHeader
                    title={t('accounts.title')}
                    description={t('accounts.description')}
                    actions={
                        permissions['account.create'] ? (
                            <Button asChild>
                                <Link href={create()}>
                                    {t('nav.add_account')}
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {/* The same cards, seven to a row, as the Supplier workspace. */}
                <StatCardGrid className="sm:grid-cols-4 2xl:grid-cols-7">
                    {tiles.map((tile) => (
                        <button
                            key={tile.key}
                            type="button"
                            onClick={() =>
                                tile.state
                                    ? setFilter('state', tile.state)
                                    : setFilter('state', undefined)
                            }
                            className="focus-visible:ring-ring h-full rounded-xl text-left focus-visible:ring-2 focus-visible:outline-none"
                            data-test={`account-tile-${tile.key}`}
                        >
                            <StatCard
                                className="hover:bg-accent/40 h-full transition"
                                label={tile.label}
                                value={tile.count.toLocaleString(locale)}
                                icon={tile.icon}
                                tone={tile.tone}
                            />
                        </button>
                    ))}
                </StatCardGrid>

                <DataTable
                    columns={columns}
                    paginator={accounts}
                    rowKey={(row) => row.id}
                    caption={t('accounts.title')}
                    searchPlaceholder={t('common.search.partners')}
                    searchHelp={t('accounts.search_placeholder')}
                    onlyReload={RELOAD_PROPS}
                    activeFilters={
                        FILTER_KEYS.filter(
                            (key) => getFilter(key) !== undefined,
                        ).length
                    }
                    filters={
                        <div className="flex flex-wrap items-center gap-2">
                            {filterSelect(
                                'state',
                                t('accounts.filters.state'),
                                [
                                    {
                                        value: 'trading',
                                        label: t('accounts.states.trading'),
                                    },
                                    {
                                        value: 'onboarding',
                                        label: t('accounts.states.onboarding'),
                                    },
                                    {
                                        value: 'halted',
                                        label: t('accounts.states.halted'),
                                    },
                                    {
                                        value: 'expired',
                                        label: t('accounts.states.expired'),
                                    },
                                    {
                                        value: 'closed',
                                        label: t('accounts.states.closed'),
                                    },
                                ],
                            )}
                            {filterSelect(
                                'facility',
                                t('accounts.filters.facility'),
                                [
                                    {
                                        value: 'wholesale',
                                        label: t(
                                            'accounts.facilities.wholesale',
                                        ),
                                    },
                                    {
                                        value: 'partner_selling',
                                        label: t(
                                            'accounts.facilities.partner_selling',
                                        ),
                                    },
                                    {
                                        value: 'both',
                                        label: t('accounts.facilities.both'),
                                    },
                                ],
                            )}
                            {filterSelect(
                                'kyc_reverification',
                                t('accounts.filters.reverification'),
                                [
                                    {
                                        value: 'required',
                                        label: t(
                                            'accounts.reverification.required',
                                        ),
                                    },
                                    {
                                        value: 'overdue',
                                        label: t(
                                            'accounts.reverification.overdue',
                                        ),
                                    },
                                    {
                                        value: 'none',
                                        label: t(
                                            'accounts.reverification.none',
                                        ),
                                    },
                                ],
                            )}
                            {filterSelect(
                                'package',
                                t('accounts.filters.package'),
                                packages.map((p) => ({
                                    value: p.id,
                                    label: p.name,
                                })),
                            )}
                            {filterSelect(
                                'wallet_restriction',
                                t('accounts.filters.wallet'),
                                [
                                    {
                                        value: 'restricted',
                                        label: t('accounts.wallet.restricted'),
                                    },
                                ],
                            )}
                        </div>
                    }
                    emptyState={
                        <ListEmptyState
                            icon={Building2}
                            title={t('accounts.empty_title')}
                            description={t('accounts.empty_description')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminAccountsIndex.layout = {
    breadcrumbs: [
        {
            title: 'nav.partners',
            href: index(),
        },
    ],
};
