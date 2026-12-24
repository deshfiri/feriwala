import { Link } from '@inertiajs/react';
import DetailList, { DetailItem } from '@/components/detail-list';
import MoneyAmount from '@/components/money-amount';
import type { PartnerPayableDetail } from '@/components/partner-payables/types';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { isPositive } from '@/lib/money';

/**
 * One record of what a Partner owes: the figures, why it is owed (product by
 * product for a sale, in Banij's own words for a due added by hand), and
 * everything taken, given back or let go since. The same for staff and the
 * Partner; every figure is the server's.
 */
export default function PayableDetail({
    payable,
}: {
    payable: PartnerPayableDetail;
}) {
    const { t, locale } = useTranslation();
    const when = (value: string) => new Date(value).toLocaleString(locale);
    const link = 'underline-offset-4 hover:underline font-medium';
    const { below_wholesale, fees, earned_on_other_products } =
        payable.breakdown;

    return (
        <>
            <SectionCard title={t('payables.summary_title')}>
                <DetailList columns={3}>
                    <DetailItem label={t('payables.fields.original')}>
                        <MoneyAmount amount={payable.original} />
                    </DetailItem>
                    {isPositive(payable.increased) && (
                        <DetailItem label={t('payables.fields.increased')}>
                            <MoneyAmount amount={payable.increased} />
                        </DetailItem>
                    )}
                    {isPositive(payable.reversed) && (
                        <DetailItem
                            label={t(
                                payable.adjusted || payable.kind === 'manual'
                                    ? 'payables.fields.reversed_staff'
                                    : 'payables.fields.reversed',
                            )}
                        >
                            <MoneyAmount amount={payable.reversed} />
                        </DetailItem>
                    )}
                    {(isPositive(payable.increased) ||
                        isPositive(payable.reversed)) && (
                        <DetailItem label={t('payables.fields.amount')}>
                            <MoneyAmount amount={payable.amount} />
                        </DetailItem>
                    )}
                    <DetailItem label={t('payables.fields.recovered')}>
                        <MoneyAmount amount={payable.recovered} />
                    </DetailItem>
                    <DetailItem label={t('payables.fields.remaining')}>
                        <MoneyAmount
                            amount={payable.remaining}
                            className="font-semibold"
                        />
                    </DetailItem>
                    {payable.partner && (
                        <DetailItem label={t('payables.fields.partner')}>
                            <Link href={payable.partner.url} className={link}>
                                {payable.partner.name}
                            </Link>
                            {payable.partner.number && (
                                <span className="text-muted-foreground block text-xs">
                                    {payable.partner.number}
                                </span>
                            )}
                        </DetailItem>
                    )}
                    {payable.order ? (
                        <DetailItem label={t('payables.fields.order')}>
                            <Link href={payable.order.url} className={link}>
                                {payable.order.reference}
                            </Link>
                        </DetailItem>
                    ) : (
                        <DetailItem label={t('payables.fields.for')}>
                            {t('payables.manual.label')}
                        </DetailItem>
                    )}
                    {payable.staff_reference && (
                        <DetailItem
                            label={t('payables.fields.staff_reference')}
                        >
                            {payable.staff_reference}
                        </DetailItem>
                    )}
                    {payable.raised_by && (
                        <DetailItem label={t('payables.fields.added_by')}>
                            {payable.raised_by}
                        </DetailItem>
                    )}
                    <DetailItem label={t('payables.fields.created_at')}>
                        {when(payable.created_at)}
                    </DetailItem>
                    {payable.settled_at && (
                        <DetailItem label={t('payables.fields.settled_at')}>
                            {when(payable.settled_at)}
                        </DetailItem>
                    )}
                    {payable.reversed_at && (
                        <DetailItem label={t('payables.fields.reversed_at')}>
                            {when(payable.reversed_at)}
                        </DetailItem>
                    )}
                </DetailList>
            </SectionCard>

            {payable.kind === 'manual' ? (
                <SectionCard title={t('payables.manual.reason_title')}>
                    <p
                        className="text-sm whitespace-pre-line"
                        data-test="due-reason"
                    >
                        {payable.reason}
                    </p>
                </SectionCard>
            ) : (
                <SectionCard
                    title={t('payables.reason_title')}
                    description={t('payables.reason_body')}
                >
                    <ul className="divide-border divide-y">
                        {payable.lines.map((line, index) => (
                            <li
                                key={`${line.sku ?? line.product}-${index}`}
                                className="space-y-3 py-4 first:pt-0"
                            >
                                <div>
                                    <p className="text-sm font-medium">
                                        {line.product}
                                        {line.variant && ` · ${line.variant}`}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {[
                                            line.sku,
                                            `${t('payables.fields.quantity')}: ${line.quantity.toLocaleString(locale)}`,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                <dl className="grid grid-cols-2 gap-3 text-sm lg:grid-cols-4">
                                    <Figure
                                        label={t(
                                            'payables.fields.selling_price',
                                        )}
                                        amount={line.selling_unit_price}
                                    />
                                    <Figure
                                        label={t(
                                            'payables.fields.wholesale_price',
                                        )}
                                        amount={line.wholesale_unit_price}
                                    />
                                    <Figure
                                        label={t(
                                            'payables.fields.wholesale_when_sold',
                                        )}
                                        amount={
                                            line.wholesale_unit_price_when_sold
                                        }
                                    />
                                    <Figure
                                        label={t('payables.fields.shortfall')}
                                        amount={line.shortfall}
                                        strong
                                    />
                                </dl>
                            </li>
                        ))}
                    </ul>

                    <dl className="border-border ml-auto max-w-md space-y-1.5 border-t pt-4 text-sm">
                        <Row
                            label={t('payables.breakdown.below_wholesale')}
                            amount={below_wholesale}
                        />
                        <Row
                            label={t('payables.breakdown.fees')}
                            amount={fees}
                        />
                        <Row
                            label={t('payables.breakdown.earned')}
                            amount={earned_on_other_products}
                            less
                        />
                        <Row
                            label={t('payables.breakdown.total')}
                            amount={payable.original}
                            strong
                        />
                    </dl>
                </SectionCard>
            )}

            <SectionCard title={t('payables.history_title')}>
                {payable.entries.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('payables.history_empty')}
                    </p>
                ) : (
                    <ol
                        className="divide-border divide-y"
                        data-test="payable-history"
                    >
                        {payable.entries.map((entry) => (
                            <li
                                key={entry.id}
                                className="flex items-start justify-between gap-4 py-3 text-sm first:pt-0 last:pb-0"
                            >
                                <div className="min-w-0 space-y-0.5">
                                    <p className="font-medium">
                                        {entry.type_label}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {when(entry.at)}
                                        {entry.by &&
                                            ` · ${t('payables.by', { name: entry.by })}`}
                                    </p>
                                    {entry.reason && (
                                        <p className="text-muted-foreground text-xs">
                                            {entry.reason}
                                        </p>
                                    )}
                                    {entry.transaction && (
                                        <p className="text-xs">
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'payables.fields.transaction',
                                                )}
                                                :{' '}
                                            </span>
                                            <Link
                                                href={entry.transaction.url}
                                                className={link}
                                            >
                                                {entry.transaction.reference}
                                            </Link>
                                        </p>
                                    )}
                                </div>
                                <MoneyAmount
                                    amount={entry.amount}
                                    className="font-medium"
                                />
                            </li>
                        ))}
                    </ol>
                )}
            </SectionCard>
        </>
    );
}

function Figure({
    label,
    amount,
    strong = false,
}: {
    label: string;
    amount: Money | null;
    strong?: boolean;
}) {
    return (
        amount && (
            <div>
                <dt className="text-muted-foreground text-xs">{label}</dt>
                <dd className={strong ? 'font-semibold' : undefined}>
                    <MoneyAmount amount={amount} />
                </dd>
            </div>
        )
    );
}

/** A line of the sum; one that comes to nothing says nothing. */
function Row({
    label,
    amount,
    less = false,
    strong = false,
}: {
    label: string;
    amount: Money | null;
    less?: boolean;
    strong?: boolean;
}) {
    if (!amount || (!strong && !isPositive(amount))) {
        return null;
    }

    return (
        <div
            className={`flex justify-between gap-4 ${strong ? 'border-border border-t pt-2 font-semibold' : ''}`}
        >
            <dt className={strong ? undefined : 'text-muted-foreground'}>
                {label}
            </dt>
            <dd>
                {less && '−'}
                <MoneyAmount amount={amount} />
            </dd>
        </div>
    );
}
