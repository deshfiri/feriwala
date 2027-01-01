import { Head, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import BusinessAccountCard from '@/components/business-account-card';
import type {
    BusinessAccountDetails,
    BusinessEdit,
} from '@/components/business-account-card';
import EditCard, {
    EditForm,
    EditFormActions,
    LockedField,
} from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import {
    useProfilePhoto,
    type ProfileIdentity,
} from '@/components/profile-photo';
import { Input } from '@/components/ui/input';
import VerifiedValue from '@/components/verified-value';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/profile';
import type { AccountContext, Auth } from '@/types';

type PageProps = {
    auth: Auth;
    account: AccountContext | null;
};

/**
 * The profile, laid out like every Banij detail page (Settings, 2026-12-27):
 * the person's own details with their photo, and a partner's business under
 * them, each card with its own button.
 */
export default function Profile({
    identity,
    business = null,
    business_edit: businessEdit = null,
    home_address: home = null,
}: {
    identity: ProfileIdentity;
    /** The Partner's business account; null for staff. */
    business?: BusinessAccountDetails | null;
    /** What its Edit opens with; null for who may not change it. */
    business_edit?: BusinessEdit | null;
    /** The owner's home; null for everyone else. */
    home_address?: { lines: string[]; form: PlaceForm | null } | null;
}) {
    const { auth, account } = usePage<PageProps>().props;
    const { t, locale } = useTranslation();
    const photo = useProfilePhoto({
        name: auth.user.name,
        avatar: auth.user.avatar,
    });

    const memberSince = identity.member_since
        ? new Date(identity.member_since).toLocaleDateString(locale, {
              month: 'long',
              year: 'numeric',
          })
        : '—';
    const role = identity.platform_role ?? account?.roleLabel ?? null;

    // What is not changed here: read on the card, greyed in its form. Staff's
    // role; a partner's is in the business card, and its place is the mobile
    // they sign in with.
    const facts = [
        business
            ? {
                  label: t('common.settings.profile.mobile'),
                  value: identity.mobile ? (
                      <VerifiedValue
                          value={identity.mobile}
                          verified={identity.mobile_verified}
                      />
                  ) : null,
              }
            : {
                  label: t('common.settings.profile.figures.role'),
                  value: role ?? '—',
              },
        {
            label: t('common.settings.profile.figures.member_since'),
            value: memberSince,
        },
    ];

    return (
        <>
            <Head title={t('common.settings.profile.title')} />

            <h1 className="sr-only">{t('common.settings.profile.title')}</h1>

            <EditCard
                title={t('common.settings.profile.details_title')}
                leading={photo.tile}
                extraActions={photo.actions}
                // In the order of the form, so nothing changes place.
                summary={[
                    {
                        label: t('common.settings.profile.name'),
                        value: auth.user.name,
                    },
                    {
                        label: t('common.settings.profile.email'),
                        value: (
                            <VerifiedValue
                                value={auth.user.email}
                                verified={identity.email_verified}
                            />
                        ),
                    },
                    ...facts,
                    home && {
                        label: t('common.settings.profile.home_address'),
                        value: home.lines.join(', '),
                        wide: true,
                    },
                ]}
                after={photo.errorLine}
            >
                <EditForm
                    {...ProfileController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    label={t('common.settings.profile.name')}
                                    error={errors.name}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            defaultValue={auth.user.name}
                                            name="name"
                                            required
                                            autoComplete="name"
                                            placeholder={t(
                                                'common.settings.profile.name_placeholder',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('common.settings.profile.email')}
                                    error={errors.email}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            type="email"
                                            defaultValue={auth.user.email}
                                            name="email"
                                            required
                                            autoComplete="username"
                                            placeholder={t(
                                                'common.settings.profile.email_placeholder',
                                            )}
                                        />
                                    )}
                                </FormField>
                                {facts.map((fact) => (
                                    <LockedField
                                        key={fact.label}
                                        label={fact.label}
                                    >
                                        {fact.value}
                                    </LockedField>
                                ))}
                            </div>

                            {home && (
                                <BanijAddressFields
                                    name="home"
                                    label={t(
                                        'common.settings.profile.home_address',
                                    )}
                                    initial={home.form}
                                    errors={errors}
                                />
                            )}

                            <EditFormActions
                                processing={processing}
                                saveLabel={t('common.settings.profile.save')}
                                testId="update-profile-button"
                            />
                        </>
                    )}
                </EditForm>
            </EditCard>

            {business && (
                <BusinessAccountCard
                    business={business}
                    role={account?.roleLabel ?? null}
                    logoUrl={account?.logoUrl ?? null}
                    editsLogo={account?.editsBusiness ?? false}
                    edit={businessEdit}
                />
            )}
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'common.settings.nav.profile',
            href: edit(),
        },
    ],
};
