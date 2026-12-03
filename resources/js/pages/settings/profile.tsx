import EditCard, { EditForm } from '@/components/edit-card';
import { Head, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import RequestAccountDeletion from '@/components/request-account-deletion';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import * as accountDeletion from '@/routes/account-deletion';
import { edit } from '@/routes/profile';
import type { Auth, OwnDeletionRequest } from '@/types';

type PageProps = {
    auth: Auth;
};

export default function Profile({
    deletionRequest,
}: {
    deletionRequest: OwnDeletionRequest | null;
}) {
    const { auth } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('common.settings.profile.title')} />

            <h1 className="sr-only">{t('common.settings.profile.title')}</h1>

            <EditCard
                title={t('common.settings.profile.title')}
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
                                >
                                    {t('common.settings.profile.save')}
                                </Button>
                            </div>
                        </>
                    )}
                </EditForm>
            </EditCard>

            <RequestAccountDeletion
                request={deletionRequest}
                requestForm={accountDeletion.store.form()}
                withdrawForm={accountDeletion.destroy.form()}
            />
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
