import { useState } from 'react';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import FormField from '@/components/forms/form-field';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { areas, districts } from '@/routes/locations';

/** A saved address as a form opens it. */
export type PlaceForm = {
    detailed_address: string;
    postcode: string | null;
    location: AddressPlace;
};

const staffDistrictsUrl = districts.url();
const staffAreasUrl = (district: string) => areas.url({ query: { district } });

/**
 * An address in the Banij address format (D128): the district and the area
 * from the address list, then the detailed address; the postcode comes with
 * the area. The same fields as every other Banij address.
 *
 * Posted as `{name}_place[…]`. An older address typed as free text is shown
 * above the fields and kept (as `{name}`) until a Banij address replaces it.
 */
export default function BanijAddressFields({
    name,
    label,
    initial = null,
    oldText = null,
    errors,
    required = false,
    onPick,
    districtsUrl = staffDistrictsUrl,
    areasUrl = staffAreasUrl,
}: {
    /** The profile column it fills, such as `business_address`. */
    name: string;
    label: string;
    initial?: PlaceForm | null;
    /** The address as it is written now, when it is older free text. */
    oldText?: string | null;
    errors: Partial<Record<string, string>>;
    required?: boolean;
    /** Told when an area is picked, which a form cannot see on its own. */
    onPick?: () => void;
    /** The address list's lookups: the vendor portal has its own. Keep stable. */
    districtsUrl?: string;
    areasUrl?: (district: string) => string;
}) {
    const { t } = useTranslation();
    const [detailed, setDetailed] = useState(initial?.detailed_address ?? '');
    const prefix = `${name}_place`;
    const error = (field: string) => errors[`${prefix}.${field}`];
    const older = initial === null && oldText !== null && oldText.trim() !== '';

    return (
        <fieldset className="space-y-3">
            <legend className="mb-3 flex items-center gap-1 text-sm font-semibold">
                {label}
                {required && (
                    <>
                        <span className="text-danger" aria-hidden="true">
                            *
                        </span>
                        <span className="sr-only">(required)</span>
                    </>
                )}
            </legend>

            {/* Kept as it is unless a Banij address is given below. */}
            <input type="hidden" name={name} value={oldText ?? ''} />

            {older && (
                <div className="bg-muted/50 rounded-lg px-3 py-2 text-sm">
                    <p className="text-muted-foreground text-xs">
                        {t('address.banij.current')}
                    </p>
                    <p className="whitespace-pre-line">{oldText}</p>
                </div>
            )}

            <AreaPicker
                idPrefix={`${name}-place`}
                name={`${prefix}[area_id]`}
                initial={initial?.location}
                districtsUrl={districtsUrl}
                areasUrl={areasUrl}
                error={error('area_id') ?? error('district_id')}
                postcode={initial?.postcode}
                postcodeName={`${prefix}[postcode]`}
                postcodeError={error('postcode')}
                onPick={onPick}
            />
            <FormField
                label={t('address.fields.detailed_address')}
                error={error('detailed_address')}
            >
                {(field) => (
                    <Input
                        {...field}
                        name={`${prefix}[detailed_address]`}
                        value={detailed}
                        onChange={(event) => setDetailed(event.target.value)}
                        placeholder={t('address.banij.detailed_placeholder')}
                    />
                )}
            </FormField>
        </fieldset>
    );
}
