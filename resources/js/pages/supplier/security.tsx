import { Head } from '@inertiajs/react';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import Notice from '@/components/notice';
import PasswordCard from '@/components/security/password-card';
import { useTranslation } from '@/hooks/use-translation';
import VendorSettingsFrame from '@/layouts/settings/vendor-settings-frame';
import { destroy, registrationOptions, store } from '@/routes/supplier/passkey';
import { update } from '@/routes/supplier/security/password';

/**
 * The vendor's Security, laid out like the partner and admin panels': a card
 * for each way a vendor signs in (password and passkeys).
 */
export default function SupplierSecurity({
    must_change_password = false,
    canManagePasskeys,
    passkeys,
}: {
    must_change_password?: boolean;
} & Pick<ManagePasskeysProps, 'canManagePasskeys' | 'passkeys'>) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.security.title')} />

            <VendorSettingsFrame>
                <h1 className="sr-only">{t('supplier.security.title')}</h1>

                {must_change_password && (
                    <Notice tone="warning" role="alert">
                        {t('supplier.security.must_change')}
                    </Notice>
                )}

                <PasswordCard
                    form={update.form()}
                    open={must_change_password}
                />

                <ManagePasskeys
                    canManagePasskeys={canManagePasskeys}
                    passkeys={passkeys}
                    routes={{
                        options: registrationOptions.url(),
                        submit: store.url(),
                        destroy: (id) => destroy.url(id),
                    }}
                />
            </VendorSettingsFrame>
        </>
    );
}
