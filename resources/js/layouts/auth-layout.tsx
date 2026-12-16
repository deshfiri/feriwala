import BrandingHead from '@/components/branding-head';
import { useTranslation } from '@/hooks/use-translation';
import AuthLayoutTemplate from '@/layouts/auth/auth-simple-layout';
import type { AuthHeading } from '@/lib/auth-heading';

/**
 * The frame of every page under `auth/`. Its name comes from `auth-heading.ts`;
 * a page that changes while it is open sets `title` and `description` itself.
 */
export default function AuthLayout({
    titleKey,
    descriptionKey,
    title,
    description,
    wide = false,
    children,
}: Partial<AuthHeading> & {
    title?: string;
    description?: string;
    children: React.ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <>
            <BrandingHead />
            <AuthLayoutTemplate
                title={title ?? (titleKey ? t(titleKey) : '')}
                description={
                    description ?? (descriptionKey ? t(descriptionKey) : '')
                }
                wide={wide}
            >
                {children}
            </AuthLayoutTemplate>
        </>
    );
}
