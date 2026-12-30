import type { SignInPortal } from '@/lib/sign-in-portal';

export type AuthHeading = {
    titleKey: string;
    descriptionKey?: string;
    /** Room for a form in two columns. */
    wide?: boolean;
};

export type AuthPageProps = {
    portal?: SignInPortal;
    channel?: 'email' | 'mobile';
    step?: 'email' | 'mobile' | 'confirm';
    expired?: boolean;
    verified?: boolean;
};

/**
 * The name and first line of each page under `auth/`, as translation keys.
 *
 * Kept here rather than set by the pages, because the frame is drawn before the
 * page in it runs. Left to the pages, the first HTML had no name, and on a slow
 * connection people looked for seconds at a sign-in form that did not say
 * whether it was the Partner's, staff's or a vendor's.
 */
export function authHeading(
    component: string,
    props: AuthPageProps,
): AuthHeading {
    switch (component) {
        case 'auth/login':
            return {
                titleKey: `auth.login.heading.${props.portal ?? 'partner'}`,
                descriptionKey: 'auth.login.intro',
            };
        case 'auth/register':
            return {
                titleKey: 'auth.register.layout_title',
                descriptionKey: 'auth.register.layout_description',
                wide: true,
            };
        case 'auth/forgot-password':
            return {
                titleKey: `auth.forgot.heading.${props.portal ?? 'partner'}`,
                descriptionKey: 'auth.forgot.description',
            };
        case 'auth/reset-password':
            return {
                titleKey: 'auth.reset.title',
                descriptionKey: 'auth.reset.description',
            };
        case 'auth/confirm-password':
            return {
                titleKey: 'auth.confirm.title',
                descriptionKey: 'auth.confirm.description',
            };
        case 'auth/verify':
            return {
                titleKey:
                    props.step === 'mobile'
                        ? 'auth.verify.mobile_title'
                        : 'auth.verify.email_title',
            };
        case 'auth/verify-contact':
            return { titleKey: verifyContactTitle(props) };
        // The page itself changes these once a recovery code is asked for.
        case 'auth/two-factor-challenge':
            return {
                titleKey: 'auth.two_factor.code_title',
                descriptionKey: 'auth.two_factor.code_description',
            };
        default:
            throw new Error(`${component} needs a name in auth-heading.ts.`);
    }
}

export function verifyContactTitle({
    channel = 'email',
    expired = false,
    verified = false,
}: AuthPageProps): string {
    if (expired) {
        return 'contact_verification.page.expired_title';
    }

    return verified
        ? 'contact_verification.page.done_title'
        : `contact_verification.page.${channel}_title`;
}
