import type { PropsWithChildren } from 'react';
import { ShieldCheck, UserRound } from '@/components/icons';
import { useTranslation } from '@/hooks/use-translation';
import { SettingsFrame } from '@/layouts/settings/layout';
import { edit as profile } from '@/routes/supplier/profile';
import { edit as security } from '@/routes/supplier/security';

/**
 * The vendor panel's Settings: the same frame as the partner and admin
 * panels', with the vendor's own two pages (Settings, 2026-12-27).
 */
export default function VendorSettingsFrame({ children }: PropsWithChildren) {
    const { t } = useTranslation();

    return (
        <SettingsFrame
            items={[
                {
                    title: t('supplier.nav.profile'),
                    href: profile(),
                    icon: UserRound,
                    group: 'account',
                },
                {
                    title: t('supplier.nav.security'),
                    href: security(),
                    icon: ShieldCheck,
                    group: 'account',
                },
            ]}
        >
            {children}
        </SettingsFrame>
    );
}
