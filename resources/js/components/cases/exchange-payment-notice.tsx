import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';
import type { ExchangePaymentPanel } from '@/types/cases';

/**
 * What needs a person about an exchange's online payment (D35, amended
 * 2027-01-16): money to give back, less arriving than is owed, or a payment
 * the provider is still confirming. Nothing when all is in order.
 */
export default function ExchangePaymentNotice({
    payment,
    audience = 'staff',
}: {
    payment: ExchangePaymentPanel;
    /** Money to give back is Banij's to refund: the Partner is told so, staff are told to do it. */
    audience?: 'staff' | 'partner';
}) {
    const { t } = useTranslation();
    const notice = payment.notice;

    if (!notice) {
        return null;
    }

    return (
        <Notice tone={notice.kind === 'in_flight' ? 'info' : 'warning'} inset>
            {t(
                audience === 'partner' && notice.kind.startsWith('give_back')
                    ? `cases.exchange_payment.partner.${notice.kind}`
                    : `cases.exchange_payment.${notice.kind}`,
                {
                    amount: notice.amount?.formatted ?? '',
                    due: notice.due?.formatted ?? '',
                },
            )}
        </Notice>
    );
}
