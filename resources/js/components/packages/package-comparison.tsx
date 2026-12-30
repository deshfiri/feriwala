import { Fragment } from 'react';
import type { ReactNode } from 'react';
import { Check, Infinity as InfinityIcon, Minus } from '@/components/icons';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type ComparisonCell = {
    kind: 'yes' | 'no' | 'unlimited' | 'value';
    text: string;
};

export type ComparisonRow = {
    key: string;
    /** The group the row sits under: buying, selling, website… */
    group: string;
    group_label: string;
    label: string;
    cells: ComparisonCell[];
};

/** One package's column: its name, and what heads and ends it. */
export type ComparisonColumn = {
    name: string;
    /** The price, as its card shows it. */
    price?: ReactNode;
    /** Under the price: "One-time · lifetime", or how long it lasts. */
    term?: string;
    /** The column's Choose button, under the last row. */
    action?: ReactNode;
    /** Outlined like its card when it carries a badge. */
    highlighted?: boolean;
};

/**
 * Every package side by side, in detail (D136): one row for each thing a
 * partner gets or does not, under a heading for its group. Each column is
 * headed by the package's name, price and length, and ends in its Choose
 * button, so the table is read and acted on in one place.
 *
 * Each cell is said in words as well as drawn, a tick, a dash or the figure,
 * so nothing rests on an icon or a colour alone (§33.9). On a phone up to
 * three packages fit the screen, their Choose buttons left to the cards above
 * (2026-12-27); with more, the table scrolls sideways with the row names held
 * in place.
 */
export default function PackageComparison({
    columns,
    rows,
}: {
    columns: ComparisonColumn[];
    rows: ComparisonRow[];
}) {
    const { t } = useTranslation();

    if (rows.length === 0 || columns.length === 0) {
        return null;
    }

    const shade = (index: number) =>
        columns[index]?.highlighted && 'bg-brand-subtle/50';
    const hasActions = columns.some((column) => column.action);

    return (
        <SectionCard title={t('package.compare.title')} contentClassName="p-0">
            <div className="overflow-x-auto">
                <table
                    className={cn(
                        'w-full min-w-[34rem] border-collapse text-sm',
                        // Up to three packages fit a phone as they are.
                        columns.length <= 3 &&
                            'max-sm:min-w-0 max-sm:table-fixed max-sm:text-xs',
                    )}
                    data-test="package-comparison"
                >
                    <thead>
                        <tr className="border-border border-b">
                            <th
                                scope="col"
                                className="bg-card sticky left-0 z-10 w-[40%] px-4 py-4 text-left font-medium max-sm:w-[34%] max-sm:px-3 sm:px-5"
                            >
                                <span className="sr-only">
                                    {t('package.compare.feature')}
                                </span>
                            </th>
                            {columns.map((column, index) => (
                                <th
                                    key={index}
                                    scope="col"
                                    className={cn(
                                        'px-3 py-4 text-center align-top font-normal max-sm:px-1',
                                        shade(index),
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'text-foreground block font-semibold',
                                            column.highlighted && 'text-brand',
                                        )}
                                    >
                                        {column.name}
                                    </span>
                                    {column.price && (
                                        <span className="text-foreground mt-1 block text-base font-semibold tabular-nums max-sm:text-xs">
                                            {column.price}
                                        </span>
                                    )}
                                    {column.term && (
                                        <span className="text-muted-foreground max-sm:text-2xs block text-xs">
                                            {column.term}
                                        </span>
                                    )}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, rowIndex) => (
                            <Fragment key={row.key}>
                                {row.group !== rows[rowIndex - 1]?.group && (
                                    <tr
                                        className="border-border border-b"
                                        data-test={`compare-group-${row.group}`}
                                    >
                                        <th
                                            scope="colgroup"
                                            colSpan={columns.length + 1}
                                            className="bg-muted/60 text-foreground px-4 pt-3.5 pb-2 text-left text-xs font-semibold tracking-wide uppercase sm:px-5"
                                        >
                                            {row.group_label}
                                        </th>
                                    </tr>
                                )}
                                <tr
                                    className="border-border border-b"
                                    data-test={`compare-row-${row.key}`}
                                >
                                    <th
                                        scope="row"
                                        className="bg-card text-muted-foreground sticky left-0 z-10 px-4 py-2.5 text-left font-normal max-sm:px-3 sm:px-5"
                                    >
                                        {row.label}
                                    </th>
                                    {row.cells.map((cell, index) => (
                                        <td
                                            key={index}
                                            className={cn(
                                                'px-3 py-2.5 text-center max-sm:px-1',
                                                shade(index),
                                            )}
                                        >
                                            <Cell cell={cell} />
                                        </td>
                                    ))}
                                </tr>
                            </Fragment>
                        ))}
                    </tbody>
                    {hasActions && (
                        <tfoot
                            className={cn(
                                columns.length <= 3 && 'max-sm:hidden',
                            )}
                        >
                            <tr>
                                <td className="bg-card sticky left-0 z-10 px-4 py-4 sm:px-5" />
                                {columns.map((column, index) => (
                                    <td
                                        key={index}
                                        className={cn(
                                            'px-3 py-4',
                                            shade(index),
                                        )}
                                    >
                                        {column.action}
                                    </td>
                                ))}
                            </tr>
                        </tfoot>
                    )}
                </table>
            </div>
        </SectionCard>
    );
}

function Cell({ cell }: { cell: ComparisonCell }) {
    if (cell.kind === 'yes') {
        return (
            <span className="text-brand inline-flex items-center justify-center">
                <Check className="size-4" strokeWidth={3} aria-hidden="true" />
                <span className="sr-only">{cell.text}</span>
            </span>
        );
    }

    if (cell.kind === 'no') {
        return (
            <span className="text-muted-foreground inline-flex items-center justify-center">
                <Minus className="size-4" aria-hidden="true" />
                <span className="sr-only">{cell.text}</span>
            </span>
        );
    }

    if (cell.kind === 'unlimited') {
        return (
            <span className="inline-flex items-center justify-center gap-1 font-medium">
                <InfinityIcon className="size-4" aria-hidden="true" />
                {cell.text}
            </span>
        );
    }

    return <span className="font-medium tabular-nums">{cell.text}</span>;
}
