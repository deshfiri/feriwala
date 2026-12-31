import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import PackageDiscountController from '@/actions/App/Http/Controllers/Admin/PackageDiscountController';
import CouponTabs, { type CouponTab } from '@/components/coupons/coupon-tabs';
import { useCouponDrawer } from '@/components/coupons/coupon-form-sidebar';
import DataTable from '@/components/data-table/data-table';
import { Pencil, Plus, Tag } from '@/components/icons';
import MoneyAmount from '@/components/money-amount';
import PackageDiscountForm, {
    type DiscountedPackage,
    type PackageChoice,
} from '@/components/packages/package-discount-form';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { SectionTabPanel } from '@/components/section-tabs';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Column, PackageDiscountRow, Paginator } from '@/types';

/**
 * Discounts on packages, a tab of the Coupons page (D156): what each package has
 * off for new registrations and for upgrades, a switch to end it, and one form
 * to put a discount on as many packages as are chosen.
 */
export default function PackageDiscounts({
    tabs,
    discounts,
    packages,
    can,
}: {
    tabs: CouponTab[];
    discounts: Paginator<DiscountedPackage>;
    packages: PackageChoice[];
    can: { edit: boolean };
}) {
    const { t } = useTranslation();
    const drawer = useCouponDrawer<{ editing: DiscountedPackage | null }>();
    const [busy, setBusy] = useState<string | null>(null);

    // Off ends it at once. On opens the form: it needs dates again.
    const toggle = (row: DiscountedPackage) => {
        if (!row.is_live) {
            drawer.show({ editing: row });

            return;
        }

        setBusy(row.id);
        router.delete(PackageDiscountController.end.url(row.id), {
            preserveScroll: true,
            onFinish: () => setBusy(null),
        });
    };

    const off = (discount: PackageDiscountRow | null) =>
        discount === null ? (
            <span className="text-muted-foreground">—</span>
        ) : (
            <>
                <span className="font-medium whitespace-nowrap">
                    {discount.label}
                </span>
                {discount.price && (
                    <div className="text-muted-foreground text-xs">
                        <MoneyAmount amount={discount.price} size="inherit" />
                    </div>
                )}
            </>
        );

    const state = (row: DiscountedPackage) => (
        <div className="flex items-center gap-2">
            {can.edit && (
                <ToggleSwitch
                    checked={row.is_live}
                    busy={busy === row.id}
                    label={t('package.offer.switch', { package: row.name })}
                    onCheckedChange={() => toggle(row)}
                />
            )}
            <StatusPill tone={row.status_tone} label={row.status_label} />
        </div>
    );

    const edit = (row: DiscountedPackage) =>
        can.edit && (
            <Button
                size="icon"
                variant="outline"
                className="size-8"
                aria-label={t('package.offer.edit')}
                title={t('package.offer.edit')}
                onClick={() => drawer.show({ editing: row })}
            >
                <Pencil aria-hidden="true" />
            </Button>
        );

    const ends = (row: DiscountedPackage) =>
        row.ends_label ?? t('package.offer.open');

    const columns: Column<DiscountedPackage>[] = [
        {
            key: 'name',
            header: t('package.offer.package'),
            priority: 'primary',
            cell: (row) => (
                <>
                    <strong className="font-medium">{row.name}</strong>
                    <div className="text-muted-foreground text-xs">
                        <MoneyAmount amount={row.fee} size="inherit" />
                    </div>
                </>
            ),
        },
        {
            key: 'registration',
            header: t('package.offer.for.registration'),
            cell: (row) => off(row.registration),
        },
        {
            key: 'upgrade',
            header: t('package.offer.for.upgrade'),
            cell: (row) => off(row.upgrade),
        },
        {
            key: 'starts_at',
            header: t('package.offer.starts'),
            priority: 'tertiary',
            cell: (row) => row.starts_label,
        },
        {
            key: 'ends_at',
            header: t('package.offer.ends_column'),
            cell: ends,
        },
        {
            key: 'status',
            header: t('package.offer.state'),
            priority: 'primary',
            cell: state,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: edit,
        },
    ];

    const add = can.edit && (
        <Button
            size="sm"
            onClick={() => drawer.show({ editing: null })}
            data-test="discount-add"
        >
            <Plus aria-hidden="true" />
            {t('package.offer.add')}
        </Button>
    );

    return (
        <>
            <Head title={t('package.offer.tab')} />

            <PageContainer>
                <PageHeader
                    title={t('billing.package_coupons.title')}
                    actions={add || undefined}
                />

                <CouponTabs tabs={tabs} active="discounts" />

                <SectionTabPanel
                    tab="discounts"
                    active="discounts"
                    alone={tabs.length < 2}
                >
                    <DataTable
                        columns={columns}
                        paginator={discounts}
                        rowKey={(row) => row.id}
                        caption={t('package.offer.tab')}
                        searchable={false}
                        renderCard={(row) => (
                            <div className="space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                    <strong className="font-medium">
                                        {row.name}
                                    </strong>
                                    {state(row)}
                                </div>
                                {(['registration', 'upgrade'] as const).map(
                                    (kind) =>
                                        row[kind] && (
                                            <div
                                                key={kind}
                                                className="flex items-start justify-between gap-2 text-sm"
                                            >
                                                <span className="text-muted-foreground">
                                                    {t(
                                                        `package.offer.for.${kind}`,
                                                    )}
                                                </span>
                                                <span className="text-right">
                                                    {off(row[kind])}
                                                </span>
                                            </div>
                                        ),
                                )}
                                <div className="flex items-center justify-between gap-2 text-sm">
                                    <span className="text-muted-foreground">
                                        {row.ends_label
                                            ? t('package.offer.ends', {
                                                  date: row.ends_label,
                                              })
                                            : t('package.offer.open')}
                                    </span>
                                    {edit(row)}
                                </div>
                            </div>
                        )}
                        emptyState={
                            <EmptyState
                                icon={Tag}
                                title={t('package.offer.empty')}
                                action={add || undefined}
                            />
                        }
                    />
                </SectionTabPanel>
            </PageContainer>

            {drawer.target !== null && (
                <PackageDiscountForm
                    key={drawer.key}
                    editing={drawer.target.editing}
                    packages={packages}
                    open={drawer.open}
                    onClose={drawer.hide}
                />
            )}
        </>
    );
}
