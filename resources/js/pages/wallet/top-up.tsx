import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import BackLink from '@/components/back-link';
import GatewayName from '@/components/gateway-name';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import type { WalletOwed } from '@/components/partner-payables/types';
import PayerAddressFields, {
    type PayerAddress,
} from '@/components/payer-address-fields';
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
    /** Null unless a method needs a postal address the account lacks (EPS). */
    payer_address?: PayerAddress | null;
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
    balances,
    minimum,
    suggested,
    gateways,
    payer_address: payerAddress = null,
    change = null,
    owed = null,
}: Props) {
    const { t } = useTranslation();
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
                    description={t('wallet.top_up.description')}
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

                {owed && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('payables.wallet_notice.title', {
                            amount: owed.total.formatted,
                        })}
                    >
                        {t(
                            owed.has_other_charges
                                ? 'payables.wallet_notice.top_up_body_with_charges'
                                : 'payables.wallet_notice.top_up_body',
                            { amount: owed.top_up.formatted },
                        )}{' '}
                        <Link
                            href={owed.url}
                            className="text-primary font-medium underline-offset-4 hover:underline"
                        >
                            {t('payables.wallet_notice.view')}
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

                <p
                    className="bg-muted border-border text-muted-foreground rounded-md border px-3 py-2.5 text-sm"
                    role="note"
                >
                    {t('wallet.top_up.platform_credit_note')}
                </p>

                <SectionCard title={t('wallet.top_up.title')}>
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
                                    defaultValue={
                                        change?.top_up?.amount ??
                                        change?.shortfall?.amount ??
                                        owed?.top_up.amount ??
                                        (isPositive(suggested)
                                            ? suggested.amount
                                            : undefined)
                                    }
                                    helpText={t('wallet.top_up.minimum', {
                                        amount: minimum.formatted,
                                    })}
                                    error={errors.amount}
                                />

                                <div className="grid gap-2">
                                    <Label htmlFor="top-up-gateway">
                                        {t('wallet.top_up.gateway')}
                                    </Label>

                                    <select
                                        id="top-up-gateway"
                                        name="gateway"
                                        required
                                        value={gatewayValue}
                                        onChange={(event) =>
                                            setGatewayValue(event.target.value)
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
                                            label={selectedGateway.label}
                                        />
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

                                <PayerAddressFields
                                    payerAddress={payerAddress}
                                    gateway={gatewayValue}
                                    errors={errors}
                                />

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

                <SectionCard title={t('wallet.statement.title')}>
                    {/* Four figures, two to a row at every width. */}
                    <dl className="grid grid-cols-2 gap-3">
                        <div className="space-y-1">
                            <dt className="text-muted-foreground text-xs font-medium">
                                {t('wallet.balances.total')}
                            </dt>
                            <dd>
                                <MoneyAmount amount={balances.total} />
                            </dd>
                        </div>

                        <div className="space-y-1">
                            <dt className="text-muted-foreground text-xs font-medium">
                                {t('wallet.balances.usable')}
                            </dt>
                            <dd>
                                <MoneyAmount amount={balances.usable} />
                            </dd>
                        </div>

                        <div className="space-y-1">
                            <dt className="text-muted-foreground text-xs font-medium">
                                {t('wallet.balances.required_deposit')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={balances.required_deposit}
                                />
                            </dd>
                        </div>

                        <div className="space-y-1">
                            <dt className="text-muted-foreground text-xs font-medium">
                                {t('wallet.balances.minimum_balance')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={balances.minimum_balance}
                                />
                            </dd>
                        </div>
                    </dl>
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
