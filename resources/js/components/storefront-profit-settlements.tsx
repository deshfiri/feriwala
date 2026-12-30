import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { FileText } from '@/components/icons';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    StorefrontProfitBreakdownList,
    type StorefrontProfitSummary,
} from '@/components/storefront-profit-card';
import { useTranslation } from '@/hooks/use-translation';
import { settlement } from '@/routes/store-orders';
import type { StatusTone } from '@/lib/status';
import type { Paginator } from '@/types/data-table';

/** How many settlements show before "Show all" (owner, 2026-12-18: a short list). */
const FIRST = 5;

/**
 * The Partner's own profit settlements, newest first: each delivered order
 * with its payment method, profit, when it is credited and when it was, and
 * its calculation on demand. The newest few show; "Show all" opens the rest.
 * Everything is the server's; nothing is added up.
 */
export function StorefrontProfitSettlements({
    settlements,
}: {
    settlements: Paginator<StorefrontProfitSummary> | null | undefined;
}) {
    const { t, locale } = useTranslation();
    const [all, setAll] = useState(false);

    if (!settlements) {
        return null;
    }

    const rows = all ? settlements.data : settlements.data.slice(0, FIRST);

    const when = (value: string | null | undefined) =>
        value ? new Date(value).toLocaleString(locale) : '—';

    return (
        <SectionCard
            title={t('storefront_profit.partner.settlements')}
            actions={
                settlements.data.length > FIRST && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setAll((open) => !open)}
                        aria-expanded={all}
                        data-test="settlements-show-all"
                    >
                        {t(
                            all
                                ? 'storefront_profit.partner.show_fewer'
                                : 'storefront_profit.partner.show_all',
                        )}
                    </Button>
                )
            }
        >
            {settlements.data.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('storefront_profit.partner.settlements_empty')}
                </p>
            ) : (
                <ul className="divide-border divide-y text-sm">
                    {rows.map((row) => (
                        <li key={row.id} className="py-3">
                            <details>
                                <summary className="flex cursor-pointer flex-wrap items-center justify-between gap-2">
                                    <span className="font-medium">
                                        {row.order?.reference}
                                    </span>
                                    {/* A line of its own on a phone: the
                                        status at the start, the profit at
                                        the end. */}
                                    <span className="flex items-center gap-3 max-sm:w-full max-sm:flex-row-reverse max-sm:justify-between">
                                        {row.profit && (
                                            <MoneyAmount
                                                amount={row.profit}
                                                className="font-semibold"
                                            />
                                        )}
                                        <StatusPill
                                            tone={row.status_tone as StatusTone}
                                            label={row.status_label}
                                        />
                                    </span>
                                </summary>
                                <div className="mt-3 space-y-3">
                                    <dl className="text-muted-foreground grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
                                        <div>
                                            {t(
                                                'storefront_profit.partner.fields.delivered_at',
                                            )}
                                            : {when(row.delivered_at)}
                                        </div>
                                        <div>
                                            {t(
                                                'storefront_profit.partner.fields.payment_method',
                                            )}
                                            :{' '}
                                            {row.payment_method
                                                ? t(
                                                      `storefront_profit.partner.payment_methods.${row.payment_method}`,
                                                  )
                                                : '—'}
                                        </div>
                                        <div>
                                            {t(
                                                'storefront_profit.partner.fields.due_at',
                                            )}
                                            : {when(row.release_at)}
                                        </div>
                                        <div>
                                            {t(
                                                'storefront_profit.partner.fields.paid_at',
                                            )}
                                            : {when(row.released_at)}
                                        </div>
                                    </dl>
                                    {row.description && (
                                        <p className="text-muted-foreground text-xs">
                                            {row.description}
                                        </p>
                                    )}
                                    {row.reason && (
                                        <p className="text-muted-foreground text-xs">
                                            {row.reason}
                                        </p>
                                    )}
                                    <StorefrontProfitBreakdownList
                                        profit={row}
                                    />
                                    {row.order && row.delivered_at && (
                                        <Link
                                            href={settlement(row.order.id)}
                                            className="inline-flex items-center gap-1.5 text-xs font-medium underline-offset-4 hover:underline"
                                            data-test="settlement-statement-link"
                                        >
                                            <FileText
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {t(
                                                'storefront_profit.statement.view',
                                            )}
                                        </Link>
                                    )}
                                </div>
                            </details>
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}
