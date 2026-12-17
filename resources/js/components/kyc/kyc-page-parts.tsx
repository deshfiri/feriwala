import {
    CheckCircle2,
    ChevronDown,
    Globe,
    Lock,
    ShieldCheck,
} from 'lucide-react';
import { useRef, useState, type ReactNode } from 'react';
import CountryFlag from '@/components/country-flag';
import CountryList, {
    type CountryOption,
} from '@/components/forms/country-list';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The parts a Partner's and a Vendor's KYC page share, so the two read as one
 * screen (the vendor panel looks as the partner panel does).
 */

/**
 * The top of a KYC page, as one banner (Project Owner, 2026-12-17): a shield,
 * the title and where the verification stands, what it is for, and along its
 * foot why the documents are safe to send — said once, where it is read
 * first. A way to the applicant's history sits in its corner when there is one.
 */
export function KycHeader({
    title,
    description,
    status,
    action,
}: {
    title: string;
    description: string;
    /** Where the verification stands: a status pill. */
    status: ReactNode;
    /** In the corner: the way to the applicant's past submissions. */
    action?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <section
            className="bg-brand-subtle/50 border-brand/20 overflow-hidden rounded-xl border"
            data-test="kyc-header"
        >
            <div className="flex items-start gap-3 p-4 sm:gap-4 sm:p-5">
                <span
                    aria-hidden="true"
                    className="bg-brand text-brand-foreground flex size-10 shrink-0 items-center justify-center rounded-xl shadow-sm sm:size-12"
                >
                    <ShieldCheck className="size-5 sm:size-6" />
                </span>
                <div className="min-w-0 flex-1 space-y-1.5">
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h1 className="text-lg font-semibold tracking-tight text-balance sm:text-2xl">
                            {title}
                        </h1>
                        {status}
                    </div>
                    <p className="text-muted-foreground text-sm text-pretty">
                        {description}
                    </p>
                </div>
                {action && <div className="-me-1 -mt-1 shrink-0">{action}</div>}
            </div>
            <p
                className="border-brand/15 text-muted-foreground flex items-start gap-2 border-t px-4 py-2.5 text-xs sm:px-5"
                data-test="kyc-privacy"
            >
                <Lock
                    className="text-success mt-px size-3.5 shrink-0"
                    aria-hidden="true"
                />
                <span>{t('kyc.submission.privacy')}</span>
            </p>
        </section>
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
 * round buttons, Bangladesh or another country. Another country is picked in
 * place (Project Owner, 2026-12-17): choosing it opens the searchable list
 * from that row, and the row then shows the country picked; tapping it again
 * changes it. Both rows keep one line whatever is chosen: the box never grows. Saved as soon as it is chosen: Bangladesh at once, another
 * country once it is picked.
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
    const [listing, setListing] = useState(false);
    const anchor = useRef<HTMLDivElement>(null);
    const label = t('kyc.submission.issuing_country');
    const picked =
        elsewhere && value !== HOME
            ? options.find((option) => option.value === value)
            : undefined;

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
                        setListing(false);

                        if (value !== HOME) {
                            onChange(HOME);
                        }
                    }}
                    leading={<CountryFlag country={HOME} className="size-4" />}
                    title={home?.label ?? 'Bangladesh'}
                    data-test="kyc-country-home"
                />
                <ChoiceRow
                    kind="radio"
                    name="issuing-country-choice"
                    value="elsewhere"
                    checked={elsewhere}
                    onPick={() => setElsewhere(true)}
                    onClick={() => setListing(true)}
                    leading={
                        picked ? (
                            <CountryFlag
                                country={picked.value}
                                className="size-4"
                            />
                        ) : (
                            <Globe
                                className="text-muted-foreground size-4 shrink-0"
                                aria-hidden="true"
                            />
                        )
                    }
                    title={
                        picked?.label ?? t('kyc.submission.issuing_elsewhere')
                    }
                    trailing={
                        elsewhere && (
                            <ChevronDown
                                className="text-muted-foreground ms-auto size-4 shrink-0"
                                aria-hidden="true"
                            />
                        )
                    }
                    data-test="kyc-country-elsewhere"
                />
            </ChoiceList>

            {/* The list drops from the "another country" row: under the second
                half of the box side by side, under its last row stacked. */}
            <div ref={anchor} className="relative -mt-2 sm:ms-[50%]">
                {listing && (
                    <CountryList
                        box={anchor}
                        options={options.filter(
                            (option) => option.value !== HOME,
                        )}
                        value={picked?.value ?? ''}
                        label={label}
                        onClose={() => setListing(false)}
                        onSelect={(country) => {
                            setListing(false);
                            onChange(country);
                        }}
                    />
                )}
            </div>

            <p className="text-muted-foreground text-xs">
                {t('kyc.submission.issuing_country_help')}
            </p>
        </fieldset>
    );
}
