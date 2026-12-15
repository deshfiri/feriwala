import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import BrandingHead from '@/components/branding-head';
import ImpersonationBanner from '@/components/impersonation-banner';
import NavigationSkeleton from '@/components/navigation-skeleton';
import { useRealtimeUpdates } from '@/hooks/use-realtime-updates';
import { useTranslation } from '@/hooks/use-translation';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { t } = useTranslation();

    useRealtimeUpdates();

    return (
        <AppShell variant="sidebar" className="flex-col">
            <BrandingHead />
            <a
                href="#main-content"
                className="bg-background focus:ring-ring sr-only rounded-md px-3 py-2 focus:not-sr-only focus:absolute focus:z-50 focus:ring-2"
            >
                {t('common.nav.skip')}
            </a>
            {/*
             * The white bar across the whole top, the logo in it, and the rail
             * beside the page: one frame. The page sits inside it on its own
             * canvas with rounded top corners (2026-12-15). Below `lg` there
             * is no rail — the menu slides out over the page — so the page
             * runs plain and full width under the bar, with no outline.
             */}
            <AppSidebarHeader breadcrumbs={breadcrumbs} />
            <div className="flex flex-1">
                <AppSidebar />
                <AppContent
                    id="main-content"
                    variant="sidebar"
                    className="min-h-[calc(100svh-var(--header-height)-var(--safe-top))] min-w-0 overflow-x-clip lg:rounded-t-2xl lg:border-t lg:border-l"
                >
                    <ImpersonationBanner />
                    <NavigationSkeleton mainId="main-content">
                        {children}
                    </NavigationSkeleton>
                </AppContent>
            </div>
        </AppShell>
    );
}
