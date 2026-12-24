import { Monitor, Moon, Sun, type LucideIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    barMenu,
    HeaderHint,
    headerIcon,
    headerIconControl,
    useBarMenuFocus,
} from '@/components/header/header-bar';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * Light, dark, or whatever the device says — from the header (§33.1).
 *
 * The same three choices, the same hook, and the same stored preference as the
 * appearance settings page; this only saves somebody a trip there. It is a radio
 * group, so the menu announces which of the three is chosen rather than offering
 * three unrelated commands.
 *
 * The trigger shows the theme actually on screen. Both marks are rendered and
 * the `dark` class picks one, so the icon is right before hydration and flips
 * with the device when the choice is System.
 *
 * In the computer's bar only: below `lg` the choice sits at the foot of the
 * slide-out menu (mobile redesign, 2026-12-15).
 */
export default function AppearanceMenu({ className }: { className?: string }) {
    const { appearance, updateAppearance } = useAppearance();
    const { t } = useTranslation();

    const focus = useBarMenuFocus<HTMLButtonElement>();
    const options: { value: Appearance; icon: LucideIcon; label: string }[] = [
        { value: 'light', icon: Sun, label: t('common.appearance.light') },
        { value: 'dark', icon: Moon, label: t('common.appearance.dark') },
        {
            value: 'system',
            icon: Monitor,
            label: t('common.appearance.system'),
        },
    ];

    return (
        <DropdownMenu {...barMenu}>
            <HeaderHint label={t('common.appearance.label')}>
                <DropdownMenuTrigger asChild>
                    <Button
                        ref={focus.trigger}
                        variant="ghost"
                        size="icon"
                        className={cn(headerIconControl, className)}
                        aria-label={t('common.appearance.label')}
                    >
                        <Sun
                            aria-hidden="true"
                            className={cn(headerIcon, 'dark:hidden')}
                        />
                        <Moon
                            aria-hidden="true"
                            className={cn(headerIcon, 'hidden dark:block')}
                        />
                    </Button>
                </DropdownMenuTrigger>
            </HeaderHint>

            <DropdownMenuContent
                // Opens at the pace of Search's panel (motion.css).
                data-bar-menu=""
                align="end"
                sideOffset={8}
                collisionPadding={8}
                onCloseAutoFocus={focus.onCloseAutoFocus}
                className="w-48"
            >
                <DropdownMenuLabel className="text-muted-foreground text-xs font-medium">
                    {t('common.appearance.label')}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />

                <DropdownMenuRadioGroup
                    value={appearance}
                    onValueChange={(value) =>
                        updateAppearance(value as Appearance)
                    }
                >
                    {options.map(({ value, icon: Icon, label }) => (
                        <DropdownMenuRadioItem key={value} value={value}>
                            <Icon aria-hidden="true" />
                            {label}
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
