import { Head, Link, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import MoneyAmount from '@/components/money-amount';
import Notice, { type NoticeTone } from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import type { WalletOwed } from '@/components/partner-payables/types';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { show } from '@/routes/wallet';
import { create as topUp } from '@/routes/wallet/top-up';
import type { Money } from '@/lib/money';
import type { WalletBalances } from '@/types/wallet';

type ResultState = 'paid' | 'checking' | 'reconciling' | 'cancelled' | 'failed';

type Props = {
    payment: {
        id: string;
        reference: string;
        amount: Money;
        /** What reaches the wallet: the amount asked for (D54). */
        credited?: Money;
        gateway: string | null;
        state: ResultState;
        paid_at: string | null;
    };
    balances: WalletBalances;
    /** A wholesale change that was waiting for this money (D70). */
    change?: { reference: string; url: string } | null;
    /** What is still owed after this money was used (D71). */
    owed?: WalletOwed | null;
};

/** How often, and for how long, a payment still being confirmed is asked about again. */
const POLL_EVERY_MS = 4_000;
const POLL_FOR_MS = 120_000;

const tones: Record<ResultState, NoticeTone> = {
    paid: 'success',
    checking: 'info',
    reconciling: 'warning',
    cancelled: 'neutral',
    failed: 'danger',
};

/**
 * Where a wallet top-up lands after the payment provider (§24, §26.4).
 *
 * Everything here is the server's reading of the payment, never the
 * redirect's: a payment still being confirmed is asked about again every few
 * seconds until it settles or two minutes pass, and then the page says so
 * plainly instead of spinning forever. The wallet is credited by the payment
 * provider's own confirmation whether or not this page is open.
 */
export default function WalletTopUpResult({
    payment,
    balances,
    change = null,
    owed = null,
}: Props) {
    const { t } = useTranslation();
    const checking = payment.state === 'checking';
    const [slow, setSlow] = useState(false);

    const { stop } = usePoll(
        POLL_EVERY_MS,
        { only: ['payment', 'balances', 'owed'] },
        { autoStart: checking },
    );

    useEffect(() => {
        if (!checking) {
            stop();

            return;
        }

        const timer = window.setTimeout(() => {
            stop();
            setSlow(true);
        }, POLL_FOR_MS);

        return () => window.clearTimeout(timer);
    }, [checking, stop]);

    const state = payment.state;

    return (
        <>
            <Head title={t('wallet.top_up.result.title')} />

            <PageContainer width="narrow">
                <PageHeader title={t('wallet.top_up.result.title')} />

                <Notice
                    tone={tones[state]}
                    title={t(`wallet.top_up.result.${state}_title`)}
                    role={state === 'failed' ? 'alert' : 'status'}
                >
                    <span className="flex items-start gap-2">
                        {checking && !slow && <Spinner />}
                        <span>
                            {state === 'paid'
                                ? t('wallet.top_up.result.paid_body', {
                                      amount: payment.amount.formatted,
                                  })
                                : checking && slow
                                  ? t('wallet.top_up.result.checking_slow')
                                  : t(`wallet.top_up.result.${state}_body`)}
                        </span>
                    </span>
                </Notice>

                <SectionCard>
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-muted-foreground">
                                {t('wallet.top_up.result.amount')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={payment.credited ?? payment.amount}
                                    direction={
                                        state === 'paid' ? 'credit' : 'neutral'
                                    }
                                    size="large"
                                />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                {t('wallet.top_up.result.reference')}
                            </dt>
                            <dd className="font-mono">{payment.reference}</dd>
                        </div>
                        {payment.gateway !== null && (
                            <div>
                                <dt className="text-muted-foreground">
                                    {t('wallet.top_up.result.method')}
                                </dt>
                                <dd>{payment.gateway}</dd>
                            </div>
                        )}
                        {payment.paid_at !== null && (
                            <div>
                                <dt className="text-muted-foreground">
                                    {t('wallet.top_up.result.paid_at')}
                                </dt>
                                <dd>
                                    {new Date(payment.paid_at).toLocaleString()}
                                </dd>
                            </div>
                        )}
                        {state === 'paid' && (
                            <>
                                <div>
                                    <dt className="text-muted-foreground">
                                        {t('wallet.top_up.result.usable_now')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount amount={balances.usable} />
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        {t('wallet.top_up.result.total_now')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount amount={balances.total} />
                                    </dd>
                                </div>
                            </>
                        )}
                    </dl>
                </SectionCard>

                {state === 'paid' && owed && (
                    <Notice tone="warning">
                        {t('payables.wallet_notice.left', {
                            amount: owed.total.formatted,
                        })}{' '}
                        <Link
                            href={owed.url}
                            className="text-primary font-medium underline-offset-4 hover:underline"
                        >
                            {t('payables.wallet_notice.view')}
                        </Link>
                    </Notice>
                )}

                {/* On a phone the buttons share the width. */}
                <div className="flex flex-wrap gap-2 max-sm:*:flex-1">
                    {state === 'paid' && change && (
                        <Button asChild>
                            <Link href={change.url}>
                                {t('wallet.top_up.back_to_change')}
                            </Link>
                        </Button>
                    )}
                    <Button
                        asChild
                        variant={
                            state === 'paid' && change ? 'outline' : 'default'
                        }
                    >
                        <Link href={show()}>
                            {t('wallet.top_up.result.to_wallet')}
                        </Link>
                    </Button>
                    {(state === 'failed' ||
                        state === 'cancelled' ||
                        state === 'paid') && (
                        <Button variant="outline" asChild>
                            <Link href={topUp()}>
                                {state === 'paid'
                                    ? t('wallet.top_up.result.top_up_again')
                                    : t('wallet.top_up.result.try_again')}
                            </Link>
                        </Button>
                    )}
                </div>
            </PageContainer>
        </>
    );
}

WalletTopUpResult.layout = {
    breadcrumbs: [
        {
            title: 'nav.wallet',
            href: show(),
        },
    ],
};
