import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Coins } from 'lucide-react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { exchangeReview, index, show } from '@/routes/admin/storefront-profits';
import type { Column, Paginator } from '@/types';

type Row = {
    id: string;
    order: { reference: string; id: string };
    partner: { name: string | null; number: string | null };
    exchanges: string[];
    credited: Money;
    taken_back: Money;
    /** What stands under today's rule; null when the cost cannot be proven. */
    stands_now: Money | null;
    give_back: Money | null;
};

type Props = {
    rows: Paginator<Row>;
    summary: {
        orders: number;
        unproven: number;
        give_back: Money | null;
        /** Orders with an amount to give back: what an approval covers. */
        payable_orders: number;
    };
    can_correct: boolean;
    give_back_url: string | null;
};

/**
 * Exchanges settled before the original sale stood (decided 2026-12-14):
 * what was taken back from each Partner beyond what still stands. Read-only —
 * Finance decides what to do with it.
 */
export default function ExchangeReview({
    rows,
    summary,
    can_correct,
    give_back_url,
}: Props) {
    const { t } = useTranslation();
    // The approval carries the figures it was given on, so nothing else is paid.
    const form = useForm({
        reason: '',
        expected_total: summary.give_back?.amount ?? '0.00',
        expected_orders: summary.payable_orders,
    });
    const canGiveBack =
        can_correct &&
        give_back_url !== null &&
        summary.give_back !== null &&
        summary.payable_orders > 0;
    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (give_back_url) {
            form.post(give_back_url, { preserveScroll: true });
        }
    };

    const columns: Column<Row>[] = [
        {
            key: 'order',
            header: t('storefront_profit.fields.order'),
            cell: (row) => (
                <Link href={show(row.id)} className="font-medium">
                    {row.order.reference}
                </Link>
            ),
        },
        {
            key: 'partner',
            header: t('storefront_profit.fields.partner'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate">{row.partner.name}</div>
                    {row.partner.number && (
                        <div className="text-muted-foreground font-mono text-xs">
                            {row.partner.number}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'exchanges',
            header: t('storefront_profit.exchange_review.exchanges'),
            cell: (row) => (
                <span className="font-mono text-xs">
                    {row.exchanges.join(', ')}
                </span>
            ),
        },
        {
            key: 'credited',
            header: t('storefront_profit.exchange_review.credited'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.credited} />,
        },
        {
            key: 'taken_back',
            header: t('storefront_profit.exchange_review.taken_back'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.taken_back} />,
        },
        {
            key: 'stands_now',
            header: t('storefront_profit.exchange_review.stands_now'),
            align: 'end',
            cell: (row) =>
                row.stands_now ? (
                    <MoneyAmount amount={row.stands_now} />
                ) : (
                    <span className="text-muted-foreground text-xs">
                        {t('storefront_profit.exchange_review.unproven')}
                    </span>
                ),
        },
        {
            key: 'give_back',
            header: t('storefront_profit.exchange_review.give_back'),
            align: 'end',
            cell: (row) =>
                row.give_back ? (
                    <MoneyAmount
                        amount={row.give_back}
                        className="font-semibold"
                    />
                ) : (
                    <span className="text-muted-foreground text-xs">—</span>
                ),
        },
    ];

    return (
        <>
            <Head title={t('storefront_profit.exchange_review.title')} />

            <PageContainer>
                <PageHeader
                    title={t('storefront_profit.exchange_review.title')}
                    description={t(
                        'storefront_profit.exchange_review.description',
                    )}
                />

                <Notice tone="info">
                    {t('storefront_profit.exchange_review.read_only')}
                </Notice>

                {/*
                 * Two to a row on a phone, the amount to give back leading
                 * on a row of its own; three across from sm, as before.
                 */}
                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <div className="bg-card rounded-xl border p-3">
                        <dt className="text-muted-foreground text-xs">
                            {t('storefront_profit.exchange_review.orders')}
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {summary.orders}
                        </dd>
                    </div>
                    <div className="bg-card rounded-xl border p-3 max-sm:order-first max-sm:col-span-2">
                        <dt className="text-muted-foreground text-xs">
                            {t('storefront_profit.exchange_review.total')}
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {summary.give_back ? (
                                <MoneyAmount amount={summary.give_back} />
                            ) : (
                                '—'
                            )}
                        </dd>
                    </div>
                    <div className="bg-card rounded-xl border p-3">
                        <dt className="text-muted-foreground text-xs">
                            {t('storefront_profit.exchange_review.unproven')}
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {summary.unproven}
                        </dd>
                    </div>
                </dl>

                {canGiveBack && summary.give_back && (
                    <SectionCard
                        title={t(
                            'storefront_profit.exchange_review.correction.heading',
                        )}
                        description={t(
                            'storefront_profit.exchange_review.correction.body',
                        )}
                    >
                        <form onSubmit={submit} className="space-y-3">
                            <div className="space-y-1">
                                <Label htmlFor="exchange-give-back-reason">
                                    {t(
                                        'storefront_profit.exchange_review.correction.reason',
                                    )}
                                </Label>
                                <ReasonTextarea
                                    context="profit_correction"
                                    id="exchange-give-back-reason"
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={form.errors.reason} />
                            </div>
                            <ConfirmButton
                                type="submit"
                                className="w-full sm:w-auto"
                                disabled={
                                    form.processing ||
                                    form.data.reason.trim().length < 10
                                }
                                confirm={{
                                    title: t(
                                        'storefront_profit.exchange_review.correction.confirm_title',
                                        { amount: summary.give_back.formatted },
                                    ),
                                    description: t(
                                        'storefront_profit.exchange_review.correction.confirm_body',
                                        { count: summary.payable_orders },
                                    ),
                                }}
                            >
                                {t(
                                    'storefront_profit.exchange_review.correction.button',
                                    {
                                        amount: summary.give_back.formatted,
                                        count: summary.payable_orders,
                                    },
                                )}
                            </ConfirmButton>
                        </form>
                    </SectionCard>
                )}

                <DataTable
                    columns={columns}
                    paginator={rows}
                    rowKey={(row) => row.id}
                    caption={t('storefront_profit.exchange_review.title')}
                    onlyReload={['rows', 'summary']}
                    renderCard={(row) => (
                        <div className="space-y-1">
                            <div className="flex items-start justify-between gap-2">
                                <Link
                                    href={show(row.id)}
                                    className="truncate text-sm font-medium"
                                >
                                    {row.order.reference}
                                </Link>
                                {row.give_back && (
                                    <MoneyAmount
                                        amount={row.give_back}
                                        className="font-semibold"
                                    />
                                )}
                            </div>
                            <div className="text-muted-foreground text-xs">
                                {row.partner.name}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={Coins}
                            title={t('storefront_profit.exchange_review.empty')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

ExchangeReview.layout = {
    breadcrumbs: [
        { title: 'storefront_profit.admin_title', href: index() },
        {
            title: 'storefront_profit.exchange_review.title',
            href: exchangeReview(),
        },
    ],
};
