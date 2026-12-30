import { Link, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import AuthPageControls from '@/components/auth-page-controls';
import ImpersonationBanner from '@/components/impersonation-banner';
import { useArrivalOfNext } from '@/hooks/use-page-arrival';
import AuthFrame, { authLogo } from '@/layouts/auth/auth-frame';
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
    const { component, props } = usePage<{
        portal?: SignInPortal;
        step?: string;
    }>();
    const { portal, step = '' } = props;

    // The card stays where it is; what the next page or step says in it comes up
    // softly, as every page of Banij does.
    const card = useRef<HTMLDivElement>(null);
    useArrivalOfNext(card, `${component} ${step}`);

    return (
        <AuthFrame
            title={title}
            description={description}
            wide={wide}
            cardRef={card}
            above={<ImpersonationBanner />}
            controls={<AuthPageControls />}
            logo={
                <Link
                    href={portal ? signInPortals[portal].login() : home()}
                    className="focus-visible:ring-ring rounded-lg outline-none focus-visible:ring-2 focus-visible:ring-offset-4 focus-visible:ring-offset-(--brand-base)"
                >
                    <AppLogoIcon className={authLogo} />
                </Link>
            }
        >
            {children}
        </AuthFrame>
    );
}
