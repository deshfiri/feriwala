import MoneyAmount from '@/components/money-amount';
import { Tag } from '@/components/icons';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';

/**
 * A package's offer, drawn one way everywhere (D156): the regular price struck
 * through, and how much comes off. Both arrive worked out by the server and
 * are only shown (§36.1).
 */

/** The regular price, struck through. Read out as "Regular price: …". */
export function RegularPrice({
    amount,
    className,
}: {
    amount: Money;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <span className={cn('text-muted-foreground font-normal', className)}>
            <span className="sr-only">{t('package.offer.was')}: </span>
            <s>
                <MoneyAmount amount={amount} size="inherit" />
            </s>
        </span>
    );
}

/** "50% OFF". Nothing for less than a whole percent. */
export function OfferBadge({
    percent,
    className,
}: {
    percent: number;
    className?: string;
}) {
    const { t } = useTranslation();

    if (percent < 1) {
        return null;
    }

    return (
        <StatusPill
            tone="success"
            icon={Tag}
            label={t('package.offer.off', { percent })}
            className={cn('tracking-normal', className)}
        />
    );
}

/** "50% OFF", with the last day beside it when there is one. */
export function OfferDiscount({
    percent,
    ends,
}: {
    percent: number;
    ends: string | null;
}) {
    const { t } = useTranslation();

    if (percent < 1 && ends === null) {
        return null;
    }

    return (
        <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
            <OfferBadge percent={percent} />
            {ends !== null && (
                <span className="text-muted-foreground text-sm font-normal tracking-normal">
                    {t('package.offer.ends', { date: ends })}
                </span>
            )}
        </span>
    );
}

/**
 * What it costs beside the regular price, and under them the discount and its
 * last day.
 */
export function OfferPrice({
    amount,
    regular,
    percent,
    ends,
}: {
    amount: Money;
    regular: Money;
    percent: number;
    ends: string | null;
}) {
    return (
        <span className="flex flex-col gap-1" data-test="offer-price">
            <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                <MoneyAmount amount={amount} size="inherit" />
                <RegularPrice amount={regular} className="text-lg" />
            </span>
            <OfferDiscount percent={percent} ends={ends} />
        </span>
    );
}
