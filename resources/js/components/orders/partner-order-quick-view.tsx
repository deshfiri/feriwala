import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import { ExternalLink, ImageOff } from '@/components/icons';
import Bar from '@/components/skeleton/bar';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import MoneyAmount from '@/components/money-amount';
import PartnerCancelOrder from '@/components/orders/partner-cancel-order';
import PartnerEditOrderDialog, {
    type PartnerOrderEditorData,
} from '@/components/orders/partner-edit-order-dialog';
import StatusPill from '@/components/status-pill';
import StoreOrderTimeline from '@/components/store-order-timeline';
import type { StoreOrderTimelineData } from '@/components/store-order-timeline';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import OrderFraudCheck from '@/pages/admin/orders/order-fraud-check';
import { quickView } from '@/routes/orders';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import partnerOrderQuickViewShape from '@/skeletons/partner-order-quick-view.json';

export type PartnerOrderKind = 'website' | 'wholesale' | 'external';

/** App\Domain\Order\Queries\PartnerOrderQuickView: one shape for every kind. */
type QuickViewData = {
    id: string;
    kind: PartnerOrderKind;
    kind_label: string;
    number: string;
    secondary_number: string | null;
    store: string | null;
    stage: { label: string; tone: StatusTone };
    status_detail: string | null;
    placed_at: string;
    customer: {
        name: string | null;
        phone: string | null;
        email: string | null;
    };
    address: string[];
    note: string | null;
    lines: {
        name: string;
        variant: string | null;
        sku: string | null;
        quantity: number;
        unit_price?: Money;
        total: Money;
        image_url?: string | null;
    }[];
    totals: { label: string; amount: Money; grand: boolean }[];
    /** A Banij order's steps; absent for an external store's order. */
    timeline?: StoreOrderTimelineData | null;
    payment: { label: string; method: string | null } | null;
    href: string;
    editor: PartnerOrderEditorData | null;
    /** Where "Cancel order" posts, while the order may still be cancelled (until Banij starts processing it); null otherwise. */
    cancel_url?: string | null;
    /** What cancelling does to a wholesale order's money; null for a storefront order. */
    cancel_help?: string | null;
};

/**
 * The "View" drawer on a business's order list, laid out like Banij staff's
 * quick view: the stage and exact status, the customer and where it goes, the
 * products and charges, and — for a store order not yet packed — "Edit
 * order" and "Cancel order". Read from the server each time it opens; after an edit it reads the
 * order again so it shows what the order now is.
 */
export default function PartnerOrderQuickView({
    order,
    onClose,
}: {
    order: { kind: PartnerOrderKind; id: string } | null;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();
    const { customerHistory } = usePage().props;
    const [data, setData] = useState<QuickViewData | null>(null);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const [refresh, setRefresh] = useState(0);
    // Keyed on what the order is, not the object holding it, so a parent that
    // builds a fresh object each render does not reload the drawer.
    const kind = order?.kind ?? null;
    const id = order?.id ?? null;

    useEffect(() => {
        if (kind === null || id === null) {
            return;
        }

        const controller = new AbortController();
        const quiet = refresh > 0;

        const load = async () => {
            if (!quiet) {
                setData(null);
            }

            setFailed(false);

            try {
                const response = await fetch(
                    quickView.url({ kind, order: id }),
                    {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    },
                );

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                setData(
                    ((await response.json()) as { data: QuickViewData }).data,
                );
            } catch {
                if (!controller.signal.aborted && !quiet) {
                    setFailed(true);
                }
            }
        };

        void load();

        return () => controller.abort();
    }, [kind, id, attempt, refresh]);

    // An edit made from inside the drawer lands through Inertia; read again.
    useEffect(() => {
        if (id === null) {
            return;
        }

        return router.on('success', () => setRefresh((n) => n + 1));
    }, [id]);

    useEffect(() => {
        setRefresh(0);
    }, [kind, id]);

    const placed = (value: string) =>
        new Date(value).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        });

    return (
        <Sheet
            open={order !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <SheetContent
                side="right"
                className="w-full gap-0 sm:max-w-xl"
                data-test="partner-order-quick-view"
            >
                <SheetHeader className="border-b">
                    <SheetTitle className="flex flex-wrap items-center gap-2">
                        <span className="font-mono">
                            {data ? (
                                t('orders.partner_view.title', {
                                    reference: data.number,
                                })
                            ) : failed ? (
                                '—'
                            ) : (
                                <Bar words={[11.4]} />
                            )}
                        </span>
                        {data && (
                            <StatusPill
                                tone={data.stage.tone}
                                label={data.stage.label}
                            />
                        )}
                    </SheetTitle>
                    <SheetDescription>
                        {data ? (
                            [data.kind_label, data.store, data.status_detail]
                                .filter(Boolean)
                                .join(' · ')
                        ) : failed ? (
                            '—'
                        ) : (
                            <Bar
                                words={[5, 6, 4]}
                                label={t('orders.partner_view.loading')}
                            />
                        )}
                    </SheetDescription>
                </SheetHeader>

                <div className="flex-1 overflow-y-auto p-4 sm:p-6">
                    {failed && (
                        <div className="space-y-3 text-sm">
                            <p className="text-danger">
                                {t('orders.partner_view.failed')}
                            </p>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setAttempt((n) => n + 1)}
                            >
                                {t('orders.partner_view.retry')}
                            </Button>
                        </div>
                    )}

                    {!failed && (
                        <FetchedSection
                            name="partner-order-quick-view"
                            shape={partnerOrderQuickViewShape as Shape}
                            content={data}
                            className="space-y-6"
                        >
                            {data && (
                                <>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Button asChild size="sm">
                                            <Link href={data.href}>
                                                <ExternalLink aria-hidden="true" />
                                                {t(
                                                    'orders.partner_view.open_page',
                                                )}
                                            </Link>
                                        </Button>
                                        {data.editor?.can_edit && (
                                            <PartnerEditOrderDialog
                                                key={`${data.id}-${data.editor.number}`}
                                                editor={data.editor}
                                                reference={data.number}
                                                size="sm"
                                            />
                                        )}
                                        {data.cancel_url && (
                                            <PartnerCancelOrder
                                                key={`cancel-${data.id}`}
                                                url={data.cancel_url}
                                                help={
                                                    data.cancel_help ??
                                                    undefined
                                                }
                                                reasons={
                                                    data.kind === 'wholesale'
                                                        ? 'wholesale'
                                                        : 'store'
                                                }
                                            />
                                        )}
                                    </div>

                                    {data.editor &&
                                        !data.editor.can_edit &&
                                        data.editor.closed_message && (
                                            <p
                                                className="text-muted-foreground text-xs"
                                                data-test="edit-closed"
                                            >
                                                {data.editor.closed_message}
                                            </p>
                                        )}

                                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                        <Fact
                                            label={t(
                                                'orders.partner_view.placed',
                                            )}
                                        >
                                            {placed(data.placed_at)}
                                        </Fact>
                                        {data.secondary_number && (
                                            <Fact
                                                label={t(
                                                    'orders.admin.quick_view.shop_reference',
                                                )}
                                            >
                                                <span className="font-mono text-xs">
                                                    {data.secondary_number}
                                                </span>
                                            </Fact>
                                        )}
                                    </dl>

                                    {/* Its progress, as on the admin drawer and the order's own page. */}
                                    {data.timeline && (
                                        <Block
                                            title={t('store_orders.timeline')}
                                        >
                                            <div className="rounded-lg border p-3">
                                                <StoreOrderTimeline
                                                    timeline={data.timeline}
                                                />
                                            </div>
                                        </Block>
                                    )}

                                    <Block
                                        title={t(
                                            'orders.partner_view.customer',
                                        )}
                                    >
                                        <div className="space-y-0.5 text-sm">
                                            <p className="font-medium">
                                                {data.customer.name ?? '—'}
                                            </p>
                                            {data.customer.phone && (
                                                <p className="font-mono">
                                                    {data.customer.phone}
                                                </p>
                                            )}
                                            {data.customer.email && (
                                                <p className="text-muted-foreground">
                                                    {data.customer.email}
                                                </p>
                                            )}
                                            {data.address.length > 0 ? (
                                                <div className="pt-2">
                                                    {data.address.map(
                                                        (line) => (
                                                            <p key={line}>
                                                                {line}
                                                            </p>
                                                        ),
                                                    )}
                                                </div>
                                            ) : (
                                                <p className="text-muted-foreground pt-2">
                                                    {t(
                                                        'orders.partner_view.no_address',
                                                    )}
                                                </p>
                                            )}
                                            {data.note && (
                                                <p className="text-muted-foreground pt-2 whitespace-pre-line">
                                                    <span className="text-foreground font-medium">
                                                        {t(
                                                            'orders.partner_view.customer_note',
                                                        )}
                                                        :{' '}
                                                    </span>
                                                    {data.note}
                                                </p>
                                            )}
                                        </div>
                                    </Block>

                                    {/* The customer's record, as in the admin drawer: courier success rate and risk (D47). */}
                                    {(kind === 'website' ||
                                        kind === 'external') &&
                                        id !== null &&
                                        customerHistory !== false && (
                                            <div
                                                className="bg-card overflow-hidden rounded-xl border shadow-xs"
                                                data-test="partner-customer-history"
                                            >
                                                <OrderFraudCheck
                                                    url={showCustomerHistory.url(
                                                        [kind, id],
                                                    )}
                                                />
                                            </div>
                                        )}

                                    <Block
                                        title={t('orders.partner_view.items')}
                                    >
                                        <ul className="divide-y rounded-lg border">
                                            {data.lines.map((line, index) => (
                                                <li
                                                    key={`${line.sku}-${index}`}
                                                    className="flex items-start gap-3 px-3 py-2.5 text-sm"
                                                    data-test="partner-view-line"
                                                >
                                                    {/* As the admin drawer shows it: the picture, the whole name, the price. */}
                                                    <div className="bg-muted flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-md border">
                                                        {line.image_url ? (
                                                            <img
                                                                src={
                                                                    line.image_url
                                                                }
                                                                alt=""
                                                                loading="lazy"
                                                                className="size-full object-cover"
                                                            />
                                                        ) : (
                                                            <ImageOff
                                                                className="text-muted-foreground size-4"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                    </div>
                                                    <div className="min-w-0 flex-1">
                                                        <p className="font-medium break-words">
                                                            {line.name}
                                                        </p>
                                                        {(line.sku ||
                                                            line.variant) && (
                                                            <p className="text-muted-foreground font-mono text-xs break-words">
                                                                {line.sku}
                                                                {line.sku &&
                                                                    line.variant &&
                                                                    ' · '}
                                                                {line.variant}
                                                            </p>
                                                        )}
                                                        <p className="text-muted-foreground flex items-center gap-1 text-xs">
                                                            {t(
                                                                'orders.partner_view.quantity',
                                                                {
                                                                    quantity:
                                                                        line.quantity,
                                                                },
                                                            )}
                                                            {line.unit_price && (
                                                                <>
                                                                    <span aria-hidden="true">
                                                                        ×
                                                                    </span>
                                                                    <MoneyAmount
                                                                        amount={
                                                                            line.unit_price
                                                                        }
                                                                        size="small"
                                                                    />
                                                                </>
                                                            )}
                                                        </p>
                                                    </div>
                                                    <MoneyAmount
                                                        amount={line.total}
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                    </Block>

                                    <Block
                                        title={t('orders.partner_view.totals')}
                                    >
                                        <dl className="divide-y rounded-lg border text-sm">
                                            {data.totals.map((total) => (
                                                <div
                                                    key={total.label}
                                                    className={
                                                        total.grand
                                                            ? 'bg-muted flex items-center justify-between gap-3 px-3 py-2.5 font-semibold'
                                                            : 'flex items-center justify-between gap-3 px-3 py-2'
                                                    }
                                                >
                                                    <dt>{total.label}</dt>
                                                    <dd>
                                                        <MoneyAmount
                                                            amount={
                                                                total.amount
                                                            }
                                                        />
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                    </Block>

                                    <Block
                                        title={t('orders.partner_view.payment')}
                                    >
                                        {data.payment ? (
                                            <p className="text-sm">
                                                {data.payment.label}
                                                {data.payment.method &&
                                                    ` · ${data.payment.method}`}
                                            </p>
                                        ) : (
                                            <p className="text-muted-foreground text-sm">
                                                {t(
                                                    'orders.partner_view.no_payment',
                                                )}
                                            </p>
                                        )}
                                    </Block>
                                </>
                            )}
                        </FetchedSection>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="space-y-2">
            <h3 className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                {title}
            </h3>
            {children}
        </section>
    );
}
