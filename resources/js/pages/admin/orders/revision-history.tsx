import { CreditCard, PackageSend, type LucideIcon } from '@/components/icons';
import SectionCard from '@/components/section-card';
import {
    OrderChangeLines,
    OrderChangeMoneyList,
} from '@/components/orders/order-change-details';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { OrderRevisionEntry } from '@/pages/admin/orders/editable-order-details';

/** A phone's change block: the cell's own column label above what it holds. */
const PHONE_LABELLED =
    'max-sm:p-0 max-sm:before:mb-0.5 max-sm:before:block max-sm:before:text-xs max-sm:before:font-normal max-sm:before:text-muted-foreground max-sm:before:content-[attr(data-label)]';

/**
 * Every revision of the order, oldest first, with the current version marked
 * (D38): who made it, when, why, what changed field by field, and what it
 * meant for payment and courier. With none, the order is as it was placed.
 */
export default function RevisionHistory({
    history,
}: {
    history: OrderRevisionEntry[];
}) {
    const { t, locale } = useTranslation();

    // A field's own name; one Banij has no word for yet reads as plain words,
    // never as its key.
    const fieldName = (key: string) => {
        const path = `orders.revision.fields.${key}`;
        const name = t(path);

        return name === path
            ? key.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase())
            : name;
    };

    const fieldLabel = (field: string) => {
        const [group, key] = field.includes('.')
            ? field.split('.', 2)
            : [null, field];

        return group
            ? `${t(`orders.revision.${group}`)} · ${fieldName(key)}`
            : fieldName(key);
    };

    const empty = (
        <span className="text-muted-foreground italic">
            {t('orders.revision.empty_value')}
        </span>
    );

    return (
        <SectionCard title={t('orders.revision.history')}>
            {history.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('orders.revision.history_empty')}
                </p>
            ) : (
                <ol className="space-y-4">
                    {history.map((entry) => (
                        <li
                            key={entry.id}
                            className="bg-card rounded-xl border p-4 shadow-xs"
                        >
                            {/* Which revision, whether it is the order now, and who made it when. */}
                            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                                <div className="flex min-w-0 items-center gap-3">
                                    <span className="text-foreground text-sm leading-6 font-semibold">
                                        {t('orders.revision.revision_number', {
                                            number: String(entry.number),
                                        })}
                                    </span>
                                    <StatusPill
                                        tone={
                                            entry.is_current
                                                ? 'success'
                                                : 'neutral'
                                        }
                                        label={
                                            entry.is_current
                                                ? t('orders.revision.current')
                                                : entry.status_label
                                        }
                                    />
                                </div>
                                <span className="text-muted-foreground pt-1 text-xs leading-6">
                                    {entry.applied_at
                                        ? new Date(
                                              entry.applied_at,
                                          ).toLocaleString(locale)
                                        : '—'}
                                    {entry.actor
                                        ? ` · ${t('orders.revision.by', { name: entry.actor })}`
                                        : ''}
                                    {entry.made_by
                                        ? ` (${t(`orders.revision.made_by.${entry.made_by}`)})`
                                        : ''}
                                </span>
                            </div>

                            {/* Why it was changed. */}
                            <div className="bg-muted/40 mt-3 rounded-lg px-3 py-2.5">
                                <p className="text-muted-foreground text-xs font-medium">
                                    {t('orders.revision.reason')}
                                </p>
                                <p className="text-foreground mt-0.5 text-sm leading-6 text-pretty">
                                    {entry.reason}
                                </p>
                                {entry.internal_note && (
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        {t('orders.revision.internal')}:{' '}
                                        {entry.internal_note}
                                    </p>
                                )}
                            </div>

                            {/*
                                What changed, before and after. A phone shows
                                each change as a block: the field across the
                                top, before and after under their own labels.
                            */}
                            {entry.changes.length > 0 && (
                                <div className="mt-3 overflow-x-auto rounded-lg border">
                                    <table className="w-full min-w-[28rem] text-left text-sm max-sm:block max-sm:min-w-0">
                                        <thead className="bg-muted/40 text-muted-foreground text-xs max-sm:hidden">
                                            <tr>
                                                <th className="w-2/5 px-3 py-2 font-medium">
                                                    {t(
                                                        'orders.revision.change_field',
                                                    )}
                                                </th>
                                                <th className="w-[30%] px-3 py-2 font-medium">
                                                    {t(
                                                        'orders.revision.before',
                                                    )}
                                                </th>
                                                <th className="w-[30%] px-3 py-2 font-medium">
                                                    {t('orders.revision.after')}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y max-sm:block">
                                            {entry.changes.map((change) => (
                                                <tr
                                                    key={change.field}
                                                    className="align-top max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-3 max-sm:gap-y-1.5 max-sm:px-3 max-sm:py-2"
                                                >
                                                    <td className="text-foreground px-3 py-2 font-medium max-sm:col-span-2 max-sm:p-0">
                                                        {fieldLabel(
                                                            change.field,
                                                        )}
                                                    </td>
                                                    <td
                                                        data-label={t(
                                                            'orders.revision.before',
                                                        )}
                                                        className={cn(
                                                            'text-muted-foreground px-3 py-2 break-words tabular-nums',
                                                            PHONE_LABELLED,
                                                        )}
                                                    >
                                                        {change.before ?? empty}
                                                    </td>
                                                    <td
                                                        data-label={t(
                                                            'orders.revision.after',
                                                        )}
                                                        className={cn(
                                                            'text-foreground px-3 py-2 font-medium break-words tabular-nums',
                                                            PHONE_LABELLED,
                                                        )}
                                                    >
                                                        {change.after ?? empty}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {/* Each product it touched, and where its money went. */}
                            {entry.lines && entry.lines.length > 0 && (
                                <div className="mt-3">
                                    <OrderChangeLines lines={entry.lines} />
                                </div>
                            )}
                            {entry.money && entry.money.length > 0 && (
                                <div className="mt-3">
                                    <OrderChangeMoneyList money={entry.money} />
                                </div>
                            )}

                            {/* What it meant for the payment and the courier. */}
                            <dl className="mt-3 grid gap-2 sm:grid-cols-2">
                                <Consequence
                                    icon={CreditCard}
                                    label={t('orders.revision.payment')}
                                    value={entry.payment_consequence}
                                />
                                <Consequence
                                    icon={PackageSend}
                                    label={t('orders.revision.courier')}
                                    value={entry.courier_consequence}
                                />
                            </dl>
                        </li>
                    ))}
                </ol>
            )}
        </SectionCard>
    );
}

function Consequence({
    icon: Icon,
    label,
    value,
}: {
    icon: LucideIcon;
    label: string;
    value: string;
}) {
    return (
        <div className="flex items-start gap-2.5 rounded-lg border px-3 py-2">
            <Icon
                className="text-muted-foreground mt-0.5 size-4 shrink-0"
                aria-hidden="true"
            />
            <div className="min-w-0 text-sm">
                <dt className="text-muted-foreground text-xs">{label}</dt>
                <dd className="text-foreground font-medium">{value}</dd>
            </div>
        </div>
    );
}
