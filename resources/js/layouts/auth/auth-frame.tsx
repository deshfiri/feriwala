import type { ElementType, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * The look of every sign-in screen: the logo, what the screen is, the form
 * under it and a line of small things at its foot.
 */
export default function AuthFrame({
    logo,
    title,
    description,
    wide = false,
    above,
    foot,
    titleAs: Title = 'h1',
    descriptionAs: Description = 'p',
    children,
}: {
    logo: ReactNode;
    title?: string;
    description?: string;
    /** Room for a form in two columns. */
    wide?: boolean;
    above?: ReactNode;
    foot?: ReactNode;
    titleAs?: ElementType;
    descriptionAs?: ElementType;
    children: ReactNode;
}) {
    return (
        <div className="bg-background flex min-h-svh flex-col">
            {above}
            <div className="flex flex-1 flex-col items-center justify-center gap-6 p-6 md:p-10">
                <div className={cn('w-full max-w-sm', wide && 'md:max-w-5xl')}>
                    <div className="flex flex-col gap-8">
                        <div className="flex flex-col items-center gap-3">
                            {logo}

                            <div className="space-y-2 text-center">
                                <Title className="text-xl font-semibold tracking-tight">
                                    {title}
                                </Title>
                                <Description className="text-muted-foreground text-center text-sm text-balance">
                                    {description}
                                </Description>
                            </div>
                        </div>
                        {children}
                        {foot}
                    </div>
                </div>
            </div>
        </div>
    );
}
