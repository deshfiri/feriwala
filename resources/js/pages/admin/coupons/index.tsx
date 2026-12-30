import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Archive,
    ArchiveRestore,
    ChartColumn,
    CircleSlash,
    Copy,
    Eye,
    MoreHorizontal,
    Pencil,
    Plus,
    Repeat,
    TicketPercent,
    Wallet,
} from '@/components/icons';
import { useCouponDrawer } from '@/components/coupons/coupon-form-sidebar';
import CouponForm, {
    type CouponChoices,
    type CouponRow,
    type Option,
} from '@/components/coupon-form';
import DataTable from '@/components/data-table/data-table';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import SearchSelect from '@/components/forms/search-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import Notice from '@/components/notice';
import ProfitProtectionPanel, {
    type ProfitProtection,
} from '@/components/profit-protection-panel';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useConfirm } from '@/hooks/use-confirm';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { COUPON_TONES, couponDay as day } from '@/lib/coupons';
import type { Column, Paginator } from '@/types';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import CouponReportController from '@/actions/App/Http/Controllers/Admin/CouponReportController';
import { index as packagesIndex } from '@/routes/admin/packages';

type Props = {
    module: 'package' | 'wholesale';
    modules: Option[];
    coupons: Paginator<CouponRow>;
    figures: { on: number; uses: number; given: Money; ended: number };
    filters: {
        search: string | null;
        state: string | null;
        package: string | null;
        partner: string | null;
        from: string | null;
        to: string | null;
    };
    states: Option[];
    choices: CouponChoices;
    /** Packages no coupon can come off yet (D124). */
    pricing: { value: string; label: string; problem: 'missing' | 'below' }[];
    /** Wholesale profit protection, on the Wholesale tab (D124). */
    protection: ProfitProtection | null;
    can: { create: boolean; edit: boolean; archive: boolean; assign: boolean };
};

type Editing =
    | { kind: 'new' }
    | { kind: 'edit'; coupon: CouponRow }
    | { kind: 'copy'; coupon: CouponRow };

/**
 * Coupon Management (D124): Banij's coupons by module, where they stand in the
 * figure cards, the list with a switch and a menu for each, and one form to
 * make, change or copy one, laid out as a website's coupons are.
 */
export default function Coupons({
    module,
    modules,
    coupons,
    figures,
    filters,
    states,
    choices,
    pricing,
    protection,
    can,
}: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const drawer = useCouponDrawer<Editing>();
    const [busy, setBusy] = useState<string | null>(null);
    const { setFilter } = useTableQuery({
        only: ['coupons', 'filters', 'figures'],
    });
    const activeFilters = [
        filters.state,
        filters.package,
        filters.partner,
        filters.from,
        filters.to,
    ].filter(Boolean).length;
    const filtered = Boolean(filters.search) || activeFilters > 0;

    const toggle = (coupon: CouponRow) => {
        setBusy(coupon.id);
        router.patch(
            CouponController.toggle.url(coupon.id),
            { is_active: !coupon.is_active },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const archive = async (coupon: CouponRow) => {
        if (coupon.archived) {
            router.post(
                CouponController.restore.url(coupon.id),
                {},
                { preserveScroll: true },
            );

            return;
        }

        const asked = await confirm({
            title: t('billing.package_coupons.archive_confirm.title', {
                code: coupon.code,
            }),
            description: t('billing.package_coupons.archive_confirm.body'),
            confirmLabel: t('billing.package_coupons.archive_confirm.confirm'),
        });

        if (asked) {
            router.post(
                CouponController.archive.url(coupon.id),
                {},
                { preserveScroll: true },
            );
        }
    };

    const valueCell = (coupon: CouponRow) => {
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

    const budgetCell = (coupon: CouponRow) =>
        coupon.budget_total === null ? (
            <span className="text-muted-foreground">
                {t('billing.package_coupons.no_budget')}
            </span>
        ) : (
            <span className="whitespace-nowrap tabular-nums">
                {coupon.budget_used.formatted} / {coupon.budget_total.formatted}
            </span>
        );

    const stateCell = (coupon: CouponRow) => (
        <div className="flex items-center gap-2">
            {can.edit && !coupon.archived && (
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
                tone={COUPON_TONES[coupon.state]}
                label={t(`billing.package_coupons.state.${coupon.state}`)}
            />
        </div>
    );

    const scopeLabel = (coupon: CouponRow) =>
        choices.scopes.find((scope) => scope.value === coupon.applies_to)
            ?.label ?? coupon.applies_to;

    const actionsCell = (coupon: CouponRow) => (
        <div className="flex justify-end gap-1">
            {can.edit && !coupon.archived && (
                <Button
                    size="icon"
                    variant="outline"
                    className="size-8"
                    aria-label={t('billing.package_coupons.edit')}
                    title={t('billing.package_coupons.edit')}
                    onClick={() => drawer.show({ kind: 'edit', coupon })}
                >
                    <Pencil aria-hidden="true" />
                </Button>
            )}
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="size-8"
                        aria-label={t('billing.package_coupons.more')}
                    >
                        <MoreHorizontal className="size-4" aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem asChild>
                        <Link href={coupon.url}>
                            <Eye className="size-4" aria-hidden="true" />
                            {t('billing.package_coupons.open')}
                        </Link>
                    </DropdownMenuItem>
                    {can.create && (
                        <DropdownMenuItem
                            onSelect={() =>
                                drawer.show({ kind: 'copy', coupon })
                            }
                        >
                            <Copy className="size-4" aria-hidden="true" />
                            {t('billing.package_coupons.copy')}
                        </DropdownMenuItem>
                    )}
                    {can.archive && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant={
                                    coupon.archived ? 'default' : 'destructive'
                                }
                                onSelect={() => void archive(coupon)}
                            >
                                {coupon.archived ? (
                                    <ArchiveRestore
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <Archive
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {t(
                                    coupon.archived
                                        ? 'billing.package_coupons.restore'
                                        : 'billing.package_coupons.archive',
                                )}
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );

    const columns: Column<CouponRow>[] = [
        {
            key: 'code',
            header: t('billing.package_coupons.column.code'),
            priority: 'primary',
            sortable: true,
            cell: (coupon) => (
                <Link href={coupon.url} className="hover:underline">
                    <strong className="font-mono">{coupon.code}</strong>
                    {coupon.automatic && (
                        <span className="text-brand ml-1.5 text-xs">
                            {t('billing.package_coupons.automatic_on')}
                        </span>
                    )}
                    {coupon.name !== coupon.code && (
                        <div className="text-muted-foreground max-w-48 truncate text-xs">
                            {coupon.name}
                        </div>
                    )}
                </Link>
            ),
        },
        {
            key: 'value',
            header: t('billing.package_coupons.column.value'),
            cell: valueCell,
        },
        {
            key: 'applies_to',
            header: t('billing.package_coupons.column.applies_to'),
            cell: (coupon) => (
                <>
                    <span className="bg-muted inline-block rounded-full px-2.5 py-0.5 text-xs whitespace-nowrap">
                        {scopeLabel(coupon)}
                    </span>
                    {module === 'wholesale' &&
                        coupon.included_products.length +
                            coupon.included_categories.length >
                            0 && (
                            <div className="text-muted-foreground mt-1 max-w-48 truncate text-xs">
                                {[
                                    ...coupon.included_categories,
                                    ...coupon.included_products,
                                ]
                                    .map((one) => one.label)
                                    .join(', ')}
                            </div>
                        )}
                    {module === 'package' && (
                        <div className="text-muted-foreground mt-1 max-w-48 truncate text-xs">
                            {coupon.included_packages.length > 0
                                ? coupon.included_packages
                                      .map((one) => one.label)
                                      .join(', ')
                                : t('billing.package_coupons.all_packages')}
                        </div>
                    )}
                </>
            ),
        },
        {
            key: 'redeemed_count',
            header: t('billing.package_coupons.column.used'),
            sortable: true,
            cell: (coupon) =>
                coupon.usage_limit === null
                    ? coupon.uses
                    : `${coupon.uses} / ${coupon.usage_limit}`,
        },
        {
            key: 'budget',
            header: t('billing.package_coupons.column.budget'),
            cell: budgetCell,
        },
        {
            key: 'effective_from',
            header: t('billing.package_coupons.column.starts'),
            sortable: true,
            priority: 'tertiary',
            cell: (coupon) => day(coupon.starts_at),
        },
        {
            key: 'effective_until',
            header: t('billing.package_coupons.column.expires'),
            sortable: true,
            cell: (coupon) =>
                coupon.expires_at
                    ? day(coupon.expires_at)
                    : t('billing.package_coupons.empty_limit.end'),
        },
        {
            key: 'status',
            header: t('billing.package_coupons.column.status'),
            priority: 'primary',
            cell: stateCell,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: actionsCell,
        },
    ];

    return (
        <>
            <Head title={t('billing.package_coupons.title')} />

            <PageContainer>
                <PageHeader
                    title={t('billing.package_coupons.title')}
                    actions={
                        <div className="flex items-center gap-2">
                            <Button size="sm" variant="outline" asChild>
                                <Link
                                    href={CouponReportController.show.url({
                                        query: { module },
                                    })}
                                    data-test="coupon-reports"
                                >
                                    <ChartColumn aria-hidden="true" />
                                    {t('billing.coupon_reports.open')}
                                </Link>
                            </Button>
                            {can.create && (
                                <Button
                                    size="sm"
                                    onClick={() => drawer.show({ kind: 'new' })}
                                    data-test="coupon-add"
                                >
                                    <Plus aria-hidden="true" />
                                    {t('billing.package_coupons.add')}
                                </Button>
                            )}
                        </div>
                    }
                />

                {modules.length > 1 && (
                    <SectionTabs
                        items={modules.map((one) => ({
                            key: one.value,
                            label: one.label,
                        }))}
                        active={module}
                        onChange={(key) =>
                            router.get(
                                CouponController.index.url({
                                    query: { module: key },
                                }),
                                {},
                                { preserveScroll: true },
                            )
                        }
                    />
                )}

                <SectionTabPanel
                    tab={module}
                    active={module}
                    alone={modules.length < 2}
                >
                    {pricing.length > 0 && (
                        <Notice
                            tone="warning"
                            title={t('billing.package_coupons.pricing.title')}
                            data-test="coupon-pricing"
                        >
                            <ul className="space-y-0.5">
                                {pricing.map((one) => (
                                    <li key={one.value}>
                                        {t(
                                            `billing.package_coupons.pricing.${one.problem}`,
                                            { package: one.label },
                                        )}
                                    </li>
                                ))}
                            </ul>
                            <Link
                                href={packagesIndex()}
                                className="mt-1 inline-block font-medium underline underline-offset-4"
                            >
                                {t('billing.package_coupons.pricing.fix')}
                            </Link>
                        </Notice>
                    )}

                    {protection !== null && (
                        <ProfitProtectionPanel
                            protection={protection}
                            categories={choices.categories}
                            canEdit={can.edit}
                        />
                    )}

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
                        paginator={coupons}
                        rowKey={(coupon) => coupon.id}
                        caption={t('billing.package_coupons.title')}
                        searchPlaceholder={t('common.search.coupons')}
                        searchHelp={t('billing.package_coupons.search')}
                        onlyReload={['coupons', 'filters', 'figures']}
                        activeFilters={activeFilters}
                        filters={
                            <>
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
                                        {t(
                                            'billing.package_coupons.all_states',
                                        )}
                                    </option>
                                    {states.map((state) => (
                                        <option
                                            key={state.value}
                                            value={state.value}
                                        >
                                            {state.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                                {module === 'package' && (
                                    <NativeSelect
                                        size="sm"
                                        aria-label={t(
                                            'billing.package_coupons.filter.package',
                                        )}
                                        value={filters.package ?? ''}
                                        onChange={(event) =>
                                            setFilter(
                                                'package',
                                                event.target.value || undefined,
                                            )
                                        }
                                        className="w-auto min-w-36"
                                    >
                                        <option value="">
                                            {t(
                                                'billing.package_coupons.filter.all_packages',
                                            )}
                                        </option>
                                        {choices.packages.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                )}
                                <div className="w-full md:w-40 md:max-w-52 md:grow">
                                    <SearchSelect
                                        id="coupon-partner-filter"
                                        value={filters.partner ?? ''}
                                        placeholder={t(
                                            'billing.package_coupons.filter.all_partners',
                                        )}
                                        options={choices.partners.map(
                                            (partner) => ({
                                                id: partner.value,
                                                label: partner.label,
                                                note: partner.note ?? undefined,
                                                words: partner.note
                                                    ? [partner.note]
                                                    : undefined,
                                            }),
                                        )}
                                        onSelect={(option) =>
                                            setFilter('partner', option.id)
                                        }
                                    />
                                </div>
                                {/* Two days side by side, as wide as the
                                partner filter beside them, not a line each. */}
                                <div className="grid w-full grid-cols-2 gap-2 md:w-auto">
                                    <div className="min-w-0 md:w-40">
                                        <DateField
                                            size="sm"
                                            aria-label={t(
                                                'billing.package_coupons.filter.from',
                                            )}
                                            value={filters.from ?? ''}
                                            placeholder={t(
                                                'billing.package_coupons.filter.from',
                                            )}
                                            max={filters.to ?? undefined}
                                            onChange={(value) =>
                                                setFilter(
                                                    'from',
                                                    value || undefined,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="min-w-0 md:w-40">
                                        <DateField
                                            size="sm"
                                            end
                                            aria-label={t(
                                                'billing.package_coupons.filter.to',
                                            )}
                                            value={filters.to ?? ''}
                                            placeholder={t(
                                                'billing.package_coupons.filter.to',
                                            )}
                                            min={filters.from ?? undefined}
                                            onChange={(value) =>
                                                setFilter(
                                                    'to',
                                                    value || undefined,
                                                )
                                            }
                                        />
                                    </div>
                                </div>
                            </>
                        }
                        renderCard={(coupon) => (
                            <div className="space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                    <Link href={coupon.url}>
                                        <strong className="font-mono">
                                            {coupon.code}
                                        </strong>
                                    </Link>
                                    {stateCell(coupon)}
                                </div>
                                <div className="text-sm">
                                    {valueCell(coupon)}
                                </div>
                                <div className="flex items-center justify-between gap-2 text-sm">
                                    {budgetCell(coupon)}
                                    {actionsCell(coupon)}
                                </div>
                            </div>
                        )}
                        emptyState={
                            filtered ? (
                                <EmptyState
                                    icon={TicketPercent}
                                    title={t(
                                        'billing.package_coupons.no_match',
                                    )}
                                    description={t('common.table.no_results')}
                                />
                            ) : (
                                <EmptyState
                                    icon={TicketPercent}
                                    title={t('billing.package_coupons.empty')}
                                    action={
                                        can.create ? (
                                            <Button
                                                onClick={() =>
                                                    drawer.show({ kind: 'new' })
                                                }
                                            >
                                                <Plus aria-hidden="true" />
                                                {t(
                                                    'billing.package_coupons.add',
                                                )}
                                            </Button>
                                        ) : undefined
                                    }
                                />
                            )
                        }
                    />
                </SectionTabPanel>
            </PageContainer>

            {drawer.target !== null && (
                <CouponForm
                    key={drawer.key}
                    module={module}
                    coupon={
                        drawer.target.kind === 'edit'
                            ? drawer.target.coupon
                            : null
                    }
                    copyOf={
                        drawer.target.kind === 'copy'
                            ? drawer.target.coupon
                            : null
                    }
                    choices={choices}
                    open={drawer.open}
                    onClose={drawer.hide}
                />
            )}
        </>
    );
}
