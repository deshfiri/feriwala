import { createInertiaApp, http, router } from '@inertiajs/react';
import { ConfirmProvider } from '@/components/confirm/confirm-provider';
import ErrorDialogHost from '@/components/errors/error-dialog-host';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import { repeatErrorToasts } from '@/hooks/use-error-toast';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import SupplierLayout from '@/layouts/supplier-layout';
import { authHeading } from '@/lib/auth-heading';
import type { AuthPageProps } from '@/lib/auth-heading';
import { compressFormData } from '@/lib/image-compression';
import { syncDocumentLocale } from '@/lib/sync-document-locale';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

router.on('success', (event) => syncDocumentLocale(event.detail.page.props));

// Every refused form, even when it is refused in the same words as before.
router.on('error', (event) => repeatErrorToasts(event.detail.errors));

// Every photo any form uploads goes up under 2 MB (D66): one place, so no
// upload screen, today's or a future one, has to remember to do it.
http.onRequest(async (config) =>
    config.data instanceof FormData
        ? { ...config, data: await compressFormData(config.data) }
        : config,
);

/**
 * Screens that draw their own full-screen, two-panel shell. Every other page
 * under `auth/`, the vendor's sign-in screens among them, still gets the shared
 * auth layout — they had all lost it, which left register, password reset,
 * email verification and the two-factor challenge rendering with no frame,
 * title or logo at all.
 */
const fullScreenPages = new Set(['welcome']);

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name, page) => {
        switch (true) {
            case fullScreenPages.has(name):
                return null;
            case name.startsWith('auth/'):
                return [
                    AuthLayout,
                    authHeading(name, page.props as AuthPageProps),
                ];
            case name.startsWith('supplier/'):
                return SupplierLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {/* The one "Are you sure?" dialog every dangerous action asks through. */}
                <ConfirmProvider>
                    {app}
                    {/* A notification can be closed while a window is open under
                        it: the window turns clicks off for the rest of the page,
                        and would take this one as a click beside itself. */}
                    <div
                        className="pointer-events-auto"
                        onPointerDown={(event) => event.stopPropagation()}
                    >
                        <Toaster />
                    </div>
                    {/* Every failed request, explained in one pop-up. */}
                    <ErrorDialogHost />
                </ConfirmProvider>
            </TooltipProvider>
        );
    },
    progress: {
        // The brand token, so the bar re-themes with the page instead of
        // carrying a grey that belongs to neither mode.
        color: 'var(--brand)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
