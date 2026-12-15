import { router } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import Heading from '@/components/heading';
import PasskeyItem from '@/components/passkey-item';
import PasskeyRegistration from '@/components/passkey-register';
import type { PasskeyRegistrationRoutes } from '@/components/passkey-register';
import { useTranslation } from '@/hooks/use-translation';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
    /** Where a vendor's own are kept; everybody else's is the default. */
    routes?: PasskeyRegistrationRoutes & { destroy: (id: number) => string };
};

function EmptyState() {
    const { t } = useTranslation();

    return (
        <div className="p-6 text-center sm:p-8">
            <div className="bg-muted mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl">
                <KeyRound className="text-muted-foreground h-7 w-7" />
            </div>
            <p className="font-medium">{t('security.passkeys.empty_title')}</p>
            <p className="text-muted-foreground mt-1 text-sm">
                {t('security.passkeys.empty_description')}
            </p>
        </div>
    );
}

export default function ManagePasskeys(props: Props) {
    const { t } = useTranslation();
    const passkeys = props.passkeys ?? [];

    const handleDelete = (id: number, onError: () => void) => {
        router.delete(props.routes?.destroy(id) ?? destroy.url(id), {
            preserveScroll: true,
            onError,
        });
    };

    const handleRegisterSuccess = () => {
        router.reload();
    };

    if (!(props.canManagePasskeys ?? false)) {
        return null;
    }

    return (
        <div className="space-y-4 sm:space-y-6">
            <Heading
                variant="small"
                title={t('security.passkeys.title')}
                description={t('security.passkeys.description')}
            />

            <div className="border-border overflow-hidden rounded-lg border">
                {passkeys.length > 0 ? (
                    passkeys.map((passkey) => (
                        <PasskeyItem
                            key={passkey.id}
                            passkey={passkey}
                            onDelete={handleDelete}
                        />
                    ))
                ) : (
                    <EmptyState />
                )}
            </div>

            <PasskeyRegistration
                routes={props.routes}
                onSuccess={handleRegisterSuccess}
            />
        </div>
    );
}
