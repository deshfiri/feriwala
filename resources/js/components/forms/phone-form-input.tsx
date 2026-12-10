import { useState } from 'react';
import type { ComponentProps } from 'react';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import { readPhone } from '@/lib/phone';

/**
 * The shared phone field for an ordinary form: it starts from a stored E.164
 * number (or empty), and sends the number with its country as
 * `<name>_country`, which the server reads into E.164 the same way for every
 * form ({@see App\Support\Localization\PhoneInput}).
 *
 * Not a second phone component: everything a person sees and types is
 * {@see PhoneField}.
 */
export default function PhoneFormInput({
    name,
    codes,
    defaultValue,
    defaultCountry = 'BD',
    hideMessage,
    ...props
}: {
    name: string;
    codes: DiallingCode[];
    /** The stored number, in E.164. */
    defaultValue?: string | null;
    defaultCountry?: string;
    hideMessage?: boolean;
} & Omit<
    ComponentProps<typeof PhoneField>,
    | 'codes'
    | 'country'
    | 'number'
    | 'onCountryChange'
    | 'onNumberChange'
    | 'defaultValue'
    | 'name'
>) {
    const stored = readPhone(defaultValue, defaultCountry);
    const [country, setCountry] = useState(stored?.country ?? defaultCountry);
    const [number, setNumber] = useState(
        stored?.national ?? defaultValue ?? '',
    );

    return (
        <>
            <input type="hidden" name={`${name}_country`} value={country} />
            <PhoneField
                {...props}
                name={name}
                codes={codes}
                country={country}
                number={number}
                onCountryChange={setCountry}
                onNumberChange={setNumber}
                hideMessage={hideMessage}
                stored={defaultValue ?? undefined}
            />
        </>
    );
}
