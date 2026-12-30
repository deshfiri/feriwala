import { X } from '@/components/icons';
import SearchSelect from '@/components/forms/search-select';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

export type PartnerOption = {
    value: string;
    label: string;
    note: string | null;
};

/**
 * Choose several partners: type a name or a Partner ID, pick one, and it joins
 * the list beneath, each with a button to take it off again (D124).
 */
export default function PartnerPicker({
    id,
    partners,
    value,
    onChange,
    placeholder,
    invalid,
}: {
    id: string;
    /** Every partner that may be chosen. */
    partners: PartnerOption[];
    /** The chosen partners' ids. */
    value: string[];
    onChange: (value: string[]) => void;
    placeholder?: string;
    invalid?: boolean;
}) {
    const { t } = useTranslation();
    const chosen = value
        .map((one) => partners.find((partner) => partner.value === one))
        .filter((partner): partner is PartnerOption => partner !== undefined);

    return (
        // One column that never grows past the field: a long name is cut short
        // in its tag instead of pushing the field into the one beside it.
        <div className="grid min-w-0 grid-cols-1 gap-2">
            <SearchSelect
                id={id}
                value=""
                invalid={invalid}
                placeholder={placeholder}
                options={partners
                    .filter((partner) => !value.includes(partner.value))
                    .map((partner) => ({
                        id: partner.value,
                        label: partner.label,
                        note: partner.note ?? undefined,
                        words: partner.note ? [partner.note] : undefined,
                    }))}
                onSelect={(option) => onChange([...value, option.id])}
            />
            {chosen.length > 0 && (
                <ul className="flex min-w-0 flex-wrap gap-1.5">
                    {chosen.map((partner) => (
                        <li
                            key={partner.value}
                            className="bg-muted flex max-w-full min-w-0 items-center gap-1 rounded-full py-0.5 pr-0.5 pl-2.5 text-xs"
                        >
                            <span className="truncate" title={partner.label}>
                                {partner.label}
                            </span>
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-5 rounded-full"
                                aria-label={t(
                                    'billing.package_coupons.assign.remove',
                                    { name: partner.label },
                                )}
                                onClick={() =>
                                    onChange(
                                        value.filter(
                                            (one) => one !== partner.value,
                                        ),
                                    )
                                }
                            >
                                <X className="size-3" aria-hidden="true" />
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
