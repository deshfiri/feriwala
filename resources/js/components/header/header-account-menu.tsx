import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ChevronDown } from '@/components/icons';
import {
    barMenu,
    headerControl,
    useBarMenuFocus,
} from '@/components/header/header-bar';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';

/**
 * The account menu at the end of the top bar (§33.2), one control for every
 * panel: in Banij's own it opens onto the person signed in, in the vendor
 * portal onto the business (2026-12-15: "make the UI same to same").
 *
 * It lives in the bar rather than at the rail's foot so there is exactly one
 * place to find it, whether the rail is expanded, collapsed to icons, or
 * closed altogether on a phone. On a wide screen the name sits beside the
 * picture, so whose session this is reads at a glance; below `lg` it is the
 * picture alone in a round 40px target, like the bar's other controls. The
 * menu is the same width and corner in every panel.
 */
export function HeaderAccountMenu({
    label,
    name,
    avatar,
    children,
}: {
    /** Whose account the button opens, as a screen reader says it. */
    label: string;
    /** Shown beside the picture from `xl`. */
    name?: string | null;
    avatar: ReactNode;
    /** Who is signed in, where to go, and last, the way out. */
    children: ReactNode;
}) {
    const focus = useBarMenuFocus<HTMLButtonElement>();

    return (
        <DropdownMenu {...barMenu}>
            <DropdownMenuTrigger asChild>
                <button
                    ref={focus.trigger}
                    type="button"
                    className={cn(
                        headerControl,
                        'flex size-10 items-center justify-center gap-2 focus-visible:ring-2 focus-visible:outline-hidden lg:w-auto lg:min-w-0 lg:shrink lg:justify-start lg:px-0.5 xl:pr-2.5',
                        'focus-visible:ring-ring/50',
                    )}
                    aria-label={label}
                    data-test="header-user-menu"
                >
                    {avatar}
                    {name ? (
                        // Beside the wallet and cart there is room for the
                        // name from 1440px; it shortens before anything else.
                        <span className="text-foreground hidden max-w-40 min-w-0 truncate text-sm font-medium xl:block xl:group-data-[tools=true]/bar-end:hidden min-[90rem]:group-data-[tools=true]/bar-end:block">
                            {name}
                        </span>
                    ) : null}
                    <ChevronDown
                        aria-hidden="true"
                        className="hidden size-3.5 shrink-0 xl:block"
                    />
                </button>
            </DropdownMenuTrigger>

            <DropdownMenuContent
                align="end"
                sideOffset={8}
                // Never closer than 8px to a phone's edge.
                collisionPadding={8}
                onCloseAutoFocus={focus.onCloseAutoFocus}
                className="w-64 max-w-[calc(100vw-1rem)] rounded-xl p-1.5"
            >
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Banij's own account menu: the person signed in, by their first name on a
 * wide screen; the full name, the email, Settings and Log out inside.
 */
export function HeaderUserMenu() {
    const { auth } = usePage().props;
    const firstName = auth.user.name.trim().split(/\s+/)[0] ?? auth.user.name;

    return (
        <HeaderAccountMenu
            label={auth.user.name}
            name={firstName}
            avatar={<UserInfo user={auth.user} showName={false} />}
        >
            <UserMenuContent user={auth.user} />
        </HeaderAccountMenu>
    );
}

/**
 * The round picture on the account button, 32px: the picture when there is
 * one, else the initials on the brand's soft tint — the same circle as the
 * person's own in Banij's panels.
 */
export function HeaderAvatar({
    name,
    src,
}: {
    name: string;
    src?: string | null;
}) {
    const getInitials = useInitials();

    return (
        <Avatar className="size-8 shrink-0 overflow-hidden rounded-full">
            {src ? <AvatarImage src={src} alt={name} /> : null}
            <AvatarFallback className="bg-brand-subtle text-brand rounded-full text-xs font-semibold">
                {getInitials(name)}
            </AvatarFallback>
        </Avatar>
    );
}
