import { Link } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import AuthPageControls from '@/components/auth-page-controls';
import { cn } from '@/lib/utils';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
    wide = false,
}: AuthLayoutProps) {
    return (
        <div className="bg-background flex min-h-svh flex-col items-center gap-6 p-6 md:justify-center md:p-10">
            <AuthPageControls />
            <div
                className={cn(
                    'my-auto w-full max-w-sm md:my-0',
                    wide && 'md:max-w-3xl',
                )}
            >
                <div className="flex flex-col gap-8">
                    <div className="flex flex-col items-center gap-3">
                        <Link
                            href={home()}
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
                </div>
            </div>
        </div>
    );
}
