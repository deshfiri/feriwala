import { router } from '@inertiajs/react';
import { Check, ChevronDown, Languages } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    barMenu,
    headerControl,
    HeaderHint,
    headerIcon,
    useBarMenuFocus,
} from '@/components/header/header-bar';
import { useTranslation } from '@/hooks/use-translation';
import { update } from '@/routes/locale';
import { cn } from '@/lib/utils';

/**
 * Switches the interface between English and Bangla (decision D6).
 *
 * Language is changed on the server, not in the browser, so the choice is stored
 * against the account and follows the person to their next device and session —
 * and so the very next server-rendered response already comes back translated.
 *
 * Each language is written in its own script: someone looking for Bangla scans
 * for "বাংলা", not for the English word "Bangla".
 *
 * Where it sits decides its look. In the top bar (`header`) it is one of the
 * bar's round icon controls below `lg`, the language's code beside the icon
 * from `lg`. At the foot of the slide-out menu (`menu`) it names the language
 * in use, since that is where a phone keeps it (mobile redesign, 2026-12-15).
 * On a signed-out screen (no `variant`) the code shows from `sm`.
 */
export default function LanguageSwitcher({
    variant,
    className,
}: {
    variant?: 'header' | 'menu';
    className?: string;
}) {
    const { t, locale, available } = useTranslation();
    const id = useId();
    const focus = useBarMenuFocus<HTMLButtonElement>();

    if (available.length < 2) {
        return null;
    }

    const inMenu = variant === 'menu';
    const inHeader = variant === 'header';

    const trigger = inMenu ? (
        <DropdownMenuTrigger asChild>
            {/*
             * Its name says what it does, then the language it shows
             * ("Change language English"), so what is read out contains what
             * is on screen.
             */}
            <Button
                ref={focus.trigger}
                variant="ghost"
                aria-labelledby={`${id}-action ${id}-current`}
                className={cn(
                    'bg-muted text-foreground hover:bg-muted/70 data-[state=open]:bg-muted/70 h-10 justify-start gap-2 rounded-lg px-3',
                    className,
                )}
            >
                <Languages
                    aria-hidden="true"
                    className="text-muted-foreground size-4"
                />
                <span id={`${id}-action`} className="sr-only">
                    {t('common.language.switch')}
                </span>
                <span id={`${id}-current`} className="truncate">
                    {available.find((option) => option.value === locale)
                        ?.label ?? locale}
                </span>
                <ChevronDown
                    aria-hidden="true"
                    className="text-muted-foreground ml-auto size-4"
                />
            </Button>
        </DropdownMenuTrigger>
    ) : (
        <HeaderHint label={t('common.language.switch')}>
            <DropdownMenuTrigger asChild>
                <Button
                    ref={focus.trigger}
                    variant="ghost"
                    className={cn(
                        headerControl,
                        'w-10 gap-1.5 px-0',
                        inHeader ? 'lg:w-auto lg:px-3' : 'sm:w-auto sm:px-3',
                        className,
                    )}
                    aria-label={t('common.language.switch')}
                >
                    <Languages aria-hidden="true" className={headerIcon} />
                    {/* Which language is in use, at a glance (2026-12-15). */}
                    <span
                        aria-hidden="true"
                        className={cn(
                            'hidden text-xs font-semibold tracking-wide uppercase',
                            inHeader ? 'lg:inline' : 'sm:inline',
                        )}
                    >
                        {locale}
                    </span>
                </Button>
            </DropdownMenuTrigger>
        </HeaderHint>
    );

    return (
        <DropdownMenu
            // In the bar, as the bar's other menus; in the side menu, as before.
            modal={inHeader ? barMenu.modal : undefined}
        >
            {trigger}

            <DropdownMenuContent
                // In the bar, at the pace of Search's panel (motion.css).
                data-bar-menu={inHeader ? '' : undefined}
                align={inMenu ? 'start' : 'end'}
                side={inMenu ? 'top' : 'bottom'}
                sideOffset={8}
                collisionPadding={8}
                onCloseAutoFocus={focus.onCloseAutoFocus}
                className="w-44"
            >
                <DropdownMenuLabel className="text-muted-foreground text-xs font-medium">
                    {t('common.language.label')}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />

                {available.map((option) => (
                    <DropdownMenuItem
                        key={option.value}
                        onSelect={() =>
                            router.put(
                                update().url,
                                { locale: option.value },
                                {
                                    preserveScroll: true,
                                    // Fetched on hover, in the language of before.
                                    onSuccess: () => router.flushAll(),
                                },
                            )
                        }
                        className={cn(
                            'justify-between',
                            option.value === locale && 'font-semibold',
                        )}
                    >
                        {option.label}
                        {option.value === locale && (
                            <Check
                                aria-hidden="true"
                                className="text-brand size-4"
                            />
                        )}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
