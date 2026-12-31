import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import {
    Package,
    PackageCheck,
    PackageMinus,
    PackageX,
} from '@/components/icons';
import DetailList, { DetailItem } from '@/components/detail-list';
import ChoiceGroup from '@/components/forms/choice-group';
import FormField from '@/components/forms/form-field';
import QuantityStepper from '@/components/forms/quantity-stepper';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import LineThumb from '@/components/line-thumb';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { index as casesIndex } from '@/routes/admin/cases';
import { receipt } from '@/routes/admin/cases/courier-returns';

/** A table heading as every Banij list draws it ({@see DataTable}). */
const HEAD =
    'text-muted-foreground text-2xs h-10 px-3 font-semibold tracking-wider whitespace-nowrap uppercase first:pl-4 last:pr-4 sm:first:pl-5 sm:last:pr-5';

/**
 * A cell beside the heading above it, at the same edges. The row's first and
 * last cells take the card's edge; on a phone each cell is a block of its own
 * and the row keeps the edge instead.
 */
const CELL = 'px-3 py-3 align-middle max-sm:p-0';
const FIRST_CELL = 'pl-4 sm:pl-5';
const LAST_CELL = 'pr-4 sm:pr-5';

/** A phone's line block: the cell's own column label above what it holds. */
const PHONE_LABELLED =
    'max-sm:p-0 max-sm:text-left max-sm:before:mb-1.5 max-sm:before:block max-sm:before:text-xs max-sm:before:font-medium max-sm:before:text-muted-foreground max-sm:before:content-[attr(data-label)]';

type Party = 'partner' | 'banij';

type Line = {
    id: string;
    product: string;
    variant: string | null;
    sku: string;
    image: { url: string; alt: string | null } | null;
    source: 'partner' | 'vendor' | 'warehouse';
    quantity_sent: number;
    restocked: number;
    damaged: number;
    damage_responsibility: Party | null;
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

/** A count as typed: an empty field is nothing counted yet. */
const counted = (text: string) => Math.max(0, Number.parseInt(text, 10) || 0);

/**
 * A parcel coming back from the courier undelivered: what went out, and,
 * while it waits, the form that counts each item back into stock or as
 * damaged.
 *
 * The figures across the top follow the counts as they are entered, so
 * "Not back" shows at once when the counts fall short of what was sent,
 * which is when the note becomes required.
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
            restock: String(line.quantity_sent),
            damaged: '0',
        })),
        note: '',
        damage_responsibility: '' as '' | Party,
        return_charge_responsibility: '' as '' | Party,
    });

    const receiving = can.receive && r.status === 'waiting_for_parcel';

    const setCount = (
        index: number,
        field: 'restock' | 'damaged',
        text: string,
    ) =>
        form.setData(
            'lines',
            form.data.lines.map((line, i) =>
                i === index ? { ...line, [field]: text } : line,
            ),
        );

    // What each line holds now: the counts being entered while receiving,
    // otherwise what was recorded.
    const counts = r.lines.map((line, i) =>
        receiving
            ? {
                  restock: counted(form.data.lines[i].restock),
                  damaged: counted(form.data.lines[i].damaged),
              }
            : { restock: line.restocked, damaged: line.damaged },
    );

    const totals = r.lines.reduce(
        (sum, line, i) => ({
            sent: sum.sent + line.quantity_sent,
            restock: sum.restock + counts[i].restock,
            damaged: sum.damaged + counts[i].damaged,
            missing:
                sum.missing +
                Math.max(
                    0,
                    line.quantity_sent - counts[i].restock - counts[i].damaged,
                ),
        }),
        { sent: 0, restock: 0, damaged: 0, missing: 0 },
    );

    const anyDamaged = receiving && totals.damaged > 0;
    const missing = receiving && totals.missing > 0;

    const parties = (hints: 'damage_hints' | 'return_charge_hints') =>
        (['partner', 'banij'] as const).map((value) => ({
            value,
            label: t(`cases.courier_return.receive.damage_parties.${value}`),
            hint: t(`cases.courier_return.receive.${hints}.${value}`),
        }));

    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            lines: data.lines.map((line) => ({
                id: line.id,
                restock: counted(line.restock),
                damaged: counted(line.damaged),
            })),
            damage_responsibility: anyDamaged
                ? data.damage_responsibility || null
                : null,
            return_charge_responsibility: needsParty
                ? data.return_charge_responsibility || null
                : null,
        }));
        form.post(receipt.url(r.id), { preserveScroll: true });
    };

    const showFigures =
        r.status !== 'cancelled' && (receiving || r.status === 'received');

    return (
        <>
            <Head title={r.reference} />

            <PageContainer>
                <PageHeader
                    title={t('cases.courier_return.title', {
                        reference: r.order.reference,
                    })}
                    meta={
                        <StatusPill
                            tone={r.status_tone}
                            label={r.status_label}
                        />
                    }
                    back={{ href: casesIndex(), label: t('cases.back') }}
                />

                {r.status === 'cancelled' && r.cancel_reason && (
                    <Notice
                        tone="neutral"
                        title={t('cases.courier_return.cancelled')}
                        data-test="courier-return-cancelled"
                    >
                        {t(
                            `cases.courier_return.cancel_reasons.${r.cancel_reason}`,
                        )}
                    </Notice>
                )}

                {showFigures && (
                    <StatCardGrid>
                        <StatCard
                            label={t('cases.courier_return.lines.sent')}
                            value={totals.sent}
                            icon={Package}
                            tone="brand"
                        />
                        <StatCard
                            label={t('cases.courier_return.lines.restock')}
                            value={totals.restock}
                            icon={PackageCheck}
                            tone="success"
                        />
                        <StatCard
                            label={t('cases.courier_return.lines.damaged')}
                            value={totals.damaged}
                            icon={PackageX}
                            tone="danger"
                        />
                        <StatCard
                            label={t('cases.courier_return.lines.missing')}
                            value={totals.missing}
                            icon={PackageMinus}
                            tone="warning"
                        />
                    </StatCardGrid>
                )}

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <form
                        onSubmit={submit}
                        className="min-w-0 space-y-4 sm:space-y-6"
                    >
                        <SectionCard
                            title={t('cases.courier_return.lines.title')}
                            contentClassName="p-0"
                        >
                            {/*
                                Below sm each line is a block of its own: the
                                product across the top, where it goes and how
                                many were sent, then the two counts side by
                                side, each under its column's own label.
                            */}
                            <table className="w-full border-collapse text-sm max-sm:block">
                                <thead className="max-sm:hidden">
                                    <tr className="bg-surface-subtle border-b text-left">
                                        <th scope="col" className={HEAD}>
                                            {t(
                                                'cases.courier_return.lines.product',
                                            )}
                                        </th>
                                        <th scope="col" className={HEAD}>
                                            {t(
                                                'cases.courier_return.lines.source',
                                            )}
                                        </th>
                                        <th
                                            scope="col"
                                            className={cn(HEAD, 'text-center')}
                                        >
                                            {t(
                                                'cases.courier_return.lines.sent',
                                            )}
                                        </th>
                                        <th
                                            scope="col"
                                            className={cn(HEAD, 'text-center')}
                                        >
                                            {t(
                                                'cases.courier_return.lines.restock',
                                            )}
                                        </th>
                                        <th
                                            scope="col"
                                            className={cn(HEAD, 'text-center')}
                                        >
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
                                            className="max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-3 max-sm:gap-y-4 max-sm:p-4"
                                        >
                                            <td
                                                className={cn(
                                                    CELL,
                                                    FIRST_CELL,
                                                    'max-sm:col-span-2 max-sm:p-0',
                                                )}
                                            >
                                                <div className="flex min-w-0 items-center gap-3">
                                                    <LineThumb
                                                        name={line.product}
                                                        image={line.image?.url}
                                                        className="size-10 text-sm"
                                                    />
                                                    <div className="min-w-0">
                                                        <div className="font-medium break-words">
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
                                                    </div>
                                                </div>
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.source',
                                                )}
                                                className={cn(
                                                    CELL,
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
                                                    CELL,
                                                    'text-center font-medium tabular-nums',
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
                                                    CELL,
                                                    'text-center',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {receiving ? (
                                                    <QuantityStepper
                                                        name={`lines[${index}][restock]`}
                                                        label={t(
                                                            'cases.courier_return.lines.restock',
                                                        )}
                                                        min={0}
                                                        max={line.quantity_sent}
                                                        value={
                                                            form.data.lines[
                                                                index
                                                            ].restock
                                                        }
                                                        onValueChange={(text) =>
                                                            setCount(
                                                                index,
                                                                'restock',
                                                                text,
                                                            )
                                                        }
                                                    />
                                                ) : (
                                                    <span className="font-medium tabular-nums">
                                                        {line.restocked}
                                                    </span>
                                                )}
                                            </td>
                                            <td
                                                data-label={t(
                                                    'cases.courier_return.lines.damaged',
                                                )}
                                                className={cn(
                                                    CELL,
                                                    LAST_CELL,
                                                    'text-center',
                                                    PHONE_LABELLED,
                                                )}
                                            >
                                                {receiving ? (
                                                    <QuantityStepper
                                                        name={`lines[${index}][damaged]`}
                                                        label={t(
                                                            'cases.courier_return.lines.damaged',
                                                        )}
                                                        min={0}
                                                        max={line.quantity_sent}
                                                        value={
                                                            form.data.lines[
                                                                index
                                                            ].damaged
                                                        }
                                                        onValueChange={(text) =>
                                                            setCount(
                                                                index,
                                                                'damaged',
                                                                text,
                                                            )
                                                        }
                                                    />
                                                ) : (
                                                    <div className="space-y-1">
                                                        <div className="font-medium tabular-nums">
                                                            {line.damaged}
                                                        </div>
                                                        {line.damaged > 0 &&
                                                            line.damage_responsibility && (
                                                                <StatusPill
                                                                    tone="neutral"
                                                                    label={`${t('cases.courier_return.lines.responsible')}: ${t(`cases.courier_return.receive.damage_parties.${line.damage_responsibility}`)}`}
                                                                />
                                                            )}
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </SectionCard>

                        {receiving && (
                            <div data-test="courier-return-receive">
                                <SectionCard
                                    title={t(
                                        'cases.courier_return.receive.title',
                                    )}
                                    contentClassName="space-y-5"
                                    footer={
                                        <Button
                                            type="submit"
                                            disabled={form.processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {t(
                                                'cases.courier_return.receive.submit',
                                            )}
                                        </Button>
                                    }
                                >
                                    <Notice tone="info" inset>
                                        <p>
                                            {t(
                                                'cases.courier_return.receive.help',
                                            )}
                                        </p>
                                        {!anyDamaged && !needsParty && (
                                            <p>
                                                {t(
                                                    'cases.courier_return.receive.money',
                                                )}
                                            </p>
                                        )}
                                    </Notice>

                                    {anyDamaged && (
                                        <div data-test="courier-return-damage">
                                            <ChoiceGroup
                                                name="damage_responsibility"
                                                label={t(
                                                    'cases.courier_return.receive.damage_title',
                                                )}
                                                choices={parties(
                                                    'damage_hints',
                                                )}
                                                value={
                                                    form.data
                                                        .damage_responsibility
                                                }
                                                onChange={(value) =>
                                                    form.setData(
                                                        'damage_responsibility',
                                                        value,
                                                    )
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors.damage_responsibility
                                                }
                                            />
                                        </div>
                                    )}

                                    {needsParty && (
                                        <div data-test="courier-return-charge-party">
                                            <ChoiceGroup
                                                name="return_charge_responsibility"
                                                label={t(
                                                    'cases.courier_return.receive.return_charge_title',
                                                )}
                                                choices={parties(
                                                    'return_charge_hints',
                                                )}
                                                value={
                                                    form.data
                                                        .return_charge_responsibility
                                                }
                                                onChange={(value) =>
                                                    form.setData(
                                                        'return_charge_responsibility',
                                                        value,
                                                    )
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors.return_charge_responsibility
                                                }
                                            />
                                        </div>
                                    )}

                                    {missing && (
                                        <Notice
                                            tone="warning"
                                            inset
                                            data-test="courier-return-missing"
                                        >
                                            {t(
                                                'cases.courier_return.receive.missing',
                                            )}
                                        </Notice>
                                    )}

                                    <FormField
                                        label={t('cases.courier_return.note')}
                                        required={missing}
                                        error={form.errors.note}
                                    >
                                        {(field) => (
                                            <Textarea
                                                {...field}
                                                rows={3}
                                                required={missing}
                                                value={form.data.note}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'note',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={t(
                                                    'placeholder.inspection',
                                                )}
                                            />
                                        )}
                                    </FormField>

                                    <InputError message={errors.case} />
                                </SectionCard>
                            </div>
                        )}
                    </form>

                    <SectionCard title={t('cases.courier_return.details')}>
                        <DetailList columns={1}>
                            <DetailItem
                                label={t('cases.courier_return.reference')}
                            >
                                <span className="font-mono">{r.reference}</span>
                            </DetailItem>
                            <DetailItem label={t('cases.courier_return.order')}>
                                <Link
                                    href={r.order.url}
                                    className="font-mono underline-offset-4 hover:underline"
                                >
                                    {r.order.reference}
                                </Link>
                            </DetailItem>
                            <DetailItem
                                label={t('cases.courier_return.reason')}
                            >
                                {r.reason_label}
                            </DetailItem>
                            <DetailItem
                                label={t('cases.courier_return.partner')}
                            >
                                {r.partner}
                            </DetailItem>
                            {r.store && (
                                <DetailItem
                                    label={t('cases.courier_return.store')}
                                >
                                    {r.store}
                                </DetailItem>
                            )}
                            <DetailItem
                                label={t('cases.courier_return.opened_at')}
                            >
                                {when(r.opened_at)}
                            </DetailItem>
                            {r.received_at && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'cases.courier_return.received_at',
                                        )}
                                    >
                                        {when(r.received_at)}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'cases.courier_return.received_by',
                                        )}
                                    >
                                        {r.received_by ?? '—'}
                                    </DetailItem>
                                </>
                            )}
                            {r.received_note && (
                                <DetailItem
                                    label={t('cases.courier_return.note')}
                                >
                                    {r.received_note}
                                </DetailItem>
                            )}
                        </DetailList>
                    </SectionCard>
                </div>
            </PageContainer>
        </>
    );
}

CourierReturnPage.layout = {
    breadcrumbs: [{ title: 'nav.cases', href: casesIndex() }],
};
