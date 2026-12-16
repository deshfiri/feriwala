import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/forms/native-select';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { index as casesIndex } from '@/routes/admin/cases';
import { receipt } from '@/routes/admin/cases/courier-returns';

/** A phone's line block: the cell's own column label above what it holds. */
const PHONE_LABELLED =
    'max-sm:p-0 max-sm:text-left max-sm:before:mb-1 max-sm:before:block max-sm:before:text-xs max-sm:before:font-medium max-sm:before:text-muted-foreground max-sm:before:content-[attr(data-label)]';

type Line = {
    id: string;
    product: string;
    variant: string | null;
    sku: string;
    source: 'partner' | 'vendor' | 'warehouse';
    quantity_sent: number;
    restocked: number;
    damaged: number;
    damage_responsibility: 'partner' | 'banij' | null;
};

type Props = {
    courier_return: {
        id: string;
        reference: string;
        status: 'waiting_for_parcel' | 'received' | 'cancelled';
        status_label: string;
        status_tone: StatusTone;
        reason: string;
        reason_label: string;
        opened_at: string;
        received_at: string | null;
        received_by: string | null;
        received_note: string | null;
        cancelled_at: string | null;
        cancel_reason: 'sent_again' | 'delivered' | 'order_cancelled' | null;
        order: { reference: string; url: string };
        partner: string;
        store: string | null;
        lines: Line[];
    };
    can: { receive: boolean };
    /** Nobody bears the courier's return charge yet: receiving asks who does. */
    return_charge_needs_party?: boolean;
};

/**
 * A parcel coming back from the courier undelivered: what went out, and,
 * while it waits, the form that counts each item back into stock or as
 * damaged. Nothing here moves money.
 */
export default function CourierReturnPage({
    courier_return: r,
    can,
    return_charge_needs_party: needsParty = false,
}: Props) {
    const { t, locale } = useTranslation();
    const when = (value: string | null) =>
        value ? new Date(value).toLocaleString(locale) : '—';

    // Every item back in stock unless staff say otherwise.
    const form = useForm({
        lines: r.lines.map((line) => ({
            id: line.id,
            restock: line.quantity_sent,
            damaged: 0,
        })),
        note: '',
        damage_responsibility: '' as '' | 'partner' | 'banij',
        return_charge_responsibility: '' as '' | 'partner' | 'banij',
    });

    const setCount = (
        index: number,
        field: 'restock' | 'damaged',
        value: string,
    ) => {
        const count = Math.max(0, Number.parseInt(value, 10) || 0);

        form.setData(
            'lines',
            form.data.lines.map((line, i) =>
                i === index ? { ...line, [field]: count } : line,
            ),
        );
    };

    const anyDamaged = form.data.lines.some((line) => line.damaged > 0);

    const missing = form.data.lines.some(
        (line, i) => line.restock + line.damaged < r.lines[i].quantity_sent,
    );

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            damage_responsibility: anyDamaged
                ? data.damage_responsibility || null
                : null,
            return_charge_responsibility: needsParty
                ? data.return_charge_responsibility || null
                : null,
        }));
        form.post(receipt.url(r.id), { preserveScroll: true });
    };

    return (
        <>
            <Head title={r.reference} />

            <PageContainer>
                <PageHeader
                    title={t('cases.courier_return.title', {
                        reference: r.order.reference,
                    })}
                    description={t('cases.courier_return.description')}
                    meta={
                        <StatusPill
                            tone={r.status_tone}
                            label={r.status_label}
                        />
                    }
                    back={{ href: casesIndex(), label: t('cases.back') }}
                />

                <SectionCard title={r.reference}>
                    <dl className="grid gap-4 text-sm sm:grid-cols-3">
                        <Fact
                            label={t('cases.courier_return.order')}
                            value={
                                <Link
                                    href={r.order.url}
                                    className="font-mono underline-offset-4 hover:underline"
                                >
                                    {r.order.reference}
                                </Link>
                            }
                        />
                        <Fact
                            label={t('cases.courier_return.reason')}
                            value={r.reason_label}
                        />
                        <Fact
                            label={t('cases.courier_return.opened_at')}
                            value={when(r.opened_at)}
                        />
                        <Fact
                            label={t('cases.courier_return.partner')}
                            value={r.partner}
                        />
                        {r.store && (
                            <Fact
                                label={t('cases.courier_return.store')}
                                value={r.store}
                            />
                        )}
                        {r.received_at && (
                            <>
                                <Fact
                                    label={t(
                                        'cases.courier_return.received_at',
                                    )}
                                    value={when(r.received_at)}
                                />
                                <Fact
                                    label={t(
                                        'cases.courier_return.received_by',
                                    )}
                                    value={r.received_by ?? '—'}
                                />
                            </>
                        )}
                        {r.received_note && (
                            <Fact
                                label={t('cases.courier_return.note')}
                                value={r.received_note}
                            />
                        )}
                    </dl>

                    {r.status === 'cancelled' && r.cancel_reason && (
                        <p
                            className="text-muted-foreground mt-4 text-sm"
                            data-test="courier-return-cancelled"
                        >
                            {t(
                                `cases.courier_return.cancel_reasons.${r.cancel_reason}`,
                            )}
                        </p>
                    )}
                </SectionCard>

                <SectionCard title={t('cases.courier_return.lines.title')}>
                    <form onSubmit={submit} className="space-y-4">
                        {/*
                            Below sm each line is a block of its own: the
                            product across the top, where it goes and how many
                            were sent, then the two counts side by side, each
                            under its column's own label.
                        */}
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm max-sm:block">
                                <thead className="text-muted-foreground text-left text-xs max-sm:hidden">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">
                                            {t(
                                                'cases.courier_return.lines.product',
                                            )}
                                        </th>
                                        <th className="py-2 pr-3 font-medium">
                                            {t(
                                                'cases.courier_return.lines.source',
                                            )}
                                        </th>
                                        <th className="py-2 pr-3 text-right font-medium">
                                            {t(
                                                'cases.courier_return.lines.sent',
                                            )}
                                        </th>
                                        <th className="py-2 pr-3 text-right font-medium">
                                            {t(
                                                'cases.courier_return.lines.restock',
                                            )}
                                        </th>
                                        <th className="py-2 text-right font-medium">
                                            {t(
                                                'cases.courier_return.lines.damaged',
                                            )}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-border divide-y max-sm:block">
                                    {r.lines.map((line, index) => (
                                        <tr
                                            key={line.id}
                                            className="max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-3 max-sm:gap-y-3 max-sm:py-3"
                                        >
                                            <td className="py-2 pr-3 max-sm:col-span-2 max-sm:p-0">
                                                <div className="font-medium">
                                                    {line.product}
                                                </div>
                                                <div className="text-muted-foreground text-xs">
                                                    {line.variant &&
                                                        `${line.variant} · `}
                                                    {t(
                                                        'cases.courier_return.lines.bpc',
                                                    )}{' '}
                                                    <span className="font-mono">
                                                        {line.sku}
                                                    </span>
                                                </div>
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.source',
                                                )}
                                                className={cn(
                                                    'py-2 pr-3',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {t(
                                                    `cases.courier_return.sources.${line.source}`,
                                                )}
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.sent',
                                                )}
                                                className={cn(
                                                    'py-2 pr-3 text-right tabular-nums',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {line.quantity_sent}
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.restock',
                                                )}
                                                className={cn(
                                                    'py-2 pr-3 text-right',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {can.receive ? (
                                                    <Input
                                                        type="number"
                                                        min={0}
                                                        max={line.quantity_sent}
                                                        inputMode="numeric"
                                                        aria-label={t(
                                                            'cases.courier_return.lines.restock',
                                                        )}
                                                        className="ml-auto w-20 text-right max-sm:w-full max-sm:text-left"
                                                        value={
                                                            form.data.lines[
                                                                index
                                                            ].restock
                                                        }
                                                        onChange={(e) =>
                                                            setCount(
                                                                index,
                                                                'restock',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                ) : (
                                                    <span className="tabular-nums">
                                                        {line.restocked}
                                                    </span>
                                                )}
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.damaged',
                                                )}
                                                className={cn(
                                                    'py-2 text-right',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {can.receive ? (
                                                    <Input
                                                        type="number"
                                                        min={0}
                                                        max={line.quantity_sent}
                                                        inputMode="numeric"
                                                        aria-label={t(
                                                            'cases.courier_return.lines.damaged',
                                                        )}
                                                        className="ml-auto w-20 text-right max-sm:w-full max-sm:text-left"
                                                        value={
                                                            form.data.lines[
                                                                index
                                                            ].damaged
                                                        }
                                                        onChange={(e) =>
                                                            setCount(
                                                                index,
                                                                'damaged',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                ) : (
                                                    <span className="tabular-nums">
                                                        {line.damaged}
                                                        {line.damaged > 0 &&
                                                            line.damage_responsibility && (
                                                                <span className="text-muted-foreground block text-xs">
                                                                    {t(
                                                                        'cases.courier_return.lines.responsible',
                                                                    )}
                                                                    :{' '}
                                                                    {t(
                                                                        `cases.courier_return.receive.damage_parties.${line.damage_responsibility}`,
                                                                    )}
                                                                </span>
                                                            )}
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {can.receive && (
                            <div
                                className="space-y-3 border-t pt-4"
                                data-test="courier-return-receive"
                            >
                                <div>
                                    <h3 className="text-sm font-medium">
                                        {t(
                                            'cases.courier_return.receive.title',
                                        )}
                                    </h3>
                                    <p className="text-muted-foreground text-sm">
                                        {t('cases.courier_return.receive.help')}
                                    </p>
                                </div>

                                {anyDamaged && (
                                    <div
                                        className="grid gap-2"
                                        data-test="courier-return-damage"
                                    >
                                        <Label htmlFor="courier-return-damage">
                                            {t(
                                                'cases.courier_return.receive.damage_title',
                                            )}
                                        </Label>
                                        <select
                                            id="courier-return-damage"
                                            required
                                            value={
                                                form.data.damage_responsibility
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'damage_responsibility',
                                                    e.target.value as
                                                        | ''
                                                        | 'partner'
                                                        | 'banij',
                                                )
                                            }
                                            className="border-input bg-background focus-visible:ring-ring h-9 w-full rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none sm:w-60"
                                        >
                                            <option value="" disabled>
                                                —
                                            </option>
                                            <option value="partner">
                                                {t(
                                                    'cases.courier_return.receive.damage_parties.partner',
                                                )}
                                            </option>
                                            <option value="banij">
                                                {t(
                                                    'cases.courier_return.receive.damage_parties.banij',
                                                )}
                                            </option>
                                        </select>
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'cases.courier_return.receive.damage_help',
                                            )}
                                        </p>
                                    </div>
                                )}

                                {needsParty && (
                                    <div
                                        className="grid gap-2"
                                        data-test="courier-return-charge-party"
                                    >
                                        <Label htmlFor="courier-return-charge-party">
                                            {t(
                                                'cases.courier_return.receive.return_charge_title',
                                            )}
                                        </Label>
                                        <NativeSelect
                                            id="courier-return-charge-party"
                                            required
                                            className="sm:w-60"
                                            value={
                                                form.data
                                                    .return_charge_responsibility
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'return_charge_responsibility',
                                                    e.target.value as
                                                        | ''
                                                        | 'partner'
                                                        | 'banij',
                                                )
                                            }
                                        >
                                            <option value="" disabled>
                                                —
                                            </option>
                                            <option value="partner">
                                                {t(
                                                    'cases.courier_return.receive.damage_parties.partner',
                                                )}
                                            </option>
                                            <option value="banij">
                                                {t(
                                                    'cases.courier_return.receive.damage_parties.banij',
                                                )}
                                            </option>
                                        </NativeSelect>
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'cases.courier_return.receive.return_charge_help',
                                            )}
                                        </p>
                                        <InputError
                                            message={
                                                (
                                                    form.errors as Record<
                                                        string,
                                                        string | undefined
                                                    >
                                                ).return_charge_responsibility
                                            }
                                        />
                                    </div>
                                )}

                                <div className="grid gap-2">
                                    <Label htmlFor="courier-return-note">
                                        {t('cases.courier_return.note')}
                                    </Label>
                                    <textarea
                                        id="courier-return-note"
                                        rows={2}
                                        required={missing}
                                        value={form.data.note}
                                        onChange={(e) =>
                                            form.setData('note', e.target.value)
                                        }
                                        className="border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {t(
                                            'cases.courier_return.receive.note_help',
                                        )}
                                    </p>
                                    <InputError
                                        message={
                                            form.errors.note ??
                                            (
                                                form.errors as Record<
                                                    string,
                                                    string
                                                >
                                            ).case
                                        }
                                    />
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <p className="text-muted-foreground text-xs">
                                        {t(
                                            'cases.courier_return.receive.money',
                                        )}
                                    </p>
                                    <Button
                                        type="submit"
                                        disabled={form.processing}
                                        className="w-full sm:w-auto"
                                    >
                                        {t(
                                            'cases.courier_return.receive.submit',
                                        )}
                                    </Button>
                                </div>
                            </div>
                        )}
                    </form>
                </SectionCard>
            </PageContainer>
        </>
    );
}

CourierReturnPage.layout = {
    breadcrumbs: [{ title: 'nav.cases', href: casesIndex() }],
};

function Fact({ label, value }: { label: string; value: React.ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className="break-words">{value}</dd>
        </div>
    );
}
