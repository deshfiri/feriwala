import { Head, router, setLayoutProps } from '@inertiajs/react';
import { ArrowLeft, Pencil, Plus, TicketPercent, Trash2 } from 'lucide-react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import WebsiteCouponForm from '@/components/website-coupon-form';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import type { Column } from '@/types';
import AdminWebsiteCouponController from '@/actions/App/Http/Controllers/Admin/WebsiteCouponController';
import WebsiteCouponController from '@/actions/App/Http/Controllers/Erp/WebsiteCouponController';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import { go as manageWebsiteGo } from '@/routes/websites';
import type {
    WebsiteCouponChoices,
    WebsiteCouponRow,
    WebsiteSummary,
} from '@/types/website';

type Props = {
    /** Which side's routes it is on: staff edit coupons for the partner too. */
    scope?: 'partner' | 'admin';
    website: WebsiteSummary;
    /** The coupons the search and state filter leave. */
    coupons: WebsiteCouponRow[];
    choices: WebsiteCouponChoices;
    filters: { search: string | null; state: string | null };
    states: { value: string; label: string }[];
};

const TONES: Record<WebsiteCouponRow['state'], StatusTone> = {
    on: 'success',
    off: 'neutral',
    scheduled: 'info',
    expired: 'neutral',
    used_up: 'warning',
};

/**
 * The coupons a partner makes for their own website (D44): a table as in DF
 * Commerce, a switch for each, and one form to make or change one.
 */
export default function WebsiteCoupons({
    scope = 'partner',
    website,
    coupons,
    choices,
    filters,
    states,
}: Props) {
    const { t } = useTranslation();
    const admin = scope === 'admin';
    const api = admin ? AdminWebsiteCouponController : WebsiteCouponController;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    /** The coupon in the form: null closed, 'new' for a new one. */
    const [editing, setEditing] = useState<WebsiteCouponRow | 'new' | null>(
        null,
    );
    const [busy, setBusy] = useState<string | null>(null);

    const toggle = (coupon: WebsiteCouponRow) => {
        setBusy(coupon.id);
        router.patch(
            api.toggle.url({
                website: website.id,
                coupon: coupon.id,
            }),
            { is_active: !coupon.is_active },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const { setFilter } = useTableQuery({ only: ['coupons', 'filters'] });
    const filtered = Boolean(filters.search || filters.state);

    const valueCell = (coupon: WebsiteCouponRow) => {
        const limits = extras(coupon, t);

        return (
            <>
                {coupon.type === 'percent'
                    ? `${coupon.percent_off}%`
                    : coupon.amount_off?.formatted}
                {limits.length > 0 && (
                    <div className="text-muted-foreground text-xs">
                        {limits.join(' · ')}
                    </div>
                )}
            </>
        );
    };

    const stateCell = (coupon: WebsiteCouponRow) => (
        <div className="flex items-center gap-2">
            <ToggleSwitch
                checked={coupon.is_active}
                busy={busy === coupon.id}
                label={t('website.coupons.switch', { code: coupon.code })}
                onCheckedChange={() => toggle(coupon)}
            />
            <StatusPill
                tone={TONES[coupon.state]}
                label={t(`website.coupons.state.${coupon.state}`)}
            />
        </div>
    );

    const actionsCell = (coupon: WebsiteCouponRow) => (
        <div className="flex justify-end gap-2">
            <Button
                size="icon"
                variant="outline"
                aria-label={t('website.coupons.edit')}
                title={t('website.coupons.edit')}
                onClick={() => setEditing(coupon)}
            >
                <Pencil aria-hidden="true" />
            </Button>
            <ConfirmButton
                size="icon"
                variant="outline"
                className="text-danger"
                aria-label={t('website.coupons.remove')}
                title={t('website.coupons.remove')}
                onClick={() =>
                    router.delete(
                        api.destroy.url({
                            website: website.id,
                            coupon: coupon.id,
                        }),
                        { preserveScroll: true },
                    )
                }
            >
                <Trash2 aria-hidden="true" />
            </ConfirmButton>
        </div>
    );

    const columns: Column<WebsiteCouponRow>[] = [
        {
            key: 'code',
            header: t('website.coupons.column.code'),
            priority: 'primary',
            cell: (coupon) => (
                <>
                    <strong className="font-mono">{coupon.code}</strong>
                    {coupon.description && (
                        <div className="text-muted-foreground max-w-48 truncate text-xs">
                            {coupon.description}
                        </div>
                    )}
                </>
            ),
        },
        {
            key: 'scope',
            header: t('website.coupons.column.scope'),
            cell: (coupon) => (
                <>
                    <span className="bg-muted inline-block rounded-full px-2.5 py-0.5 text-xs whitespace-nowrap">
                        {t(`website.coupons.scope.${coupon.applies_to}`)}
                    </span>
                    <div className="text-muted-foreground mt-1 max-w-48 truncate text-xs">
                        {scopeNames(coupon)}
                    </div>
                </>
            ),
        },
        {
            key: 'type',
            header: t('website.coupons.column.type'),
            cell: (coupon) => t(`website.coupons.type.${coupon.type}`),
        },
        {
            key: 'value',
            header: t('website.coupons.column.value'),
            cell: valueCell,
        },
        {
            key: 'used',
            header: t('website.coupons.column.used'),
            cell: (coupon) =>
                coupon.usage_limit === null
                    ? coupon.uses
                    : `${coupon.uses} / ${coupon.usage_limit}`,
        },
        {
            key: 'given',
            header: t('website.coupons.column.given'),
            cell: (coupon) => coupon.discount_given.formatted,
        },
        {
            key: 'expires',
            header: t('website.coupons.column.expires'),
            cell: (coupon) =>
                coupon.expires_at ? day(coupon.expires_at) : '—',
        },
        {
            key: 'status',
            header: t('website.coupons.column.status'),
            priority: 'primary',
            cell: stateCell,
        },
        {
            key: 'actions',
            header: t('website.coupons.edit'),
            alwaysVisible: true,
            align: 'end',
            cell: actionsCell,
        },
    ];

    if (editing !== null) {
        return (
            <>
                <Head title={t('website.coupons.title')} />

                <WebsiteWorkspace
                    website={website}
                    scope={scope}
                    current="coupons"
                >
                    <PageHeader
                        title={t(
                            editing === 'new'
                                ? 'website.coupons.add'
                                : 'website.coupons.edit',
                        )}
                        description={t('website.coupons.form_help')}
                        actions={
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setEditing(null)}
                            >
                                <ArrowLeft aria-hidden="true" />
                                {t('website.coupons.title')}
                            </Button>
                        }
                    />
                    <WebsiteCouponForm
                        key={editing === 'new' ? 'new' : editing.id}
                        websiteId={website.id}
                        api={api}
                        coupon={editing === 'new' ? null : editing}
                        choices={choices}
                        onDone={() => setEditing(null)}
                    />
                </WebsiteWorkspace>
            </>
        );
    }

    return (
        <>
            <Head title={t('website.coupons.title')} />

            <WebsiteWorkspace website={website} scope={scope} current="coupons">
                <PageHeader
                    title={t('website.coupons.title')}
                    description={t('website.coupons.subtitle')}
                    actions={
                        <Button size="sm" onClick={() => setEditing('new')}>
                            <Plus aria-hidden="true" />
                            {t('website.coupons.add')}
                        </Button>
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={{
                        data: coupons,
                        current_page: 1,
                        last_page: 1,
                        per_page: Math.max(coupons.length, 1),
                        from: coupons.length > 0 ? 1 : null,
                        to: coupons.length > 0 ? coupons.length : null,
                        total: coupons.length,
                    }}
                    rowKey={(coupon) => coupon.id}
                    caption={t('website.coupons.title')}
                    searchPlaceholder={t('website.coupons.search')}
                    onlyReload={['coupons', 'filters']}
                    activeFilters={filters.state ? 1 : 0}
                    filters={
                        <NativeSelect
                            size="sm"
                            aria-label={t('website.coupons.column.status')}
                            value={filters.state ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'state',
                                    event.target.value || undefined,
                                )
                            }
                            className="w-auto min-w-36"
                            data-test="coupon-state-filter"
                        >
                            <option value="">
                                {t('website.coupons.all_states')}
                            </option>
                            {states.map((state) => (
                                <option key={state.value} value={state.value}>
                                    {state.label}
                                </option>
                            ))}
                        </NativeSelect>
                    }
                    renderCard={(coupon) => (
                        <div className="space-y-2">
                            <div className="flex items-center justify-between gap-2">
                                <strong className="font-mono">
                                    {coupon.code}
                                </strong>
                                {stateCell(coupon)}
                            </div>
                            <div className="text-sm">{valueCell(coupon)}</div>
                            {actionsCell(coupon)}
                        </div>
                    )}
                    emptyState={
                        filtered ? (
                            <EmptyState
                                icon={TicketPercent}
                                title={t('website.coupons.no_match')}
                                description={t('common.table.no_results')}
                            />
                        ) : (
                            <EmptyState
                                icon={TicketPercent}
                                title={t('website.coupons.empty')}
                                description={t('website.coupons.empty_help')}
                                action={
                                    <Button onClick={() => setEditing('new')}>
                                        <Plus aria-hidden="true" />
                                        {t('website.coupons.add')}
                                    </Button>
                                }
                            />
                        )
                    }
                />
            </WebsiteWorkspace>
        </>
    );
}

type Translate = (key: string, replace?: Record<string, string>) => string;

function day(value: string): string {
    return new Date(value).toLocaleDateString(undefined, {
        dateStyle: 'medium',
    });
}

/** The coupon's limits besides its value, in short parts. */
function extras(coupon: WebsiteCouponRow, t: Translate): string[] {
    return [
        coupon.max_discount_amount &&
            t('website.coupons.summary.up_to', {
                amount: coupon.max_discount_amount.formatted,
            }),
        coupon.min_order_amount &&
            t('website.coupons.summary.min', {
                amount: coupon.min_order_amount.formatted,
            }),
        coupon.eligible_quantity !== null &&
            t('website.coupons.summary.pieces', {
                count: String(coupon.eligible_quantity),
            }),
        coupon.usage_limit_per_customer !== null &&
            t('website.coupons.summary.per_customer', {
                count: String(coupon.usage_limit_per_customer),
            }),
        coupon.starts_at &&
            t('website.coupons.summary.starts', {
                date: day(coupon.starts_at),
            }),
    ].filter((part): part is string => typeof part === 'string');
}

/** The names behind a coupon's scope: its products, categories or brands. */
function scopeNames(coupon: WebsiteCouponRow): string {
    return {
        all: [],
        products: coupon.products,
        brands: coupon.brands,
        categories: coupon.categories,
    }[coupon.applies_to]
        .map((item) => item.name)
        .join(', ');
}

WebsiteCoupons.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
