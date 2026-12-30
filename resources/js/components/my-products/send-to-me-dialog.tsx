import { Link, router, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { RotateCw, Wallet } from '@/components/icons';
import Bar from '@/components/skeleton/bar';
import AddressChoice, {
    type AddressCard,
} from '@/components/address-book/address-choice';
import QuantityStepper from '@/components/forms/quantity-stepper';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PaymentMethodOption, {
    type PaymentMethodChoice,
} from '@/components/payment-method-option';
import { ProductThumb } from '@/components/product-search-select';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isPositive, type Money } from '@/lib/money';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { index as addressesIndex } from '@/routes/addresses';
import { send as sendRoute } from '@/routes/catalog/mine';
import { quote as sendQuoteRoute } from '@/routes/catalog/mine/send';
import { create as topUp } from '@/routes/wallet/top-up';

/** Where the stock can go, and the ways to pay for sending it. */
export type SendOptions = {
    addresses: AddressCard[];
    payment_methods: PaymentMethodChoice[];
};

type SendProduct = {
    slug: string;
    name: string;
    image: { url: string; alt: string | null } | null;
    units: {
        bpc: string;
        variant: string | null;
        variant_sku: string | null;
        available: number;
    }[];
};

type SendPayload = {
    lines: { product: string; variant: string | null; quantity: number }[];
    address: string;
};

type SendQuote = {
    delivery: Money;
    tax: Money;
    total: Money;
    payment_methods: PaymentMethodChoice[];
    /** What the wallet would have left; null when it does not cover the total. */
    wallet_after: Money | null;
};

const WALLET = 'wallet';

/** Addresses shown before "Show all": two rows of cards. */
const FIRST_ADDRESSES = 4;

/**
 * Send my stock to me (2026-12-15): units of the Partner's own stock to one of
 * their saved addresses, paid for the delivery charge only.
 *
 * Laid out as the wholesale checkout is: what is sent and where on one side,
 * how it is paid and what it comes to on the other. The charge, each way to
 * pay it and what the wallet would have left all come back from the server as
 * the choices change; nothing is worked out here.
 */
export default function SendToMeDialog({
    product,
    send,
    onClose,
}: {
    product: SendProduct;
    send: SendOptions;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const words = (key: string, replace?: Record<string, string>) =>
        t(`partner_products.my_products.send.${key}`, replace);

    const units = product.units.filter((unit) => unit.available > 0);
    const [quantities, setQuantities] = useState<Record<string, string>>(() =>
        Object.fromEntries(
            units.map((unit, index) => [unit.bpc, index === 0 ? '1' : '0']),
        ),
    );

    // An address without an area has no delivery charge, so it is never the start.
    const [address, setAddress] = useState(() => {
        const priced = send.addresses.filter((entry) => entry.has_area);

        return (
            (priced.find((entry) => entry.is_default) ?? priced[0])?.id ?? ''
        );
    });
    const [allAddresses, setAllAddresses] = useState(
        () =>
            send.addresses.findIndex((entry) => entry.id === address) >=
            FIRST_ADDRESSES,
    );

    const [picked, setPicked] = useState(WALLET);
    const [quote, setQuote] = useState<SendQuote | null>(null);
    const [quoting, setQuoting] = useState(false);
    const [refusal, setRefusal] = useState<{
        message: string;
        retry: boolean;
    } | null>(null);
    const [attempt, setAttempt] = useState(0);
    const asked = useRef(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>(undefined);
    // Sent with the order, so pressing twice places one.
    const [key] = useState(uuid);
    const http = useHttp<SendPayload, { data: SendQuote }>({
        lines: [],
        address: '',
    });

    const lines = units
        .map((unit) => ({
            product: product.slug,
            variant: unit.variant_sku,
            quantity: Number(quantities[unit.bpc] || 0),
        }))
        .filter((line) => line.quantity > 0);
    const linesKey = JSON.stringify(lines);
    const count = lines.reduce((sum, line) => sum + line.quantity, 0);

    useEffect(() => {
        // Only the answer to the latest choices is shown.
        const turn = ++asked.current;
        const latest = () => turn === asked.current;

        setRefusal(null);

        if (address === '' || lines.length === 0) {
            setQuote(null);
            setQuoting(false);

            return;
        }

        setQuoting(true);

        const refuse = (message: string, retry: boolean) => {
            if (latest()) {
                setQuote(null);
                setRefusal({ message, retry });
            }
        };

        const timer = window.setTimeout(() => {
            http.transform(() => ({ lines, address }));
            http.submit(sendQuoteRoute(), {
                onSuccess: (answer) => {
                    if (latest()) {
                        setQuote(answer.data);
                    }
                },
                // Refused, in the server's own words: nothing to try again.
                onError: (errors) =>
                    refuse(
                        Object.values(errors)[0] ?? words('quote_failed'),
                        false,
                    ),
            })
                .catch(() => refuse(words('quote_failed'), true))
                .finally(() => {
                    if (latest()) {
                        setQuoting(false);
                    }
                });
        }, 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [linesKey, address, attempt]);

    // The wallet to begin with; when it cannot cover the charge, a way that can.
    const methods = quote?.payment_methods ?? send.payment_methods;
    const usable = methods.filter((option) => option.sufficient !== false);
    const method =
        (usable.find((option) => option.name === picked) ?? usable[0])?.name ??
        '';
    const byWallet = method === WALLET;
    const walletShort = methods.some(
        (option) => option.name === WALLET && option.sufficient === false,
    );

    const submit = () => {
        setError(undefined);

        router.post(
            sendRoute.url(),
            { lines, address, payment_method: method, key },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) =>
                    setError(
                        errors.lines ??
                            errors.address ??
                            errors.payment_method ??
                            errors.order ??
                            Object.values(errors)[0],
                    ),
            },
        );
    };

    const shown = allAddresses
        ? send.addresses
        : send.addresses.slice(0, FIRST_ADDRESSES);

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent
                className="flex max-h-[94vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl"
                data-test="send-to-me-dialog"
            >
                <DialogHeader className="border-b px-4 py-4 sm:px-6">
                    <DialogTitle className="text-lg">
                        {words('open')}
                    </DialogTitle>
                    <DialogDescription>{words('help')}</DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain lg:grid lg:grid-cols-[minmax(0,1fr)_21rem] lg:overflow-hidden">
                    <div className="min-w-0 space-y-6 p-4 sm:p-6 lg:overflow-y-auto">
                        <Part title={words('units')}>
                            <ul className="space-y-2" data-test="send-units">
                                {units.map((unit) => {
                                    const label = unit.variant
                                        ? `${product.name} — ${unit.variant}`
                                        : product.name;

                                    return (
                                        <li
                                            key={unit.bpc}
                                            className="bg-card flex flex-wrap items-center gap-3 rounded-xl border p-3"
                                        >
                                            <ProductThumb
                                                src={product.image?.url ?? null}
                                                label={label}
                                                className="size-14 rounded-lg"
                                            />
                                            <div className="min-w-0 flex-1 basis-40 space-y-0.5">
                                                <p className="text-sm leading-snug font-medium break-words">
                                                    {label}
                                                </p>
                                                <p className="text-muted-foreground font-mono text-xs break-all">
                                                    {unit.bpc}
                                                </p>
                                                <p className="text-muted-foreground text-xs">
                                                    {words('available', {
                                                        count: String(
                                                            unit.available,
                                                        ),
                                                    })}
                                                </p>
                                            </div>
                                            <QuantityStepper
                                                className="shrink-0"
                                                name={`send-${unit.bpc}`}
                                                min={0}
                                                max={unit.available}
                                                disabled={busy}
                                                label={words('quantity_of', {
                                                    product: label,
                                                })}
                                                value={
                                                    quantities[unit.bpc] ?? '0'
                                                }
                                                onValueChange={(text) =>
                                                    setQuantities((all) => ({
                                                        ...all,
                                                        [unit.bpc]: text,
                                                    }))
                                                }
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        </Part>

                        <Part
                            title={words('address')}
                            action={
                                // Never a way out while the order is being placed.
                                send.addresses.length > 0 &&
                                !busy && (
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="-my-1.5 -me-3"
                                    >
                                        <Link href={addressesIndex()}>
                                            {t(
                                                'wholesale.checkout.address.manage',
                                            )}
                                        </Link>
                                    </Button>
                                )
                            }
                        >
                            {send.addresses.length === 0 ? (
                                <Notice
                                    inset
                                    title={words('no_address_title')}
                                    action={
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <Link href={addressesIndex()}>
                                                {words('add_address')}
                                            </Link>
                                        </Button>
                                    }
                                >
                                    {words('no_address')}
                                </Notice>
                            ) : (
                                <>
                                    <fieldset className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <legend className="sr-only">
                                            {words('address')}
                                        </legend>
                                        {shown.map((entry) => (
                                            <AddressChoice
                                                key={entry.id}
                                                address={entry}
                                                name="send-address"
                                                selected={address === entry.id}
                                                usable={
                                                    entry.has_area !== false
                                                }
                                                disabled={busy}
                                                onSelect={() =>
                                                    setAddress(entry.id)
                                                }
                                                data-test="send-address"
                                            >
                                                {entry.is_default && (
                                                    <StatusPill
                                                        tone="neutral"
                                                        label={t(
                                                            'wholesale.checkout.address.default',
                                                        )}
                                                        className="mt-1"
                                                    />
                                                )}
                                                {entry.has_area === false && (
                                                    <span className="text-danger text-xs">
                                                        {words('no_area')}
                                                    </span>
                                                )}
                                            </AddressChoice>
                                        ))}
                                    </fieldset>
                                    {shown.length < send.addresses.length && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setAllAddresses(true)
                                            }
                                        >
                                            {words('more_addresses', {
                                                count: String(
                                                    send.addresses.length,
                                                ),
                                            })}
                                        </Button>
                                    )}
                                </>
                            )}
                        </Part>
                    </div>

                    <div className="bg-muted/40 min-w-0 space-y-6 border-t p-4 sm:p-6 lg:overflow-y-auto lg:border-t-0 lg:border-l">
                        <Part title={words('pay_with')}>
                            <fieldset
                                className="space-y-2"
                                disabled={busy}
                                data-test="send-payment"
                            >
                                <legend className="sr-only">
                                    {words('pay_with')}
                                </legend>
                                {methods.map((option) => (
                                    <PaymentMethodOption
                                        key={option.name}
                                        option={option}
                                        selected={method === option.name}
                                        onSelect={() => setPicked(option.name)}
                                    />
                                ))}
                            </fieldset>
                            {walletShort && !busy && (
                                <Button asChild variant="outline" size="sm">
                                    <Link
                                        href={topUp()}
                                        data-test="send-top-up"
                                    >
                                        <Wallet aria-hidden="true" />
                                        {words('top_up')}
                                    </Link>
                                </Button>
                            )}
                        </Part>

                        <Part title={words('summary')}>
                            <div
                                data-test="send-quote"
                                aria-live="polite"
                                aria-busy={quoting}
                            >
                                {refusal ? (
                                    <Notice
                                        tone="warning"
                                        inset
                                        role="alert"
                                        className="bg-card"
                                        action={
                                            refusal.retry && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        setAttempt(
                                                            (last) => last + 1,
                                                        )
                                                    }
                                                >
                                                    <RotateCw aria-hidden="true" />
                                                    {t('common.actions.retry')}
                                                </Button>
                                            )
                                        }
                                    >
                                        {refusal.message}
                                    </Notice>
                                ) : quote === null && !quoting ? (
                                    <p className="text-muted-foreground text-sm">
                                        {words(
                                            lines.length === 0
                                                ? 'choose_units'
                                                : 'choose_address',
                                        )}
                                    </p>
                                ) : (
                                    <dl
                                        className={cn(
                                            'space-y-3 text-sm transition-opacity',
                                            quote && quoting && 'opacity-60',
                                        )}
                                    >
                                        <Row
                                            label={words('from_stock', {
                                                count: String(count),
                                            })}
                                        >
                                            {words('already_paid')}
                                        </Row>
                                        <Row label={words('delivery')}>
                                            <Figure amount={quote?.delivery} />
                                        </Row>
                                        {quote && isPositive(quote.tax) && (
                                            <Row label={words('tax')}>
                                                <Figure amount={quote.tax} />
                                            </Row>
                                        )}
                                        <div className="flex items-center justify-between gap-3 border-t pt-3">
                                            <dt className="font-medium">
                                                {words('total')}
                                            </dt>
                                            <dd>
                                                <Figure
                                                    amount={quote?.total}
                                                    large
                                                />
                                            </dd>
                                        </div>
                                        {byWallet && quote?.wallet_after && (
                                            <Row label={words('wallet_after')}>
                                                <Figure
                                                    amount={quote.wallet_after}
                                                />
                                            </Row>
                                        )}
                                    </dl>
                                )}
                            </div>
                        </Part>
                    </div>
                </div>

                <InputError message={error} />

                <DialogFooter className="border-t px-4 py-4 sm:px-6">
                    <Button variant="outline" onClick={onClose} disabled={busy}>
                        {t('common.actions.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={
                            busy || quoting || quote === null || method === ''
                        }
                        data-test="send-to-me-pay"
                    >
                        {busy && <Spinner />}
                        {quote === null
                            ? words('pay')
                            : words(byWallet ? 'pay_wallet' : 'pay_online', {
                                  amount: quote.total.formatted,
                              })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** One part of the window: its name, and what belongs beside it. */
function Part({
    title,
    action,
    children,
}: {
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="space-y-3">
            <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-medium">{title}</h3>
                {action}
            </div>
            {children}
        </section>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right">{children}</dd>
        </div>
    );
}

/** An amount, or its place while the server works it out. */
function Figure({ amount, large }: { amount?: Money; large?: boolean }) {
    if (!amount) {
        return (
            <Bar
                words={[4.6]}
                className={
                    large ? 'text-2xl font-semibold max-sm:text-lg' : 'text-sm'
                }
            />
        );
    }

    return <MoneyAmount amount={amount} size={large ? 'large' : 'default'} />;
}
