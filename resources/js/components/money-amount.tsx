import { cn } from '@/lib/utils';
import { signed, type Money, type MoneyDirection } from '@/lib/money';

/**
 * Renders a monetary amount from the server.
 *
 * Always tabular, so a column of figures aligns on the decimal and an outlier
 * can be spotted without reading every row (§33.7). Direction is passed in
 * rather than inferred from the sign, because ledger rows store a debit as a
 * positive amount with a debit type — inferring would colour half the statement
 * wrongly.
 *
 * Never broken over two lines: a browser may part a sign from its figure in a
 * narrow column.
 */
export default function MoneyAmount({
    amount,
    direction = 'neutral',
    showSign = false,
    size = 'default',
    className,
}: {
    amount: Money;
    direction?: MoneyDirection;
    showSign?: boolean;
    /** `inherit` takes the size of what holds it: a figure card's figure. */
    size?: 'default' | 'large' | 'small' | 'inherit';
    className?: string;
}) {
    const sizeClasses = {
        small: 'text-xs',
        default: 'text-sm',
        // Two sizes down on a phone, so a seven-figure balance in tabular
        // digits fits a card that shares the row with another.
        large: 'text-2xl font-semibold tracking-tight max-sm:text-lg',
        inherit: '',
    }[size];

    const directionClasses = {
        credit: 'text-credit',
        debit: 'text-debit',
        neutral: '',
    }[direction];

    return (
        <span
            className={cn(
                'whitespace-nowrap tabular-nums',
                sizeClasses,
                directionClasses,
                className,
            )}
            // The exact decimal is available to assistive tech and to anyone
            // inspecting the page, without the formatted value losing its
            // separators.
            title={`${amount.amount} ${amount.currency}`}
        >
            {showSign ? signed(amount, direction) : amount.formatted}
        </span>
    );
}
