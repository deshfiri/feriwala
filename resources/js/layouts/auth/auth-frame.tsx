import type { ElementType, ReactNode, Ref } from 'react';
import { cn } from '@/lib/utils';

/** The logo on the orange top: white, as in the top bar. */
export const authLogo =
    'h-11 w-auto max-w-56 object-contain brightness-0 invert';

/**
 * The look of every sign-in screen (the owner's pick from three designs,
 * 2026-12-30): Banij's orange across the top with the logo on it, and a card
 * over its edge that says what the screen is and holds the form. On a phone the
 * card is the page itself, rising over the orange with rounded corners.
 *
 * The orange is the top bar's own (`.banij-bar`), so what stands on it is white
 * and a pull past the top shows more of it. The card starts at one height on
 * every one of these screens, whatever is in it: centred instead, the logo would
 * leave the orange on a tall screen, and move from one screen to the next.
 */
export default function AuthFrame({
    logo,
    title,
    description,
    wide = false,
    above,
    controls,
    titleAs: Title = 'h1',
    descriptionAs: Description = 'p',
    cardRef,
    children,
}: {
    logo: ReactNode;
    title?: string;
    description?: string;
    /** Room for a form in two columns. */
    wide?: boolean;
    above?: ReactNode;
    /** Small controls in the top right corner, on the orange. */
    controls?: ReactNode;
    titleAs?: ElementType;
    descriptionAs?: ElementType;
    cardRef?: Ref<HTMLDivElement>;
    children: ReactNode;
}) {
    return (
        <div className="bg-background sm:not-dark:bg-surface-subtle flex min-h-svh flex-col">
            {above}
            <div className="banij-bar relative flex h-[calc(10.5rem+var(--safe-top))] shrink-0 items-end justify-center pb-16 sm:h-[clamp(14.5rem,35svh,21.5rem)] sm:pb-36">
                {controls && (
                    <div className="absolute top-[calc(var(--safe-top)+0.375rem)] right-2 flex items-center gap-1 sm:right-3.5">
                        {controls}
                    </div>
                )}
                {logo}
                {/* The page's own top edge, its corners rounded at both sides
                    of the screen, as under the top bar once signed in. */}
                <div
                    aria-hidden="true"
                    className="bg-background not-dark:bg-surface-subtle absolute inset-x-0 bottom-0 hidden h-6 rounded-t-3xl sm:block"
                />
            </div>
            <div className="bg-background relative -mt-6 flex-1 rounded-t-3xl sm:-mt-30 sm:bg-transparent sm:px-6 sm:pb-10">
                <div
                    ref={cardRef}
                    className={cn(
                        'sm:bg-card mx-auto grid w-full max-w-md gap-6 px-5 pt-7 pb-[calc(2rem+var(--safe-bottom))] sm:rounded-2xl sm:border sm:px-8 sm:pt-8 sm:pb-7 sm:shadow-lg',
                        wide ? 'sm:max-w-190' : 'sm:max-w-110',
                    )}
                >
                    <div className="grid gap-1.5 text-center">
                        <Title className="text-xl font-semibold tracking-tight sm:text-2xl">
                            {title}
                        </Title>
                        {description && (
                            <Description className="text-muted-foreground text-sm text-balance">
                                {description}
                            </Description>
                        )}
                    </div>
                    {children}
                </div>
            </div>
        </div>
    );
}

/** The last line of a sign-in card: another way on, in words and a link. */
export function AuthFootnote({ children }: { children: ReactNode }) {
    return (
        <p className="text-muted-foreground text-center text-sm">{children}</p>
    );
}
