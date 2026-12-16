import { Link } from '@inertiajs/react';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import type { WaitingRefund } from '@/components/refunds/types';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

/**
 * A refund of this order that waits for somebody (D75): to be decided, or to be
 * given back. Said where the order is worked, with the way to it.
 */
export default function WaitingRefundsNotice({
    refunds,
}: {
    refunds: WaitingRefund[] | undefined;
}) {
    const { t } = useTranslation();

    return (refunds ?? []).map((refund) => (
        <Notice
            key={refund.id}
            tone={refund.state === 'in_flight' ? 'info' : 'warning'}
            title={t(`refunds.waiting.${refund.state}`)}
            action={
                refund.url && (
                    <Button variant="outline" size="sm" asChild>
                        <Link href={refund.url}>
                            {t('refunds.waiting.open')}
                        </Link>
                    </Button>
                )
            }
            data-test="waiting-refund"
        >
            <p>
                <MoneyAmount amount={refund.amount} /> · {refund.reference}
            </p>
        </Notice>
    ));
}
