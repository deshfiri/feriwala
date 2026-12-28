import type { ReactNode } from 'react';
import { useBusinessLogo } from '@/components/business-logo';
import DetailList, { DetailItem } from '@/components/detail-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

type Pill = { label: string; tone: StatusTone };

export type BusinessAccountDetails = {
    name: string;
    partner_number: string | null;
    status: Pill;
    account_type: string;
    owner: { name: string; email: string; mobile: string | null } | null;
    email: string | null;
    mobile: string | null;
    package: {
        name: string | null;
        status: Pill;
        expires_at: string | null;
    } | null;
    verification: Pill | null;
    registered_at: string | null;
    activated_at: string | null;
};

/**
 * The business account as its people see it on their profile, read-only:
 * who it is, where it stands, what it is on and how to reach it. Its logo
 * starts the title row, and whoever may change the business changes it from
 * the end of that row.
 */
export default function BusinessAccountCard({
    business,
    role,
    logoUrl = null,
    editsLogo = false,
}: {
    business: BusinessAccountDetails;
    /** This person's place in the business, e.g. Owner. */
    role: string | null;
    logoUrl?: string | null;
    editsLogo?: boolean;
}) {
    const { t, locale } = useTranslation();
    const logo = useBusinessLogo({
        businessName: business.name,
        logoUrl,
        editable: editsLogo,
    });
    const date = (value: string | null) =>
        value
            ? new Date(value).toLocaleDateString(locale, {
                  dateStyle: 'medium',
              })
            : '—';

    const rows: { label: string; value: ReactNode }[] = [
        {
            label: t('common.settings.profile.business.name'),
            value: business.name,
        },
        {
            label: t('common.settings.profile.business.partner_number'),
            value: business.partner_number ? (
                <span className="font-mono">{business.partner_number}</span>
            ) : (
                '—'
            ),
        },
        {
            label: t('common.settings.profile.business.role'),
            value: role ?? '—',
        },
        {
            label: t('common.settings.profile.business.account_type'),
            value: business.account_type,
        },
        {
            label: t('common.settings.profile.business.package'),
            value: business.package ? (
                <span className="inline-flex flex-wrap items-center gap-2">
                    <span>{business.package.name ?? '—'}</span>
                    {/* Shown only when it says more than the account status does: renewal due, grace period. */}
                    {business.package.status.tone !== 'success' && (
                        <StatusPill
                            tone={business.package.status.tone}
                            label={business.package.status.label}
                        />
                    )}
                </span>
            ) : (
                t('common.settings.profile.business.no_package')
            ),
        },
        {
            label: t('common.settings.profile.business.valid_until'),
            value: date(business.package?.expires_at ?? null),
        },
        {
            label: t('common.settings.profile.business.verification'),
            value: business.verification ? (
                <StatusPill
                    tone={business.verification.tone}
                    label={business.verification.label}
                />
            ) : (
                t('common.settings.profile.business.not_verified')
            ),
        },
        {
            label: t('common.settings.profile.business.email'),
            value: business.email ?? '—',
        },
        {
            label: t('common.settings.profile.business.mobile'),
            value: business.mobile ? (
                <span className="font-mono">{business.mobile}</span>
            ) : (
                '—'
            ),
        },
        {
            label: t('common.settings.profile.business.owner'),
            value: business.owner ? business.owner.name : '—',
        },
        {
            label: t('common.settings.profile.business.registered'),
            value: date(business.registered_at),
        },
        {
            label: t('common.settings.profile.business.activated'),
            value: date(business.activated_at),
        },
    ];

    return (
        <SectionCard
            title={t('common.settings.profile.business.title')}
            badge={
                <StatusPill
                    tone={business.status.tone}
                    label={business.status.label}
                />
            }
            leading={logo.tile}
            actions={logo.actions}
            actionsInline
        >
            {logo.errorLine && <div className="mb-3">{logo.errorLine}</div>}
            <DetailList>
                {rows.map((row) => (
                    <DetailItem key={row.label} label={row.label}>
                        {row.value}
                    </DetailItem>
                ))}
            </DetailList>
        </SectionCard>
    );
}
