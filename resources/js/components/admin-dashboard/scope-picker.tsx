import { X } from '@/components/icons';
import SearchSelect from '@/components/forms/search-select';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import type { DashboardOption } from '@/types/admin-dashboard';

/**
 * A searchable picker for whose figures a dashboard or a report shows: one
 * partner, vendor or website, with a clear button once something is chosen.
 */
export default function ScopePicker({
    id,
    label,
    placeholder,
    options,
    value,
    clearLabel,
    onSelect,
    onClear,
    className,
}: {
    id: string;
    label: string;
    placeholder: string;
    /** A `note` tells two kinds in one list apart. */
    options: (DashboardOption & { note?: string })[];
    value: string;
    clearLabel: string;
    onSelect: (value: string) => void;
    onClear: () => void;
    className?: string;
}) {
    return (
        <div
            className={cn(
                // A grid, not a row: a phone's filter sheet stacks its rows.
                'col-span-2 grid min-w-0 items-center gap-1 sm:w-60',
                value !== '' && 'grid-cols-[minmax(0,1fr)_auto]',
                className,
            )}
        >
            <Label htmlFor={id} className="sr-only">
                {label}
            </Label>
            <div className="min-w-0">
                <SearchSelect
                    id={id}
                    value={value}
                    options={options.map((option) => ({
                        id: option.value,
                        label: option.label,
                        note: option.note,
                    }))}
                    onSelect={(option) => onSelect(option.id)}
                    placeholder={placeholder}
                />
            </div>
            {value !== '' && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    // As narrow in that sheet, where buttons are full width.
                    className="w-9!"
                    onClick={onClear}
                    aria-label={clearLabel}
                    title={clearLabel}
                >
                    <X className="size-4" aria-hidden />
                </Button>
            )}
        </div>
    );
}
