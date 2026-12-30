import { Head, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    Download,
    Package as PackageIcon,
    Repeat,
    TicketPercent,
    PackageSend,
    Wallet,
} from '@/components/icons';
import PeriodPicker, {
    type PeriodChoice,
} from '@/components/admin-dashboard/period-picker';
import DetailList, { DetailItem } from '@/components/detail-list';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { DashboardFilterState } from '@/types/admin-dashboard';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import CouponReportController from '@/actions/App/Http/Controllers/Admin/CouponReportController';

type Row = { name: string; uses?: number; quantity?: number; discount: Money };

type Report = {
    common: {
        uses: number;
        discount: Money;
        returned_uses: number;
        returned: Money;
        collected: Money;
        refunded: Money;
        budget: Money;
        budget_used: Money;
        budget_held: Money;
        budget_left: Money;
    };
    coupons: {
        id: string;
        code: string;
        name: string;
        uses: number;
        returned: number;
        discount: Money;
        held: Money;
        budget: Money | null;
    }[];
    partners: (Row & { partner_number: string | null })[];
    package?: { purchases: number; gross: Money; net: Money };
    packages?: Row[];
    kinds?: (Row & { kind: string })[];
    wholesale?: {
        orders: number;
        gross: Money;
        product_discount: Money;
        delivery: Money;
        delivery_discount: Money;
        net: Money;
    };
    profit?: {
        before: Money;
        after: Money;
        lines_costed: number;
        lines: number;
    } | null;
    products?: Row[];
    categories?: Row[];
};

type Props = {
    module: 'package' | 'wholesale';
    modules: { value: string; label: string }[];
    /** The dashboards' period, chosen with the same button. */
    filters: DashboardFilterState;
    report: Report;
    can: { export: boolean; profit: boolean };
};

/**
 * Coupon reports (D124): what coupons did over a period, for one module at a
 * time. Four figure cards, the rest in one panel, then where it went: by
 * coupon, by package or product, by category, by partner.
 */
export default function CouponReports({
    module,
    modules,
    filters,
    report,
    can,
}: Props) {
    const { t } = useTranslation();
    // What the address keeps: the module and the period (its days only
    // when it is a range of its own).
    const custom = filters.period === 'custom';
    const current: Record<string, string | null> = {
        module,
        period: filters.period === 'all_time' ? null : filters.period,
        from: custom ? filters.from : null,
        to: custom ? filters.to : null,
    };
    const query = (changes: Record<string, string | null> = {}) =>
        Object.fromEntries(
            Object.entries({ ...current, ...changes }).filter(
                (entry): entry is [string, string] =>
                    entry[1] !== null && entry[1] !== '',
            ),
        );
    const go = (changes: Record<string, string | null>) =>
        router.get(
            CouponReportController.show.url({ query: query(changes) }),
            {},
            { preserveScroll: true, preserveState: true },
        );
    const choose = (choice: PeriodChoice) =>
        go({
            period: choice.period === 'all_time' ? null : choice.period,
            from: choice.period === 'custom' ? (choice.from ?? null) : null,
            to: choice.period === 'custom' ? (choice.to ?? null) : null,
        });
    const exportUrl = CouponReportController.export.url({ query: query() });
    const c = report.common;

    return (
        <>
            <Head title={t('billing.coupon_reports.title')} />

            <PageContainer>
                <PageHeader
                    title={t('billing.coupon_reports.title')}
                    back={{
                        href: CouponController.index.url({ query: { module } }),
                        label: t('billing.package_coupons.title'),
                    }}
                    actions={
                        // The period's panel opens from this row's end, as on
                        // the dashboards.
                        <div className="relative flex flex-wrap items-center justify-end gap-2">
                            <PeriodPicker filters={filters} onApply={choose} />
                            {can.export && (
                                <Button variant="outline" asChild>
                                    <a
                                        href={exportUrl}
                                        data-test="coupon-report-export"
                                    >
                                        <Download aria-hidden="true" />
                                        {t('billing.coupon_reports.export')}
                                    </a>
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
                        onChange={(key) => go({ module: key })}
                    />
                )}

                <SectionTabPanel
                    tab={module}
                    active={module}
                    alone={modules.length < 2}
                >
                    <StatCardGrid>
                        <StatCard
                            label={t('billing.coupon_reports.figures.uses')}
                            value={c.uses}
                            icon={Repeat}
                            tone="info"
                        />
                        <StatCard
                            label={t('billing.coupon_reports.figures.discount')}
                            value={c.discount.formatted}
                            icon={TicketPercent}
                            tone="brand"
                        />
                        {report.package && (
                            <>
                                <StatCard
                                    label={t(
                                        'billing.coupon_reports.figures.gross',
                                    )}
                                    value={report.package.gross.formatted}
                                    icon={PackageIcon}
                                    tone="neutral"
                                />
                                <StatCard
                                    label={t(
                                        'billing.coupon_reports.figures.net',
                                    )}
                                    value={report.package.net.formatted}
                                    icon={Wallet}
                                    tone="success"
                                />
                            </>
                        )}
                        {report.wholesale && (
                            <>
                                <StatCard
                                    label={t(
                                        'billing.coupon_reports.figures.delivery_discount',
                                    )}
                                    value={
                                        report.wholesale.delivery_discount
                                            .formatted
                                    }
                                    icon={PackageSend}
                                    tone="neutral"
                                />
                                <StatCard
                                    label={t(
                                        'billing.coupon_reports.figures.net',
                                    )}
                                    value={report.wholesale.net.formatted}
                                    icon={Wallet}
                                    tone="success"
                                />
                            </>
                        )}
                    </StatCardGrid>

                    <SectionCard title={t('billing.coupon_reports.more')}>
                        <DetailList columns={3}>
                            {report.package && (
                                <DetailItem
                                    label={t(
                                        'billing.coupon_reports.figures.purchases',
                                    )}
                                >
                                    {report.package.purchases}
                                </DetailItem>
                            )}
                            {report.wholesale && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.figures.orders',
                                        )}
                                    >
                                        {report.wholesale.orders}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.figures.gross',
                                        )}
                                    >
                                        {report.wholesale.gross.formatted}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.figures.product_discount',
                                        )}
                                    >
                                        {
                                            report.wholesale.product_discount
                                                .formatted
                                        }
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.more_rows.delivery',
                                        )}
                                    >
                                        {report.wholesale.delivery.formatted}
                                    </DetailItem>
                                </>
                            )}
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.figures.collected',
                                )}
                            >
                                {c.collected.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.more_rows.refunded',
                                )}
                            >
                                {c.refunded.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.figures.returned',
                                )}
                            >
                                {c.returned.formatted} · {c.returned_uses}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.more_rows.budget',
                                )}
                            >
                                {c.budget.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.more_rows.budget_used',
                                )}
                            >
                                {c.budget_used.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.more_rows.budget_held',
                                )}
                            >
                                {c.budget_held.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.coupon_reports.more_rows.budget_left',
                                )}
                            >
                                {c.budget_left.formatted}
                            </DetailItem>
                            {can.profit && report.profit && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.figures.profit_before',
                                        )}
                                    >
                                        {report.profit.before.formatted}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.figures.profit_after',
                                        )}
                                    >
                                        {report.profit.after.formatted}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.coupon_reports.more_rows.profit_lines',
                                        )}
                                    >
                                        {report.profit.lines_costed} /{' '}
                                        {report.profit.lines}
                                    </DetailItem>
                                </>
                            )}
                        </DetailList>
                    </SectionCard>

                    <SectionCard
                        title={t('billing.coupon_reports.sections.coupons')}
                    >
                        {report.coupons.length === 0 ? (
                            <Empty />
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="text-muted-foreground text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-3 font-medium">
                                                {t(
                                                    'billing.package_coupons.column.code',
                                                )}
                                            </th>
                                            <Th>
                                                {t(
                                                    'billing.coupon_reports.column.uses',
                                                )}
                                            </Th>
                                            <Th>
                                                {t(
                                                    'billing.coupon_reports.column.discount',
                                                )}
                                            </Th>
                                            <Th>
                                                {t(
                                                    'billing.coupon_reports.column.held',
                                                )}
                                            </Th>
                                            <Th>
                                                {t(
                                                    'billing.coupon_reports.column.returned',
                                                )}
                                            </Th>
                                            <Th>
                                                {t(
                                                    'billing.coupon_reports.column.budget',
                                                )}
                                            </Th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {report.coupons.map((row) => (
                                            <tr key={row.id}>
                                                <td className="py-2 pr-3">
                                                    <a
                                                        href={CouponController.show.url(
                                                            row.id,
                                                        )}
                                                        className="font-mono font-medium hover:underline"
                                                    >
                                                        {row.code}
                                                    </a>
                                                </td>
                                                <Td>{row.uses}</Td>
                                                <Td>
                                                    {row.discount.formatted}
                                                </Td>
                                                <Td>{row.held.formatted}</Td>
                                                <Td>{row.returned}</Td>
                                                <Td>
                                                    {row.budget?.formatted ??
                                                        t(
                                                            'billing.package_coupons.no_budget',
                                                        )}
                                                </Td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </SectionCard>

                    <div className="grid items-start gap-4 lg:grid-cols-2 lg:gap-6">
                        {report.packages && (
                            <Ranked
                                title={t(
                                    'billing.coupon_reports.sections.packages',
                                )}
                                rows={report.packages}
                            />
                        )}
                        {report.kinds && (
                            <Ranked
                                title={t(
                                    'billing.coupon_reports.sections.kinds',
                                )}
                                rows={report.kinds.map((row) => ({
                                    ...row,
                                    name: t(
                                        `billing.package_coupons.purchase.${row.kind}`,
                                    ),
                                }))}
                            />
                        )}
                        {report.products && (
                            <Ranked
                                title={t(
                                    'billing.coupon_reports.sections.products',
                                )}
                                rows={report.products}
                                pieces
                            />
                        )}
                        {report.categories && (
                            <Ranked
                                title={t(
                                    'billing.coupon_reports.sections.categories',
                                )}
                                rows={report.categories.map((row) => ({
                                    ...row,
                                    name:
                                        row.name === ''
                                            ? t(
                                                  'billing.coupon_reports.uncategorised',
                                              )
                                            : row.name,
                                }))}
                                pieces
                            />
                        )}
                        <Ranked
                            title={t(
                                'billing.coupon_reports.sections.partners',
                            )}
                            rows={report.partners}
                        />
                    </div>
                </SectionTabPanel>
            </PageContainer>
        </>
    );
}

/** A short list: name, how many, how much. */
function Ranked({
    title,
    rows,
    pieces = false,
}: {
    title: string;
    rows: Row[];
    pieces?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard title={title}>
            {rows.length === 0 ? (
                <Empty />
            ) : (
                <ol className="divide-y text-sm">
                    {rows.map((row, index) => (
                        <li
                            key={`${row.name}-${index}`}
                            className="flex items-baseline justify-between gap-3 py-2 first:pt-0 last:pb-0"
                        >
                            <span className="min-w-0 truncate">{row.name}</span>
                            <span className="flex shrink-0 gap-4 tabular-nums">
                                <span className="text-muted-foreground">
                                    {pieces
                                        ? `${row.quantity ?? 0} ${t('billing.coupon_reports.column.quantity')}`
                                        : `${row.uses ?? 0} ${t('billing.coupon_reports.column.uses')}`}
                                </span>
                                <span className="font-medium">
                                    {row.discount.formatted}
                                </span>
                            </span>
                        </li>
                    ))}
                </ol>
            )}
        </SectionCard>
    );
}

function Empty() {
    const { t } = useTranslation();

    return (
        <p className="text-muted-foreground text-sm">
            {t('billing.coupon_reports.none')}
        </p>
    );
}

function Th({ children }: { children: ReactNode }) {
    return <th className="py-2 pr-3 text-right font-medium">{children}</th>;
}

function Td({ children }: { children: ReactNode }) {
    return <td className="py-2 pr-3 text-right tabular-nums">{children}</td>;
}
