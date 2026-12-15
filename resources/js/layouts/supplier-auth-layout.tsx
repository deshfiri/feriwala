import { Link } from '@inertiajs/react';
import { Store } from 'lucide-react';
import type { ReactNode } from 'react';
import AppearanceToggleTab from '@/components/appearance-tabs';
import BrandingHead from '@/components/branding-head';
import LanguageSwitcher from '@/components/language-switcher';
import { useTranslation } from '@/hooks/use-translation';
import { login } from '@/routes';

/**
 * The shell for Supplier registration, sign in and password reset (D25).
 *
 * Deliberately not the Client/Partner `AuthLayout`: the Supplier account is a
 * separate domain, and the person arriving here should be able to tell at a
 * glance that they are on the Supplier side — with a way across to the
 * Client/Partner sign in if they came to the wrong door.
 */
export default function SupplierAuthLayout({
    titleKey,
    descriptionKey,
    children,
}: {
    titleKey?: string;
    descriptionKey?: string;
    children: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <>
            <BrandingHead />
            {/*
             * From `md` the language and appearance switches sit in the
             * top corner over a centred form. On a phone they are the first row
             * of the page instead, so a tall form on a short screen can never
             * run up under them, and the appearance choices are icons, their
             * names kept for screen readers (mobile redesign, 2026-12-15).
             */}
            <div className="bg-background flex min-h-svh flex-col items-center gap-6 p-6 md:justify-center md:p-10">
                <div className="flex w-full items-center justify-end gap-2 md:absolute md:end-4 md:top-4 md:w-auto">
                    <LanguageSwitcher />
                    <AppearanceToggleTab iconOnly className="sm:hidden" />
                    <AppearanceToggleTab className="hidden sm:inline-flex" />
                </div>

                <div className="my-auto w-full max-w-sm md:my-0">
                    <div className="flex flex-col gap-8">
                        <div className="flex flex-col items-center gap-3">
                            <span className="bg-brand-subtle text-brand inline-flex items-center gap-2 rounded-md px-3 py-1 text-sm font-medium">
                                <Store className="size-4" aria-hidden="true" />
                                {t('supplier.portal_name')}
                            </span>

                            <div className="space-y-2 text-center">
                                <h1 className="text-xl font-semibold tracking-tight">
                                    {titleKey ? t(titleKey) : ''}
                                </h1>
                                {descriptionKey && (
                                    <p className="text-muted-foreground text-center text-sm text-balance">
                                        {t(descriptionKey)}
                                    </p>
                                )}
                            </div>
                        </div>

                        {children}

                        <p className="text-muted-foreground text-center text-xs">
                            {t('supplier.auth.client_notice')}{' '}
                            <Link href={login()} className="underline">
                                {t('supplier.auth.login_submit')}
                            </Link>
                        </p>
                    </div>
                </div>
            </div>
        </>
    );
}
