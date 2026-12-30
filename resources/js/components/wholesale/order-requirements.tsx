import { CircleCheck, CircleDashed } from '@/components/icons';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WholesaleRequirements } from '@/types/wholesale';

/**
 * The wholesale order requirements (D116), a card of their own beside the
 * order summary: where the order stands in a word at the top, each rule Banij
 * has switched on, met or not, how far along, and in one notice what is still
 * missing. Every figure, the bars included, comes from the server; nothing
 * here is counted or totalled.
 */
export default function OrderRequirements({
    requirements,
}: {
    requirements: WholesaleRequirements;
}) {
    const { t } = useTranslation();
    const { per_product, order_amount, order_quantity } = requirements;

    if (
        !requirements.enabled ||
        (!per_product && !order_amount && !order_quantity)
    ) {
        return null;
    }

    const joiner = t(`wholesale.requirements.${requirements.logic}`);

    return (
        <SectionCard
            title={t('wholesale.requirements.title')}
            badge={
                <StatusPill
                    tone={requirements.met ? 'success' : 'warning'}
                    label={t(
                        requirements.met
                            ? 'wholesale.requirements.status_met'
                            : 'wholesale.requirements.status_not_met',
                    )}
                />
            }
            contentClassName="space-y-4 text-sm"
        >
            <ul className="space-y-3">
                {per_product && (
                    <Requirement
                        met={per_product.met}
                        label={t('wholesale.requirements.per_product')}
                        value={t('wholesale.settings.pieces', {
                            count: per_product.minimum,
                        })}
                    />
                )}

                {order_amount && (
                    <Requirement
                        met={order_amount.met}
                        label={t('wholesale.requirements.order_amount')}
                        value={`${order_amount.current.formatted} / ${order_amount.required.formatted}`}
                        percent={order_amount.percent}
                    />
                )}

                {order_amount && order_quantity && (
                    <li
                        aria-hidden="true"
                        className="text-muted-foreground flex items-center gap-2 text-xs font-medium uppercase"
                    >
                        <span className="bg-border h-px flex-1" />
                        {joiner}
                        <span className="bg-border h-px flex-1" />
                    </li>
                )}

                {order_quantity && (
                    <Requirement
                        met={order_quantity.met}
                        label={t('wholesale.requirements.order_quantity')}
                        value={t('wholesale.requirements.of_pieces', {
                            current: order_quantity.current,
                            required: order_quantity.required,
                        })}
                        percent={order_quantity.percent}
                    />
                )}
            </ul>

            {requirements.messages.map((message) => (
                <Notice
                    key={message}
                    tone={requirements.met ? 'success' : 'warning'}
                    inset
                >
                    {message}
                </Notice>
            ))}
        </SectionCard>
    );
}

function Requirement({
    met,
    label,
    value,
    percent,
}: {
    met: boolean;
    label: string;
    value: string;
    percent?: number;
}) {
    const { t } = useTranslation();
    const Icon = met ? CircleCheck : CircleDashed;

    return (
        <li className="space-y-1.5">
            <div className="flex items-center gap-2">
                <Icon
                    className={cn(
                        'size-4 shrink-0',
                        met ? 'text-success' : 'text-muted-foreground',
                    )}
                    aria-hidden="true"
                />
                <span className="text-muted-foreground min-w-0 flex-1">
                    {label}
                    <span className="sr-only">
                        {': '}
                        {t(
                            met
                                ? 'wholesale.requirements.state_met'
                                : 'wholesale.requirements.state_not_met',
                        )}
                    </span>
                </span>
                <span className="font-medium tabular-nums">{value}</span>
            </div>

            {percent !== undefined && (
                <div
                    className="bg-muted ms-6 h-1.5 overflow-hidden rounded-full"
                    role="progressbar"
                    aria-valuenow={percent}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-label={label}
                >
                    <div
                        className={cn(
                            'h-full transition-[width] duration-[240ms]',
                            met ? 'bg-success' : 'bg-brand',
                        )}
                        style={{ width: `${percent}%` }}
                    />
                </div>
            )}
        </li>
    );
}
