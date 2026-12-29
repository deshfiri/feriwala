import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import { useTranslation } from '@/hooks/use-translation';

export type LengthOption = { value: string; label: string };

export type LengthChoice = { length: string; ends_at: string };

/**
 * How long a restriction (D137) or a suspension (D149) lasts: one of the
 * lengths Banij offers, or a date and time of its own.
 */
export default function LengthFields({
    lengths,
    value,
    onChange,
    lengthError,
    endError,
}: {
    lengths: LengthOption[];
    value: LengthChoice;
    onChange: (value: LengthChoice) => void;
    lengthError?: string;
    endError?: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-3 @md:grid-cols-2">
            <FormField
                label={t('restriction.panel.length')}
                error={lengthError}
                required
            >
                {(field) => (
                    <NativeSelect
                        {...field}
                        value={value.length}
                        onChange={(event) =>
                            onChange({ ...value, length: event.target.value })
                        }
                    >
                        {lengths.map((length) => (
                            <option key={length.value} value={length.value}>
                                {length.label}
                            </option>
                        ))}
                    </NativeSelect>
                )}
            </FormField>
            {value.length === 'custom' && (
                <FormField
                    label={t('restriction.panel.ends_at')}
                    error={endError}
                    required
                >
                    {(field) => (
                        <DateField
                            {...field}
                            time
                            end
                            value={value.ends_at}
                            onChange={(ends_at) =>
                                onChange({ ...value, ends_at })
                            }
                        />
                    )}
                </FormField>
            )}
        </div>
    );
}
