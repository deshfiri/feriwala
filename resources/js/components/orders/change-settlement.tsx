import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PayerAddressFields, {
    type PayerAddress,
} from '@/components/payer-address-fields';
import PaymentMethodOption from '@/components/payment-method-option';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';

/**
 * What a change to a paid wholesale order means for its money, as the server
 * worked it out (D71). Only what this change needs is there: a refund has no
 * wallet balance, a charge no refund.
 */
export type ChangeSettlement = {
    paid: Money;
    additional: Money | null;
    refund: Money | null;
    wallet_available: Money | null;
    shortfall: Money | null;
    message: string | null;
};

/** How a change the wallet cannot cover may be paid for. */
export type ChangePaymentOptions = {
    store: string;
    gateways: { name: string; label: string }[];
    /** Asked for here when the business has no complete billing address on file. */
    payer_address?: PayerAddress | null;
};

export type PayerAddressInput = { line_1: string; area_id: string };

export type ChangePaymentMethod = 'top_up' | 'online' | 'wallet_online';

function Row({
    label,
    amount,
    strong = false,
}: {
    label: string;
    amount: Money;
    strong?: boolean;
}) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={cn('text-end tabular-nums', strong && 'font-medium')}
            >
                <MoneyAmount amount={amount} />
            </dd>
        </div>
    );
}

/** What is taken from or returned to the wallet, in the editor's summary. */
export function SettlementSummary({
    settlement,
}: {
    settlement: ChangeSettlement;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2 border-t pt-3" data-test="settlement">
            <h4 className="font-medium">
                {t('orders.amend.settlement.title')}
            </h4>
            {settlement.additional === null && settlement.refund === null ? (
                <p className="text-muted-foreground">
                    {t('orders.amend.settlement.none')}
                </p>
            ) : (
                <dl className="space-y-1.5">
                    <Row
                        label={t('orders.amend.settlement.paid')}
                        amount={settlement.paid}
                    />
                    {settlement.additional && (
                        <Row
                            label={t('orders.amend.settlement.additional')}
                            amount={settlement.additional}
                            strong
                        />
                    )}
                    {settlement.refund && (
                        <Row
                            label={t('orders.amend.settlement.refund')}
                            amount={settlement.refund}
                            strong
                        />
                    )}
                    {settlement.wallet_available && (
                        <Row
                            label={t(
                                'orders.amend.settlement.wallet_available',
                            )}
                            amount={settlement.wallet_available}
                        />
                    )}
                    {settlement.shortfall && (
                        <Row
                            label={t('orders.amend.settlement.shortfall')}
                            amount={settlement.shortfall}
                            strong
                        />
                    )}
                </dl>
            )}
            {settlement.message && (
                <Notice tone="warning" role="status">
                    {settlement.message}
                </Notice>
            )}
        </div>
    );
}

/**
 * A business whose wallet is short for its change chooses how to pay: add money
 * first, pay all of it online, or the wallet and the rest online. Every amount
 * is the server's. Nothing on the order changes until the money is there.
 */
export function ChangePaymentChoices({
    settlement,
    options,
    processing,
    disabled,
    errors,
    onChoose,
}: {
    settlement: ChangeSettlement;
    options: ChangePaymentOptions;
    processing: boolean;
    /** The reason is still missing, say. */
    disabled: boolean;
    errors: Record<string, string | undefined>;
    onChoose: (
        method: ChangePaymentMethod,
        gateway: string | null,
        address: PayerAddressInput | null,
    ) => void;
}) {
    const { t } = useTranslation();
    const { additional, shortfall, wallet_available: wallet } = settlement;
    const online = options.gateways.length > 0;
    // What the wallet has is worth using only when it has something.
    const split = online && wallet !== null && wallet.amount !== '0.00';
    const [method, setMethod] = useState<ChangePaymentMethod>(
        split ? 'wallet_online' : online ? 'online' : 'top_up',
    );
    const [gateway, setGateway] = useState(options.gateways[0]?.name ?? '');
    const addressFields = useRef<HTMLDivElement>(null);

    if (additional === null || shortfall === null) {
        return null;
    }

    // The address inputs keep their own values; they are read when Pay is pressed.
    const readAddress = (): PayerAddressInput | null => {
        const value = (name: string) =>
            addressFields.current?.querySelector<
                HTMLInputElement | HTMLSelectElement
            >(`[name="address[${name}]"]`)?.value;
        const [line, area] = [value('line_1'), value('area_id')];

        return line === undefined && area === undefined
            ? null
            : { line_1: line ?? '', area_id: area ?? '' };
    };

    const choices: {
        key: ChangePaymentMethod;
        label: string;
        hint: string;
    }[] = [
        ...(split && wallet
            ? [
                  {
                      key: 'wallet_online' as const,
                      label: t('orders.changes.option_split', {
                          amount: shortfall.formatted,
                      }),
                      hint: t('orders.changes.option_split_hint', {
                          wallet: wallet.formatted,
                      }),
                  },
              ]
            : []),
        ...(online
            ? [
                  {
                      key: 'online' as const,
                      label: t('orders.changes.option_online', {
                          amount: additional.formatted,
                      }),
                      hint: t('orders.changes.option_online_hint'),
                  },
              ]
            : []),
        {
            key: 'top_up',
            label: t('orders.changes.option_top_up'),
            hint: t('orders.changes.option_top_up_hint'),
        },
    ];

    return (
        <fieldset className="space-y-3" data-test="change-payment">
            <legend className="text-sm font-medium">
                {t('orders.changes.options_title', {
                    amount: shortfall.formatted,
                })}
            </legend>
            <div className="grid gap-2 md:grid-cols-3">
                {choices.map((choice) => (
                    <label
                        key={choice.key}
                        className={cn(
                            'flex cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition-colors',
                            method === choice.key
                                ? 'border-brand bg-brand-subtle'
                                : 'border-input hover:bg-muted',
                        )}
                    >
                        <input
                            type="radio"
                            name="change-method"
                            value={choice.key}
                            checked={method === choice.key}
                            disabled={processing}
                            onChange={() => setMethod(choice.key)}
                            className="accent-brand mt-1"
                        />
                        <span className="min-w-0">
                            <span className="block font-medium">
                                {choice.label}
                            </span>
                            <span className="text-muted-foreground block text-xs">
                                {choice.hint}
                            </span>
                        </span>
                    </label>
                ))}
            </div>
            {method !== 'top_up' && options.gateways.length > 1 && (
                <div className="space-y-2">
                    <Label>{t('orders.changes.gateway')}</Label>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {options.gateways.map((option) => (
                            <PaymentMethodOption
                                key={option.name}
                                option={option}
                                selected={gateway === option.name}
                                onSelect={() => setGateway(option.name)}
                            />
                        ))}
                    </div>
                </div>
            )}
            {method !== 'top_up' && (
                <div ref={addressFields}>
                    <PayerAddressFields
                        payerAddress={options.payer_address}
                        gateway={gateway}
                        errors={errors}
                    />
                </div>
            )}
            <InputError
                message={
                    errors.gateway ??
                    errors.wallet ??
                    errors.method ??
                    errors.address
                }
            />
            <div className="flex justify-end">
                <Button
                    type="button"
                    disabled={processing || disabled}
                    onClick={() =>
                        method === 'top_up'
                            ? onChoose(method, null, null)
                            : onChoose(method, gateway, readAddress())
                    }
                    className="max-sm:w-full"
                    data-test="pay-for-change"
                >
                    {processing && <Spinner />}
                    {method === 'top_up'
                        ? t('orders.changes.top_up')
                        : t('orders.changes.pay', {
                              amount:
                                  method === 'online'
                                      ? additional.formatted
                                      : shortfall.formatted,
                          })}
                </Button>
            </div>
        </fieldset>
    );
}
