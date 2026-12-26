import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';
import GatewayName from '@/components/gateway-name';
import MoneyAmount from '@/components/money-amount';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Money } from '@/lib/money';

export type PaymentMethodChoice = {
    name: string;
    label: string;
    /** Set when the gateway is charged in another currency at the administrator's rate. */
    fx?: GatewayFx | null;
    /** The wallet's spendable balance, as the server worked it out. Gateways carry none. */
    balance?: Money | null;
    /** False for a wallet that cannot cover the payment; it is shown but cannot be chosen. */
    sufficient?: boolean;
};

/**
 * One way to pay: a gateway, or the wallet with what it can spend.
 *
 * A wallet that cannot cover the payment stays on the screen, greyed out and
 * saying so in words, rather than disappearing — the person is told where it is
 * and why it cannot be used, and nothing here compares an amount in the browser.
 *
 * Where the screen lets the wallet pay part and a gateway the rest (D138), a
 * short wallet with something to spend is given as `part`, the amount it would
 * pay: it becomes a box to tick beside the gateways instead of a greyed-out row.
 */
export default function PaymentMethodOption({
    option,
    selected,
    onSelect,
    part = null,
}: {
    option: PaymentMethodChoice;
    selected: boolean;
    onSelect: () => void;
    part?: Money | null;
}) {
    const { t } = useTranslation();
    const asPart = part !== null && option.sufficient === false;
    const usable = option.sufficient !== false || asPart;
    const isWallet = option.balance !== undefined && option.balance !== null;

    return (
        <label
            className={cn(
                // One height for every way to pay, room for a name and one line under it (owner 2026-12-26).
                'flex min-h-18 items-center gap-3 rounded-lg border px-4 py-3 text-sm transition-colors',
                usable ? 'cursor-pointer' : 'cursor-not-allowed opacity-60',
                selected && usable
                    ? 'border-brand bg-brand-subtle'
                    : 'border-input bg-card',
                usable && !selected && 'hover:bg-muted',
            )}
        >
            <input
                type={asPart ? 'checkbox' : 'radio'}
                name={asPart ? 'pay_part_from_wallet' : 'payment_method'}
                value={asPart ? '1' : option.name}
                checked={selected && usable}
                disabled={!usable}
                onChange={onSelect}
                className="accent-brand shrink-0"
            />
            <span className="min-w-0 flex-1">
                <GatewayName name={option.name} label={option.label} />
                <GatewayFxNote fx={option.fx} />
                {asPart && (
                    <span className="text-muted-foreground mt-0.5 block text-xs">
                        {t('wallet.pay.part', { amount: part?.formatted })}
                    </span>
                )}
            </span>
            {/*
             * The wallet's balance as a figure, label over amount, on the
             * row's right, like a figure card: never a line of small print
             * under the name that makes this row taller than the others.
             * Paying part (D138) shows only its own line: the breakdown under
             * the rows already gives the balance.
             */}
            {isWallet && option.balance && !asPart && (
                <span
                    className="flex shrink-0 flex-col items-end gap-0.5 text-right"
                    data-test="wallet-balance"
                >
                    <span
                        className={cn(
                            'text-xs',
                            usable ? 'text-muted-foreground' : 'text-danger',
                        )}
                    >
                        {t(usable ? 'wallet.pay.balance' : 'wallet.pay.short')}
                    </span>
                    <MoneyAmount
                        amount={option.balance}
                        className="font-semibold"
                    />
                </span>
            )}
            {!usable && !option.balance && (
                <span className="text-danger shrink-0 text-right text-xs">
                    {t('wallet.pay.no_wallet')}
                </span>
            )}
        </label>
    );
}
