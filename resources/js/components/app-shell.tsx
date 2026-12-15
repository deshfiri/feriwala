import { router, usePage } from '@inertiajs/react';
import { useEffect, type ReactNode } from 'react';
import { SidebarProvider, useSidebar } from '@/components/ui/sidebar';
import type { AppVariant } from '@/types';

type Props = {
    children: ReactNode;
    variant?: AppVariant;
    className?: string;
};

export function AppShell({ children, variant = 'sidebar', className }: Props) {
    const isOpen = usePage().props.sidebarOpen;

    if (variant === 'header') {
        return (
            <div className="flex min-h-screen w-full flex-col">{children}</div>
        );
    }

    return (
        <SidebarProvider
            defaultOpen={isOpen}
            className={className}
            /*
             * Set here rather than in `ui/sidebar.tsx`, which is vendored and
             * must not be hand-edited — the provider reads these off its own
             * style, which is the supported way to size the rail.
             */
            style={
                {
                    '--sidebar-width': '16.25rem',
                    '--sidebar-width-icon': '3.25rem',
                } as React.CSSProperties
            }
        >
            <MenuAutoClose />
            {children}
        </SidebarProvider>
    );
}

/**
 * Below `lg` the navigation is a menu sliding out over the page. Whatever
 * takes the person to another page — a row in the menu, Search pages, a
 * notification, the browser's back gesture — the menu is shut when the page
 * arrives, so the page asked for is what they see. A row in the menu also
 * shuts it the moment it is tapped (`NavMain`); this catches every other way.
 *
 * It is shut too when the screen grows past `lg` and the rail takes over (a
 * tablet turned sideways), so turning it back does not bring the menu out
 * again unasked.
 */
function MenuAutoClose() {
    const { isMobile, setOpenMobile } = useSidebar();

    useEffect(
        () => router.on('navigate', () => setOpenMobile(false)),
        [setOpenMobile],
    );

    useEffect(() => {
        if (!isMobile) {
            setOpenMobile(false);
        }
    }, [isMobile, setOpenMobile]);

    return null;
}
