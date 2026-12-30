import { useRef, useState, type ReactNode } from 'react';
import {
    ArrowLeft,
    Building2,
    CheckCircle2,
    ChevronDown,
    FileCheck2,
    Globe,
    IdCard,
    ShieldCheck,
    type LucideIcon,
} from '@/components/icons';
import BackLink from '@/components/back-link';
import CountryFlag from '@/components/country-flag';
import CountryList, {
    type CountryOption,
} from '@/components/forms/country-list';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';
import type { KycVerificationKind } from '@/types';

/**
 * The parts a Partner's and a Vendor's KYC page share, so the two read as one
 * screen (the vendor panel looks as the partner panel does).
 */

/**
 * The top of a KYC page, kept minimal (Project Owner, 2026-12-17, after a
 * banner): the title and where the verification stands, and one line on what
 * it is for, ending in the way to the applicant's history when there is one.
 */
export function KycHeader({
    title,
    description,
    status,
    action,
    controls,
    back,
}: {
    title: string;
    /** Only what the title cannot say; for staff, the account's number and the due date. */
    description?: ReactNode;
    /** Where the verification stands: a status pill, and for staff the account's. */
    status: ReactNode;
    /** At the end of the line: the applicant's history, or staff's way to the review. */
    action?: ReactNode;
    /** Beside the title, at the right: a button, such as the applicant's history. */
    controls?: ReactNode;
    /** Staff only: the way back to the partner or vendor. */
    back?: { href: string; label: string };
}) {
    // A details line may come as a list of parts; an empty one says nothing.
    const said = Array.isArray(description)
        ? description.length > 0
        : Boolean(description);

    return (
        <header className="space-y-1.5" data-test="kyc-header">
            {back && (
                <BackLink
                    href={back.href}
                    className="text-muted-foreground hover:text-foreground mb-1.5 -ml-0.5 inline-flex items-center gap-1.5 rounded-md text-sm font-medium transition-colors"
                >
                    <ArrowLeft aria-hidden="true" className="size-4" />
                    {back.label}
                </BackLink>
            )}
            {/* Title and status, and what can be done at the right of the same
                line (Project Owner, 2026-12-23). */}
            <div className="flex items-start justify-between gap-3">
                <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                    <h1 className="text-xl font-semibold tracking-tight text-balance sm:text-2xl">
                        {title}
                    </h1>
                    {status}
                </div>
                {controls && <div className="shrink-0">{controls}</div>}
            </div>
            {(said || action) && (
                <p className="text-muted-foreground text-sm text-pretty">
                    {description}
                    {said && action && (
                        <span aria-hidden="true" className="mx-1.5">
                            ·
                        </span>
                    )}
                    {action}
                </p>
            )}
        </header>
    );
}

/**
 * Why the documents are safe to send, at the foot of the form: one slim line
 * in Banij's own colour — the compact notice, a shield on its tile and the
 * sentence, no title (Project Owner, 2026-12-18: "thin and on one line").
 */
export function KycPrivacy() {
    const { t } = useTranslation();

    return (
        <Notice
            tone="info"
            icon={ShieldCheck}
            role="note"
            inset
            className="items-center"
            data-test="kyc-privacy"
        >
            {/* One line on a phone too: the short form there, the whole
                sentence from a tablet up. */}
            <span className="text-xs leading-5 sm:hidden">
                {t('kyc.submission.privacy_short')}
            </span>
            <span className="max-sm:hidden">{t('kyc.submission.privacy')}</span>
        </Notice>
    );
}

/** One verification that was sent: its name and what it holds. */
export type KycSentItem = {
    key: string;
    name: string;
    /** Left out where the round has no verifications, only documents. */
    kind?: KycVerificationKind;
    /** The documents in it, joined: "National ID · Live selfie". */
    detail?: string | null;
};

/** An older round lists its documents, each known only by its key. */
function kindOfDocument(key: string): KycVerificationKind {
    if (/identity|national_id|nid|passport/.test(key)) {
        return 'identity';
    }

    return /business|trade|company|tin|bin/.test(key) ? 'business' : 'other';
}

/**
 * The tile beside a verification, in the tinted squares Banij's figure cards
 * carry (owner, 2026-12-19): identity, business, or any other step. The server
 * says which it is: a verification's key can be an older name for it.
 */
export function verificationIcon(kind: KycVerificationKind): {
    icon: LucideIcon;
    tile: string;
} {
    if (kind === 'identity') {
        return { icon: IdCard, tile: 'bg-brand-subtle text-brand' };
    }

    return kind === 'business'
        ? { icon: Building2, tile: 'bg-info-subtle text-info' }
        : {
              icon: FileCheck2,
              tile: 'bg-neutral-status-subtle text-neutral-status',
          };
}

/**
 * In place of the form while the documents are with Banij's team, or once
 * they are approved: on the applicant's page and on staff's alike.
 *
 * One card in Banij's own build (Project Owner, 2026-12-23): the tinted tile,
 * the title and what happens next on the left, the way on at the right, and
 * under them what was sent, each verification on its own row.
 */
export function KycWithTeam({
    title,
    description,
    action,
    items = [],
    status,
    approved = false,
}: {
    title?: string;
    description: string;
    action?: ReactNode;
    /** What was sent, one row each. */
    items?: KycSentItem[];
    /** Where each sent verification stands: the round's own pill. */
    status?: ReactNode;
    approved?: boolean;
}) {
    const { t } = useTranslation();
    const Icon = approved ? ShieldCheck : CheckCircle2;

    return (
        <SectionCard>
            <div
                className="flex flex-wrap items-start gap-x-4 gap-y-3 sm:items-center"
                data-test="kyc-with-team"
            >
                <span
                    aria-hidden="true"
                    className="bg-success-subtle text-success flex size-10 shrink-0 items-center justify-center rounded-lg"
                >
                    <Icon className="size-5" />
                </span>
                <div className="min-w-0 flex-1 basis-56 space-y-0.5">
                    <h2 className="text-base font-semibold tracking-tight">
                        {title ?? t('kyc.submission.with_team_title')}
                    </h2>
                    <p className="text-muted-foreground text-sm text-pretty">
                        {description}
                    </p>
                </div>
                {action && <div className="w-full sm:w-auto">{action}</div>}
            </div>

            {items.length > 0 && (
                <ul
                    className="mt-4 divide-y border-t"
                    data-test="kyc-sent-items"
                >
                    {items.map((item) => {
                        const { icon: ItemIcon, tile } = verificationIcon(
                            item.kind ?? kindOfDocument(item.key),
                        );

                        return (
                            <li
                                key={item.key}
                                className="flex items-start gap-3 pt-3 sm:items-center [&:not(:last-child)]:pb-3"
                            >
                                <span
                                    aria-hidden="true"
                                    className={`flex size-9 shrink-0 items-center justify-center rounded-lg ${tile}`}
                                >
                                    <ItemIcon className="size-4" />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium">
                                        {item.name}
                                    </p>
                                    {item.detail && (
                                        <p className="text-muted-foreground text-sm">
                                            {item.detail}
                                        </p>
                                    )}
                                    {/* Under the names on a small phone, so
                                        they keep the row's width. */}
                                    {status && (
                                        <div className="mt-1.5 sm:hidden">
                                            {status}
                                        </div>
                                    )}
                                </div>
                                {status && (
                                    <div className="shrink-0 max-sm:hidden">
                                        {status}
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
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
    staff = false,
}: {
    value: string;
    options: CountryOption[];
    onChange: (country: string) => void;
    /** Staff filling it in for them: "their document", not "your". */
    staff?: boolean;
}) {
    const { t } = useTranslation();
    const home = options.find((option) => option.value === HOME);
    const [elsewhere, setElsewhere] = useState(value !== HOME);
    const [listing, setListing] = useState(false);
    const anchor = useRef<HTMLDivElement>(null);
    const label = t(
        staff
            ? 'kyc.submission.issuing_country_staff'
            : 'kyc.submission.issuing_country',
    );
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
        </fieldset>
    );
}
