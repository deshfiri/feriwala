import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import AuthPageControls from '@/components/auth-page-controls';
import ImpersonationBanner from '@/components/impersonation-banner';
import AuthFrame from '@/layouts/auth/auth-frame';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';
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
        <AuthFrame
            title={title}
            description={description}
            wide={wide}
            above={<ImpersonationBanner />}
            foot={<AuthPageControls />}
            logo={
                <Link
                    href={portal ? signInPortals[portal].login() : home()}
                    className="flex flex-col items-center gap-2 font-medium"
                >
                    <div className="mb-1 flex h-10 items-center justify-center">
                        <AppLogoIcon className="h-10 w-auto max-w-56" />
                    </div>
                    <span className="sr-only">{title}</span>
                </Link>
            }
        >
            {children}
        </AuthFrame>
    );
}
