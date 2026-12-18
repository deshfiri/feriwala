import {
    Banknote,
    CircleAlert,
    HandCoins,
    Landmark,
    Wallet,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import MoneyAmount from '@/components/money-amount';
import type { PayerAddress } from '@/components/payer-address-fields';
import SectionCard from '@/components/section-card';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import PayOwedButton from '@/components/wallet/pay-owed-button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { WalletBalances } from '@/types/wallet';

type Figure = {
    key: string;
    label: string;
    amount: Money;
    icon: LucideIcon;
    tone: StatCardTone;
    action?: ReactNode;
};

/**
 * A wallet at a glance (§33.7), in the cards every Banij figure uses (owner,
 * 2026-12-18: "banij consistence UI").
 *
 * The Partner's own wallet leads with what they can act on: what can be used,
 * what can be withdrawn, the profit on its way, and what is owed to Banij with
 * "Pay now". The administrator's view of a wallet keeps the three balances.
 * Everything that explains the gap between them, the total included for a
 * Partner, sits in one label/value panel below, never as small print under a
 * card.
 *
 * Written once for both screens, so a support call cannot end up with two
 * descriptions of one balance. Every figure arrives formatted from the server.
 */
export default function WalletBalanceCards({
    balances,
    profitAwaiting,
    owed,
}: {
    balances: WalletBalances;
    /** The Partner's own wallet: the profit on its way to the withdrawable balance. */
    profitAwaiting?: Money;
    /** The Partner's own wallet: what is owed to Banij, and where Pay now goes. */
    owed?: {
        amount: Money;
        pay_url: string | null;
        payer_address?: PayerAddress | null;
    };
}) {
    const { t } = useTranslation();
    const partner = profitAwaiting !== undefined && owed !== undefined;

    const usable: Figure = {
        key: 'usable',
        label: t('wallet.balances.usable'),
        amount: balances.usable,
        icon: Wallet,
        tone: 'brand',
    };
    const withdrawable: Figure = {
        key: 'withdrawable',
        label: t('wallet.balances.withdrawable'),
        amount: balances.available_for_withdrawal,
        icon: Banknote,
        tone: 'success',
    };

    const figures: Figure[] =
        profitAwaiting !== undefined && owed !== undefined
            ? [
                  usable,
                  withdrawable,
                  {
                      key: 'profit_awaiting',
                      label: t('wallet.balances.profit_awaiting'),
                      amount: profitAwaiting,
                      icon: HandCoins,
                      tone: 'warning',
                  },
                  {
                      key: 'owed',
                      label: t('payables.owed_label'),
                      amount: owed.amount,
                      icon: CircleAlert,
                      tone: 'danger',
                      action: owed.pay_url ? (
                          <PayOwedButton
                              url={owed.pay_url}
                              payerAddress={owed.payer_address}
                          />
                      ) : undefined,
                  },
              ]
            : [
                  {
                      key: 'total',
                      label: t('wallet.balances.total'),
                      amount: balances.total,
                      icon: Landmark,
                      tone: 'info',
                  },
                  usable,
                  withdrawable,
              ];

    // What the total is made of, then what stands against it. Platform credit
    // can be spent inside Banij and never withdrawn; withdrawable can be both.
    const details = [
        ...(partner ? [{ key: 'total', amount: balances.total }] : []),
        { key: 'platform_credit', amount: balances.platform_credit },
        { key: 'withdrawable_part', amount: balances.withdrawable },
        { key: 'reserved', amount: balances.reserved },
        { key: 'pending', amount: balances.pending },
        { key: 'hold', amount: balances.hold },
        { key: 'required_deposit', amount: balances.required_deposit },
        // §24.2 lists this beside the deposit, not instead of it.
        { key: 'minimum_balance', amount: balances.minimum_balance },
        { key: 'cod_receivable', amount: balances.cod_receivable },
    ];

    return (
        <div className="space-y-4">
            <StatCardGrid className={partner ? undefined : 'lg:grid-cols-3'}>
                {figures.map((figure) => (
                    <StatCard
                        key={figure.key}
                        label={figure.label}
                        icon={figure.icon}
                        tone={figure.tone}
                        value={
                            <MoneyAmount amount={figure.amount} size="large" />
                        }
                        action={figure.action}
                    />
                ))}
            </StatCardGrid>

            <SectionCard
                title={t('wallet.balances.details_title')}
                headingLevel="h2"
            >
                <dl className="grid gap-x-8 gap-y-3 sm:grid-cols-2 lg:grid-cols-3">
                    {details.map((bucket) => (
                        <div
                            key={bucket.key}
                            className="flex items-baseline justify-between gap-3"
                            title={t(`wallet.balances.${bucket.key}_help`)}
                        >
                            <dt className="text-muted-foreground text-sm">
                                {t(`wallet.balances.${bucket.key}`)}
                            </dt>
                            <dd>
                                <MoneyAmount amount={bucket.amount} />
                            </dd>
                        </div>
                    ))}
                </dl>
            </SectionCard>
        </div>
    );
}
