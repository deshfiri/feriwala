import { useRef, useState } from 'react';
import AreaPicker from '@/components/address-book/area-picker';
import type { AddressPlace } from '@/components/address-book/area-picker';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { parsePhone, readPhone } from '@/lib/phone';
import { cn } from '@/lib/utils';
import { areas, districts } from '@/routes/locations';

type Fields = Record<string, string | null>;

const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/** The first of these keys the saved value uses, else the shop's own. */
export const keyOf = (values: Fields, keys: string[]): string =>
    keys.find((key) => key in values) ?? keys[0];

/**
 * A mobile number as the shop's checkout takes it: the country's flag and
 * calling code, then the number. Saved as the whole number (`+8801…`); a
 * number that is not yet a whole mobile is kept as typed, for the server to
 * judge.
 */
export function OrderPhoneField({
    id,
    label,
    value,
    codes,
    disabled,
    required,
    error,
    className,
    onChange,
}: {
    id: string;
    label: string;
    value: string | null;
    codes: DiallingCode[];
    disabled?: boolean;
    required?: boolean;
    error?: string;
    className?: string;
    onChange: (value: string) => void;
}) {
    // As it was when the field opened: `value` follows what is typed.
    const [saved] = useState(() => {
        const found = readPhone(value);

        return codes.some((code) => code.value === found?.country)
            ? found
            : null;
    });
    const [stored] = useState(saved?.national ?? value ?? '');
    const [country, setCountry] = useState(saved?.country ?? 'BD');
    const [number, setNumber] = useState(stored);
    // A number pasted in full changes its country and itself in one go.
    const owner = useRef(country);

    const report = (nextCountry: string, nextNumber: string) => {
        const whole = parsePhone(nextCountry, nextNumber);

        onChange(whole?.e164 ?? nextNumber);
    };

    return (
        <div className={cn('grid min-w-0 content-start gap-1.5', className)}>
            <Label htmlFor={id}>{label}</Label>
            <PhoneField
                id={id}
                codes={codes}
                country={country}
                number={number}
                disabled={disabled}
                required={required}
                stored={saved ? undefined : stored}
                hideMessage={error !== undefined}
                aria-invalid={error ? true : undefined}
                onCountryChange={(next) => {
                    owner.current = next;
                    setCountry(next);
                    report(next, number);
                }}
                onNumberChange={(next) => {
                    setNumber(next);
                    report(owner.current, next);
                }}
            />
            <InputError message={error} />
        </div>
    );
}

/**
 * One address of an order, laid out exactly as the shop's checkout asks for
 * it: name and mobile, then District → Area from the list, then the address.
 * Anything else an older order was saved with (a postcode, a second line) is
 * kept as it is, just not offered here.
 *
 * Picking an area is sent as `area_id`; the server fills in the district and
 * area names from it, as the checkout does.
 */
export default function OrderAddressFields({
    prefix,
    values,
    place,
    codes,
    editable,
    errors,
    onChange,
}: {
    prefix: 'shipping_address' | 'billing_address';
    values: Fields;
    place: AddressPlace | null;
    codes: DiallingCode[];
    editable: boolean;
    errors: Record<string, string | undefined>;
    onChange: (next: Fields) => void;
}) {
    const { t } = useTranslation();
    const [picking, setPicking] = useState(false);

    const nameKey = keyOf(values, ['name', 'contact_name']);
    const mobileKey = keyOf(values, ['mobile', 'contact_mobile']);
    const lineKey = keyOf(values, ['line1', 'detailed_address', 'line_1']);

    const set = (field: string, value: string) =>
        onChange({ ...values, [field]: value });
    const error = (field: string) => errors[`${prefix}.${field}`];

    // What the address says now, for one saved before areas were chosen from a list.
    const savedPlace = [
        values.city,
        values.area,
        values.upazila,
        values.district,
    ]
        .filter((part): part is string => Boolean(part && part.trim()))
        .filter((part, index, all) => all.indexOf(part) === index)
        .join(', ');

    const text = (
        field: string,
        label: string,
        placeholder: string,
        hint?: string,
    ) => (
        <div key={field} className="grid min-w-0 content-start gap-1.5">
            <Label htmlFor={`${prefix}-${field}`}>{label}</Label>
            <Input
                id={`${prefix}-${field}`}
                value={values[field] ?? ''}
                disabled={!editable}
                onChange={(event) => set(field, event.target.value)}
                aria-invalid={error(field) ? true : undefined}
                autoComplete="off"
                placeholder={placeholder}
            />
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
            <InputError message={error(field)} />
        </div>
    );

    return (
        <div className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
                {text(
                    nameKey,
                    t('orders.revision.fields.name'),
                    t('placeholder.person'),
                )}
                <OrderPhoneField
                    id={`${prefix}-${mobileKey}`}
                    label={t('orders.amend.mobile')}
                    value={values[mobileKey] ?? null}
                    codes={codes}
                    disabled={!editable}
                    error={error(mobileKey)}
                    onChange={(value) => set(mobileKey, value)}
                />
            </div>

            <fieldset disabled={!editable} className="space-y-2">
                <AreaPicker
                    idPrefix={prefix}
                    initial={place}
                    districtsUrl={districtsUrl}
                    areasUrl={areasUrl}
                    error={error('area_id')}
                    postcode={values.postcode}
                    onPostcodeChange={(postcode) => {
                        // Only once an area is chosen here: an older order keeps its own.
                        if (values.area_id && postcode !== values.postcode) {
                            set('postcode', postcode);
                        }
                    }}
                    postcodeError={error('postcode')}
                    onPick={(area) => {
                        setPicking(area === '');

                        if (area === '') {
                            const { area_id: _dropped, ...rest } = values;
                            void _dropped;
                            onChange(rest);
                        } else {
                            set('area_id', area);
                        }
                    }}
                />
                {!place?.area && savedPlace !== '' && !values.area_id && (
                    <p className="text-muted-foreground text-xs">
                        {t('orders.amend.saved_place', { place: savedPlace })}
                    </p>
                )}
                <p
                    className={
                        picking
                            ? 'text-warning text-xs'
                            : 'text-muted-foreground text-xs'
                    }
                >
                    {picking
                        ? t('orders.amend.choose_area')
                        : t('orders.amend.area_hint')}
                </p>
            </fieldset>

            {text(
                lineKey,
                t('orders.amend.address_line'),
                t('address.banij.detailed_placeholder'),
                t('orders.amend.address_line_hint'),
            )}
        </div>
    );
}
