import { router, useHttp } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { Clock, Copy, Send } from '@/components/icons';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

/** How an order is paid, as the order page shows it (D68). */
export type OrderPaymentPanel =
    | { method: 'cod' }
    | {
          method: 'online';
          status: string;
          amount: Money;
          expires_at: string | null;
          /** Still waiting for its payment, within its time. */
          awaiting: boolean;
          /** This person may copy the link or send it again. */
          can_share: boolean;
          has_email: boolean;
          sends_left: number;
          /** False when no link was sent yet (an exchange's is only sent by hand). */
          sent?: boolean;
      };

/** Whole minutes as "2 h 05 min" / "12 min" — time, never money. */
const duration = (milliseconds: number) => {
    const minutes = Math.max(0, Math.ceil(milliseconds / 60000));
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    return hours > 0
        ? `${hours} h ${String(rest).padStart(2, '0')} min`
        : `${rest} min`;
};

/**
 * An online order's payment (D68): whether the customer has paid, how long
 * they have left, and — while it waits — a fresh payment link to copy, or the
 * link sent again by SMS and email. A link is made by the server each time; it
 * is never kept on this page longer than it is shown.
 */
export default function OrderPaymentCard({
    payment,
    linkUrl,
    title,
    amountLabel,
    notice,
    reloadOnly = 'payment',
}: {
    payment: OrderPaymentPanel;
    linkUrl?: string;
    /** In place of "Paid online", such as an exchange's payment. */
    title?: string;
    /** In place of the order's total, such as what an exchange's customer pays. */
    amountLabel?: string;
    /** Shown above the figures, such as a paid exchange that is to be given back. */
    notice?: ReactNode;
    /** The page prop holding this payment, to refresh after a link is made or sent. */
    reloadOnly?: string;
}) {
    const { t, locale } = useTranslation();
    const [, copy] = useClipboard();
    const [link, setLink] = useState<string | null>(null);
    const [now, setNow] = useState(() => Date.now());
    const http = useHttp<
        { sms: boolean; email: boolean },
        { data: { url: string; message: string } }
    >({ sms: false, email: false });

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 30000);

        return () => window.clearInterval(timer);
    }, []);

    if (payment.method !== 'online') {
        return null;
    }

    const closes = payment.expires_at ? Date.parse(payment.expires_at) : null;
    const left = closes === null ? null : closes - now;
    const paid = payment.status === 'paid';
    const error = (http.errors as Record<string, string | undefined>).link;

    const request = async (send: boolean) => {
        http.transform(() => ({ sms: send, email: send && payment.has_email }));

        try {
            const answer = await http.post(linkUrl ?? '');
            setLink(answer.data.url);

            if (send) {
                toast.success(answer.data.message);
                router.reload({ only: [reloadOnly] });

                return;
            }

            // Copying an exchange's link may have opened its payment: show when it closes.
            if (reloadOnly !== 'payment') {
                router.reload({ only: [reloadOnly] });
            }

            if (await copy(answer.data.url)) {
                toast.success(t('store_orders.paying.copied'));
            } else {
                toast.error(t('store_orders.paying.copy_failed'));
            }
        } catch {
            // The reason is shown under the buttons.
        }
    };

    return (
        <SectionCard
            title={title ?? t('store_orders.paying.online')}
            actions={
                <StatusPill
                    tone={
                        paid
                            ? 'success'
                            : payment.awaiting
                              ? 'warning'
                              : 'neutral'
                    }
                    label={
                        paid
                            ? t('store_orders.paying.paid')
                            : payment.awaiting
                              ? t('store_orders.paying.awaiting')
                              : t('store_orders.paying.closed')
                    }
                />
            }
        >
            <div className="space-y-3 text-sm" data-test="order-payment-card">
                {notice}
                <div className="flex items-center justify-between gap-3">
                    <span className="text-muted-foreground">
                        {amountLabel ?? t('store_orders.create.total_online')}
                    </span>
                    <MoneyAmount amount={payment.amount} />
                </div>

                {payment.awaiting && closes !== null && left !== null && (
                    <p className="flex items-center gap-2">
                        <Clock
                            className="text-muted-foreground size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>
                            {left > 0
                                ? `${t('store_orders.paying.pay_by', {
                                      time: new Date(closes).toLocaleString(
                                          locale === 'bn' ? 'bn-BD' : 'en-GB',
                                          {
                                              day: 'numeric',
                                              month: 'short',
                                              hour: 'numeric',
                                              minute: '2-digit',
                                          },
                                      ),
                                  })} · ${t('store_orders.paying.time_left', {
                                      time: duration(left),
                                  })}`
                                : t('store_orders.paying.expired')}
                        </span>
                    </p>
                )}

                {payment.can_share && (
                    <>
                        {link && (
                            <Input
                                readOnly
                                value={link}
                                onFocus={(event) => event.target.select()}
                                className="font-mono text-xs"
                                aria-label={t('store_orders.paying.copy')}
                                data-test="payment-link"
                            />
                        )}
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => void request(false)}
                                disabled={http.processing}
                                data-test="copy-payment-link"
                            >
                                <Copy aria-hidden="true" />
                                {t('store_orders.paying.copy')}
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => void request(true)}
                                disabled={
                                    http.processing || payment.sends_left === 0
                                }
                                data-test="send-payment-link"
                            >
                                <Send aria-hidden="true" />
                                {payment.sent === false
                                    ? t('store_orders.paying.send')
                                    : t('store_orders.paying.send_again')}
                            </Button>
                        </div>
                        <p className="text-muted-foreground text-xs">
                            {t('store_orders.paying.sends_left', {
                                count: payment.sends_left,
                            })}
                        </p>
                        <InputError message={error} />
                    </>
                )}
            </div>
        </SectionCard>
    );
}
