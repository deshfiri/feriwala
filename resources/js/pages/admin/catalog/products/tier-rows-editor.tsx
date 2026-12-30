import type { ReactNode } from 'react';
import { useState } from 'react';
import { Plus, Trash2 } from '@/components/icons';
import AlertError from '@/components/alert-error';
import InputError from '@/components/input-error';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';

export type TierRow = { key: number; min_quantity: string; unit_price: string };

let nextTierKey = 0;

/** A row for the editor, blank unless the server's figures are given. */
export const tierRow = (min_quantity = '', unit_price = ''): TierRow => ({
    key: nextTierKey++,
    min_quantity,
    unit_price,
});

/** The rows worth sending: one left wholly blank is not a band. */
export const filledTierRows = (rows: TierRow[]) =>
    rows
        .filter((row) => row.min_quantity !== '' || row.unit_price !== '')
        .map((row) => ({
            min_quantity: row.min_quantity,
            unit_price: row.unit_price,
        }));

/** A whole number of units, or null while it is still being typed. */
const units = (value: string): number | null =>
    /^\d+$/.test(value) ? Number(value) : null;

type Props = {
    rows: TierRow[];
    onChange: (rows: TierRow[]) => void;
    errors: Record<string, string | undefined>;
    /** Starting quantities the server no longer charges (base price was cut beneath them). */
    notApplying?: number[];
    /** What an empty table means here; by default, the base price at every quantity. */
    emptyText?: string;
    /** Shown beside "Add tier", e.g. the save button of its own screen. */
    children?: ReactNode;
};

/**
 * The one quantity pricing table (§11.1), the same on a new product's first
 * save (D66) and on a saved product.
 *
 * Each row says which order sizes it covers, worked out from the starting
 * quantities alone — whole units, never money. The prices are sent exactly as
 * typed; the server checks them (no band dearer than the one before it) and
 * says which band is wrong.
 */
export default function TierRowsEditor({
    rows,
    onChange,
    errors,
    notApplying = [],
    emptyText,
    children,
}: Props) {
    const { t } = useTranslation();
    const [focusKey, setFocusKey] = useState<number | null>(null);

    const starts = [
        ...new Set(
            rows
                .map((row) => units(row.min_quantity))
                .filter(
                    (value): value is number => value !== null && value >= 2,
                ),
        ),
    ].sort((a, b) => a - b);

    const covers = (value: string): string | null => {
        const from = units(value);

        if (from === null || from < 2) {
            return null;
        }

        const next = starts.find((start) => start > from);

        return next === undefined
            ? t('catalog.tiers.covers_open', { from })
            : next - 1 === from
              ? t('catalog.tiers.covers_one', { from })
              : t('catalog.tiers.covers', { from, to: next - 1 });
    };

    const repeated = (value: string) =>
        rows.filter((row) => row.min_quantity === value && value !== '')
            .length > 1;

    const update = (
        key: number,
        field: keyof Omit<TierRow, 'key'>,
        value: string,
    ) =>
        onChange(
            rows.map((row) =>
                row.key === key ? { ...row, [field]: value } : row,
            ),
        );

    const add = () => {
        const row = tierRow();
        setFocusKey(row.key);
        onChange([...rows, row]);
    };

    return (
        <div className="space-y-3" data-test="tier-editor">
            {errors.tiers && <AlertError errors={[errors.tiers]} />}

            {rows.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {emptyText ?? t('catalog.tiers.empty')}
                </p>
            ) : (
                <div className="rounded-lg border">
                    <div className="text-muted-foreground hidden grid-cols-[1fr_1fr_2.25rem] gap-3 border-b px-3 py-2 text-xs font-medium sm:grid">
                        <span>{t('catalog.tiers.from')}</span>
                        <span>{t('catalog.tiers.unit_price')}</span>
                        <span className="sr-only">
                            {t('catalog.tiers.remove')}
                        </span>
                    </div>

                    <ul className="divide-border divide-y">
                        {rows.map((row, index) => {
                            const range = covers(row.min_quantity);
                            const quantity = units(row.min_quantity);

                            return (
                                <li
                                    key={row.key}
                                    className="grid items-start gap-x-3 gap-y-1.5 px-3 py-3 sm:grid-cols-[1fr_1fr_2.25rem]"
                                    data-test="tier-row"
                                >
                                    <div className="grid gap-1">
                                        <label
                                            htmlFor={`tier-${row.key}-quantity`}
                                            className="text-muted-foreground text-xs font-medium sm:sr-only"
                                        >
                                            {t('catalog.tiers.from')}
                                        </label>
                                        <Input
                                            id={`tier-${row.key}-quantity`}
                                            type="number"
                                            inputMode="numeric"
                                            min={2}
                                            step={1}
                                            placeholder="10"
                                            autoFocus={row.key === focusKey}
                                            className="tabular-nums"
                                            value={row.min_quantity}
                                            onChange={(event) =>
                                                update(
                                                    row.key,
                                                    'min_quantity',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `tiers.${index}.min_quantity`
                                                ] ??
                                                (quantity !== null &&
                                                quantity < 2
                                                    ? t(
                                                          'catalog.tiers.at_least_two',
                                                      )
                                                    : repeated(row.min_quantity)
                                                      ? t(
                                                            'catalog.tiers.repeated',
                                                        )
                                                      : undefined)
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1">
                                        <label
                                            htmlFor={`tier-${row.key}-price`}
                                            className="text-muted-foreground text-xs font-medium sm:sr-only"
                                        >
                                            {t('catalog.tiers.unit_price')}
                                        </label>
                                        <div className="relative">
                                            <span
                                                aria-hidden="true"
                                                className="text-muted-foreground pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-sm"
                                            >
                                                ৳
                                            </span>
                                            <Input
                                                id={`tier-${row.key}-price`}
                                                type="text"
                                                inputMode="decimal"
                                                pattern="^\d+(\.\d{1,2})?$"
                                                placeholder="0.00"
                                                className="pl-7 tabular-nums"
                                                value={row.unit_price}
                                                onChange={(event) =>
                                                    update(
                                                        row.key,
                                                        'unit_price',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                        <InputError
                                            message={
                                                errors[
                                                    `tiers.${index}.unit_price`
                                                ]
                                            }
                                        />
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="justify-self-end sm:justify-self-auto"
                                        aria-label={t('catalog.tiers.remove')}
                                        onClick={() =>
                                            onChange(
                                                rows.filter(
                                                    (candidate) =>
                                                        candidate.key !==
                                                        row.key,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                    {(range ||
                                        (quantity !== null &&
                                            notApplying.includes(
                                                quantity,
                                            ))) && (
                                        <div className="flex flex-wrap items-center gap-2 sm:col-span-3">
                                            {range && (
                                                <span
                                                    className="text-muted-foreground text-xs"
                                                    data-test="tier-covers"
                                                >
                                                    {range}
                                                </span>
                                            )}
                                            {quantity !== null &&
                                                notApplying.includes(
                                                    quantity,
                                                ) && (
                                                    <StatusPill
                                                        tone="warning"
                                                        label={t(
                                                            'catalog.tiers.no_longer_applies',
                                                        )}
                                                    />
                                                )}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}

            {starts.length > 0 && (
                <p
                    className="text-muted-foreground text-xs"
                    data-test="tier-below"
                >
                    {t('catalog.tiers.below', { quantity: starts[0] })}
                </p>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <Button type="button" variant="outline" size="sm" onClick={add}>
                    <Plus className="size-4" aria-hidden="true" />
                    {t('catalog.tiers.add')}
                </Button>
                {children}
            </div>
        </div>
    );
}
