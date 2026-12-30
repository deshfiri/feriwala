import { headerIcon, headerIconControl } from '@/components/header/header-bar';
import { Menu, PanelLeftClose, PanelLeftOpen } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { useSidebar } from '@/components/ui/sidebar';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * The top bar's menu button, the same in every panel. On a computer it folds
 * the rail and opens it again, its arrow pointing the way the rail will go (the
 * owner's pick, 2026-12-30); below `lg`, where there is no rail, it is the three
 * lines every phone app uses and slides the menu out.
 *
 * `ui/sidebar` has a button of its own, but its icons are not from Banij's set.
 */
export default function SidebarToggle({ className }: { className?: string }) {
    const { toggleSidebar, state } = useSidebar();
    const { t } = useTranslation();
    const Panel = state === 'collapsed' ? PanelLeftOpen : PanelLeftClose;

    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            data-sidebar="trigger"
            data-slot="sidebar-trigger"
            className={cn(headerIconControl, 'shrink-0', className)}
            aria-label={t('nav.toggle_sidebar')}
            onClick={toggleSidebar}
        >
            <Menu aria-hidden="true" className={cn(headerIcon, 'lg:hidden')} />
            <Panel
                aria-hidden="true"
                className={cn(headerIcon, 'hidden lg:block')}
            />
        </Button>
    );
}
