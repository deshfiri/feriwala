import { Head, Link } from '@inertiajs/react';
import DetailList, { DetailItem } from '@/components/detail-list';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import {
    DecideRefundCard,
    GiveBackCard,
    ReopenRefundCard,
    type RefundAbilities,
    type RefundSecurity,
} from '@/components/refunds/refund-actions';
import MaybeLink from '@/components/refunds/maybe-link';
import type { RefundDetail } from '@/components/refunds/types';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/refunds';

const link = 'underline-offset-4 hover:underline';

/** One refund: what it is for, what the payment still holds, and what to do next (D75). */
export default function AdminRefund({
    refund,
    can,
    security,
}: {
    refund: RefundDetail;
    can: RefundAbilities;
    security: RefundSecurity;
}) {
    const { t, locale } = useTranslation();
    const at = (value: string | null) =>
        value === null ? '' : new Date(value).toLocaleString(locale);

    return (
        <>
            <Head title={refund.reference} />

            <PageContainer width="narrow">
                <PageHeader
                    title={refund.reference}
                    description={refund.kind_label}
                    back={{ href: index(), label: t('refunds.back') }}
                    meta={
                        <StatusPill
                            tone={refund.status_tone}
                            label={refund.status_label}
                        />
                    }
                />

                {(can.approve || can.reject) && (
                    <DecideRefundCard refund={refund} can={can} />
                )}

                {can.reopen && <ReopenRefundCard refund={refund} />}

                <GiveBackCard refund={refund} can={can} security={security} />

                <SectionCard title={t('refunds.sections.about')}>
                    <DetailList>
                        <DetailItem label={t('refunds.fields.amount')}>
                            <MoneyAmount
                                amount={refund.amount}
                                className="text-base font-semibold"
                            />
                        </DetailItem>
                        {refund.platform_fee && (
                            <DetailItem label={t('platform_fee.included')}>
                                <MoneyAmount amount={refund.platform_fee} />
                            </DetailItem>
                        )}
                        {refund.order && (
                            <DetailItem label={t('refunds.fields.order')}>
                                <MaybeLink href={refund.order.url}>
                                    {refund.order.reference}
                                </MaybeLink>
                            </DetailItem>
                        )}
                        {refund.case && (
                            <DetailItem label={t('refunds.fields.case')}>
                                <MaybeLink href={refund.case.url}>
                                    {refund.case.reference}
                                </MaybeLink>
                            </DetailItem>
                        )}
                        <DetailItem label={t('refunds.fields.business')}>
                            <MaybeLink href={refund.business.url}>
                                {refund.business.name}
                            </MaybeLink>
                        </DetailItem>
                        {refund.customer?.name && (
                            <DetailItem label={t('refunds.fields.customer')}>
                                {refund.customer.name}
                            </DetailItem>
                        )}
                        {refund.customer?.phone && (
                            <DetailItem label={t('refunds.fields.phone')}>
                                <a
                                    href={`tel:${refund.customer.phone}`}
                                    className={link}
                                >
                                    {refund.customer.phone}
                                </a>
                            </DetailItem>
                        )}
                        <DetailItem label={t('refunds.fields.component')}>
                            {refund.component}
                        </DetailItem>
                        <DetailItem label={t('refunds.fields.reason')} span>
                            {refund.reason}
                        </DetailItem>
                        {refund.decision_note && (
                            <DetailItem
                                label={t('refunds.fields.decision_note')}
                                span
                            >
                                {refund.decision_note}
                            </DetailItem>
                        )}
                        {refund.hand_note && (
                            <DetailItem label={t('refunds.fields.how')} span>
                                {refund.hand_note}
                            </DetailItem>
                        )}
                        {refund.refund_reference && (
                            <DetailItem
                                label={t('refunds.fields.refund_reference')}
                            >
                                {refund.refund_reference}
                            </DetailItem>
                        )}
                    </DetailList>
                </SectionCard>

                <SectionCard title={t('refunds.sections.money')}>
                    <DetailList>
                        <DetailItem label={t('refunds.fields.payment')}>
                            <Link href={refund.payment.url} className={link}>
                                {refund.payment.reference}
                            </Link>
                        </DetailItem>
                        {refund.payment.method && (
                            <DetailItem label={t('refunds.fields.method')}>
                                {refund.payment.method}
                            </DetailItem>
                        )}
                        {refund.payment.gateway_reference && (
                            <DetailItem
                                label={t('refunds.fields.gateway_reference')}
                            >
                                {refund.payment.gateway_reference}
                            </DetailItem>
                        )}
                        <DetailItem label={t('refunds.fields.paid')}>
                            <MoneyAmount amount={refund.payment.paid} />
                        </DetailItem>
                        <DetailItem label={t('refunds.fields.refunded')}>
                            <MoneyAmount amount={refund.payment.refunded} />
                        </DetailItem>
                        <DetailItem label={t('refunds.fields.remaining')}>
                            <MoneyAmount amount={refund.payment.remaining} />
                        </DetailItem>
                    </DetailList>
                </SectionCard>

                <SectionCard title={t('refunds.sections.steps')}>
                    <ol className="space-y-3 text-sm">
                        {refund.steps.map((step) => (
                            <li
                                key={step.key}
                                className="flex flex-wrap items-baseline justify-between gap-x-4"
                            >
                                <span className="font-medium">
                                    {t(`refunds.steps.${step.key}`)}
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    {[
                                        step.by &&
                                            t('refunds.steps.by', {
                                                name: step.by,
                                            }),
                                        at(step.at),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </li>
                        ))}
                    </ol>
                </SectionCard>
            </PageContainer>
        </>
    );
}

AdminRefund.layout = {
    breadcrumbs: [{ title: 'refunds.title', href: index() }],
};
