import FormField from '@/components/forms/form-field';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import VerifyStrip from '@/components/onboarding/verify-strip';
import type { ToVerify } from '@/components/onboarding/verify-strip';
import { useTranslation } from '@/hooks/use-translation';

export type { DiallingCode };

/**
 * A mobile number from any country (D39): the country picks the calling code,
 * the number is typed without it. The server turns the two into E.164 and has
 * the last word.
 */
export default function MobileField({
    label,
    countries,
    country,
    number,
    onCountryChange,
    onNumberChange,
    error,
    help,
    disabled = false,
    namePrefix = 'mobile',
    verify,
}: {
    label: string;
    countries: DiallingCode[];
    country: string;
    number: string;
    onCountryChange: (value: string) => void;
    onNumberChange: (value: string) => void;
    error?: string;
    help?: string;
    disabled?: boolean;
    namePrefix?: string;
    /** Offered under the field while the number is still to be proved. */
    verify?: ToVerify | null;
}) {
    const { t } = useTranslation();

    return (
        <FormField
            label={label}
            description={help ?? t('onboarding.mobile.help')}
            error={error}
            required
        >
            {(props) => (
                <VerifyStrip verify={verify}>
                    {(className) => (
                        <PhoneField
                            {...props}
                            className={className}
                            name={`${namePrefix}_number`}
                            codes={countries}
                            country={country}
                            number={number}
                            onCountryChange={onCountryChange}
                            onNumberChange={onNumberChange}
                            hideMessage={error !== undefined}
                            disabled={disabled}
                        />
                    )}
                </VerifyStrip>
            )}
        </FormField>
    );
}
