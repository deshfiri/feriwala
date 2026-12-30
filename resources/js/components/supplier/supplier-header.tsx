import { Link, router } from '@inertiajs/react';
import { LogOut, ShieldCheck, UserCog } from '@/components/icons';
import {
    HeaderAccountMenu,
    HeaderAvatar,
} from '@/components/header/header-account-menu';
import StatusPill from '@/components/status-pill';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/hooks/use-translation';
import { logout } from '@/routes/supplier';
import { edit as profile } from '@/routes/supplier/profile';
import { edit as security } from '@/routes/supplier/security';

type SupplierAccount = {
    business_name: string;
    reference: string;
    status_label: string;
    operational: boolean;
};

/**
 * The vendor portal's account menu, at the end of the same top bar as
 * Banij's own panels (2026-12-15: "make the UI same to same"): the business's
 * initials in a circle, its name beside them on a wide screen. Inside, whose
 * portal this is — the business, its reference and where its account stands
 * (the standing lives here now, not in the bar) — then its profile and
 * security, and last, the way out. It is wired to the vendor's own guard
 * session, never Banij's.
 */
export function SupplierAccountMenu({
    account,
}: {
    account: SupplierAccount | null;
}) {
    const { t } = useTranslation();
    const label = account?.business_name ?? t('supplier.portal_name');

    return (
        <HeaderAccountMenu
            label={label}
            name={account?.business_name}
            avatar={<HeaderAvatar name={label} />}
        >
            {account && (
                <>
                    <DropdownMenuLabel className="p-0 font-normal">
                        <div className="text-foreground flex items-start gap-2.5 px-2 py-2 text-left text-sm font-normal">
                            <HeaderAvatar name={account.business_name} />
                            <div className="grid min-w-0 flex-1 justify-items-start leading-tight">
                                <span className="max-w-full truncate text-sm font-medium">
                                    {account.business_name}
                                </span>
                                <span className="text-muted-foreground max-w-full truncate text-xs">
                                    {account.reference}
                                </span>
                                <StatusPill
                                    tone={
                                        account.operational ? 'success' : 'info'
                                    }
                                    label={account.status_label}
                                    className="mt-1.5"
                                />
                            </div>
                        </div>
                    </DropdownMenuLabel>
                    <DropdownMenuSeparator />
                </>
            )}

            <DropdownMenuGroup>
                <DropdownMenuItem asChild>
                    <Link
                        href={profile()}
                        className="flex w-full cursor-pointer items-center gap-2"
                    >
                        <UserCog aria-hidden="true" />
                        {t('supplier.nav.profile')}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link
                        href={security()}
                        className="flex w-full cursor-pointer items-center gap-2"
                    >
                        <ShieldCheck aria-hidden="true" />
                        {t('supplier.nav.security')}
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                className="cursor-pointer"
                onSelect={() => router.post(logout().url)}
            >
                <LogOut aria-hidden="true" />
                {t('supplier.nav.sign_out')}
            </DropdownMenuItem>
        </HeaderAccountMenu>
    );
}
