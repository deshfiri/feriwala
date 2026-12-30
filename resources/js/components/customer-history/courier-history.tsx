import { RefreshCw } from '@/components/icons';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { Section } from './parts';
import type { CustomerHistory } from './types';

/**
 * What the couriers say about the number. A figure a courier did not give is a
 * dash: nothing here is worked out from something else.
 */
export default function CourierHistory({
    couriers,
    problems,
    asking,
    checkUrl,
    onCheck,
}: {
    couriers: CustomerHistory['couriers'];
    problems: string[];
    asking: boolean;
    checkUrl: string | null;
    onCheck: (url: string) => void;
}) {
    const { t, locale } = useTranslation();
    const { summary } = couriers;
    const percent = (value: number | null) =>
        value === null ? null : `${value}%`;
    // Each figure's own label, which a phone shows above it in place of the heading row.
    const labels = [
        t('fraud.history.total'),
        t('fraud.history.delivered'),
        t('fraud.history.returned'),
        t('fraud.history.success'),
    ];
    /*
     * Below `sm` a drawer is too narrow for five columns: each courier is a
     * block, its name across the top and its four figures under it, each
     * with its label.
     */
    const figureCell =
        'max-sm:p-0 max-sm:text-left max-sm:before:block max-sm:before:text-xs max-sm:before:font-normal max-sm:before:text-muted-foreground max-sm:before:content-[attr(data-label)]';
    const phoneRow =
        'max-sm:grid max-sm:grid-cols-[repeat(4,auto)] max-sm:justify-between max-sm:gap-x-3 max-sm:gap-y-1 max-sm:py-2';

    const empty = !couriers.available
        ? 'fraud.history.no_courier'
        : couriers.checked_at
          ? 'fraud.history.courier_nothing'
          : 'fraud.history.courier_unknown';

    return (
        <Section
            title={t('fraud.history.couriers')}
            actions={
                asking ? (
                    <span className="text-muted-foreground flex items-center gap-1.5 text-xs">
                        <Spinner />
                        {t('fraud.history.checking')}
                    </span>
                ) : couriers.can_check && checkUrl ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => onCheck(checkUrl)}
                        data-test="check-couriers"
                    >
                        <RefreshCw aria-hidden="true" />
                        {t('fraud.history.check')}
                    </Button>
                ) : couriers.checked_at ? (
                    <span className="text-muted-foreground text-xs">
                        {t('fraud.history.checked_at', {
                            when: new Date(couriers.checked_at).toLocaleString(
                                locale,
                            ),
                        })}
                    </span>
                ) : undefined
            }
        >
            {problems.length > 0 && (
                <Notice tone="warning" title={problems.join(' ')} />
            )}

            {couriers.records.length === 0 ? (
                !asking && (
                    <p className="text-muted-foreground text-sm">{t(empty)}</p>
                )
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm max-sm:block">
                        <thead className="text-muted-foreground text-left text-xs max-sm:hidden">
                            <tr className="border-b">
                                <th className="py-1.5 pr-2 font-normal">
                                    {t('fraud.history.courier')}
                                </th>
                                <th className="px-2 py-1.5 text-right font-normal">
                                    {t('fraud.history.total')}
                                </th>
                                <th className="px-2 py-1.5 text-right font-normal">
                                    {t('fraud.history.delivered')}
                                </th>
                                <th className="px-2 py-1.5 text-right font-normal">
                                    {t('fraud.history.returned')}
                                </th>
                                <th className="py-1.5 pl-2 text-right font-normal">
                                    {t('fraud.history.success')}
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y max-sm:block">
                            {couriers.records.map((record) => (
                                <tr key={record.courier} className={phoneRow}>
                                    <td className="py-1.5 pr-2 max-sm:col-span-4 max-sm:p-0">
                                        <div className="font-medium">
                                            {record.label}
                                        </div>
                                        {(record.rating_label ||
                                            (record.reports ?? 0) > 0) && (
                                            <div className="text-muted-foreground text-xs">
                                                {[
                                                    record.rating_label,
                                                    (record.reports ?? 0) > 0
                                                        ? t(
                                                              'fraud.history.reports',
                                                              {
                                                                  count: String(
                                                                      record.reports,
                                                                  ),
                                                              },
                                                          )
                                                        : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </div>
                                        )}
                                    </td>
                                    {[
                                        record.total,
                                        record.delivered,
                                        record.returned,
                                        percent(record.success_rate),
                                    ].map((value, index) => (
                                        <td
                                            key={index}
                                            data-label={labels[index]}
                                            className={cn(
                                                'px-2 py-1.5 text-right align-top tabular-nums last:pr-0',
                                                figureCell,
                                            )}
                                        >
                                            {value ?? '—'}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                            {couriers.records.length > 1 && summary && (
                                <tr className={cn('font-semibold', phoneRow)}>
                                    <td className="py-1.5 pr-2 max-sm:col-span-4 max-sm:p-0">
                                        {t('fraud.history.total')}
                                    </td>
                                    {[
                                        summary.total,
                                        summary.delivered,
                                        summary.returned,
                                        percent(summary.success_rate),
                                    ].map((value, index) => (
                                        <td
                                            key={index}
                                            data-label={labels[index]}
                                            className={cn(
                                                'px-2 py-1.5 text-right tabular-nums last:pr-0',
                                                figureCell,
                                            )}
                                        >
                                            {value ?? '—'}
                                        </td>
                                    ))}
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            )}
        </Section>
    );
}
