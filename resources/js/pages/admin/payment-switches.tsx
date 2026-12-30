import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    ArrowLeftRight,
    Banknote,
    CreditCard,
    KeyRound,
    ReceiptText,
    ScrollText,
} from '@/components/icons';
import PaymentGatewayController from '@/actions/App/Http/Controllers/Admin/PaymentGatewayController';
import PaymentGatewayFeeController from '@/actions/App/Http/Controllers/Admin/PaymentGatewayFeeController';
import PlatformFeeController from '@/actions/App/Http/Controllers/Admin/PlatformFeeController';
import DeliveryAttemptLimitController from '@/actions/App/Http/Controllers/Admin/DeliveryAttemptLimitController';
import StuckOrderThresholdController from '@/actions/App/Http/Controllers/Admin/StuckOrderThresholdController';
import GatewayFeeCard from '@/components/payment/gateway-fee-card';
import PlatformFeeCard, {
    type PlatformFeeSettings,
} from '@/components/payment/platform-fee-card';
import DeliveryAttemptLimitCard, {
    type DeliveryAttemptSettings,
} from '@/components/payment/delivery-attempt-limit-card';
import StuckOrderThresholdsCard, {
    type StuckOrderSettings,
} from '@/components/payment/stuck-order-thresholds-card';
import type { GatewayFeeSettings } from '@/components/payment/gateway-fee-card';
import StorefrontPaymentHubController from '@/actions/App/Http/Controllers/Admin/StorefrontPaymentHubController';
import SubmitButton from '@/components/forms/submit-button';
import GatewayName from '@/components/gateway-name';
import GatewayKeysForm from '@/components/payment/gateway-keys-form';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import StorefrontPaymentHubCard from '@/components/storefront-payment-hub-card';
import type { StorefrontPaymentHub } from '@/components/storefront-payment-hub-card';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { exchangeRates, switches } from '@/routes/admin/gateways';
import { index as paymentsIndex } from '@/routes/admin/payments';
import { settings } from '@/routes/admin';

export type GatewaySwitchRow = {
    /** Currencies the gateway takes. */
    currencies?: string[];
    name: string;
    label: string;
    is_implemented: boolean;
    is_operational: boolean;
    is_enabled: boolean;
    is_configured: boolean;
    is_available: boolean;
    is_sandbox: boolean | null;
    missing_configuration: string[];
    /** The keys this gateway needs, by name; never their values. */
    required_configuration?: string[];
    can_test_connection?: boolean;
    /** Settled payments through this gateway, one figure per currency. */
    received: Money[];
    payments: number;
    /** Server-formatted, or null when it has never taken a payment. */
    last_paid_at: string | null;
};

export type PaymentSwitchSummary = {
    received: Money[];
    payments: number;
    taking_payments: number;
};

type Props = {
    gateways: GatewaySwitchRow[];
    summary: PaymentSwitchSummary;
    can: { manage: boolean; manage_platform_fee?: boolean };
    /** Live and test, for each gateway's keys. */
    modes?: string[];
    /** The gateway every new payment goes through, or null: the payer chooses. */
    default_gateway?: string | null;
    /** The partner storefront payment hub (D41). */
    storefront_hub?: StorefrontPaymentHub;
    /** The Platform fee (D140): its rates, and every change to one. */
    platform_fee?: PlatformFeeSettings;
    /** The payment gateway fee (D54): its rate and who covers it on top-ups. */
    gateway_fee?: GatewayFeeSettings;
    /** How many delivery attempts an order gets (D56). */
    delivery_attempts?: DeliveryAttemptSettings;
    /** Days in one stage before an order is flagged as stuck (D58). */
    stuck_orders?: StuckOrderSettings;
};

/**
 * One or more amounts, one per currency — never added together across
 * currencies, which is why this is a list and not a single figure.
 */
function ReceivedAmounts({
    amounts,
    size = 'default',
}: {
    amounts: Money[];
    size?: 'default' | 'large' | 'inherit';
}) {
    return (
        <span className="inline-flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
            {amounts.map((amount) => (
                <MoneyAmount
                    key={amount.currency}
                    amount={amount}
                    size={size}
                />
            ))}
        </span>
    );
}

/**
 * Every payment gateway on one list, each with its own on/off switch.
 *
 * The switch posts to the same `toggle` action the credentials screen uses,
 * so whether a gateway may be switched on — its credentials stored, able to
 * confirm a payment with its provider — is decided by the server. The page
 * only mirrors that: a switch that the server would refuse to turn on is
 * shown disabled with the reason beside it, rather than offered and then
 * refused. A gateway already on can always be switched off.
 */
export default function PaymentSwitches({
    gateways,
    summary,
    can,
    default_gateway: defaultGateway = null,
    modes = ['sandbox', 'live'],
    storefront_hub: storefrontHub,
    platform_fee: platformFee,
    gateway_fee: gatewayFee,
    delivery_attempts: deliveryAttempts,
    stuck_orders: stuckOrders,
}: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    // Rates only matter to a gateway that cannot take Taka.
    const needsRates = gateways.some(
        (gateway) => gateway.currencies && !gateway.currencies.includes('BDT'),
    );
    const [pending, setPending] = useState<string | null>(null);
    // The gateway whose keys are open for editing, in its own row.
    const [editing, setEditing] = useState<string | null>(null);
    const [failure, setFailure] = useState<{
        gateway: string;
        message: string;
    } | null>(null);

    const toggle = async (gateway: GatewaySwitchRow, enabled: boolean) => {
        if (!enabled && !(await confirm())) {
            return;
        }

        setFailure(null);

        router.put(
            PaymentGatewayController.toggle.url(),
            { gateway: gateway.name, enabled },
            {
                preserveScroll: true,
                onStart: () => setPending(gateway.name),
                onFinish: () => setPending(null),
                onError: (errors) =>
                    setFailure({
                        gateway: gateway.name,
                        message: errors.enabled ?? errors.gateway ?? '',
                    }),
            },
        );
    };

    const state = (
        gateway: GatewaySwitchRow,
    ): { tone: StatusTone; label: string } => {
        if (!gateway.is_operational) {
            return {
                tone: 'neutral',
                label: t('gateways.state.not_implemented'),
            };
        }

        if (!gateway.is_configured) {
            return {
                tone: 'warning',
                label: t('gateways.state.not_configured'),
            };
        }

        if (!gateway.is_enabled) {
            return { tone: 'neutral', label: t('gateways.state.disabled') };
        }

        return { tone: 'success', label: t('gateways.state.available') };
    };

    const reason = (gateway: GatewaySwitchRow): string => {
        if (!gateway.is_operational) {
            return t('gateways.switches.reason.not_implemented');
        }

        if (!gateway.is_configured) {
            return gateway.missing_configuration.length > 0
                ? t('gateways.switches.reason.not_configured', {
                      fields: gateway.missing_configuration
                          .map((key) => t(`gateways.fields.${key}`))
                          .join(', '),
                  })
                : t('gateways.switches.reason.not_configured_plain');
        }

        return gateway.is_sandbox
            ? t('gateways.switches.reason.sandbox')
            : t('gateways.switches.reason.live');
    };

    /*
     * Mirrors what `ConfigureGateway::setEnabled()` accepts: switching on
     * needs a driver that can verify and every credential present; switching
     * off is always allowed for a gateway the server knows how to toggle.
     */
    const isSwitchable = (gateway: GatewaySwitchRow): boolean =>
        can.manage &&
        gateway.is_implemented &&
        (gateway.is_enabled ||
            (gateway.is_operational && gateway.is_configured));

    return (
        <>
            <Head title={t('gateways.switches.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('gateways.switches.title')}
                    description={t('gateways.switches.description')}
                    back={{
                        href: settings(),
                        label: t('settings.hub.title'),
                    }}
                    actions={
                        <>
                            <Button asChild variant="outline">
                                <Link href={paymentsIndex()} prefetch>
                                    <ScrollText
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {t('gateways.switches.payment_log')}
                                </Link>
                            </Button>
                            {needsRates && (
                                <Button asChild variant="outline">
                                    <Link href={exchangeRates()} prefetch>
                                        <ArrowLeftRight
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        {t('gateways.rates.nav')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                {!can.manage && (
                    <Notice tone="info">
                        {t('gateways.switches.read_only')}
                    </Notice>
                )}

                {/*
                 * Figures are the server's: settled payments only, summed
                 * exactly per currency. Nothing here adds or converts money.
                 */}
                <StatCardGrid className="lg:grid-cols-3">
                    <StatCard
                        label={t('gateways.switches.summary.received')}
                        value={
                            <ReceivedAmounts
                                amounts={summary.received}
                                size="inherit"
                            />
                        }
                        hint={t('gateways.switches.summary.received_hint')}
                        icon={Banknote}
                        tone="success"
                    />
                    <StatCard
                        label={t('gateways.switches.summary.payments')}
                        value={
                            <span className="tabular">{summary.payments}</span>
                        }
                        icon={ReceiptText}
                        tone="info"
                    />
                    <StatCard
                        label={t('gateways.switches.summary.taking_payments')}
                        value={
                            <span className="tabular">
                                {t('gateways.switches.summary.of_total', {
                                    count: summary.taking_payments,
                                    total: gateways.length,
                                })}
                            </span>
                        }
                        icon={CreditCard}
                        tone="brand"
                    />
                </StatCardGrid>

                <DefaultGatewayCard
                    gateways={gateways}
                    chosen={defaultGateway}
                    canManage={can.manage}
                />

                {platformFee && (
                    <PlatformFeeCard
                        fee={platformFee}
                        canManage={can.manage_platform_fee === true}
                        form={PlatformFeeController.update.form()}
                    />
                )}

                {gatewayFee && (
                    <GatewayFeeCard
                        fee={gatewayFee}
                        canManage={can.manage}
                        form={PaymentGatewayFeeController.update.form()}
                    />
                )}

                {deliveryAttempts && (
                    <DeliveryAttemptLimitCard
                        limit={deliveryAttempts}
                        canManage={can.manage}
                        form={DeliveryAttemptLimitController.update.form()}
                    />
                )}

                {stuckOrders && (
                    <StuckOrderThresholdsCard
                        thresholds={stuckOrders}
                        canManage={can.manage}
                        form={StuckOrderThresholdController.update.form()}
                    />
                )}

                {storefrontHub && (
                    <StorefrontPaymentHubCard
                        hub={storefrontHub}
                        canManage={can.manage}
                        form={StorefrontPaymentHubController.update.form()}
                    />
                )}

                <SectionCard
                    title={t('gateways.switches.list_title')}
                    description={t('gateways.switches.list_description')}
                    contentClassName="p-0"
                >
                    <ul className="divide-border divide-y">
                        {gateways.map((gateway) => (
                            <li
                                key={gateway.name}
                                data-test={`gateway-row-${gateway.name}`}
                                className="px-4 py-4 sm:px-6"
                            >
                                {/*
                                 * Below md the gateway and why it is (not)
                                 * switchable take the whole width, its takings
                                 * go under them, and its keys and switch share
                                 * the last line; one flex row, as before, from
                                 * md.
                                 */}
                                <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-3 md:flex md:flex-wrap md:gap-y-2">
                                    <div className="col-span-2 min-w-0 flex-1 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <GatewayName
                                                name={gateway.name}
                                                label={gateway.label.toUpperCase()}
                                                className="h-6"
                                            />
                                            {/* Label carries the state, never colour alone (§33.9). */}
                                            <StatusPill
                                                tone={state(gateway).tone}
                                                label={state(gateway).label}
                                            />
                                            {gateway.name ===
                                                defaultGateway && (
                                                <StatusPill
                                                    tone="info"
                                                    label={t(
                                                        'gateways.default.badge',
                                                    )}
                                                />
                                            )}
                                        </div>
                                        <p className="text-muted-foreground text-sm">
                                            {reason(gateway)}
                                        </p>
                                        {failure?.gateway === gateway.name && (
                                            <InputError
                                                message={failure.message}
                                            />
                                        )}
                                    </div>

                                    <div
                                        className="col-span-2 min-w-36 text-left md:text-right"
                                        data-test={`gateway-received-${gateway.name}`}
                                    >
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'gateways.switches.row.received',
                                            )}
                                        </p>
                                        <ReceivedAmounts
                                            amounts={gateway.received}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'gateways.switches.row.payments',
                                                {
                                                    count: gateway.payments,
                                                },
                                            )}
                                            {gateway.last_paid_at &&
                                                ` · ${t('gateways.switches.row.last_paid', { date: gateway.last_paid_at })}`}
                                        </p>
                                    </div>

                                    {can.manage && gateway.is_implemented && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            aria-expanded={
                                                editing === gateway.name
                                            }
                                            onClick={() =>
                                                setEditing(
                                                    editing === gateway.name
                                                        ? null
                                                        : gateway.name,
                                                )
                                            }
                                            data-test={`gateway-keys-${gateway.name}`}
                                            className="justify-self-start"
                                        >
                                            <KeyRound
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                            {editing === gateway.name
                                                ? t('common.actions.cancel')
                                                : t('gateways.switches.keys')}
                                        </Button>
                                    )}

                                    <ToggleSwitch
                                        checked={gateway.is_enabled}
                                        onCheckedChange={(enabled) =>
                                            void toggle(gateway, enabled)
                                        }
                                        label={t('gateways.switches.toggle', {
                                            gateway: gateway.label,
                                        })}
                                        disabled={!isSwitchable(gateway)}
                                        busy={pending === gateway.name}
                                        className="col-start-2"
                                    />
                                </div>

                                {editing === gateway.name && (
                                    <div className="bg-muted/30 mt-4 rounded-lg border p-4">
                                        <GatewayKeysForm
                                            gateway={gateway}
                                            modes={modes}
                                            onSaved={() => setEditing(null)}
                                        />
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                </SectionCard>
            </PageContainer>
        </>
    );
}

PaymentSwitches.layout = {
    breadcrumbs: [
        { title: 'settings.hub.title', href: settings() },
        { title: 'nav.payments', href: switches() },
    ],
};

/**
 * The gateway every new payment goes through, chosen like the default
 * courier. "No default" leaves the payer to choose, as before. Only a
 * gateway that can take payments now can be picked.
 */
function DefaultGatewayCard({
    gateways,
    chosen,
    canManage,
}: {
    gateways: GatewaySwitchRow[];
    chosen: string | null;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const chosenRow = gateways.find((gateway) => gateway.name === chosen);
    const option =
        'has-[:checked]:border-primary has-[:checked]:bg-primary/5 flex items-start gap-3 rounded-lg border p-3 text-sm';

    return (
        <SectionCard
            title={t('gateways.default.title')}
            description={t('gateways.default.hint')}
        >
            <Form
                {...PaymentGatewayController.makeDefault.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        {chosenRow && !chosenRow.is_available && (
                            <Notice tone="warning">
                                {t('gateways.default.not_ready_now')}
                            </Notice>
                        )}

                        <div
                            role="radiogroup"
                            aria-label={t('gateways.default.title')}
                            className="grid gap-2 sm:grid-cols-2"
                        >
                            {gateways
                                .filter((gateway) => gateway.is_implemented)
                                .map((gateway) => (
                                    <label
                                        key={gateway.name}
                                        className={`${option} ${
                                            gateway.is_available && canManage
                                                ? 'cursor-pointer'
                                                : 'cursor-not-allowed opacity-60'
                                        }`}
                                    >
                                        <input
                                            type="radio"
                                            name="gateway"
                                            value={gateway.name}
                                            defaultChecked={
                                                gateway.name === chosen
                                            }
                                            disabled={
                                                !canManage ||
                                                (!gateway.is_available &&
                                                    gateway.name !== chosen)
                                            }
                                            className="mt-0.5"
                                        />
                                        <span className="flex-1 space-y-1">
                                            <span className="flex h-7 items-center">
                                                <GatewayName
                                                    name={gateway.name}
                                                    label={gateway.label.toUpperCase()}
                                                    className="h-7"
                                                />
                                            </span>
                                            {!gateway.is_available && (
                                                <span className="text-muted-foreground block text-xs">
                                                    {t(
                                                        gateway.is_configured
                                                            ? 'gateways.state.disabled'
                                                            : 'gateways.state.not_configured',
                                                    )}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                ))}

                            <label
                                className={`${option} sm:col-span-2 ${
                                    canManage
                                        ? 'cursor-pointer'
                                        : 'cursor-not-allowed opacity-60'
                                }`}
                            >
                                <input
                                    type="radio"
                                    name="gateway"
                                    value=""
                                    defaultChecked={chosen === null}
                                    disabled={!canManage}
                                    className="mt-0.5"
                                />
                                <span className="flex-1">
                                    <span className="block font-medium">
                                        {t('gateways.default.none')}
                                    </span>
                                    <span className="text-muted-foreground block text-xs">
                                        {t('gateways.default.none_hint')}
                                    </span>
                                </span>
                            </label>
                        </div>

                        <p className="text-muted-foreground text-xs">
                            {t('gateways.default.fallback_note')}
                        </p>

                        <InputError message={errors.gateway} />

                        {canManage && (
                            <SubmitButton size="sm" processing={processing}>
                                {t('gateways.default.save')}
                            </SubmitButton>
                        )}
                    </>
                )}
            </Form>
        </SectionCard>
    );
}
