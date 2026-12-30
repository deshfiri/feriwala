import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Plus, X } from '@/components/icons';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import PasskeyItem from '@/components/passkey-item';
import PasskeyRegistration from '@/components/passkey-register';
import type { PasskeyRegistrationRoutes } from '@/components/passkey-register';
import DetailList, { DetailItem } from '@/components/detail-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
    /** Where a vendor's own are kept; everybody else's is the default. */
    routes?: PasskeyRegistrationRoutes & { destroy: (id: number) => string };
};

export default function ManagePasskeys(props: Props) {
    const { t } = useTranslation();
    const passkeys = props.passkeys ?? [];
    const [adding, setAdding] = useState(false);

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

    /*
     * The Passkeys card: how many there are beside the title, Add passkey at
     * the end of its row (the form opens in the card), and the ones added.
     */
    return (
        <SectionCard
            title={t('security.passkeys.title')}
            badge={
                <StatusPill
                    tone={passkeys.length > 0 ? 'success' : 'neutral'}
                    label={
                        passkeys.length > 0
                            ? t('security.passkeys.count', {
                                  count: passkeys.length,
                              })
                            : t('security.passkeys.none')
                    }
                />
            }
            actionsInline
            actions={
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    aria-expanded={adding}
                    onClick={() => setAdding(!adding)}
                    data-test="add-passkey"
                >
                    {adding ? <X /> : <Plus />}
                    {adding
                        ? t('common.actions.cancel')
                        : t('security.passkeys.add')}
                </Button>
            }
            contentClassName={
                passkeys.length > 0 && !adding ? 'p-0' : undefined
            }
        >
            {adding ? (
                <PasskeyRegistration
                    routes={props.routes}
                    onSuccess={handleRegisterSuccess}
                    onClose={() => setAdding(false)}
                />
            ) : passkeys.length > 0 ? (
                <div className="divide-y">
                    {passkeys.map((passkey) => (
                        <PasskeyItem
                            key={passkey.id}
                            passkey={passkey}
                            onDelete={handleDelete}
                        />
                    ))}
                </div>
            ) : (
                <DetailList>
                    <DetailItem label={t('security.passkeys.how')}>
                        {t('security.passkeys.row_hint')}
                    </DetailItem>
                </DetailList>
            )}
        </SectionCard>
    );
}
