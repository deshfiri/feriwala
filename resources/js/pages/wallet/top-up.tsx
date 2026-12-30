import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft } from '@/components/icons';
import BackLink from '@/components/back-link';
import GatewayName from '@/components/gateway-name';
import InputError from '@/components/input-error';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import type { WalletOwed } from '@/components/partner-payables/types';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import WalletTopUpController from '@/actions/App/Http/Controllers/Erp/WalletTopUpController';
import { show } from '@/routes/wallet';
import { isPositive, type Money } from '@/lib/money';
import type { WalletBalances } from '@/types/wallet';
import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';

type Props = {
    balances: WalletBalances;
    minimum: Money;
    suggested: Money;
    gateways: { value: string; label: string; fx?: GatewayFx | null }[];
    /** The amounts one press puts in (owner, 2026-12-18). */
    presets: Money[];
    /** A wholesale change waiting for this money (D71). */
    change?: {
        reference: string;
        url: string;
        shortfall: Money | null;
        /** How much to add for it, with anything owed, which is taken first (D72). */
        top_up: Money | null;
        with_owed: boolean;
    } | null;
    /** What is owed, taken from this money as it arrives (D72). */
    owed?: WalletOwed | null;
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Putting money into your own wallet (§24, §26.3).
 *
 * Every figure on this page came from the server, including the smallest amount
 * allowed and the amount that would clear the shortfall. Nothing is worked out
 * here — a total a browser calculated is a total the ledger cannot vouch for
 * (§36.1) — and the amount is the only thing sent back.
 *
 * The split is stated before the button, not after the payment: money into a
 * wallet that is short does two jobs, and "top up ৳5,000, of which ৳3,000 has to
 * stay" is a different sentence from "top up ৳5,000".
 */
export default function WalletTopUp({
    minimum,
    suggested,
    gateways,
    presets,
    change = null,
}: Props) {
    const { t } = useTranslation();
    // Starts empty (owner, 2026-12-18); a preset fills it, typing changes it.
    const [amount, setAmount] = useState('');
    const [gatewayValue, setGatewayValue] = useState(gateways[0]?.value ?? '');
    const selectedGateway = gateways.find(
        (gateway) => gateway.value === gatewayValue,
    );

    return (
        <>
            <Head title={t('wallet.top_up.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('wallet.top_up.title')}
                    actions={
                        <Button
                            variant="ghost"
                            size="sm"
                            asChild
                            className="max-sm:border-input max-sm:bg-background max-sm:border max-sm:shadow-xs"
                        >
                            <BackLink href={show()}>
                                <ArrowLeft aria-hidden="true" />
                                {t('wallet.detail.back')}
                            </BackLink>
                        </Button>
                    }
                />

                {change?.shortfall && (
                    <Notice
                        tone="info"
                        role="status"
                        title={t('wallet.top_up.for_change_title', {
                            order: change.reference,
                        })}
                    >
                        {t(
                            change.with_owed
                                ? 'wallet.top_up.for_change_body_owed'
                                : 'wallet.top_up.for_change_body',
                            {
                                amount: (change.top_up ?? change.shortfall)
                                    .formatted,
                            },
                        )}{' '}
                        <Link
                            href={change.url}
                            className="text-primary font-medium underline-offset-4 hover:underline"
                        >
                            {t('wallet.top_up.back_to_change')}
                        </Link>
                    </Notice>
                )}

                {isPositive(suggested) && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('wallet.shortfall.title')}
                    >
                        {t('wallet.top_up.suggested', {
                            amount: suggested.formatted,
                        })}
                    </Notice>
                )}

                <SectionCard>
                    <Form
                        {...WalletTopUpController.store.form()}
                        className="space-y-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <MoneyInput
                                    id="top-up-amount"
                                    name="amount"
                                    label={t('wallet.top_up.amount')}
                                    required
                                    value={amount}
                                    onChange={setAmount}
                                    helpText={t('wallet.top_up.amount_help', {
                                        amount: minimum.formatted,
                                    })}
                                    error={errors.amount}
                                />

                                <div
                                    className="flex flex-wrap gap-2"
                                    data-test="top-up-presets"
                                >
                                    {presets.map((preset) => (
                                        <Button
                                            key={preset.amount}
                                            type="button"
                                            size="sm"
                                            variant={
                                                amount === preset.amount
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            aria-pressed={
                                                amount === preset.amount
                                            }
                                            onClick={() =>
                                                setAmount(preset.amount)
                                            }
                                        >
                                            {preset.formatted}
                                        </Button>
                                    ))}
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="top-up-gateway">
                                        {t('wallet.top_up.gateway')}
                                    </Label>

                                    {/* The default way to pay, shown by its
                                        logo; a choice only when there is one
                                        (owner, 2026-12-18). */}
                                    {gateways.length === 1 &&
                                    selectedGateway ? (
                                        <>
                                            <input
                                                type="hidden"
                                                name="gateway"
                                                value={selectedGateway.value}
                                            />
                                            <div
                                                id="top-up-gateway"
                                                className="border-input bg-background flex h-12 items-center rounded-lg border px-3"
                                                data-test="top-up-gateway-logo"
                                            >
                                                <GatewayName
                                                    name={selectedGateway.value}
                                                    label={
                                                        selectedGateway.label
                                                    }
                                                />
                                            </div>
                                        </>
                                    ) : (
                                        <>
                                            <select
                                                id="top-up-gateway"
                                                name="gateway"
                                                required
                                                value={gatewayValue}
                                                onChange={(event) =>
                                                    setGatewayValue(
                                                        event.target.value,
                                                    )
                                                }
                                                className={controlClass}
                                            >
                                                {gateways.map((gateway) => (
                                                    <option
                                                        key={gateway.value}
                                                        value={gateway.value}
                                                    >
                                                        {gateway.label}
                                                    </option>
                                                ))}
                                            </select>

                                            {selectedGateway && (
                                                <GatewayName
                                                    name={selectedGateway.value}
                                                    label={
                                                        selectedGateway.label
                                                    }
                                                />
                                            )}
                                        </>
                                    )}

                                    {gateways
                                        .filter((gateway) => gateway.fx)
                                        .map((gateway) => (
                                            <p
                                                key={gateway.value}
                                                className="text-xs"
                                            >
                                                <GatewayName
                                                    name={gateway.value}
                                                    label={gateway.label}
                                                    className="h-5"
                                                />
                                                <GatewayFxNote
                                                    fx={gateway.fx}
                                                />
                                            </p>
                                        ))}

                                    <InputError message={errors.gateway} />
                                </div>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="w-full sm:w-auto"
                                >
                                    {processing && <Spinner />}
                                    {t('wallet.top_up.submit')}
                                </Button>
                            </>
                        )}
                    </Form>
                </SectionCard>
            </PageContainer>
        </>
    );
}

WalletTopUp.layout = {
    breadcrumbs: [
        {
            title: 'nav.wallet',
            href: show(),
        },
    ],
};
