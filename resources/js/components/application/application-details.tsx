import { Pencil } from 'lucide-react';
import { useState, type ReactNode } from 'react';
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
        mobile_verified?: boolean;
        email: string | null;
        email_is_personal: boolean;
        email_verified?: boolean;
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
}: {
    accountId: string;
    application: SubmittedApplication;
    /** Present only for someone who may correct it on the partner's behalf. */
    edit?: ApplicationEditForm | null;
    /** Under the domain: the manual availability check, where it is offered. */
    domainExtra?: ReactNode;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState<EditPart | null>(null);
    const asked = new Map(
        (application.correction?.fields ?? []).map((field) => [
            field.key,
            field,
        ]),
    );
    const dash = <span className="text-muted-foreground">—</span>;
    const lines = (values: string[]) =>
        values.length === 0
            ? dash
            : values.map((line) => (
                  <span key={line} className="block">
                      {line}
                  </span>
              ));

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
        edit ? (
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

    return (
        <>
            <SectionCard
                title={t('onboarding.review.personal')}
                actions={editButton('personal')}
            >
                <DetailList>
                    <DetailItem label={t('activation.details.legal_name')}>
                        {value(
                            'legal_name',
                            application.personal.legal_name ?? dash,
                        )}
                    </DetailItem>
                    <DetailItem label={t('onboarding.review.nationality')}>
                        {value(
                            'nationality',
                            <CountryText
                                country={application.personal.nationality}
                            />,
                        )}
                    </DetailItem>
                    <DetailItem label={t('onboarding.review.country')}>
                        {value(
                            'country',
                            <CountryText
                                country={application.personal.country}
                            />,
                        )}
                    </DetailItem>
                    <DetailItem label={t('activation.details.issuing_country')}>
                        <CountryText
                            country={application.kyc_issuing_country}
                        />
                    </DetailItem>
                    <DetailItem label={t('activation.details.login_mobile')}>
                        <span className="flex flex-wrap items-center gap-2">
                            <span className="font-mono">
                                <PhoneText
                                    number={application.personal.mobile}
                                />
                            </span>
                            {verified(application.personal.mobile_verified)}
                        </span>
                    </DetailItem>
                    <DetailItem label={t('activation.details.login_email')}>
                        {application.personal.email ?? dash}
                    </DetailItem>
                    {application.personal.date_of_birth && (
                        <DetailItem
                            label={t('onboarding.review.date_of_birth')}
                        >
                            {application.personal.date_of_birth}
                        </DetailItem>
                    )}
                    {application.personal.address.length > 0 && (
                        <DetailItem label={t('onboarding.review.address')}>
                            {lines(application.personal.address)}
                        </DetailItem>
                    )}
                </DetailList>
            </SectionCard>

            <SectionCard
                title={t('onboarding.review.business')}
                actions={editButton('business')}
            >
                <DetailList>
                    <DetailItem label={t('activation.details.business_name')}>
                        {value('business_name', application.business.name)}
                    </DetailItem>
                    <DetailItem label={t('activation.details.business_mobile')}>
                        {value(
                            'business_mobile',
                            <span className="flex flex-wrap items-center gap-2">
                                <span className="font-mono">
                                    <PhoneText
                                        number={application.business.mobile}
                                    />
                                </span>
                                {application.business.mobile_is_personal ? (
                                    <span className="text-muted-foreground text-sm">
                                        {t('onboarding.review.personal_mobile')}
                                    </span>
                                ) : (
                                    verified(
                                        application.business.mobile_verified,
                                    )
                                )}
                            </span>,
                        )}
                    </DetailItem>
                    <DetailItem label={t('activation.details.business_email')}>
                        {value(
                            'business_email',
                            <span className="flex flex-wrap items-center gap-2">
                                <span className="break-all">
                                    {application.business.email ?? '—'}
                                </span>
                                {application.business.email_is_personal ? (
                                    <span className="text-muted-foreground text-sm">
                                        {t('onboarding.review.personal_email')}
                                    </span>
                                ) : (
                                    verified(
                                        application.business.email_verified,
                                    )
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
                </DetailList>
            </SectionCard>

            <SectionCard
                title={t('activation.application.domain')}
                description={t('activation.application.domain_manual')}
                actions={editButton('domain')}
            >
                <div className="space-y-3">
                    <DetailList>
                        <DetailItem label={t('activation.details.domain')}>
                            {value(
                                'domain',
                                <span className="font-mono break-all">
                                    {application.domain.address ?? '—'}
                                </span>,
                            )}
                        </DetailItem>
                        <DetailItem
                            label={t('activation.details.domain_check')}
                        >
                            {application.domain.check ? (
                                <span className="flex flex-wrap items-center gap-2">
                                    <StatusPill
                                        tone={
                                            application.domain.check.result ===
                                            'available'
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
                    </DetailList>
                    {domainExtra}
                </div>
            </SectionCard>

            {edit && editing && (
                <ApplicationEditDialog
                    accountId={accountId}
                    part={editing}
                    form={edit}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
