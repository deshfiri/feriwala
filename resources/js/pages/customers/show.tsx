import { Head, Link } from '@inertiajs/react';
import {
    Ban,
    CircleCheck,
    ClipboardList,
    PackageReturn,
    Wallet,
} from '@/components/icons';
import PhoneText from '@/components/phone-text';
import { CustomerRestrictionsNotice } from '@/components/customer-history/customer-restrictions';
import DetailList, { DetailItem } from '@/components/detail-list';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/customers';
import type { BusinessCustomerDetail } from '@/types/stores';

type Props = { customer: BusinessCustomerDetail };

/**
 * One customer of one store, and what they ordered there (D29).
 */
export default function CustomerShow({ customer }: Props) {
    const { t, locale } = useTranslation();
    const name = customer.name ?? t('orders.customers.unnamed');
    const count = (value: number) => value.toLocaleString(locale);

    return (
        <>
            <Head title={name} />

            <PageContainer>
                <PageHeader
                    title={name}
                    description={`${customer.store} · ${customer.kind_label}`}
                    back={{ href: index(), label: t('orders.customers.back') }}
                />

                <CustomerRestrictionsNotice
                    restrictions={customer.restrictions}
                />

                <StatCardGrid
                    className={
                        customer.total_spent
                            ? 'lg:grid-cols-3 xl:grid-cols-5'
                            : undefined
                    }
                >
                    <StatCard
                        icon={ClipboardList}
                        tone="brand"
                        label={t('orders.customers.stats.total')}
                        value={count(customer.stats.total)}
                    />
                    {customer.total_spent && (
                        <StatCard
                            icon={Wallet}
                            tone="info"
                            label={t('orders.customers.stats.spent')}
                            value={
                                <MoneyAmount
                                    amount={customer.total_spent}
                                    direction="neutral"
                                    size="inherit"
                                />
                            }
                        />
                    )}
                    <StatCard
                        icon={CircleCheck}
                        tone="success"
                        label={t('orders.customers.stats.delivered')}
                        value={count(customer.stats.delivered)}
                    />
                    <StatCard
                        icon={Ban}
                        tone="neutral"
                        label={t('orders.customers.stats.cancelled')}
                        value={count(customer.stats.cancelled)}
                    />
                    <StatCard
                        icon={PackageReturn}
                        tone="warning"
                        label={t('orders.customers.stats.returned')}
                        value={count(customer.stats.returned)}
                    />
                </StatCardGrid>

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-3">
                    <SectionCard title={t('orders.customers.contact')}>
                        <DetailList>
                            <DetailItem
                                label={t('orders.external.fields.name')}
                            >
                                {name}
                            </DetailItem>
                            <DetailItem
                                label={t('orders.external.fields.phone')}
                            >
                                <PhoneText number={customer.phone} />
                            </DetailItem>
                            <DetailItem
                                label={t('orders.external.fields.email')}
                            >
                                {customer.email ?? '—'}
                            </DetailItem>
                            <DetailItem
                                label={t('orders.customers.columns.store')}
                            >
                                {customer.store}
                            </DetailItem>
                            {customer.kind === 'website' && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'orders.customers.columns.registered',
                                        )}
                                    >
                                        {customer.registered_at
                                            ? new Date(
                                                  customer.registered_at,
                                              ).toLocaleDateString(locale)
                                            : t('orders.customers.guest')}
                                    </DetailItem>
                                    <DetailItem
                                        label={t('orders.customers.verified')}
                                    >
                                        <div className="flex flex-wrap gap-1.5">
                                            <StatusPill
                                                tone={
                                                    customer.mobile_verified
                                                        ? 'success'
                                                        : 'neutral'
                                                }
                                                label={t(
                                                    customer.mobile_verified
                                                        ? 'orders.customers.mobile_verified'
                                                        : 'orders.customers.mobile_unverified',
                                                )}
                                            />
                                            <StatusPill
                                                tone={
                                                    customer.email_verified
                                                        ? 'success'
                                                        : 'neutral'
                                                }
                                                label={t(
                                                    customer.email_verified
                                                        ? 'orders.customers.email_verified'
                                                        : 'orders.customers.email_unverified',
                                                )}
                                            />
                                        </div>
                                    </DetailItem>
                                </>
                            )}
                        </DetailList>
                        <p className="text-muted-foreground mt-3 text-xs">
                            {t('orders.customers.separate_note')}
                        </p>
                    </SectionCard>

                    <SectionCard
                        title={t('orders.customers.orders')}
                        className="lg:col-span-2"
                    >
                        {customer.orders.length === 0 ? (
                            <p className="text-muted-foreground text-sm">
                                {t('orders.customers.no_orders')}
                            </p>
                        ) : (
                            <PagedList
                                items={customer.orders}
                                pageKey="orders_page"
                                bleed
                            >
                                {(rows) => (
                                    <ul className="divide-y">
                                        {rows.map((order) => (
                                            <li
                                                key={order.id}
                                                className="flex flex-wrap items-center justify-between gap-2 py-2"
                                            >
                                                <div className="min-w-0 text-sm">
                                                    <Link
                                                        href={order.href}
                                                        className="font-medium break-all underline-offset-4 hover:underline"
                                                    >
                                                        {order.number}
                                                    </Link>
                                                    <div className="text-muted-foreground text-xs">
                                                        {new Date(
                                                            order.placed_at,
                                                        ).toLocaleString(
                                                            locale,
                                                        )}
                                                    </div>
                                                </div>
                                                {/* On a phone, a line of its own:
                                            the status, and the amount at
                                            the end. */}
                                                <div className="flex items-center gap-3 max-sm:w-full max-sm:justify-between">
                                                    <StatusPill
                                                        tone={order.status_tone}
                                                        label={
                                                            order.status_label
                                                        }
                                                    />
                                                    <MoneyAmount
                                                        amount={order.total}
                                                        direction="neutral"
                                                    />
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </PagedList>
                        )}
                    </SectionCard>
                </div>
            </PageContainer>
        </>
    );
}

CustomerShow.layout = {
    breadcrumbs: [{ title: 'nav.customers', href: index() }],
};
