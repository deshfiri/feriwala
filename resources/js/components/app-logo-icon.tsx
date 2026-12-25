import { usePage } from '@inertiajs/react';
import type { ImgHTMLAttributes } from 'react';
import { cn } from '@/lib/utils';

type AppLogoIconProps = Omit<ImgHTMLAttributes<HTMLImageElement>, 'src'>;

/**
 * The platform logo, from the shared branding contract.
 *
 * An image rather than an inline SVG, because the logo is whatever an
 * administrator uploaded — so it takes image attributes, and it is sized by its
 * height with its width following. The shipped logo, in a screen's size, if the
 * contract is absent.
 */
export default function AppLogoIcon(props: AppLogoIconProps) {
    const { branding, name } = usePage().props;

    return <LogoImage url={branding?.logo_url} name={name} {...props} />;
}

/** The same, for what is mounted beside the page and has no page to ask. */
export function LogoImage({
    url,
    name,
    alt,
    className,
    ...props
}: AppLogoIconProps & { url?: string | null; name?: string }) {
    return (
        <img
            src={url ?? '/images/logo-screen.webp'}
            alt={alt ?? name ?? 'Banij'}
            decoding="async"
            className={cn('object-contain', className)}
            {...props}
        />
    );
}
