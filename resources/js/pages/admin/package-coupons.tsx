import { Head, router } from '@inertiajs/react';
import {
    ArrowLeft,
    CircleSlash,
    Pencil,
    Plus,
    Repeat,
    TicketPercent,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PackageCouponForm, {
    type PackageCouponChoices,
    type PackageCouponRow,
} from '@/components/package-coupon-form';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { Column } from '@/types';
import PackageCouponController from '@/actions/App/Http/Controllers/Admin/PackageCouponController';

type Props = {
    coupons: PackageCouponRow[];
    figures: { on: number; uses: number; given: Money; ended: number };
    filters: { search: string | null; state: string | null };
    states: { value: string; label: string }[];
    choices: PackageCouponChoices;
    can: { manage: boolean };
};

const TONES: Record<PackageCouponRow['state'], StatusTone> = {
    on: 'success',
    off: 'neutral',
    scheduled: 'info',
    expired: 'neutral',
    used_up: 'warning',
};

/**
 * Banij's coupons for the package payment (D118), under Settings: where they
 * stand in the figure cards, the list with a switch for each, and one form
 * to make or change one, as a website's coupons are laid out.
 */
export default function PackageCoupons({
    coupons,
    figures,
    filters,
    states,
    choices,
    can,
}: Props) {
    const { t } = useTranslation();
    /** The coupon in the form: null closed, 'new' for a new one. */
    const [editing, setEditing] = useState<PackageCouponRow | 'new' | null>(
        null,
    );
    const [busy, setBusy] = useState<string | null>(null);
    const { setFilter } = useTableQuery({ only: ['coupons', 'filters'] });
    const filtered = Boolean(filters.search || filters.state);

    const toggle = (coupon: PackageCouponRow) => {
        setBusy(coupon.id);
        router.patch(
            PackageCouponController.toggle.url(coupon.id),
            { is_active: !coupon.is_active },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const valueCell = (coupon: PackageCouponRow) => {
        const limits = [
            coupon.max_discount &&
                t('billing.package_coupons.summary.up_to', {
                    amount: coupon.max_discount.formatted,
                }),
            coupon.min_spend &&
                t('billing.package_coupons.summary.min', {
                    amount: coupon.min_spend.formatted,
                }),
            coupon.per_partner !== null &&
                t('billing.package_coupons.summary.per_partner', {
                    count: String(coupon.per_partner),
                }),
        ].filter((part): part is string => typeof part === 'string');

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

    const stateCell = (coupon: PackageCouponRow) => (
        <div className="flex items-center gap-2">
            {can.manage && (
                <ToggleSwitch
                    checked={coupon.is_active}
                    busy={busy === coupon.id}
                    label={t('billing.package_coupons.switch', {
                        code: coupon.code,
                    })}
                    onCheckedChange={() => toggle(coupon)}
                />
            )}
            <StatusPill
                tone={TONES[coupon.state]}
                label={t(`billing.package_coupons.state.${coupon.state}`)}
            />
        </div>
    );

    const scopeLabel = (coupon: PackageCouponRow) =>
        choices.scopes.find((scope) => scope.value === coupon.applies_to)
            ?.label ?? coupon.applies_to;

    const columns: Column<PackageCouponRow>[] = [
        {
            key: 'code',
            header: t('billing.package_coupons.column.code'),
            priority: 'primary',
            cell: (coupon) => (
                <>
                    <strong className="font-mono">{coupon.code}</strong>
                    {coupon.name !== coupon.code && (
                        <div className="text-muted-foreground max-w-48 truncate text-xs">
                            {coupon.name}
                        </div>
                    )}
                </>
            ),
        },
        {
            key: 'applies_to',
            header: t('billing.package_coupons.column.applies_to'),
            cell: (coupon) => (
                <>
                    <span className="bg-muted inline-block rounded-full px-2.5 py-0.5 text-xs whitespace-nowrap">
                        {scopeLabel(coupon)}
                    </span>
                    <div className="text-muted-foreground mt-1 max-w-48 truncate text-xs">
                        {coupon.package?.label ??
                            t('billing.package_coupons.all_packages')}
                    </div>
                </>
            ),
        },
        {
            key: 'value',
            header: t('billing.package_coupons.column.value'),
            cell: valueCell,
        },
        {
            key: 'used',
            header: t('billing.package_coupons.column.used'),
            cell: (coupon) =>
                coupon.usage_limit === null
                    ? coupon.uses
                    : `${coupon.uses} / ${coupon.usage_limit}`,
        },
        {
            key: 'given',
            header: t('billing.package_coupons.column.given'),
            cell: (coupon) => coupon.discount_given.formatted,
        },
        {
            key: 'expires',
            header: t('billing.package_coupons.column.expires'),
            cell: (coupon) =>
                coupon.expires_at ? day(coupon.expires_at) : '—',
        },
        {
            key: 'status',
            header: t('billing.package_coupons.column.status'),
            priority: 'primary',
            cell: stateCell,
        },
        ...(can.manage
            ? [
                  {
                      key: 'actions',
                      header: t('billing.package_coupons.column.edit'),
                      alwaysVisible: true,
                      align: 'end' as const,
                      cell: (coupon: PackageCouponRow) => (
                          <div className="flex justify-end">
                              <Button
                                  size="icon"
                                  variant="outline"
                                  aria-label={t('billing.package_coupons.edit')}
                                  title={t('billing.package_coupons.edit')}
                                  onClick={() => setEditing(coupon)}
                              >
                                  <Pencil aria-hidden="true" />
                              </Button>
                          </div>
                      ),
                  },
              ]
            : []),
    ];

    if (editing !== null) {
        return (
            <>
                <Head title={t('billing.package_coupons.title')} />

                <PageContainer>
                    <PageHeader
                        title={t(
                            editing === 'new'
                                ? 'billing.package_coupons.add'
                                : 'billing.package_coupons.edit',
                        )}
                        actions={
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setEditing(null)}
                            >
                                <ArrowLeft aria-hidden="true" />
                                {t('billing.package_coupons.title')}
                            </Button>
                        }
                    />
                    <PackageCouponForm
                        key={editing === 'new' ? 'new' : editing.id}
                        coupon={editing === 'new' ? null : editing}
                        choices={choices}
                        onDone={() => setEditing(null)}
                    />
                </PageContainer>
            </>
        );
    }

    return (
        <>
            <Head title={t('billing.package_coupons.title')} />

            <PageContainer>
                <PageHeader
                    title={t('billing.package_coupons.title')}
                    description={t('billing.package_coupons.subtitle')}
                    actions={
                        can.manage ? (
                            <Button
                                size="sm"
                                onClick={() => setEditing('new')}
                                data-test="package-coupon-add"
                            >
                                <Plus aria-hidden="true" />
                                {t('billing.package_coupons.add')}
                            </Button>
                        ) : undefined
                    }
                />

                <StatCardGrid>
                    <StatCard
                        label={t('billing.package_coupons.figures.on')}
                        value={figures.on}
                        icon={TicketPercent}
                        tone="success"
                    />
                    <StatCard
                        label={t('billing.package_coupons.figures.uses')}
                        value={figures.uses}
                        icon={Repeat}
                        tone="info"
                    />
                    <StatCard
                        label={t('billing.package_coupons.figures.given')}
                        value={figures.given.formatted}
                        icon={Wallet}
                        tone="brand"
                    />
                    <StatCard
                        label={t('billing.package_coupons.figures.ended')}
                        value={figures.ended}
                        icon={CircleSlash}
                        tone="neutral"
                    />
                </StatCardGrid>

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
                    caption={t('billing.package_coupons.title')}
                    searchPlaceholder={t('billing.package_coupons.search')}
                    onlyReload={['coupons', 'filters']}
                    activeFilters={filters.state ? 1 : 0}
                    filters={
                        <NativeSelect
                            size="sm"
                            aria-label={t(
                                'billing.package_coupons.column.status',
                            )}
                            value={filters.state ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'state',
                                    event.target.value || undefined,
                                )
                            }
                            className="w-auto min-w-36"
                        >
                            <option value="">
                                {t('billing.package_coupons.all_states')}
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
                            {can.manage && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setEditing(coupon)}
                                >
                                    <Pencil aria-hidden="true" />
                                    {t('billing.package_coupons.edit')}
                                </Button>
                            )}
                        </div>
                    )}
                    emptyState={
                        filtered ? (
                            <EmptyState
                                icon={TicketPercent}
                                title={t('billing.package_coupons.no_match')}
                                description={t('common.table.no_results')}
                            />
                        ) : (
                            <EmptyState
                                icon={TicketPercent}
                                title={t('billing.package_coupons.empty')}
                                description={t(
                                    'billing.package_coupons.empty_help',
                                )}
                                action={
                                    can.manage ? (
                                        <Button
                                            onClick={() => setEditing('new')}
                                        >
                                            <Plus aria-hidden="true" />
                                            {t('billing.package_coupons.add')}
                                        </Button>
                                    ) : undefined
                                }
                            />
                        )
                    }
                />
            </PageContainer>
        </>
    );
}

function day(value: string): string {
    return new Date(value).toLocaleDateString(undefined, {
        dateStyle: 'medium',
    });
}
