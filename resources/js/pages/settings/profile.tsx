import EditCard, { EditForm } from '@/components/edit-card';
import { Head, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import BusinessAccountCard from '@/components/business-account-card';
import type { BusinessAccountDetails } from '@/components/business-account-card';
import BusinessLogoCard from '@/components/business-logo-card';
import InputError from '@/components/input-error';
import ProfilePhotoCard, {
    type ProfileIdentity,
} from '@/components/profile-photo-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/profile';
import type { AccountContext, Auth } from '@/types';

type PageProps = {
    auth: Auth;
    account: AccountContext | null;
};

export default function Profile({
    identity,
    business = null,
}: {
    identity: ProfileIdentity;
    /** The Partner's business account, read-only; null for staff. */
    business?: BusinessAccountDetails | null;
}) {
    const { auth, account } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('common.settings.profile.title')} />

            <h1 className="sr-only">{t('common.settings.profile.title')}</h1>

            <ProfilePhotoCard
                name={auth.user.name}
                email={auth.user.email}
                avatar={auth.user.avatar}
                identity={identity}
            />

            {business && (
                <BusinessAccountCard
                    business={business}
                    role={account?.roleLabel ?? null}
                />
            )}

            {account?.editsBusiness && (
                <BusinessLogoCard
                    businessName={account.name}
                    logoUrl={account.logoUrl}
                />
            )}

            <EditCard
                title={t('common.settings.profile.details_title')}
                summary={[
                    {
                        label: t('common.settings.profile.name'),
                        value: auth.user.name,
                    },
                    {
                        label: t('common.settings.profile.email'),
                        value: auth.user.email,
                    },
                ]}
            >
                <EditForm
                    {...ProfileController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    className="space-y-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">
                                    {t('common.settings.profile.name')}
                                </Label>

                                <Input
                                    id="name"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.name}
                                    name="name"
                                    required
                                    autoComplete="name"
                                    placeholder={t(
                                        'common.settings.profile.name_placeholder',
                                    )}
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.name}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('common.settings.profile.email')}
                                </Label>

                                <Input
                                    id="email"
                                    type="email"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.email}
                                    name="email"
                                    required
                                    autoComplete="username"
                                    placeholder={t(
                                        'common.settings.profile.email_placeholder',
                                    )}
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.email}
                                />
                            </div>

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-profile-button"
                                    className="w-full sm:w-auto"
                                >
                                    {t('common.settings.profile.save')}
                                </Button>
                            </div>
                        </>
                    )}
                </EditForm>
            </EditCard>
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
