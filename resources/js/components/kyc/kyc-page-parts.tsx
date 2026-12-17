import { CheckCircle2, Globe, ShieldCheck } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import CountryFlag from '@/components/country-flag';
import CountryPicker from '@/components/forms/country-picker';
import type { CountryOption } from '@/components/forms/country-list';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The parts a Partner's and a Vendor's KYC page share, so the two read as one
 * screen (the vendor panel looks as the partner panel does).
 */

/** Why the documents are safe to send: said once, quietly, under the heading. */
export function KycPrivacy() {
    const { t } = useTranslation();

    return (
        <p
            className="text-muted-foreground flex items-start gap-2 text-xs"
            data-test="kyc-privacy"
        >
            <ShieldCheck
                className="text-success mt-px size-4 shrink-0"
                aria-hidden="true"
            />
            <span>{t('kyc.submission.privacy')}</span>
        </p>
    );
}

/** In place of the form while the documents are with Banij's team. */
export function KycWithTeam({
    description,
    action,
}: {
    description: string;
    action?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard>
            <div
                className="mx-auto grid max-w-md justify-items-center gap-3 py-4 text-center"
                data-test="kyc-with-team"
            >
                <span className="bg-success-subtle text-success flex size-12 items-center justify-center rounded-full">
                    <CheckCircle2 className="size-6" aria-hidden="true" />
                </span>
                <h2 className="text-base font-semibold">
                    {t('kyc.submission.with_team_title')}
                </h2>
                <p className="text-muted-foreground text-sm">{description}</p>
                {action}
            </div>
        </SectionCard>
    );
}

/** Where most IDs on Banij come from: offered first, in one tap. */
const HOME = 'BD';

/**
 * Which country issued the ID (D39), as the document itself is chosen: two
 * round buttons, Bangladesh or another country, and the searchable list only
 * for the second (Project Owner, 2026-12-17). Saved as soon as it is chosen:
 * Bangladesh at once, another country once it is picked.
 */
export function IssuingCountryChoice({
    value,
    options,
    onChange,
}: {
    value: string;
    options: CountryOption[];
    onChange: (country: string) => void;
}) {
    const { t } = useTranslation();
    const home = options.find((option) => option.value === HOME);
    const [elsewhere, setElsewhere] = useState(value !== HOME);
    const label = t('kyc.submission.issuing_country');

    return (
        <fieldset className="space-y-2" data-test="kyc-issuing-country">
            <legend className="mb-2 text-sm font-medium">{label}</legend>
            <ChoiceList
                kind="radio"
                label={label}
                data-test="kyc-country-choices"
            >
                <ChoiceRow
                    kind="radio"
                    name="issuing-country-choice"
                    value={HOME}
                    checked={!elsewhere}
                    onPick={() => {
                        setElsewhere(false);

                        if (value !== HOME) {
                            onChange(HOME);
                        }
                    }}
                    leading={<CountryFlag country={HOME} />}
                    title={home?.label ?? 'Bangladesh'}
                    data-test="kyc-country-home"
                />
                <ChoiceRow
                    kind="radio"
                    name="issuing-country-choice"
                    value="elsewhere"
                    checked={elsewhere}
                    onPick={() => setElsewhere(true)}
                    leading={
                        <Globe
                            className="text-muted-foreground size-4 shrink-0"
                            aria-hidden="true"
                        />
                    }
                    title={t('kyc.submission.issuing_elsewhere')}
                    data-test="kyc-country-elsewhere"
                />
            </ChoiceList>

            {elsewhere && (
                <div className="max-w-sm pt-1">
                    <CountryPicker
                        name="issuing_country"
                        label={label}
                        value={value === HOME ? '' : value}
                        options={options.filter(
                            (option) => option.value !== HOME,
                        )}
                        onChange={onChange}
                    />
                </div>
            )}

            <p className="text-muted-foreground text-xs">
                {t('kyc.submission.issuing_country_help')}
            </p>
        </fieldset>
    );
}
