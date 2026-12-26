import { Check, Infinity as InfinityIcon, Minus } from 'lucide-react';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type ComparisonCell = {
    kind: 'yes' | 'no' | 'unlimited' | 'value';
    text: string;
};

export type ComparisonRow = {
    key: string;
    label: string;
    cells: ComparisonCell[];
};

/**
 * Every package side by side, one row per thing a partner compares (D136).
 *
 * Each cell is said in words as well as drawn, a tick, a dash or the figure,
 * so nothing rests on an icon or a colour alone (§33.9). On a phone the table
 * scrolls sideways with the row names held in place.
 */
export default function PackageComparison({
    packages,
    rows,
    highlighted = [],
}: {
    /** The packages' names, in the order the cells are. */
    packages: string[];
    rows: ComparisonRow[];
    /** Which columns carry a badge, outlined like their card. */
    highlighted?: boolean[];
}) {
    const { t } = useTranslation();

    if (rows.length === 0 || packages.length === 0) {
        return null;
    }

    return (
        <SectionCard title={t('package.compare.title')} contentClassName="p-0">
            <div className="overflow-x-auto">
                <table
                    className="w-full min-w-[30rem] border-collapse text-sm"
                    data-test="package-comparison"
                >
                    <thead>
                        <tr className="border-border border-b">
                            <th
                                scope="col"
                                className="bg-card sticky left-0 w-[38%] px-4 py-3 text-left font-medium sm:px-5"
                            >
                                <span className="sr-only">
                                    {t('package.compare.feature')}
                                </span>
                            </th>
                            {packages.map((name, index) => (
                                <th
                                    key={index}
                                    scope="col"
                                    className={cn(
                                        'px-3 py-3 text-center font-semibold',
                                        highlighted[index] && 'text-brand',
                                    )}
                                >
                                    {name}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y">
                        {rows.map((row) => (
                            <tr key={row.key}>
                                <th
                                    scope="row"
                                    className="bg-card text-muted-foreground sticky left-0 px-4 py-3 text-left font-normal sm:px-5"
                                >
                                    {row.label}
                                </th>
                                {row.cells.map((cell, index) => (
                                    <td
                                        key={index}
                                        className={cn(
                                            'px-3 py-3 text-center',
                                            highlighted[index] &&
                                                'bg-brand-subtle/50',
                                        )}
                                    >
                                        <Cell cell={cell} />
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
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
