import { useForm, useHttp } from '@inertiajs/react';
import { PackagePlus, Trash2 } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import QuantityStepper from '@/components/forms/quantity-stepper';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import ProductSearchSelect, {
    type ProductOption,
} from '@/components/product-search-select';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

/** The order's products, as `PartnerOrderEditor::lines()` sends them. */
export type PartnerOrderLines = {
    storefront: string | null;
    items: {
        id: string;
        sku: string;
        name: string;
        variant: string | null;
        quantity: number;
        unit_price: Money;
        line_total: Money;
    }[];
    urls: { preview: string; save: string; products: string };
};

type Row = {
    key: string;
    /** The existing line, or null for a product added here. */
    id: string | null;
    sku: string;
    name: string;
    variant: string | null;
    quantity: number;
};

type Preview =
    | {
          ok: true;
          totals: {
              subtotal: Money;
              delivery: Money;
              total: Money;
              total_before: Money;
              difference: Money;
          };
          profit: { partner_profit: Money | null } | null;
      }
    | { ok: false; message: string };

const newKey = (): string =>
    typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

const rowsOf = (lines: PartnerOrderLines): Row[] =>
    lines.items.map((item) => ({
        key: item.id,
        id: item.id,
        sku: item.sku,
        name: item.name,
        variant: item.variant,
        quantity: item.quantity,
    }));

/**
 * "Change products" on a cash-on-delivery storefront order before it reaches
 * processing (D68): add a product, remove one, or change a quantity. The
 * server prices every change at the storefront's own prices and shows the new
 * total before anything is saved; prices, the discount and delivery are not
 * reachable here. Every save is one recorded revision with a reason.
 */
export default function PartnerEditProductsDialog({
    lines,
    baseRevision,
    reference,
}: {
    lines: PartnerOrderLines;
    baseRevision: number;
    reference: string;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [rows, setRows] = useState<Row[]>(() => rowsOf(lines));
    const [preview, setPreview] = useState<Preview | null>(null);
    const sequence = useRef(0);

    const form = useForm({ reason: '', idempotency_key: newKey() });
    const previewing = useHttp<
        {
            lines: {
                id: string | null;
                sku: string | null;
                quantity: number;
            }[];
            base_revision: number;
        },
        { data: Preview }
    >({ lines: [], base_revision: baseRevision });
    const errors = form.errors as Record<string, string | undefined>;

    const wanted = useMemo(
        () =>
            rows.map((row) => ({
                id: row.id,
                sku: row.id === null ? row.sku : null,
                quantity: row.quantity,
            })),
        [rows],
    );
    const wantedKey = JSON.stringify(wanted);
    const initialKey = JSON.stringify(
        rowsOf(lines).map((row) => ({
            id: row.id,
            sku: null,
            quantity: row.quantity,
        })),
    );
    const changed = wantedKey !== initialKey;

    // What the change would do, asked of the server a moment after the last edit.
    useEffect(() => {
        if (!open || !changed) {
            setPreview(null);

            return;
        }

        const current = ++sequence.current;
        const timer = window.setTimeout(async () => {
            previewing.transform(() => ({
                lines: wanted,
                base_revision: baseRevision,
            }));

            try {
                const answer = await previewing.post(lines.urls.preview);

                if (current === sequence.current) {
                    setPreview(answer.data);
                }
            } catch {
                if (current === sequence.current) {
                    setPreview(null);
                }
            }
        }, 400);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, wantedKey]);

    const setQuantity = (key: string, quantity: number) =>
        setRows((current) =>
            current.map((row) =>
                row.key === key ? { ...row, quantity } : row,
            ),
        );

    const add = (option: ProductOption) =>
        setRows((current) => {
            const existing = current.find(
                (row) => row.sku.toUpperCase() === option.sku.toUpperCase(),
            );

            if (existing) {
                return current.map((row) =>
                    row.key === existing.key
                        ? { ...row, quantity: row.quantity + 1 }
                        : row,
                );
            }

            return [
                ...current,
                {
                    key: newKey(),
                    id: null,
                    sku: option.sku,
                    name: option.label,
                    variant: null,
                    quantity: 1,
                },
            ];
        });

    const reset = () => {
        setRows(rowsOf(lines));
        setPreview(null);
        form.reset();
        form.clearErrors();
        form.setData('idempotency_key', newKey());
    };

    const close = async () => {
        if (form.processing) {
            return;
        }

        if (changed) {
            const discard = await confirm({
                title: t('orders.amend.discard_title'),
                description: t('orders.amend.discard_body'),
                confirmLabel: t('orders.amend.discard'),
            });

            if (!discard) {
                return;
            }
        }

        setOpen(false);
        reset();
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (form.processing || !changed || preview?.ok === false) {
            return;
        }

        form.transform((data) => ({
            lines: wanted,
            reason: data.reason.trim(),
            base_revision: baseRevision,
            idempotency_key: data.idempotency_key,
        }));
        form.post(lines.urls.save, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                reset();
            },
        });
    };

    const searchUrl = (term: string) =>
        `${lines.urls.products}?${new URLSearchParams({
            storefront: lines.storefront ?? '',
            search: term,
        })}`;

    return (
        <>
            <Button
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
                data-test="change-products"
            >
                <PackagePlus aria-hidden="true" />
                {t('orders.partner_view.change_products')}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : void close())}
            >
                <DialogContent className="flex max-h-[94vh] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl">
                    <DialogHeader className="border-b px-5 py-4">
                        <DialogTitle className="text-lg">
                            {t('orders.partner_view.change_products_title', {
                                reference,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('orders.partner_view.change_products_help')}
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={save}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
                            <ul className="divide-y rounded-lg border">
                                {rows.map((row) => (
                                    <li
                                        key={row.key}
                                        className="flex flex-wrap items-center gap-3 px-3 py-2.5"
                                        data-test="product-line"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">
                                                {row.name}
                                            </p>
                                            <p className="text-muted-foreground truncate font-mono text-xs">
                                                {row.sku}
                                                {row.variant
                                                    ? ` · ${row.variant}`
                                                    : ''}
                                            </p>
                                        </div>
                                        <QuantityStepper
                                            key={`${row.key}-${row.quantity}`}
                                            name={`quantity-${row.key}`}
                                            defaultValue={row.quantity}
                                            min={1}
                                            label={t('orders.amend.quantity')}
                                            onCommit={(quantity) =>
                                                setQuantity(row.key, quantity)
                                            }
                                            disabled={form.processing}
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            disabled={
                                                form.processing ||
                                                rows.length === 1
                                            }
                                            onClick={() =>
                                                setRows((current) =>
                                                    current.filter(
                                                        (one) =>
                                                            one.key !== row.key,
                                                    ),
                                                )
                                            }
                                            aria-label={t(
                                                'orders.partner_view.remove_product',
                                                { name: row.name },
                                            )}
                                        >
                                            <Trash2 aria-hidden="true" />
                                        </Button>
                                    </li>
                                ))}
                            </ul>

                            <div className="grid gap-1.5">
                                <Label>
                                    {t('orders.partner_view.add_product')}
                                </Label>
                                <ProductSearchSelect
                                    value=""
                                    selectedLabel={null}
                                    searchUrl={searchUrl}
                                    disabled={
                                        form.processing ||
                                        lines.storefront === null
                                    }
                                    ariaLabel={t(
                                        'orders.partner_view.add_product',
                                    )}
                                    onSelect={add}
                                    onClear={() => undefined}
                                />
                            </div>

                            <InputError message={errors.lines} />

                            {changed && preview && (
                                <div
                                    className="bg-surface-subtle rounded-lg p-3 text-sm"
                                    data-test="products-preview"
                                >
                                    {preview.ok ? (
                                        <dl className="space-y-1.5">
                                            <div className="flex justify-between gap-3">
                                                <dt className="text-muted-foreground">
                                                    {t(
                                                        'orders.partner_view.total_before',
                                                    )}
                                                </dt>
                                                <dd>
                                                    <MoneyAmount
                                                        amount={
                                                            preview.totals
                                                                .total_before
                                                        }
                                                    />
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-3 font-semibold">
                                                <dt>
                                                    {t(
                                                        'orders.partner_view.total_after',
                                                    )}
                                                </dt>
                                                <dd>
                                                    <MoneyAmount
                                                        amount={
                                                            preview.totals.total
                                                        }
                                                    />
                                                </dd>
                                            </div>
                                            {preview.profit?.partner_profit && (
                                                <div className="text-muted-foreground flex justify-between gap-3 text-xs">
                                                    <dt>
                                                        {t(
                                                            'orders.partner_view.profit_after',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        <MoneyAmount
                                                            amount={
                                                                preview.profit
                                                                    .partner_profit
                                                            }
                                                            size="small"
                                                        />
                                                    </dd>
                                                </div>
                                            )}
                                        </dl>
                                    ) : (
                                        <p className="text-danger">
                                            {preview.message}
                                        </p>
                                    )}
                                </div>
                            )}

                            <div className="grid gap-1.5">
                                <Label htmlFor="partner-products-reason">
                                    {t('orders.amend.reason')}
                                </Label>
                                <ReasonTextarea
                                    context="order_revision"
                                    id="partner-products-reason"
                                    value={form.data.reason}
                                    maxLength={1000}
                                    disabled={form.processing}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                    aria-invalid={
                                        errors.reason ? true : undefined
                                    }
                                />
                                <InputError message={errors.reason} />
                                <InputError message={errors.revision} />
                            </div>
                        </div>

                        <DialogFooter className="border-t px-5 py-3">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => void close()}
                                disabled={form.processing}
                            >
                                {t('orders.amend.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    !changed ||
                                    previewing.processing ||
                                    preview?.ok === false
                                }
                                data-test="save-products"
                            >
                                {t('orders.partner_view.save_products')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
