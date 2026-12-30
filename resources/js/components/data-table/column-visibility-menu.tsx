import { Columns3 } from '@/components/icons';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Column } from '@/types';

/**
 * Lets an operator hide columns they do not need.
 *
 * Different roles read the same table for different reasons — a finance manager
 * wants the money columns, a fulfillment manager wants addresses and courier.
 * Rather than build two tables, let each person keep the one they need.
 *
 * Columns marked `alwaysVisible` are not offered: hiding a row's identifier or
 * its actions leaves a table nobody can act on.
 */
export default function ColumnVisibilityMenu<T>({
    columns,
    hidden,
    onToggle,
    className,
}: {
    columns: Column<T>[];
    hidden: Set<string>;
    onToggle: (key: string) => void;
    /** On the trigger button. */
    className?: string;
}) {
    const { t } = useTranslation();
    const toggleable = columns.filter((column) => !column.alwaysVisible);

    if (toggleable.length === 0) {
        return null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    size="sm"
                    className={cn('h-8 gap-1.5', className)}
                    // The visible label is hidden on a phone, where this is an
                    // icon alone and would otherwise have no name at all.
                    aria-label={t('common.table.columns')}
                >
                    <Columns3 aria-hidden="true" className="size-3.5" />
                    <span className="hidden sm:inline">
                        {t('common.table.columns')}
                    </span>
                </Button>
            </DropdownMenuTrigger>

            <DropdownMenuContent
                align="end"
                collisionPadding={8}
                className="w-48"
            >
                <DropdownMenuLabel>
                    {t('common.table.columns')}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />

                {toggleable.map((column) => (
                    <DropdownMenuCheckboxItem
                        key={column.key}
                        checked={!hidden.has(column.key)}
                        onCheckedChange={() => onToggle(column.key)}
                        onSelect={(event) => event.preventDefault()}
                    >
                        {column.header}
                    </DropdownMenuCheckboxItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
