import { useState, type ReactNode } from 'react';
import { Pencil } from '@/components/icons';
import CountryText from '@/components/country-text';
import DetailList, { DetailItem } from '@/components/detail-list';
import PhoneText from '@/components/phone-text';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { CorrectionField } from '@/components/onboarding/correction-notice';
import ApplicationEditDialog, {
    type ApplicationEditForm,
    type EditPart,
} from './application-edit-dialog';

export type { ApplicationEditForm } from './application-edit-dialog';

export type { CorrectionField } from '@/components/onboarding/correction-notice';

export type SubmittedApplication = {
    personal: {
        legal_name: string | null;
        email: string | null;
        email_verified?: boolean;
        mobile: string | null;
        mobile_verified: boolean;
        country: string | null;
        nationality: string | null;
        date_of_birth: string | null;
        address: string[];
        complete: boolean;
    };
    business: {
        name: string;
        mobile: string | null;
        mobile_is_personal: boolean;
        email: string | null;
        email_is_personal: boolean;
        address: string[];
        complete: boolean;
    };
    domain: {
        name: string | null;
        extension: string | null;
        address: string | null;
        check?: {
            result: 'available' | 'unavailable';
            at: string | null;
            by: string | null;
            note: string | null;
        } | null;
    };
    kyc_submitted: boolean;
    kyc_issuing_country?: string | null;
    kyc_approved: boolean;
    paid: boolean;
    submitted_at: string | null;
    correction: {
        sections: string[];
        fields?: CorrectionField[];
        feedback: string | null;
    } | null;
};

/**
 * Everything a partner gave in their application (D39), as staff read it on
 * the activation review and on the account page (D117): one place, so both
 * show the same facts from the same records. A field sent back for
 * correction says so beside it, with the note; with the right to edit, each
 * part has an Edit that changes those same records, never a copy.
 */
export default function ApplicationDetails({
    accountId,
    application,
    edit = null,
    domainExtra,
    personalExtra,
    actions,
    dateOfBirth = null,
    address,
    personalId,
    businessExtra,
    tradeLicence,
    withoutDomain = false,
}: {
    /** The date of birth given with the identity document, when the record has none (D130). */
    dateOfBirth?: string | null;
    /** The home address, with what was given for verification when the record has none. */
    address?: ReactNode;
    /** The identity document's number, after the address (D130). */
    personalId?: ReactNode;
    /** More business facts after the ones the partner gave: website, licence and tax numbers (D130). */
    businessExtra?: ReactNode;
    /** The masked trade licence number on record, changed from the business Edit (D164). */
    tradeLicence?: string | null;
    /** No domain card: the account page shows the website instead, the same address (D130). */
    withoutDomain?: boolean;
    /** Each card's own button, in place of the application's Edit (D130). */
    actions?: Partial<Record<EditPart, ReactNode>>;
    accountId: string;
    application: SubmittedApplication;
    /** Present only for someone who may correct it on the partner's behalf. */
    edit?: ApplicationEditForm | null;
    /** Under the domain: the manual availability check, where it is offered. */
    domainExtra?: ReactNode;
    /** More of the owner's facts, after the ones the partner gave (D128). */
    personalExtra?: ReactNode;
}) {
    const { t, locale } = useTranslation();
    const [editing, setEditing] = useState<EditPart | null>(null);
    // A stored date (2000-08-24) read the way KYC shows one: "24 Aug 2000".
    const day = (value: string) => {
        const [year, month, date] = value.split('-').map(Number);

        return year && month && date
            ? new Date(year, month - 1, date).toLocaleDateString(
                  locale === 'bn' ? 'bn-BD' : 'en-GB',
                  { day: 'numeric', month: 'short', year: 'numeric' },
              )
            : value;
    };
    const asked = new Map(
        (application.correction?.fields ?? []).map((field) => [
            field.key,
            field,
        ]),
    );
    const missing = t('account.profile_edit.not_provided');
    const dash = <span className="text-muted-foreground">{missing}</span>;
    // An address on one line, its parts joined (Project Owner, 2026-12-25).
    const lines = (values: string[]) =>
        values.length === 0 ? dash : <span>{values.join(', ')}</span>;

    // The value, and under it, when it was sent back, what the partner was told.
    const value = (key: string, content: ReactNode) => {
        const field = asked.get(key);

        return (
            <>
                {content}
                {field && (
                    <span className="mt-1 flex flex-wrap items-center gap-1.5">
                        <StatusPill
                            tone="warning"
                            label={t('activation.send_back.sent_back')}
                        />
                        {field.note && (
                            <span className="text-sm">{field.note}</span>
                        )}
                    </span>
                )}
            </>
        );
    };

    const editButton = (part: EditPart) =>
        actions?.[part] !== undefined ? (
            actions[part]
        ) : edit ? (
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setEditing(part)}
            >
                <Pencil aria-hidden="true" />
                {t('activation.edit.button')}
            </Button>
        ) : undefined;

    const verified = (isVerified: boolean | undefined) =>
        isVerified === undefined ? null : (
            <StatusPill
                tone={isVerified ? 'success' : 'warning'}
                label={
                    isVerified
                        ? t('activation.details.verified')
                        : t('activation.details.unverified')
                }
            />
        );

    // The preferred domain and whether it was found free.
    const domainItems = (
        <>
            <DetailItem label={t('activation.details.domain')}>
                {value(
                    'domain',
                    application.domain.address ? (
                        <span className="font-mono break-all">
                            {application.domain.address}
                        </span>
                    ) : (
                        dash
                    ),
                )}
            </DetailItem>
            <DetailItem label={t('activation.details.domain_check')}>
                {application.domain.check ? (
                    <span className="flex flex-wrap items-center gap-2">
                        <StatusPill
                            tone={
                                application.domain.check.result === 'available'
                                    ? 'success'
                                    : 'danger'
                            }
                            label={t(
                                `activation.details.domain_${application.domain.check.result}`,
                            )}
                        />
                        <span className="text-muted-foreground text-sm">
                            {application.domain.check.by ?? '—'}
                        </span>
                    </span>
                ) : (
                    t('activation.application.domain_not_checked')
                )}
            </DetailItem>
        </>
    );

    return (
        <>
            <SectionCard
                title={t('account.profile_edit.cards.personal')}
                actions={editButton('personal')}
            >
                <DetailList>
                    <DetailItem label={t('activation.details.legal_name')}>
                        {value(
                            'legal_name',
                            application.personal.legal_name ?? dash,
                        )}
                    </DetailItem>
                    <DetailItem label={t('onboarding.review.date_of_birth')}>
                        {application.personal.date_of_birth
                            ? day(application.personal.date_of_birth)
                            : (dateOfBirth ?? dash)}
                    </DetailItem>
                    <DetailItem label={t('onboarding.review.country')}>
                        {value(
                            'country',
                            <CountryText
                                country={application.personal.country}
                                fallback={missing}
                            />,
                        )}
                    </DetailItem>
                    <DetailItem label={t('onboarding.review.address')}>
                        {address ?? lines(application.personal.address)}
                    </DetailItem>
                    {personalId}
                    <DetailItem label={t('activation.details.issuing_country')}>
                        <CountryText
                            country={application.kyc_issuing_country}
                            fallback={missing}
                        />
                    </DetailItem>
                    <DetailItem label={t('activation.details.login_mobile')}>
                        <span className="flex flex-wrap items-center gap-2">
                            <span>
                                <PhoneText
                                    number={application.personal.mobile}
                                    fallback={missing}
                                />
                            </span>
                            {verified(application.personal.mobile_verified)}
                        </span>
                    </DetailItem>
                    <DetailItem label={t('activation.details.login_email')}>
                        <span className="flex flex-wrap items-center gap-2">
                            <span className="break-all">
                                {application.personal.email ?? dash}
                            </span>
                            {verified(application.personal.email_verified)}
                        </span>
                    </DetailItem>
                    {personalExtra}
                </DetailList>
            </SectionCard>

            <SectionCard
                title={t('account.profile_edit.cards.business')}
                actions={editButton('business')}
            >
                <div className="space-y-3">
                    <DetailList>
                        <DetailItem
                            label={t('activation.details.business_name')}
                        >
                            {value('business_name', application.business.name)}
                        </DetailItem>
                        <DetailItem
                            label={t('activation.details.business_mobile')}
                        >
                            {value(
                                'business_mobile',
                                <span className="flex flex-wrap items-center gap-2">
                                    <span>
                                        <PhoneText
                                            number={application.business.mobile}
                                            fallback={missing}
                                        />
                                    </span>
                                    {application.business
                                        .mobile_is_personal && (
                                        <span className="text-muted-foreground text-sm">
                                            {t(
                                                'onboarding.review.personal_mobile',
                                            )}
                                        </span>
                                    )}
                                </span>,
                            )}
                        </DetailItem>
                        <DetailItem
                            label={t('activation.details.business_email')}
                        >
                            {value(
                                'business_email',
                                <span className="flex flex-wrap items-center gap-2">
                                    <span className="break-all">
                                        {application.business.email ?? missing}
                                    </span>
                                    {application.business.email_is_personal && (
                                        <span className="text-muted-foreground text-sm">
                                            {t(
                                                'onboarding.review.personal_email',
                                            )}
                                        </span>
                                    )}
                                </span>,
                            )}
                        </DetailItem>
                        <DetailItem
                            label={t('activation.details.business_address')}
                        >
                            {value(
                                'business_address',
                                lines(application.business.address),
                            )}
                        </DetailItem>
                        {businessExtra}
                    </DetailList>
                </div>
            </SectionCard>

            {/* Not asked any more (D150): only where an earlier one was given. */}
            {!withoutDomain && application.domain.address && (
                <SectionCard
                    title={t('activation.application.domain')}
                    actions={editButton('domain')}
                >
                    <div className="space-y-3">
                        <DetailList>{domainItems}</DetailList>
                        {domainExtra}
                    </div>
                </SectionCard>
            )}

            {edit && editing && (
                <ApplicationEditDialog
                    accountId={accountId}
                    part={editing}
                    form={edit}
                    tradeLicence={tradeLicence}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
