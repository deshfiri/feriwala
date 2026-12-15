import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import AuthPageControls from '@/components/auth-page-controls';
import ImpersonationBanner from '@/components/impersonation-banner';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';
import { cn } from '@/lib/utils';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
    wide = false,
}: AuthLayoutProps) {
    // The logo stays on the page's own side: the bare address is the Partner's,
    // and the pages look too alike to notice having changed.
    const { portal } = usePage<{ portal?: SignInPortal }>().props;

    return (
        <div className="bg-background flex min-h-svh flex-col">
            <ImpersonationBanner />
            <div className="flex flex-1 flex-col items-center justify-center gap-6 p-6 md:p-10">
                <div className={cn('w-full max-w-sm', wide && 'md:max-w-3xl')}>
                    <div className="flex flex-col gap-8">
                        <div className="flex flex-col items-center gap-3">
                            <Link
                                href={
                                    portal
                                        ? signInPortals[portal].login()
                                        : home()
                                }
                                className="flex flex-col items-center gap-2 font-medium"
                            >
                                <div className="mb-1 flex h-10 items-center justify-center">
                                    <AppLogoIcon className="h-10 w-auto max-w-56" />
                                </div>
                                <span className="sr-only">{title}</span>
                            </Link>

                            <div className="space-y-2 text-center">
                                <h1 className="text-xl font-semibold tracking-tight">
                                    {title}
                                </h1>
                                <p className="text-muted-foreground text-center text-sm text-balance">
                                    {description}
                                </p>
                            </div>
                        </div>
                        {children}
                        <AuthPageControls />
                    </div>
                </div>
            </div>
        </div>
    );
}
