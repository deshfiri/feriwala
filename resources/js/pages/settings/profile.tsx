import { Head, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import BusinessAccountCard from '@/components/business-account-card';
import type { BusinessAccountDetails } from '@/components/business-account-card';
import EditCard, { EditForm, EditFormActions } from '@/components/edit-card';
import InputError from '@/components/input-error';
import {
    useProfilePhoto,
    type ProfileIdentity,
} from '@/components/profile-photo';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
}: {
    identity: ProfileIdentity;
    /** The Partner's business account, read-only; null for staff. */
    business?: BusinessAccountDetails | null;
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

    return (
        <>
            <Head title={t('common.settings.profile.title')} />

            <h1 className="sr-only">{t('common.settings.profile.title')}</h1>

            <EditCard
                title={t('common.settings.profile.details_title')}
                leading={photo.tile}
                extraActions={photo.actions}
                summary={[
                    {
                        label: t('common.settings.profile.name'),
                        value: auth.user.name,
                    },
                    {
                        label: t('common.settings.profile.email'),
                        value: (
                            <span className="inline-flex flex-wrap items-center gap-2">
                                {auth.user.email}
                                {identity.email_verified && (
                                    <StatusPill
                                        tone="success"
                                        label={t(
                                            'common.settings.profile.email_verified',
                                        )}
                                    />
                                )}
                            </span>
                        ),
                    },
                    // Staff: their role. A partner's is in the business card.
                    !business && role
                        ? {
                              label: t('common.settings.profile.figures.role'),
                              value: role,
                          }
                        : null,
                    {
                        label: t(
                            'common.settings.profile.figures.member_since',
                        ),
                        value: memberSince,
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
                            <div className="grid gap-2">
                                <Label htmlFor="name">
                                    {t('common.settings.profile.name')}
                                </Label>

                                <Input
                                    id="name"
                                    defaultValue={auth.user.name}
                                    name="name"
                                    required
                                    autoComplete="name"
                                    placeholder={t(
                                        'common.settings.profile.name_placeholder',
                                    )}
                                />

                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('common.settings.profile.email')}
                                </Label>

                                <Input
                                    id="email"
                                    type="email"
                                    defaultValue={auth.user.email}
                                    name="email"
                                    required
                                    autoComplete="username"
                                    placeholder={t(
                                        'common.settings.profile.email_placeholder',
                                    )}
                                />

                                <InputError message={errors.email} />
                            </div>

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
