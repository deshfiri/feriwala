import BusinessDetailsController from '@/actions/App/Http/Controllers/Settings/BusinessDetailsController';
import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import { useBusinessLogo } from '@/components/business-logo';
import EditCard, {
    EditForm,
    EditFormActions,
    LockedField,
    type SummaryItem,
} from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import PhoneFormInput from '@/components/forms/phone-form-input';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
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
    address: string[];
    package: {
        name: string | null;
        status: Pill;
        expires_at: string | null;
    } | null;
    verification: Pill | null;
    registered_at: string | null;
    activated_at: string | null;
};

/** What its Edit opens with, for whoever may change the business (D165). */
export type BusinessEdit = {
    address: PlaceForm | null;
    dialling_codes: DiallingCode[];
};

/**
 * The business account as its people see it on their profile: who it is, where
 * it stands, what it is on and how to reach it. Its logo starts the title row,
 * and whoever may change the business changes the logo, and what it is reached
 * on, from the end of that row.
 */
export default function BusinessAccountCard({
    business,
    role,
    logoUrl = null,
    editsLogo = false,
    edit = null,
}: {
    business: BusinessAccountDetails;
    /** This person's place in the business, e.g. Owner. */
    role: string | null;
    logoUrl?: string | null;
    editsLogo?: boolean;
    edit?: BusinessEdit | null;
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

    const f = (key: string) => t(`common.settings.profile.business.${key}`);

    // What only Banij changes: read on the card, greyed in its form.
    const facts = [
        { label: f('name'), value: business.name },
        {
            label: f('partner_number'),
            value: business.partner_number ? (
                <span className="font-mono">{business.partner_number}</span>
            ) : (
                '—'
            ),
        },
        { label: f('role'), value: role ?? '—' },
        { label: f('owner'), value: business.owner?.name ?? '—' },
        { label: f('account_type'), value: business.account_type },
        {
            label: f('verification'),
            value: business.verification ? (
                <StatusPill
                    tone={business.verification.tone}
                    label={business.verification.label}
                />
            ) : (
                f('not_verified')
            ),
        },
        {
            label: f('package'),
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
                f('no_package')
            ),
        },
        {
            label: f('valid_until'),
            value: date(business.package?.expires_at ?? null),
        },
        { label: f('registered'), value: date(business.registered_at) },
        { label: f('activated'), value: date(business.activated_at) },
    ];

    // In the order of its form, so nothing changes place when it opens.
    const rows: SummaryItem[] = [
        ...facts,
        {
            label: f('mobile'),
            value: business.mobile ? (
                <span className="font-mono">{business.mobile}</span>
            ) : (
                '—'
            ),
        },
        { label: f('email'), value: business.email ?? '—' },
        { label: f('address'), value: business.address.join(', '), wide: true },
    ];

    return (
        <EditCard
            title={f('title')}
            badge={
                <StatusPill
                    tone={business.status.tone}
                    label={business.status.label}
                />
            }
            leading={logo.tile}
            extraActions={logo.actions}
            summary={rows}
            canEdit={edit !== null}
            after={logo.errorLine}
        >
            <EditForm
                {...BusinessDetailsController.update.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {facts.map((fact) => (
                                <LockedField
                                    key={fact.label}
                                    label={fact.label}
                                >
                                    {fact.value}
                                </LockedField>
                            ))}
                            {/* Filled with the sign-in ones until the
                                business has its own. */}
                            <FormField
                                label={f('mobile')}
                                error={errors.business_mobile}
                            >
                                {(field) => (
                                    <PhoneFormInput
                                        {...field}
                                        name="business_mobile"
                                        codes={edit?.dialling_codes ?? []}
                                        defaultValue={business.mobile}
                                        hideMessage={
                                            errors.business_mobile !== undefined
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={f('email')}
                                error={errors.business_email}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        type="email"
                                        name="business_email"
                                        defaultValue={business.email ?? ''}
                                        placeholder="email@example.com"
                                    />
                                )}
                            </FormField>
                        </div>
                        <BanijAddressFields
                            name="business"
                            label={f('address')}
                            initial={edit?.address}
                            errors={errors}
                        />
                        <EditFormActions
                            processing={processing}
                            saveLabel={t('common.settings.profile.save')}
                        />
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
